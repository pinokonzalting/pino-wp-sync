#!/usr/bin/env bash
# Runs the cases of docs/wp-endpoint-spec.md section 10 (plus a few extras) against the local Docker stack.
#
#   bash tests/run-tests.sh
#
# Needs: the stack running with pino-monday-sync active, docker compose, curl, openssl, python3.
# Creates its own users (pino-test-<run>-*@example.com) and removes them again, so it can be run repeatedly.
# Also deletes the plugin's options (pino_monday_sync_*): locally every setting is a wp-config constant.
# Prints one PASS/FAIL line per case and a summary; exits non-zero if any case fails.

set -uo pipefail
cd "$(dirname "$0")/.." || exit 2

BASE_URL=${BASE_URL:-http://localhost:8080}
ENDPOINT="$BASE_URL/wp-json/pino/v1/membership"
MAILPIT=${MAILPIT:-http://localhost:8026}
TOKEN=${PINO_TOKEN:-lokalni-testni-token-pino-monday-sync} # its SHA-256 is PINO_MONDAY_TOKEN_HASH in docker-compose.yml

RUN=$(date +%s)
A="pino-test-$RUN-a@example.com"   # main member
A2="pino-test-$RUN-a2@example.com" # main member's new e-mail (case 6)
B="pino-test-$RUN-b@example.com"   # another user (cases 7, 13c)
C="pino-test-$RUN-c@example.com"   # dry run for a new member (case 11)
D="pino-test-$RUN-d@example.com"   # rejected requests (cases 10, 13, 16, 17)
E="pino-test-$RUN-e@example.com"   # real login (case 20)
F="pino-test-$RUN-f@example.com"   # concurrent calls (case 21)
G="pino-test-$RUN-g@example.com"   # display_name (case 14)
H="pino-test-$RUN-h@example.com"   # settings from the options (case 15)
I="pino-test-$RUN-i@example.com"   # constants win over the options (case 15)
ADM="pino-test-$RUN-admin@example.com" # administrator (case 15)
SUB="pino-test-$RUN-sub@example.com"   # subscriber (case 15)

E1='2027-02-28 23:59:59'
E2='2027-08-31 23:59:59'
E3='2028-02-29 23:59:59'
E4='2028-08-31 23:59:59'

PASS=0
FAIL=0
CALLS=0
RESP='null'
STATUS=''
S='null'
T='null'
PAGE_FILE='' # HTML page for checks (as p), when set

# --- helpers -------------------------------------------------------------------------------------

# wp_helper COMMAND [ARGS...]: runs tests/wp-helper.php in the wpcli container, prints its JSON line.
wp_helper() {
	docker compose run --rm -T wpcli wp eval-file - "$@" <tests/wp-helper.php 2>/dev/null | tail -n 1
}

# wp_helper_cfg EXTRA COMMAND [ARGS...]: like wp_helper, but in a wpcli process whose wp-config extra is EXTRA
# instead of the one in docker-compose.yml (e.g. without the PINO_* constants).
wp_helper_cfg() {
	local extra=$1
	shift
	docker compose run --rm -T -e WORDPRESS_CONFIG_EXTRA="$extra" wpcli wp eval-file - "$@" <tests/wp-helper.php 2>/dev/null | tail -n 1
}

# The wp-config extra of docker-compose.yml without the PINO_* constants.
EXTRA_BASE="define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false); define('WP_ENVIRONMENT_TYPE', 'local');"

# sha256 STRING: lowercase hex SHA-256.
sha256() {
	printf '%s' "$1" | openssl dgst -sha256 | sed 's/^.* //'
}

TOKEN_HASH=$(sha256 "$TOKEN")

# call BODY [MODE] [TOKEN]: POSTs BODY, sets STATUS and RESP.
# MODE: ok (default; X-Pino-Token is TOKEN, default $TOKEN), notoken (no header), emptytoken (empty header).
call() {
	local body=$1 mode=${2:-ok} token=${3:-$TOKEN} out

	local -a headers=(-H 'Content-Type: application/json')
	case $mode in
		notoken) ;;
		emptytoken) headers+=(-H 'X-Pino-Token;') ;;
		*) headers+=(-H "X-Pino-Token: $token") ;;
	esac

	out=$(curl -s -w '\n%{http_code}' -X POST "$ENDPOINT" "${headers[@]}" --data-binary "$body")
	STATUS=${out##*$'\n'}
	RESP=${out%$'\n'*}
	[ -n "$RESP" ] || RESP='null'
	CALLS=$((CALLS + 1))
}

# member_body ITEM EMAIL LEVEL EXPIRATION PIN [WP_USER_ID] [EXTRA_JSON] [FIRST_NAME]
# An empty LEVEL leaves the `level` key out of the body. FIRST_NAME defaults to Ana; "-" leaves `first_name` out.
member_body() {
	local uid_part='' level_part='' first_part='' first=${8:-Ana}
	[ -n "${6:-}" ] && uid_part=",\"wp_user_id\":$6"
	[ -n "$3" ] && level_part=",\"level\":\"$3\""
	[ "$first" != - ] && first_part="\"first_name\":\"$first\","
	printf '{"monday_item_id":"%s"%s,"email":"%s",%s"last_name":"Test"%s,"expiration":"%s","pin":"%s"%s}' \
		"$1" "$uid_part" "$2" "$first_part" "$level_part" "$4" "$5" "${7:-}"
}

