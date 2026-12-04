# pino-monday-sync: specifikacija WordPress endpointa

*18. 11. 2026., ažurirano 4. 12. 2026. Plugin `pino-monday-sync` 1.3.0 (token umjesto HMAC-a, stranica s postavkama) je napisan i prolazi sve lokalne testove (46/46, 4. 12. 2026.). monday strana (modul `wp_sync` u monday-apps) specificira se zasebno.*

## 1. Svrha

Mali WordPress plugin koji dodaje jedan REST endpoint. monday modul `wp_sync` ga poziva kad treba kreirati ili ažurirati WP korisnika, Restrict customera i pretplatu člana. monday je izvor istine: plugin upisuje ono što dobije i ne donosi poslovne odluke (ne računa datume isteka, obnove ni promjene razine).

## 2. Okruženje (provjereno lokalno, 18. 11. 2026.)

- WordPress 7.1.4, PHP 8.2, MySQL 8.4, SiteGround. Vremenska zona weba **Europe/Zagreb**.
- **Kadence Memberships 4.0.5** (free; bivši Restrict Content, slug `restrict-content`). Nije Pro.
- Više pretplata po customeru: **isključeno** (free verzija). Customer ima najviše jednu pretplatu; promjena razine mijenja `object_id` na toj pretplati.
- Funkcije i metode koje koristimo, sve potvrđene: `rcp_get_customer_by_user_id`, `rcp_get_customer`, `rcp_add_customer`, `rcp_get_membership`, `rcp_add_membership`, `rcp_get_membership_levels`, `RCP_Customer` (`get_user_id`, `get_memberships`, `add_note`, `get_notes`), `RCP_Membership` (`get_status`, `get_object_id`, `get_expiration_date`, `update`).
- Ponašanje Restricta utvrđeno testovima:
  - `rcp_add_customer` s `user_args` kreira WP korisnika i customera; `email_verification` je `none`; ne šalje se nikakav mail.
  - `rcp_add_membership` sa statusom `active` okida dva Restrictova maila ("membership has been activated" članu, "New free membership" adminu). Hoće li oni ostati uključeni, stvar je postavki Restricta, ne plugina.
  - `update()` polja `object_id`, `expiration_date` ili `status` (expired → active) ne šalje mail.
  - Datumi isteka spremaju se i uspoređuju u lokalnom vremenu weba, na sekundu točno. Pristup prestaje u točno vrijeme isteka; prva provjera pristupa nakon toga označi pretplatu kao `expired` i pošalje Restrictove mailove o isteku; dnevni cron `rcp_expired_users_check` pokriva ostale.
  - Notes customera: `add_note()` dodaje redak s datumom i vremenom; notes se nikad ne prepisuju.

## 3. Konfiguracija

Do `wp-config.php` na produkciji nemamo pristup, pa se postavke upisuju na **stranici s postavkama plugina** u wp-adminu (Settings → Pino monday sync, samo za `manage_options`, s nonceom). Konstante u `wp-config.php` imaju prednost; tada je to polje na stranici samo za čitanje i piše "postavljeno u wp-config".

| Postavka | Konstanta | Opcija (bez autoloada) | Napomena |
|---|---|---|---|
| Token | `PINO_MONDAY_TOKEN_HASH` | `pino_monday_sync_token_hash` | Sprema se samo **SHA-256 hash** tokena (hex). Na stranici se token upisuje u polje za lozinku; plugin odmah izračuna hash i sprema samo njega. Token se nikad ne prikazuje; stranica pokazuje samo je li postavljen i kad je zadnji put promijenjen. |
| Standard | `PINO_LEVEL_STANDARD` | `pino_monday_sync_level_standard` | ID levela; na stranici padajući izbornik levela iz Restricta |
| Plus | `PINO_LEVEL_PLUS` | `pino_monday_sync_level_plus` | |
| Premium | `PINO_LEVEL_PREMIUM` | `pino_monday_sync_level_premium` | |

