# wp_sync: specifikacija monday modula

*1. 12. 2026. Podloga za modul `wp_sync` u projektu `monday-apps`. Druga strana je plugin `pino-monday-sync` na webu; njegov spec je `wp-endpoint-spec.md`.*

## 1. Svrha

Kad pretplata na boardu Pretplate postane Aktivna ili Zakazana, modul pozove endpoint na webu da kreira ili ažurira korisnika i pretplatu člana. Rezultat upiše natrag na item: WP user ID i Web status. Web status pokreće mail o pristupu preko native automatizacija.

Modul gleda **samo item koji je okinuo sync**. Ne čita ostale iteme člana i ne računa ništa iz njih.

## 2. Gdje živi

- Modul `apps/wp_sync/` u projektu `monday-apps`, na istom FastAPI servisu i s istim `core` (JWT, `monday_client`, brave, background taskovi) kao `pretplate_pin`.
- Ruta `POST /wp-sync/execute`.
- monday strana: **drugi Automation block u postojećoj aplikaciji "Pretplate PIN"**, naziv "Pošalji na web", s ulazima `boardId` i `itemId` (`itemId` je glavni). Modul ima vlastite postavke za signing secret i Execution URL, kao svaki modul.

## 3. Board Pretplate: kolone koje modul koristi

| Kolona | ID | Tip | Uloga |
|---|---|---|---|
| Status pretplate | `color_mm8meyd7` | status | Zakazana (0), Aktivna (1), Neaktivna (2) |
| Razina | `color_mm8rqvsv` | status | STANDARD (0), PLUS (1), PREMIUM (2) |
| Datum isteka | `date_mm8myabq` | date | prvi dan bez pristupa |
| Email naručitelja | `email_mm1rxc4z` | email | |
| Ime i prezime naručitelja | `short_textoy3g5r3x` | text | |
| PIN | `text_mm8d8yyd` | text | |
| Korisnik na webu | `numeric_mm9m19b8` | numbers | WP user ID; čita se i upisuje |
| Web status | `color_mm9mgvbe` | status | Ažurirano (0), Novi račun (1), Greška (2); samo se upisuje |
| Pošalji na web | (nova) | button | ručni ponovni pokušaj |

Statusi se prepoznaju po indeksu, s labelom (trim, bez obzira na velika slova) kao rezervom, kao u PIN appu. Sve kolone, indeksi i board ID dolaze iz env postavki (8).

## 4. Okidači

Tri Automation templatea u aplikaciji "Pretplate PIN", svaki s blockom "Pošalji na web":

| Template | Kada se uključuje |
|---|---|
| Status pretplate se promijeni u **Aktivna** → Pošalji na web | prije 1. 1. 2027. |
| Status pretplate se promijeni u **Zakazana** → Pošalji na web | 1. 1. 2027., nakon jednokratnog pokretanja (7) |
| Klik na gumb **Pošalji na web** → Pošalji na web | od testiranja nadalje |

Treba provjeriti (checklista D3):
- okida li se template kad Status pretplate mijenja **native automatizacija** (1. 1. u 9h, i svaki idući prijelaz Zakazana → Aktivna)
- pune li sva tri triggera `itemId` (kod PIN appa provjereno za "item created", button trigger nije)

Template za Zakazanu se do 1. 1. ne uključuje: Zakazana šalje samo istek, a član bez pretplate na webu dobio bi `422 level_required`.

## 5. Obrada

### 5.1 Ulaz

- JWT provjera kao u `core`; loš JWT → 401.
- Neispravno tijelo ili drugi board → log i 200.
- Inače odmah 200, a obrada ide u pozadini, pod bravom po `item_id`.

### 5.2 Čitanje itema

Jedan upit s kolonama iz 3. Ovisno o statusu pretplate:

| Status pretplate | Što modul radi |
|---|---|
| Aktivna | šalje `level` + `expiration` |
| Zakazana | šalje samo `expiration` |
| Neaktivna ili prazno | ništa ne šalje, Web status ne dira; update "Pretplata nije aktivna ni zakazana, web nije ažuriran." (samo kod klika na gumb; kod ostalih triggera samo log) |

### 5.3 Provjera podataka