# py EXPR: evaluates a Python expression with r = $RESP, s = $S, t = $T (parsed JSON), p = text of $PAGE_FILE.
py() {
	python3 - "$1" "$RESP" "$S" "$T" "$PAGE_FILE" <<'PY'
import json, re, sys

def load(raw):
    try:
        return json.loads(raw)
    except ValueError:
        return None

def only(state):
    """The member's single enabled membership, or None."""
    ms = [m for m in state["memberships"] if str(m["disabled"]) == "0"]
    return ms[0] if len(ms) == 1 and len(state["memberships"]) == 1 else None

def chosen(html, field):
    """Selected option values of the settings page's level select for FIELD, or None if it is not there."""
    m = re.search(r'<select id="pino-monday-sync-' + field + r'"[^>]*>(.*?)</select>', html or "", re.S)
    return re.findall(r'<option value="(\d*)"[^>]*\bselected\b', m.group(1)) if m else None

def page(path):
    try:
        with open(path, encoding="utf-8", errors="replace") as f:
            return f.read()
    except OSError:
        return ""

env = {"r": load(sys.argv[2]), "s": load(sys.argv[3]), "t": load(sys.argv[4]), "p": page(sys.argv[5]) if sys.argv[5] else "",
       "only": only, "chosen": chosen, "re": re}
try:
    ok = bool(eval("(" + sys.argv[1] + ")", env))  # parentheses allow multi-line expressions
except Exception:
    ok = False
sys.exit(0 if ok else 1)
PY
}

# jget JSON EXPR: prints a value from JSON (as d).
jget() {
	python3 -c 'import json, sys; d = json.loads(sys.argv[1]); print(eval(sys.argv[2], {"d": d}))' "$1" "$2" 2>/dev/null
}

short() {
	printf '%s' "$1" | tr '\n' ' ' | head -c 300
}

case_begin() {
	CASE=$1
	ERRS=()
}

# check WHY EXPR: records WHY as a failure unless EXPR holds.
check() {
	py "$2" || ERRS+=("$1")
}

status_is() {
	[ "$STATUS" = "$1" ] || ERRS+=("HTTP $STATUS, expected $1: $(short "$RESP")")
}

same_state() {
	case $1 in
		'[{"user":{'*) ;;
		*) ERRS+=("no state snapshot (wp-cli failed?): $(short "$1")") ;;
	esac
	[ "$1" = "$2" ] || ERRS+=("state changed: before $(short "$1") after $(short "$2")")
}

# same_settings BEFORE AFTER: records a failure unless both settings-get snapshots are real and equal.
same_settings() {
	case $1 in
		'{"options":{"pino_monday_sync_'*) ;;
		*) ERRS+=("no settings snapshot (wp-cli failed or no options?): $(short "$1")") ;;
	esac
	[ "$1" = "$2" ] || ERRS+=("options changed: before $(short "$1") after $(short "$2")")
}