- Token je nasumičan, najmanje 32 znaka (npr. `openssl rand -hex 32`). Isti token je na monday strani u `WP_SYNC_TOKEN`.
- Kopija baze ne otkriva token, jer je u bazi samo hash.
- Lokalno (Docker) postavke idu kao konstante u `WORDPRESS_CONFIG_EXTRA`; `PINO_MONDAY_TOKEN_HASH` je hash lokalnog testnog tokena.
- Ako hash tokena ili neki level nedostaje, ili ID levela ne postoji, svaki poziv vraća `500 not_configured` i u log upisuje što nedostaje (nazive postavki, nikad vrijednosti).

## 4. Endpoint

```
POST /wp-json/pino/v1/membership
Content-Type: application/json
X-Pino-Token: <token>
```

### 4.1 Autentikacija

- monday šalje token u headeru `X-Pino-Token`. Ne koristi se `Authorization`, jer ga neki hostinzi (Apache/FastCGI) ne prosljeđuju PHP-u.
- Plugin izračuna `hash('sha256', $token)` i usporedi ga sa spremljenim hashom pomoću `hash_equals`.
- Provjera ide u `permission_callback` rute (nikad `__return_true`).
- Nema headera ili je prazan → `401 missing_token`. Hash se ne podudara → `401 invalid_token`.
- Promet ide samo preko HTTPS-a; integritet tijela i zaštitu od presretanja daje TLS. Potpis tijela i timestamp se više ne koriste.
- Application passwords i WordPress prijava se ne koriste.

### 4.2 Tijelo zahtjeva

| Polje | Tip | Obavezno | Pravila |
|---|---|---|---|
| `monday_item_id` | string znamenki | da | Koristi se u PIN noteu i u logu. |
| `wp_user_id` | int ili null | ne | Iz kolone "Korisnik na webu" s bilo kojeg ranijeg itema člana; null za prvi poziv. |
| `email` | string | da | Trim, mala slova, `is_email()`. |
| `first_name` | string | ne | |
| `last_name` | string | ne | |
| `level` | enum ili izostavljeno | ne | `standard`, `plus`, `premium`. Bez `level` razina postojeće pretplate ostaje ista (sync kod Zakazane obnove). Ako član nema pretplatu, `level` je obavezan → `422 level_required`. |
| `expiration` | string | da | `YYYY-MM-DD HH:MM:SS`, lokalno vrijeme weba, ispravan datum i vrijeme kasniji od sada. |
| `pin` | string | da | 4 znamenke. |
| `dry_run` | bool | ne | Default `false`. |

`expiration` računa monday strana (Datum isteka minus jedan dan u 23:59:59). Plugin ga upisuje točno kako ga dobije, i kad je raniji od trenutnog.

monday šalje `level` samo kad item postane Aktivna. Kad obnova postane Zakazana, šalje samo novi `expiration`: pristup se odmah produži do kraja nove pretplate, a razina se promijeni tek kad zakazani item postane Aktivna.

## 5. Obrada

### 5.1 Pronalaženje korisnika

Ključ člana je **WP user ID**. monday ga nakon prvog uspješnog poziva sprema u kolonu "Korisnik na webu" na itemu, a kod svakog sljedećeg poziva za istog člana (obnova, promjena razine, nova pretplata) modul ga uzima s bilo kojeg ranijeg itema tog člana i šalje kao `wp_user_id`. PIN nije ključ, jer se kod promjene razine mijenja.

1. Ako je zadan `wp_user_id`: učitaj tog korisnika. Ne postoji → `422 wp_user_not_found`.
2. Inače: traži korisnika po `email`.
3. Ako ni njega nema: korisnik ne postoji i kreirat će se.

Bez `wp_user_id` član u pravilu još nema račun. Korak 2 je mreža za dva rubna slučaja: prekinuto pokretanje (plugin je kreirao korisnika, ali monday nije stigao upisati WP user ID, pa ponovni pokušaj dolazi bez njega) i račun nastao izvan plugina s istim emailom. U oba slučaja plugin preuzima postojećeg korisnika i vraća njegov WP user ID, pa se ponovni pokušaj sam popravi.