Nedostaje ili je neispravno nešto od ovoga → Web status **Greška**, update s popisom što fali, na web se ništa ne šalje:
- Email naručitelja
- PIN (4 znamenke)
- Datum isteka
- Razina (samo kod Aktivne)

### 5.4 Tijelo zahtjeva za web

| Polje | Izvor |
|---|---|
| `monday_item_id` | ID itema, kao string |
| `wp_user_id` | Korisnik na webu, cijeli broj; prazno → `null` |
| `email` | Email naručitelja |
| `first_name`, `last_name` | Ime i prezime naručitelja, razdvojeno po **zadnjem** razmaku ("Ana Marija Horvat" → "Ana Marija" + "Horvat"); jedna riječ → samo `first_name`; prazno → oba izostavljena. Pravilo čeka potvrdu klijenta (A7). |
| `level` | samo kod Aktivne: STANDARD → `standard`, PLUS → `plus`, PREMIUM → `premium` |
| `expiration` | Datum isteka minus 1 dan, `YYYY-MM-DD 23:59:59` |
| `pin` | PIN |

`wp_user_id` dolazi samo s vlastitog itema; PIN app ga prepisuje sa starog itema kod obnove (checklista D6). Ako je prazan, plugin traži člana po emailu.

Potpis i headeri točno kao u `wp-endpoint-spec.md` 4.1: `X-Pino-Timestamp`, `X-Pino-Signature` = hex `HMAC-SHA256("{timestamp}.{raw_body}")`. Potpisuje se točno tijelo koje se šalje.

### 5.5 Odgovor weba

| Odgovor | Upis na item |
|---|---|
| 200, `is_new_user: true` | Korisnik na webu = `wp_user_id`, Web status = **Novi račun** |
| 200, `is_new_user: false` | Korisnik na webu = `wp_user_id`, Web status = **Ažurirano** |
| 4xx | Web status = **Greška** + update s porukom iz 6, bez ponavljanja |
| 5xx, mrežna greška, timeout | još dva pokušaja (nakon ~5 s i ~20 s); ako ni onda ne uspije: Web status = **Greška** + update "Web trenutno nije dostupan. Pokušaj ponovno gumbom Pošalji na web." |

- Korisnik na webu i Web status upisuju se **jednim** pozivom (`change_multiple_column_values`), da automatizacija maila vidi oba.
- Ako je Web status već ista labela, monday ne bilježi promjenu i mail se ne šalje ponovno. To je namjerno.
- Svi pokušaji moraju završiti unutar trajanja monday `shortLivedToken` (5 min).

## 6. Poruke na itemu (hrvatski)

| Kod | Update |
|---|---|
| `email_conflict` | "Web nije ažuriran: email {email} već koristi drugi korisnik na webu (WP user ID {conflicting_wp_user_id})." |
| `wp_user_not_found` | "Web nije ažuriran: korisnik iz kolone Korisnik na webu ({wp_user_id}) ne postoji na webu. Provjeri ID ili ga obriši pa klikni Pošalji na web." |
| `level_required` | "Web nije ažuriran: član još nema pretplatu na webu, a zakazana obnova ne šalje razinu. Pričekaj da pretplata postane Aktivna." |
| `expiration_in_past` | "Web nije ažuriran: Datum isteka je već prošao." |
| `unknown_level`, `invalid_field`, `invalid_body` | "Web nije ažuriran: neispravan podatak ({field ili code}). Provjeri item." |
| `missing_signature`, `stale_timestamp`, `invalid_signature`, `not_configured` | "Web nije ažuriran zbog greške u postavkama integracije. Javi se administratoru." |
| nedostaju podaci (5.3) | "Web nije ažuriran: nedostaje {popis polja}." |

## 7. Jednokratno pokretanje i ručni pokušaj (skripta)

```
python -m apps.wp_sync.bulk [--dry-run]
python -m apps.wp_sync.bulk --item <ID> [--dry-run]
```

Na Scalingu: `scalingo run python -m apps.wp_sync.bulk …`.