case_end() {
	if [ ${#ERRS[@]} -eq 0 ]; then
		PASS=$((PASS + 1))
		printf 'PASS  %s\n' "$CASE"
	else
		FAIL=$((FAIL + 1))
		local msg=${ERRS[0]} e
		for e in "${ERRS[@]:1}"; do msg+=" | $e"; done
		printf 'FAIL  %s\n      %s\n' "$CASE" "$msg"
	fi
}

# login EMAIL PASSWORD JAR: logs in through wp-login.php and keeps the cookies in JAR; non-zero on failure.
login() {
	local headers
	headers=$(curl -s -o /dev/null -D - -c "$3" \
		-b 'wordpress_test_cookie=WP%20Cookie%20check' \
		--data-urlencode "log=$1" --data-urlencode "pwd=$2" \
		--data-urlencode 'wp-submit=Log In' --data-urlencode 'testcookie=1' \
		--data-urlencode "redirect_to=$BASE_URL/wp-admin/" \
		"$BASE_URL/wp-login.php")
	grep -qi '^set-cookie: wordpress_logged_in' <<<"$headers"
}

# get_page JAR PATH: GETs a wp-admin page as JAR's user into $PAGE_FILE, sets STATUS and RESP (start of the page).
get_page() {
	STATUS=$(curl -s -b "$1" -o "$PAGE_FILE" -w '%{http_code}' "$BASE_URL/wp-admin/$2")
	RESP=$(head -c 300 "$PAGE_FILE")
}

# settings_post JAR [CURL_ARGS...]: POSTs the settings form to admin-post.php as JAR's user, with the given
# fields (--data-urlencode name=value). Body to $PAGE_FILE; sets STATUS, LOCATION and RESP (start of the body).
settings_post() {
	local jar=$1 out
	shift
	out=$(curl -s -b "$jar" -o "$PAGE_FILE" -w '%{http_code} %{redirect_url}' \
		--data-urlencode 'action=pino_monday_sync_save' "$@" "$BASE_URL/wp-admin/admin-post.php")
	STATUS=${out%% *}
	LOCATION=${out#* }
	RESP=$(head -c 300 "$PAGE_FILE")
}

# mail_ids: JSON list of the IDs of all messages in Mailpit.
mail_ids() {
	python3 - "$MAILPIT" <<'PY'
import json, sys, urllib.request
data = json.load(urllib.request.urlopen(sys.argv[1] + "/api/v1/messages?limit=1000"))
print(json.dumps([m["ID"] for m in data.get("messages") or []]))
PY
}

# mail_new BEFORE ADDR...: JSON list of new messages (not in BEFORE) that mention any ADDR anywhere.
mail_new() {
	python3 - "$MAILPIT" "$@" <<'PY'
import json, sys, urllib.request
base, before, addrs = sys.argv[1], set(json.loads(sys.argv[2])), [a.lower() for a in sys.argv[3:]]
data = json.load(urllib.request.urlopen(base + "/api/v1/messages?limit=1000"))
out = []
for m in data.get("messages") or []:
    if m["ID"] in before:
        continue
    full = json.load(urllib.request.urlopen(base + "/api/v1/message/" + m["ID"]))
    rcpts = [x.get("Address", "").lower() for k in ("To", "Cc", "Bcc") for x in (full.get(k) or [])]
    text = " ".join(str(full.get(k) or "") for k in ("Subject", "Text", "HTML")).lower()
    if any(a in rcpts or a in text for a in addrs):
        out.append({"subject": full.get("Subject"), "to": rcpts})
print(json.dumps(out))
PY
}

# no_mail BEFORE ADDR...: records a failure if any new message mentions one of the addresses.
no_mail() {
	local new
	new=$(mail_new "$@")
	[ "$new" = '[]' ] || ERRS+=("unexpected mail: $new")
}

# --- setup ---------------------------------------------------------------------------------------

echo "pino-monday-sync tests, run $RUN"

code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/wp-json/pino/v1")
if [ "$code" != 200 ]; then
	echo "ABORT: $BASE_URL/wp-json/pino/v1 returned HTTP $code. Is the stack up and the plugin active?"
	exit 2
fi

wp_helper cleanup >/dev/null
LOG_START=$(jget "$(wp_helper log-count)" "d['count']")
if [ -z "$LOG_START" ]; then
	echo "ABORT: tests/wp-helper.php did not run (docker compose run wpcli)."
	exit 2
fi

# --- 1. new member ---------------------------------------------------------------------------------

case_begin "1   new member -> created, user + customer + Plus membership + PIN note, activation mail"
M0=$(mail_ids)
BODY1=$(member_body 9001 "$A" plus "$E1" 5123)
call "$BODY1"
status_is 200
check "response: $(short "$RESP")" \
	"r['action'] == 'created' and r['is_new_user'] is True and r['dry_run'] is False
	 and r['changes'] == ['user', 'customer', 'membership', 'pin_note']
	 and all(isinstance(r[k], int) for k in ('wp_user_id', 'customer_id', 'membership_id'))"
UID_A=$(jget "$RESP" "d['wp_user_id']")
CID_A=$(jget "$RESP" "d['customer_id']")
MID_A=$(jget "$RESP" "d['membership_id']")
S=$(wp_helper state "$A")
check "user: $(short "$S")" \
	"s[0]['user']['ID'] == r['wp_user_id'] and s[0]['user']['user_login'] == '$A' and s[0]['user']['user_email'] == '$A'
	 and s[0]['user']['first_name'] == 'Ana' and s[0]['user']['last_name'] == 'Test' and s[0]['user']['display_name'] == 'Ana'"
check "customer/membership: $(short "$S")" \
	"int(s[0]['customer']['id']) == r['customer_id'] and int(only(s[0])['id']) == r['membership_id']
	 and only(s[0])['object_id'] == '2' and only(s[0])['status'] == 'active' and only(s[0])['expiration_date'] == '$E1'"
check "PIN note missing: $(short "$S")" "'PIN: 5123 (monday item 9001)' in s[0]['customer']['notes']"
T=$(mail_new "$M0" "$A")
check "no activation mail to member: $T" "any('has been activated' in (m['subject'] or '') and '$A' in m['to'] for m in t)"
case_end

# --- 2. same call again (also the retry after an interrupted first call) -----------------------------

case_begin "2   same call again, no wp_user_id, never logged in -> unchanged, is_new_user=true, nothing written"
M0=$(mail_ids)
S_BEFORE=$S
call "$BODY1"
status_is 200
check "response: $(short "$RESP")" \
	"r['action'] == 'unchanged' and r['changes'] == [] and r['is_new_user'] is True
	 and (r['wp_user_id'], r['customer_id'], r['membership_id']) == ($UID_A, $CID_A, $MID_A)"
S=$(wp_helper state "$UID_A")
same_state "$S_BEFORE" "$S"
no_mail "$M0" "$A"
case_end

case_begin "2b  member has logged in (helper sets last_login) -> same call gives is_new_user=false"
S=$(wp_helper login-mark "$UID_A")
check "last_login not set by helper: $(short "$S")" "s[0]['customer']['last_login'] not in (None, '')"
S_BEFORE=$S
M0=$(mail_ids)
call "$BODY1"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'unchanged' and r['is_new_user'] is False and r['changes'] == []"
S=$(wp_helper state "$UID_A")
same_state "$S_BEFORE" "$S"
no_mail "$M0" "$A"
case_end

# --- 3. level change ---------------------------------------------------------------------------------

case_begin "3   same member, level premium -> updated, still one membership, no mail"
M0=$(mail_ids)
call "$(member_body 9001 "$A" premium "$E1" 5123 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" \
	"r['action'] == 'updated' and r['changes'] == ['membership'] and r['is_new_user'] is False
	 and (r['wp_user_id'], r['membership_id']) == ($UID_A, $MID_A)"
S=$(wp_helper state "$UID_A")
check "membership: $(short "$S")" \
	"int(only(s[0])['id']) == $MID_A and only(s[0])['object_id'] == '3' and only(s[0])['status'] == 'active'
	 and only(s[0])['expiration_date'] == '$E1'"
no_mail "$M0" "$A"
case_end

# --- 4. later expiration -------------------------------------------------------------------------------

case_begin "4   same member, later expiration -> updated"
M0=$(mail_ids)
call "$(member_body 9001 "$A" premium "$E2" 5123 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'updated' and r['changes'] == ['membership']"
S=$(wp_helper state "$UID_A")
check "membership: $(short "$S")" \
	"int(only(s[0])['id']) == $MID_A and only(s[0])['object_id'] == '3' and only(s[0])['expiration_date'] == '$E2'"
no_mail "$M0" "$A"
case_end

# --- 5. expired membership ---------------------------------------------------------------------------

case_begin "5   membership expired, new call -> reactivated, no mail"
S=$(wp_helper expire "$UID_A")
check "helper did not expire: $(short "$S")" "only(s[0])['status'] == 'expired'"
M0=$(mail_ids)
call "$(member_body 9001 "$A" premium "$E3" 5123 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'reactivated' and r['changes'] == ['membership']"
S=$(wp_helper state "$UID_A")
check "membership: $(short "$S")" \
	"int(only(s[0])['id']) == $MID_A and only(s[0])['status'] == 'active' and only(s[0])['expiration_date'] == '$E3'"
no_mail "$M0" "$A"
case_end

# --- 6. new e-mail -----------------------------------------------------------------------------------

case_begin "6   wp_user_id + new e-mail -> updated, user_email changed, user_login unchanged, no mail"
M0=$(mail_ids)
call "$(member_body 9001 "$A2" premium "$E3" 5123 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'updated' and r['changes'] == ['user'] and r['wp_user_id'] == $UID_A"
S=$(wp_helper state "$UID_A")
check "user: $(short "$S")" "s[0]['user']['user_email'] == '$A2' and s[0]['user']['user_login'] == '$A'"
no_mail "$M0" "$A" "$A2"
case_end

# --- 7. e-mail of another user -------------------------------------------------------------------------

case_begin "7   wp_user_id + another user's e-mail -> 409 email_conflict with conflicting_wp_user_id, nothing written"
T=$(wp_helper make-user "$B")
BID=$(jget "$T" "d['id']")
S_BEFORE=$(wp_helper state "$UID_A" "$BID")
M0=$(mail_ids)
call "$(member_body 9001 "$B" premium "$E3" 5123 "$UID_A")"
status_is 409
check "body: $(short "$RESP")" \
	"r == {'code': 'email_conflict', 'message': 'Email already belongs to another user.', 'conflicting_wp_user_id': int('$BID')}"
S=$(wp_helper state "$UID_A" "$BID")
same_state "$S_BEFORE" "$S"
no_mail "$M0" "$A2" "$B"
case_end

# --- 8. level change with new PIN ----------------------------------------------------------------------

case_begin "8   wp_user_id + new PIN + other level -> updated, new PIN note, same user"
M0=$(mail_ids)
call "$(member_body 9002 "$A2" standard "$E3" 6789 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" \
	"r['action'] == 'updated' and r['changes'] == ['membership', 'pin_note'] and r['wp_user_id'] == $UID_A"
S=$(wp_helper state "$UID_A")
check "state: $(short "$S")" \
	"s[0]['user']['user_email'] == '$A2' and only(s[0])['object_id'] == '1' and int(only(s[0])['id']) == $MID_A
	 and 'PIN: 5123 (monday item 9001)' in s[0]['customer']['notes']
	 and 'PIN: 6789 (monday item 9002)' in s[0]['customer']['notes']"
no_mail "$M0" "$A2"
case_end

# --- 9. token ------------------------------------------------------------------------------------------

S_BEFORE=$S
BODY9=$(member_body 9003 "$A2" plus "$E3" 1234 "$UID_A")
for spec in \
	"9a  wrong token -> 401 invalid_token|ok|invalid_token" \
	"9b  no X-Pino-Token header -> 401 missing_token|notoken|missing_token" \
	"9c  empty X-Pino-Token header -> 401 missing_token|emptytoken|missing_token"; do
	IFS='|' read -r name mode want <<<"$spec"
	case_begin "$name"
	call "$BODY9" "$mode" "$(openssl rand -hex 32)"
	status_is 401
	check "body: $(short "$RESP")" "r['code'] == '$want' and set(r) == {'code', 'message'}"
	case_end
done

case_begin "9d  no token and invalid JSON -> 401 missing_token (token is checked first)"
call '{"monday_item_id":"9012",' notoken
status_is 401
check "body: $(short "$RESP")" "r['code'] == 'missing_token'"
case_end

case_begin "9e  the rejected calls wrote nothing"
S=$(wp_helper state "$UID_A")
same_state "$S_BEFORE" "$S"
case_end

# --- 10. validation ------------------------------------------------------------------------------------

case_begin "10a level gold -> 422 unknown_level"
call "$(member_body 9004 "$D" gold "$E1" 1234)"
status_is 422
check "body: $(short "$RESP")" "r['code'] == 'unknown_level' and set(r) == {'code', 'message'}"
case_end

case_begin "10b invalid e-mail -> 400 invalid_field, field=email"
call "$(member_body 9004 'not-an-email' plus "$E1" 1234)"
status_is 400
check "body: $(short "$RESP")" "r['code'] == 'invalid_field' and r['field'] == 'email'"
case_end

case_begin "10c expiration in the past -> 422 expiration_in_past"
call "$(member_body 9004 "$D" plus '2020-01-01 00:00:00' 1234)"
status_is 422
check "body: $(short "$RESP")" "r['code'] == 'expiration_in_past'"
case_end

case_begin "10d the rejected calls created no user"
S=$(wp_helper state "$D")
check "user exists: $(short "$S")" "s[0]['user'] is None"
case_end

case_begin "10e invalid JSON with a valid token -> 400 invalid_body"
call '{"monday_item_id":"9012",'
status_is 400
check "body: $(short "$RESP")" "r == {'code': 'invalid_body', 'message': 'Request body must be a JSON object.'}"
case_end

# --- 11. dry run ---------------------------------------------------------------------------------------

case_begin "11a dry_run, new member -> created with null IDs, nothing written, no mail"
M0=$(mail_ids)
call "$(member_body 9005 "$C" plus "$E1" 1111 '' ',"dry_run":true')"
status_is 200
check "response: $(short "$RESP")" \
	"r == {'action': 'created', 'wp_user_id': None, 'customer_id': None, 'membership_id': None, 'is_new_user': True,
	       'changes': ['user', 'customer', 'membership', 'pin_note'], 'dry_run': True}"
S=$(wp_helper state "$C")
check "user exists: $(short "$S")" "s[0]['user'] is None"
no_mail "$M0" "$C"
case_end

case_begin "11b dry_run, existing member with level and PIN change -> updated, nothing written"
S_BEFORE=$(wp_helper state "$UID_A")
M0=$(mail_ids)
call "$(member_body 9006 "$A2" premium "$E3" 7777 "$UID_A" ',"dry_run":true')"
status_is 200
check "response: $(short "$RESP")" \
	"r == {'action': 'updated', 'wp_user_id': $UID_A, 'customer_id': $CID_A, 'membership_id': $MID_A, 'is_new_user': False,
	       'changes': ['membership', 'pin_note'], 'dry_run': True}"
S=$(wp_helper state "$UID_A")
same_state "$S_BEFORE" "$S"
no_mail "$M0" "$A2"
case_end

# --- 12. no level, existing member (renewal becomes Zakazana) ------------------------------------------

case_begin "12  existing member, no level, later expiration -> updated, level unchanged, new expiration, no mail"
M0=$(mail_ids)
call "$(member_body 9007 "$A2" '' "$E4" 6789 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" \
	"r['action'] == 'updated' and r['changes'] == ['membership']
	 and (r['wp_user_id'], r['customer_id'], r['membership_id']) == ($UID_A, $CID_A, $MID_A)"
S=$(wp_helper state "$UID_A")
check "membership: $(short "$S")" \
	"int(only(s[0])['id']) == $MID_A and only(s[0])['object_id'] == '1' and only(s[0])['status'] == 'active'
	 and only(s[0])['expiration_date'] == '$E4'"
no_mail "$M0" "$A2"
case_end

# --- 13. no level, member without a membership ---------------------------------------------------------

S_BEFORE=$(wp_helper state "$D")
for spec in \
	"13  new member (unknown e-mail, no wp_user_id), no level -> 422 level_required, nothing written, no mail|" \
	"13  same call with dry_run: true -> 422 level_required, nothing written, no mail|,\"dry_run\":true" \
	"13  same call with \"level\": null -> 422 level_required, nothing written, no mail|,\"level\":null"; do
	IFS='|' read -r name extra <<<"$spec"
	case_begin "$name"
	M0=$(mail_ids)
	call "$(member_body 9008 "$D" '' "$E1" 1234 '' "$extra")"
	status_is 422
	check "body: $(short "$RESP")" "r['code'] == 'level_required' and set(r) == {'code', 'message'}"
	S=$(wp_helper state "$D")
	check "user exists: $(short "$S")" "s[0]['user'] is None"
	[ "$S" = "$S_BEFORE" ] || ERRS+=("state changed: before $(short "$S_BEFORE") after $(short "$S")")
	no_mail "$M0" "$D"
	case_end
done

case_begin "13b expired member, no level -> reactivated at the old level, no mail"
S=$(wp_helper expire "$UID_A")
check "helper did not expire: $(short "$S")" "only(s[0])['status'] == 'expired' and only(s[0])['object_id'] == '1'"
M0=$(mail_ids)
call "$(member_body 9009 "$A2" '' "$E4" 6789 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" \
	"r['action'] == 'reactivated' and r['changes'] == ['membership'] and r['membership_id'] == $MID_A"
S=$(wp_helper state "$UID_A")
check "membership: $(short "$S")" \
	"int(only(s[0])['id']) == $MID_A and only(s[0])['object_id'] == '1' and only(s[0])['status'] == 'active'
	 and only(s[0])['expiration_date'] == '$E4'"
no_mail "$M0" "$A2"
case_end

case_begin "13c existing WP user without customer, no level -> 422 level_required, snapshot unchanged, no mail"
S=$(wp_helper state "$BID")
S_BEFORE=$S
check "B is not a user without customer: $(short "$S")" "s[0]['user'] is not None and s[0]['customer'] is None"
M0=$(mail_ids)
call "$(member_body 9010 "$B" '' "$E1" 1234 "$BID")"
status_is 422
check "body: $(short "$RESP")" "r['code'] == 'level_required' and set(r) == {'code', 'message'}"
S=$(wp_helper state "$BID")
same_state "$S_BEFORE" "$S"
no_mail "$M0" "$B"
case_end

# --- 14. display_name = first_name ---------------------------------------------------------------------

case_begin "14a new member with first_name -> created, display_name = first_name (last_name not in it)"
call "$(member_body 9022 "$G" plus "$E1" 8642 '' '' 'Vrtić Sunce')"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'created' and r['changes'] == ['user', 'customer', 'membership', 'pin_note']"
GID=$(jget "$RESP" "d['wp_user_id']")
S=$(wp_helper state "$G")
check "user: $(short "$S")" \
	"s[0]['user']['first_name'] == 'Vrtić Sunce' and s[0]['user']['last_name'] == 'Test'
	 and s[0]['user']['display_name'] == 'Vrtić Sunce'"
case_end

case_begin "14b wp_user_id + new first_name -> updated, changes [user], first_name and display_name changed, no mail"
M0=$(mail_ids)
BODY14=$(member_body 9022 "$G" plus "$E1" 8642 "$GID" '' 'Vrtić Sunce Zagreb')
call "$BODY14"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'updated' and r['changes'] == ['user'] and r['wp_user_id'] == $GID"
S=$(wp_helper state "$GID")
check "user: $(short "$S")" \
	"s[0]['user']['first_name'] == 'Vrtić Sunce Zagreb' and s[0]['user']['display_name'] == 'Vrtić Sunce Zagreb'
	 and s[0]['user']['last_name'] == 'Test' and s[0]['user']['user_login'] == '$G'"
no_mail "$M0" "$G"
case_end

case_begin "14c same call again -> unchanged, nothing written"
S_BEFORE=$S
call "$BODY14"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'unchanged' and r['changes'] == []"
S=$(wp_helper state "$GID")
same_state "$S_BEFORE" "$S"
case_end

case_begin "14d without first_name -> unchanged, display_name untouched"
S_BEFORE=$S
call "$(member_body 9022 "$G" plus "$E1" 8642 "$GID" '' -)"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'unchanged' and r['changes'] == []"
S=$(wp_helper state "$GID")
same_state "$S_BEFORE" "$S"
check "display_name: $(short "$S")" "s[0]['user']['display_name'] == 'Vrtić Sunce Zagreb'"
case_end

# --- 15. settings page ---------------------------------------------------------------------------------
# Locally every setting is a constant, so the options are tested in wpcli processes whose wp-config has no
# PINO_* constants (wp_helper_cfg with EXTRA_BASE), like case 23; the web, which has the constants, shows
# that they win. The page itself is fetched and posted over HTTP as a logged-in admin and subscriber.

wp_helper settings-reset >/dev/null
TOKEN15=$(openssl rand -hex 32)
HASH15=$(sha256 "$TOKEN15")
ADM_ID=$(jget "$(wp_helper make-user "$ADM" administrator)" "d['id']")
SUB_ID=$(jget "$(wp_helper make-user "$SUB" subscriber)" "d['id']")
wp_helper set-pass "$ADM_ID" 'Pino-Test-Admin-9' >/dev/null
wp_helper set-pass "$SUB_ID" 'Pino-Test-Sub-9' >/dev/null
JARS=$(mktemp -d)
PAGE_FILE=$JARS/page.html

case_begin "15a admin saves token + levels (valid nonce, no constants) -> only the token's SHA-256 stored, autoload off; page shows status only"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$ADM_ID" valid \
	"{\"token\":\"$TOKEN15\",\"level_standard\":\"3\",\"level_plus\":\"1\",\"level_premium\":\"2\"}")
check "save: $(short "$T")" "t == {'result': True}"
S=$(wp_helper settings-get "$TOKEN15")
check "token found in wp_options: $(short "$S")" "s['contains'] == 0"
check "options: $(short "$S")" \
	"{k: v['value'] for k, v in s['options'].items() if k != 'pino_monday_sync_token_changed'}
	 == {'pino_monday_sync_token_hash': '$HASH15', 'pino_monday_sync_level_standard': '3',
	     'pino_monday_sync_level_plus': '1', 'pino_monday_sync_level_premium': '2'}
	 and abs(int(s['options']['pino_monday_sync_token_changed']['value']) - $(date +%s)) < 600"
check "autoload: $(short "$S")" "len(s['options']) == 5 and all(v['autoload'] in ('off', 'no') for v in s['options'].values())"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-page "$ADM_ID")
check "page: $(short "$T")" \
	"'Token je postavljen. Zadnja promjena:' in t['html'] and 'postavljeno u wp-config' not in t['html']
	 and '$TOKEN15' not in t['html'] and '$HASH15' not in t['html']
	 and re.search(r'<input type=\"password\" id=\"pino-monday-sync-token\" name=\"token\"[^>]* value=\"\"', t['html'])
	 and [chosen(t['html'], f) for f in ('level_standard', 'level_plus', 'level_premium')] == [['3'], ['1'], ['2']]"