### 5.2 Email

- Ako je korisnik pronađen po `wp_user_id` i njegov email se razlikuje od `email`:
  - ako `email` već ima drugi korisnik → `409 email_conflict` s `conflicting_wp_user_id` tog korisnika, ništa se ne upisuje;
  - inače se `user_email` ažurira s `wp_update_user`. `user_login` ostaje kakav je bio (WordPress ga ne dopušta mijenjati).

### 5.3 Korisnik i customer

- Novi korisnik: `rcp_add_customer` s `user_args`: `user_login` = email, `user_email` = email, `user_pass` = `wp_generate_password( 32 )`, `first_name`, `last_name`. WordPressov mail "novi korisnik" se ne šalje. `is_new_user` = true.
- Postojeći korisnik bez customera: `rcp_add_customer( [ 'user_id' => ... ] )`.
- Postojeći korisnik: ažuriraj `first_name` / `last_name` ako su poslani i razlikuju se.
- `display_name` = `first_name` kad je `first_name` poslan (i kod novog i kod postojećeg korisnika), tako da se u wp-adminu i Restrictu vidi naziv organizacije umjesto emaila. monday šalje naziv organizacije kao `first_name`, bez `last_name`.
- Utrka: ako kreiranje korisnika ne uspije jer email već postoji, još jednom potraži korisnika po emailu i nastavi kao s postojećim.

### 5.4 Pretplata

Ciljno stanje: `object_id` = ID levela za `level` (bez `level`: trenutni `object_id` pretplate), `status` = `active`, `expiration_date` = `expiration`.

- Nema pretplate → `rcp_add_membership` s ciljnim stanjem; bez `level` → `422 level_required`, ništa se ne upisuje (ni korisnik ni customer).
- Jedna pretplata → `update()` samo polja koja se razlikuju od ciljnog stanja.
- Više od jedne (ne bi se smjelo dogoditi kad je više pretplata isključeno) → uzmi najnoviju, u log upiši upozorenje.

### 5.5 PIN note

Na customeru (ne na pretplati, tako da ostaje kroz obnove): `add_note( "PIN: {pin} (monday item {monday_item_id})" )`, samo ako notes customera još ne sadrže `PIN: {pin}`. Kod promjene razine član dobiva novi PIN, pa notes čuvaju povijest njegovih PIN-ova. Služi samo adminu; plugin po PIN-u ne pretražuje.

### 5.6 Akcija

| `action` | Kada |
|---|---|
| `created` | Kreiran je novi WP korisnik (s customerom i pretplatom). |
| `reactivated` | Postojeći korisnik čija je pretplata nedostajala, bila `expired` ili `cancelled`, sada je `active`. |
| `updated` | Aktivna pretplata kojoj se promijenila razina, istek, email ili ime, ili je dodan PIN note. |
| `unchanged` | Ništa nije upisano. Ponovljeni identični poziv uvijek vraća ovo. |

### 5.7 Dry run

S `dry_run: true` plugin radi sve provjere i pretraživanja, ništa ne upisuje i vraća odgovor koji bi vratio, s `wp_user_id`, `customer_id` i `membership_id` postavljenima na null za zapise koji bi se tek kreirali. Koristi se za pokretanje 1. 1. 2027. (checklista E8).

## 6. Odgovori

### 6.1 Uspjeh: 200

```json
{
  "action": "created",
  "wp_user_id": 42,
  "customer_id": 17,
  "membership_id": 17,
  "is_new_user": true,
  "changes": ["user", "customer", "membership", "pin_note"],
  "dry_run": false
}
```

`wp_user_id` monday upisuje u kolonu "Korisnik na webu" na itemu. `is_new_user` govori mondayu koji mail o pristupu treba poslati (s linkom za postavljanje lozinke ili bez njega).