- **Bez `--item`:** obrađuje iteme sa Status pretplate = **Aktivna i praznim Web statusom**. Greška se ne računa kao prazno. Ponovno pokretanje zato preskače sve što je već obrađeno.
- **S `--item`:** obrađuje samo taj item, bez obzira na Web status (rezerva za ručni pokušaj).
- Obrada pojedinog itema je ista kao u 5.
- **`--dry-run`:** šalje web pozive s `"dry_run": true` i ne upisuje ništa u monday. Ispisuje po jedan red po itemu: item ID, akcija ili kod greške, `is_new_user`.
- Skripta nema `shortLivedToken`, pa za monday API koristi `MONDAY_API_TOKEN` (osobni token admina klijenta), samo u ovoj skripti.
- Itemi se obrađuju jedan po jedan.

Raspored za 1. 1. 2027.:
1. Prije: template "→ Aktivna" i gumb su uključeni, template "→ Zakazana" nije.
2. U 9h native automatizacija prebaci istekle u Neaktivna i Zakazane u Aktivna; novi Aktivni se sinkaju preko templatea.
3. Nakon toga: `bulk --dry-run`, pregled ispisa, pa `bulk`.
4. Uključi se template "→ Zakazana".

## 8. Konfiguracija (env)

| Varijabla | Napomena |
|---|---|
| `WP_SYNC_SIGNING_SECRET` | signing secret aplikacije "Pretplate PIN" (ista vrijednost kao za `pretplate_pin`) |
| `WP_SYNC_EXECUTION_URL` | Execution URL blocka "Pošalji na web" (aud u JWT-u) |
| `WP_SYNC_ENDPOINT_URL` | `https://<web>/wp-json/pino/v1/membership` |
| `WP_SYNC_HMAC_SECRET` | ista vrijednost kao `PINO_MONDAY_SECRET` na webu |
| `WP_SYNC_BOARD_ID` | board Pretplate |
| ID-jevi kolona iz 3 | jedna varijabla po koloni |
| `MONDAY_API_TOKEN` | samo za skriptu (7) |

Pravila kao u ostatku `monday-apps`: neispravne postavke → servis se ne pokreće, greška bez sirovih vrijednosti; tajne se nikad ne logiraju.

## 9. Log

Jedan red po obradi, uvijek s `item_id`: trigger ili `bulk`, status pretplate, akcija ili kod greške, broj pokušaja, `wp_user_id`. Nikad email, PIN, tajne ni potpis.

## 10. Izvan opsega

- Čitanje ostalih itema člana (PIN lanac) i računanje iz njih.
- Prepisivanje Korisnika na webu kod obnove: to radi PIN app (checklista D6), zasebna izmjena.
- Slanje mailova: to rade native automatizacije na Web status.
- Bilo kakva akcija kod statusa Neaktivna: Restrict sam zatvara pristup.
- Sync kad se na itemu promijene podaci bez promjene statusa: za to služi gumb.
- Ručno rješavanje obnova predanih prije 1. 1. 2027.

## 11. Testovi

`FakeMondayClient` iz `core` i lažni web (mock httpx), bez mreže:

1. Aktivna, novi član → poslani `level` i `expiration`; upisani Korisnik na webu i Novi račun, jednim pozivom.
2. Aktivna, `is_new_user: false` → Ažurirano.
3. Zakazana → bez `level` u tijelu.
4. Korisnik na webu popunjen → poslan kao `wp_user_id`; prazan → `null`.
5. Ime: "Ana Marija Horvat", "Ana", prazno.
6. Istek: Datum isteka 1. 3. 2027. → `2027-02-28 23:59:59`; prijelaz godine i prijestupna godina.
7. Nedostaje email / PIN / Datum isteka / Razina (Aktivna) → Greška + update, nema poziva na web.
8. Neaktivna preko gumba → update, Web status netaknut; preko templatea → samo log.
9. Svaki kod greške iz 6 → Greška + ispravan tekst.
10. 5xx pa 200 → uspjeh nakon ponovnog pokušaja; tri puta 5xx → Greška.
11. Potpis: tijelo i headeri odgovaraju algoritmu iz `wp-endpoint-spec.md` (provjera s istom tajnom).
12. Dva istovremena okidanja istog itema → jedan poziv na web u isto vrijeme.
13. Skripta: odabir (Aktivna + prazan Web status), `--item`, `--dry-run` ne upisuje ništa u monday.