SNAP15=$(wp_helper settings-get)
case_end

case_begin "15b no constants: call with the saved token passes and uses the levels from the options (plus -> level 1)"
BODY15=$(member_body 9030 "$H" plus "$E1" 9753)
RESP=$(wp_helper_cfg "$EXTRA_BASE" rest-call "$BODY15" "$TOKEN15")
CALLS=$((CALLS + 1))
check "response: $(short "$RESP")" "r['status'] == 200 and r['data']['action'] == 'created'"
S=$(wp_helper state "$H")
check "membership: $(short "$S")" "only(s[0])['object_id'] == '1' and only(s[0])['status'] == 'active'"
RESP=$(wp_helper_cfg "$EXTRA_BASE" rest-call "$BODY15" "$TOKEN")
CALLS=$((CALLS + 1))
check "other token: $(short "$RESP")" "r == {'status': 401, 'data': {'code': 'invalid_token', 'message': 'Token does not match.'}}"
case_end

case_begin "15c token under 32 characters or unknown level -> rejected, nothing saved; empty token keeps the hash"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$ADM_ID" valid "{\"token\":\"$(openssl rand -hex 16 | cut -c 1-31)\",\"level_premium\":\"3\"}")
check "short token: $(short "$T")" "t == {'result': 'token_too_short'}"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$ADM_ID" valid "{\"token\":\"$(openssl rand -hex 32)\",\"level_plus\":\"999999\"}")
check "unknown level: $(short "$T")" "t == {'result': 'unknown_level'}"
S=$(wp_helper settings-get)
same_settings "$SNAP15" "$S"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$ADM_ID" valid "{\"token\":\"\",\"level_standard\":\"3\",\"level_plus\":\"1\",\"level_premium\":\"3\"}")
check "empty token: $(short "$T")" "t == {'result': True}"
S=$(wp_helper settings-get)
T=$SNAP15
check "after empty token: $(short "$S")" \
	"s['options']['pino_monday_sync_token_hash'] == t['options']['pino_monday_sync_token_hash']
	 and s['options']['pino_monday_sync_token_changed'] == t['options']['pino_monday_sync_token_changed']
	 and s['options']['pino_monday_sync_level_premium']['value'] == '3'"