`is_new_user` je `true` kad se član još nikad nije prijavio na web, a ne samo kad je korisnik kreiran u ovom pozivu. Plugin to čita iz `last_login` na Restrictovom customeru: Restrict ga upisuje kod svake prijave (hook `wp_login`, lokalno vrijeme weba), pa je prazan dok se član prvi put ne prijavi. Ako customer još ne postoji, vrijednost je `true`. Zato i ponovljeni poziv nakon prekinutog pokretanja (korisnik postoji, pronađen je po emailu, nikad se nije prijavio) vraća `true`, pa član ipak dobije link za postavljanje lozinke. `dry_run` računa isto; za korisnika koji bi se tek kreirao vrijednost je `true`. Prijave koje zaobilaze `wp_login` (npr. neki SSO pluginovi) Restrict ne bilježi.

### 6.2 Greške

Tijelo: `{ "code": "...", "message": "...", "field": "..." }` (`field` samo kod grešaka validacije).

Kod `email_conflict` tijelo ima i `conflicting_wp_user_id`, ID korisnika koji već ima taj email, da ga monday navede u updateu na itemu:

```json
{ "code": "email_conflict", "message": "Email already belongs to another user.", "conflicting_wp_user_id": 57 }
```

| Status | `code` | monday strana |
|---|---|---|
| 400 | `invalid_body`, `invalid_field` | update na itemu, bez ponavljanja |
| 401 | `missing_token`, `invalid_token` | update na itemu, bez ponavljanja |
| 409 | `email_conflict` | update na itemu, bez ponavljanja |
| 422 | `unknown_level`, `level_required`, `wp_user_not_found`, `expiration_in_past` | update na itemu, bez ponavljanja |
| 500 | `not_configured`, `internal_error` | ponavljanje |

Mrežne greške i ostali 5xx: ponavljanje.

## 7. Log

- `error_log` redovi s prefiksom `[pino-monday-sync]`, jedan po pozivu: `monday_item_id`, `action` ili `code` greške, `wp_user_id`.
- U log nikad ne idu token, njegov hash, PIN ni email.

## 8. Izvan opsega

- Jedini admin ekran je stranica s postavkama iz 3 (token i leveli); nema drugih ekrana, izvještaja ni popisa.
- Plugin ne šalje mailove i ne bavi se lozinkama. Novi članovi postavljaju lozinku preko standardne stranice za zaboravljenu lozinku, na koju vodi link iz maila iz mondaya. (Otvoreno: Vanja želi samo jedan mail; WP admin je pitan za ideje. Ako pozdravni mail prijeđe na WordPress, to je kasnija izmjena.)
- Nema endpointa za deaktivaciju: Restrict sam prekida pristup u trenutku `expiration`.
- Nema više pretplata po korisniku.
- Nema izmjena Restrictovih postavki ni mailova.

## 9. Struktura i implementacijske odluke

```
pino-monday-sync/
├── pino-monday-sync.php                    header, provjera da je Restrict aktivan, registracija rute
└── includes/
    ├── class-pino-monday-sync-config.php   konstante iz wp-config ili opcije → provjerena konfiguracija
    ├── class-pino-monday-sync-auth.php     provjera tokena (hash, hash_equals)
    ├── class-pino-monday-sync-settings.php stranica s postavkama (token, leveli)
    ├── class-pino-monday-sync-request.php  čitanje i validacija tijela zahtjeva
    ├── class-pino-monday-sync-sync.php     plan (samo čitanje) i primjena: korisnik, customer, pretplata, note, dry run
    └── class-pino-monday-sync-rest.php     ruta, oblik grešaka, jedan red u logu po pozivu
tests/
├── run-tests.sh                            testni slučajevi protiv lokalnog Dockera
└── wp-helper.php                           pomoćne naredbe za testove (čišćenje, stanje, istek, prijava)
```

Odluke donesene kod pisanja plugina:

- **Kreiranje korisnika** ide u dva koraka: `wp_insert_user()`, pa `rcp_add_customer( [ 'user_id' => … ] )`. `rcp_add_customer` s `user_args` grešku "email već postoji" pretvara u običan `false`, pa se utrka iz 5.3 ne bi mogla prepoznati.
- **user_login:** email, prošao kroz `sanitize_user( $email, true )`. Ako je prazan, dulji od 60 znakova ili već zauzet, dodaje se `-2`, `-3` itd.
- **Mail o promjeni emaila:** WordPressov mail "[Site] Email Changed" na staru adresu ne šalje se kad email mijenja plugin.
- **`reactivated`** vrijedi kad član prije poziva nije imao pristup: pretplata ne postoji, `expired`, `cancelled`, `pending` ili `active` s istekom koji je već prošao.
- **Restrictove metode koje same pišu** (`is_active()`, `is_expired()` i slične prebace pretplatu u `expired` i pošalju mail) plugin ne koristi; čita samo čiste gettere, a sve promjene pretplate radi jednim `update()`.
- **Brava:** upisi idu pod MySQL `GET_LOCK('pino_monday_sync', 10)`, da monday ponovni pokušaj koji se preklopi sa sporim prvim pozivom ne napravi duplikat. Istek brave → `500 internal_error`. Dry run ne uzima bravu.
- **Restrictova opcija "Auto Add Users to Level"** mora ostati isključena: inače `wp_insert_user` sam kreira customera i aktivnu pretplatu, s mailom o aktivaciji.
- **Leveli na produkciji** trebaju trajanje 0 (neograničeno), kao lokalno; inače Restrict popunjava `trial_end_date`.

## 10. Lokalno testiranje

Poziv s računala (lokalni testni token; u `docker-compose.yml` je njegov hash):

```bash
BODY='{"monday_item_id":"123","email":"ana@example.com","first_name":"Ana","last_name":"Test","level":"plus","expiration":"2027-02-28 23:59:59","pin":"5123"}'
curl -s -X POST http://localhost:8080/wp-json/pino/v1/membership \
  -H "Content-Type: application/json" \
  -H "X-Pino-Token: $PINO_TOKEN" \
  -d "$BODY"
```

Slučajevi za testiranje (prate checklistu F). `tests/run-tests.sh` pokriva ove i još nekoliko dodatnih (stvarna prijava i `last_login`, nepoznat `wp_user_id`, neispravan JSON, log bez osobnih podataka):

1. Novi član → `created`, korisnik + customer + Plus pretplata, PIN note, Restrictov mail "activated" u Mailpitu.
2. Isti poziv ponovno → `unchanged`.
3. Isti član, `level: premium` → `updated`, jedna pretplata, bez maila.
4. Isti član, kasniji `expiration` → `updated`.
5. Pretplata je istekla, novi poziv → `reactivated`, bez maila.
6. `wp_user_id` + novi email → `updated`, `user_email` promijenjen, `user_login` isti.
7. `wp_user_id` + email drugog korisnika → `409 email_conflict` s ispravnim `conflicting_wp_user_id`, ništa nije upisano.
8. `wp_user_id` + novi PIN i druga razina (promjena razine) → `updated`, novi PIN note, isti korisnik.
9. Krivi token → `401 invalid_token`; nema headera ili je prazan → `401 missing_token`.
10. `level: gold`, neispravan email, `expiration` u prošlosti → 400 / 422.
11. `dry_run: true` za novog i za postojećeg člana → ispravan `action`, ništa nije upisano.
12. Postojeći član, bez `level`, kasniji `expiration` → `updated`, razina ista, novi istek.
13. Novi član bez `level` → `422 level_required`, ništa nije upisano (ni korisnik).
14. Novi član s `first_name` → `display_name` = `first_name`; postojeći član s promijenjenim `first_name` → `updated`, `display_name` promijenjen.
15. Stranica s postavkama: upis tokena sprema samo hash (token se ne može pročitati iz baze ni sa stranice); poziv s tim tokenom prolazi. Leveli izabrani na stranici rade kao konstante. Konstanta ima prednost pred opcijom. Spremanje bez noncea ili bez `manage_options` se odbija.