case_end

case_begin "15d constants win over the options: on the web the saved token -> 401, plus -> level 2; one constant overrides only its setting"
BODY15I=$(member_body 9031 "$I" plus "$E1" 8531)
call "$BODY15I" ok "$TOKEN15"
status_is 401
check "saved token on the web: $(short "$RESP")" "r == {'code': 'invalid_token', 'message': 'Token does not match.'}"
call "$BODY15I"
status_is 200
check "local token: $(short "$RESP")" "r['action'] == 'created'"
S=$(wp_helper state "$I")
check "membership: $(short "$S")" "only(s[0])['object_id'] == '2'"
BODY15D=$(member_body 9030 "$H" plus "$E1" 9753 '' ',"dry_run":true')
RESP=$(wp_helper_cfg "$EXTRA_BASE" rest-call "$BODY15D" "$TOKEN15")
CALLS=$((CALLS + 1))
check "options only, plus member at level 1: $(short "$RESP")" "r['status'] == 200 and r['data']['action'] == 'unchanged'"
RESP=$(wp_helper_cfg "$EXTRA_BASE define('PINO_LEVEL_PLUS', 2);" rest-call "$BODY15D" "$TOKEN15")
CALLS=$((CALLS + 1))
check "PINO_LEVEL_PLUS=2 beside the options: $(short "$RESP")" \
	"r['status'] == 200 and r['data']['action'] == 'updated' and r['data']['changes'] == ['membership']"
case_end

case_begin "15e settings page over HTTP as admin (constants on the web) -> all fields read-only, no token or hash; posted token ignored"
login "$ADM" 'Pino-Test-Admin-9' "$JARS/admin" || ERRS+=("admin login failed")
get_page "$JARS/admin" 'options-general.php?page=pino-monday-sync'
status_is 200
check "read-only fields: $(short "$RESP")" \
	"p.count('postavljeno u wp-config') == 4 and 'name=\"token\"' not in p and 'name=\"level_' not in p
	 and len(re.findall(r'<select id=\"pino-monday-sync-level_\w+\" disabled>', p)) == 3
	 and re.search(r'<input type=\"password\" id=\"pino-monday-sync-token\" class=\"regular-text\" value=\"\" disabled>', p)
	 and [chosen(p, f) for f in ('level_standard', 'level_plus', 'level_premium')] == [['1'], ['2'], ['3']]"
check "token or hash on the page" "not any(x in p for x in ('$TOKEN', '$TOKEN_HASH', '$TOKEN15', '$HASH15'))"
NONCE=$(sed -n 's/.*name="_wpnonce" value="\([0-9a-f]*\)".*/\1/p' "$PAGE_FILE" | head -n 1)
[ -n "$NONCE" ] || ERRS+=("no nonce on the page")
S_BEFORE=$(wp_helper settings-get)
settings_post "$JARS/admin" --data-urlencode "_wpnonce=$NONCE" --data-urlencode "token=$(openssl rand -hex 32)" \
	--data-urlencode 'level_plus=3'
status_is 302
[[ $LOCATION == *'page=pino-monday-sync'*'pino-status=saved'* ]] || ERRS+=("redirect: $LOCATION")
S=$(wp_helper settings-get)
same_settings "$S_BEFORE" "$S"
case_end

case_begin "15f save without a valid nonce or without manage_options -> rejected (403), nothing saved"
S_BEFORE=$(wp_helper settings-get)
settings_post "$JARS/admin" --data-urlencode "token=$(openssl rand -hex 32)"
status_is 403
check "admin, no nonce: $(short "$RESP")" "'Sigurnosna provjera nije uspjela' in p"
settings_post "$JARS/admin" --data-urlencode '_wpnonce=0123456789' --data-urlencode "token=$(openssl rand -hex 32)"
status_is 403
check "admin, wrong nonce: $(short "$RESP")" "'Sigurnosna provjera nije uspjela' in p"
login "$SUB" 'Pino-Test-Sub-9' "$JARS/sub" || ERRS+=("subscriber login failed")
get_page "$JARS/sub" 'options-general.php?page=pino-monday-sync'
status_is 403
settings_post "$JARS/sub" --data-urlencode "token=$(openssl rand -hex 32)" --data-urlencode 'level_plus=3'
status_is 403
check "subscriber: $(short "$RESP")" "'Nemate ovlasti' in p"
# Without the constants, so a write that got through would really land in the options:
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$SUB_ID" valid "{\"token\":\"$(openssl rand -hex 32)\",\"level_plus\":\"2\"}")
check "subscriber with a valid nonce: $(short "$T")" "t == {'result': 'forbidden'}"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$ADM_ID" none "{\"token\":\"$(openssl rand -hex 32)\",\"level_plus\":\"2\"}")
check "admin, no nonce (wp-cli): $(short "$T")" "t == {'result': 'invalid_nonce'}"
T=$(wp_helper_cfg "$EXTRA_BASE" settings-save "$ADM_ID" bad "{\"token\":\"$(openssl rand -hex 32)\",\"level_plus\":\"2\"}")
check "admin, wrong nonce (wp-cli): $(short "$T")" "t == {'result': 'invalid_nonce'}"
S=$(wp_helper settings-get)
same_settings "$S_BEFORE" "$S"
case_end

wp_helper settings-reset >/dev/null
rm -rf "$JARS"
PAGE_FILE=''

# --- extras --------------------------------------------------------------------------------------------

case_begin "16  unknown wp_user_id -> 422 wp_user_not_found"
call "$(member_body 9013 "$D" plus "$E1" 1234 999999999)"
status_is 422
check "body: $(short "$RESP")" "r['code'] == 'wp_user_not_found'"
case_end

case_begin "17  missing pin -> 400 invalid_field, field=pin"
call "{\"monday_item_id\":\"9014\",\"email\":\"$D\",\"level\":\"plus\",\"expiration\":\"$E1\"}"
status_is 400
check "body: $(short "$RESP")" "r['code'] == 'invalid_field' and r['field'] == 'pin'"
case_end

case_begin "18  new member whose e-mail is still another member's login -> created with fallback login"
call "$(member_body 9015 "$A" plus "$E1" 2468)"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'created' and r['wp_user_id'] != $UID_A"
S=$(wp_helper state "$A")
check "user: $(short "$S")" \
	"s[0]['user']['user_login'] == '$A-2' and s[0]['user']['user_email'] == '$A' and s[0]['user']['ID'] == r['wp_user_id']"
case_end

case_begin "19  stored active but expiration passed -> reactivated, no mail"
S=$(wp_helper stale "$UID_A")
check "helper did not set stale state: $(short "$S")" "only(s[0])['status'] == 'active' and only(s[0])['expiration_date'] < '$E1'"
M0=$(mail_ids)
call "$(member_body 9002 "$A2" standard "$E3" 6789 "$UID_A")"
status_is 200
check "response: $(short "$RESP")" "r['action'] == 'reactivated' and r['changes'] == ['membership']"
S=$(wp_helper state "$UID_A")
check "membership: $(short "$S")" "only(s[0])['status'] == 'active' and only(s[0])['expiration_date'] == '$E3'"
no_mail "$M0" "$A2"
case_end

case_begin "20  a real login through wp-login.php sets last_login -> next call gives is_new_user=false"
BODY17=$(member_body 9017 "$E" plus "$E1" 4321)
call "$BODY17"
check "first call: $(short "$RESP")" "r['action'] == 'created' and r['is_new_user'] is True"
EID=$(jget "$RESP" "d['wp_user_id']")
wp_helper set-pass "$EID" 'Pino-Test-Login-9' >/dev/null
login_headers=$(curl -s -o /dev/null -D - \
	-b 'wordpress_test_cookie=WP%20Cookie%20check' \
	--data-urlencode "log=$E" --data-urlencode 'pwd=Pino-Test-Login-9' \
	--data-urlencode 'wp-submit=Log In' --data-urlencode 'testcookie=1' \
	--data-urlencode "redirect_to=$BASE_URL/wp-admin/" \
	"$BASE_URL/wp-login.php")
grep -qi '^set-cookie: wordpress_logged_in' <<<"$login_headers" || ERRS+=("login failed: $(short "$login_headers")")
S=$(wp_helper state "$EID")
check "last_login not set by the login: $(short "$S")" "s[0]['customer']['last_login'] not in (None, '')"
call "$BODY17"
status_is 200
check "second call: $(short "$RESP")" "r['action'] == 'unchanged' and r['is_new_user'] is False"
case_end

case_begin "21  two identical new-member calls at the same time -> one user, one membership"
BODY18=$(member_body 9018 "$F" plus "$E1" 3579)
TMP=$(mktemp -d)
for i in 1 2; do
	curl -s -w '\n%{http_code}' -X POST "$ENDPOINT" -H 'Content-Type: application/json' \
		-H "X-Pino-Token: $TOKEN" --data-binary "$BODY18" >"$TMP/$i" &
done
wait
CALLS=$((CALLS + 2))
STATUS="$(tail -n 1 "$TMP/1") $(tail -n 1 "$TMP/2")"
RESP="[$(head -n 1 "$TMP/1"),$(head -n 1 "$TMP/2")]"
rm -rf "$TMP"
status_is '200 200'
check "responses: $(short "$RESP")" \
	"sorted(x['action'] for x in r) == ['created', 'unchanged']
	 and r[0]['wp_user_id'] == r[1]['wp_user_id'] and r[0]['membership_id'] == r[1]['membership_id']"
S=$(wp_helper state "$F")
check "state: $(short "$S")" "only(s[0]) is not None and s[0]['customer']['notes'].count('PIN: 3579') == 1"
case_end

case_begin "22  one log line per call, without e-mail, PIN, token or its hash"
T=$(wp_helper log-since "$LOG_START")
check "expected $CALLS lines, got: $(short "$T")" "len(t) == $CALLS"
check "line format: $(short "$T")" \
	"all(re.fullmatch(r'\[[^\]]+\] \[pino-monday-sync\] monday_item_id=(\d+|-) (action|code)=[a-z_]+ wp_user_id=(\d+|-)( detail=[A-Za-z0-9_:.,\\\\-]+)?', l) for l in t)"
check "personal data or token in log: $(short "$T")" \
	"not any('@' in l or '$TOKEN' in l or '$TOKEN15' in l or re.search(r'[0-9a-fA-F]{64}', l)
	         or re.search(r'(?<!\d)(5123|6789|1234|1111|7777|2468|4321|3579|8642|9753|8531)(?!\d)', l) for l in t)"
case_end

# The last two cases run the route inside a wpcli process (rest_do_request), so the configuration or the
# active plugins can differ for that one process without touching the site.

case_begin "23  unknown and missing level constants -> 500 not_configured, log names them (never the token hash)"
N=$(jget "$(wp_helper log-count)" "d['count']")
EXTRA="$EXTRA_BASE"
EXTRA+=" define('PINO_MONDAY_TOKEN_HASH', '$TOKEN_HASH'); define('PINO_LEVEL_STANDARD', 1); define('PINO_LEVEL_PLUS', 99);"
RESP=$(docker compose run --rm -T -e WORDPRESS_CONFIG_EXTRA="$EXTRA" wpcli wp eval-file - rest-call \
	"$(member_body 9020 "$D" plus "$E1" 1234)" <tests/wp-helper.php 2>/dev/null | tail -n 1)
check "response: $(short "$RESP")" \
	"r == {'status': 500, 'data': {'code': 'not_configured', 'message': 'The endpoint is not configured.'}}"
T=$(wp_helper log-since "$N")
check "log: $(short "$T")" \
	"len(t) == 1 and t[0].endswith('code=not_configured wp_user_id=- detail=no_such_level:PINO_LEVEL_PLUS,missing:PINO_LEVEL_PREMIUM')
	 and '$TOKEN_HASH' not in t[0]"
case_end

case_begin "24  Restrict not active -> route not registered, one warning in the log"
N=$(jget "$(wp_helper log-count)" "d['count']")
RESP=$(docker compose run --rm -T wpcli wp --skip-plugins=restrict-content eval-file - rest-call \
	"$(member_body 9021 "$D" plus "$E1" 1234)" <tests/wp-helper.php 2>/dev/null | tail -n 1)
check "response: $(short "$RESP")" "r['status'] == 404 and r['data']['code'] == 'rest_no_route'"
T=$(wp_helper log-since "$N")
check "log: $(short "$T")" \
	"len(t) == 1 and 'warning: Kadence Memberships (restrict-content) is not active' in t[0]"
case_end

# --- cleanup and summary -------------------------------------------------------------------------------

wp_helper cleanup >/dev/null
echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
