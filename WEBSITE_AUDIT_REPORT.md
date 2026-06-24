# 6CENTO TEAM — Website Architecture Audit

Data audit: 22 giugno 2026  
Ambito: solo repository Website pubblico  
Metodo: analisi statica del codice disponibile nel workspace; nessuna modifica al CRM o al database.

## Executive summary

Lo stato corrente non rispetta il confine architetturale richiesto:

```text
CRM privato → proiezioni pubbliche read-only → Website
```

Il Website tenta prima alcune risorse denominate `public_*`, ma mantiene fallback espliciti verso tabelle operative (`site_pages`, `events`, `rides`, `ride_reports`, `itinerary_stops`) e legge sempre `sponsors` direttamente. La lista delle tabelle ammesse dal client Website include entrambe le famiglie. Evidenze: `index.php:259-510`, `index.php:545-559`, `index.php:801-833`.

Risultati principali:

- **CRITICO — violazione del boundary CRM/Website:** fallback verso tabelle operative e lettura diretta di `sponsors`.
- **CRITICO — privilegi:** `config.php` contiene una Supabase `service_role` nel repository Website (`config.php:17`).
- **CRITICO — segreto SMTP:** password applicativa Gmail hard-coded (`config.php:13`).
- **CRITICO — possibile XSS persistente:** dati database inseriti dentro un attributo `onclick` senza escaping HTML contestuale (`index.php:3590`).
- **ALTO — N+1:** una richiesta separata delle tappe per ogni uscita (`index.php:52-56`, `index.php:788-798`).
- **ALTO — endpoint voucher:** `partner-convention.php` legge la tabella operativa `sponsors`, inclusi `phone` e `contact_phone` (`partner-convention.php:31-37`).
- **ALTO — snapshot incompleto:** componenti centrali (`lib/security.php`, API, download voucher, routing `.htaccess`) sono file da 0 byte; non è possibile verificarne il comportamento.
- **ALTO — modello SQL non conforme al target:** `docs/partner-gdpr-authorization.sql` inserisce metadati privati di autorizzazione in `public.sponsors` (`docs/partner-gdpr-authorization.sql:5-16`).

La migrazione deve eliminare dal Website ogni nome di tabella CRM, ogni credenziale privilegiata e ogni fallback operativo. Il ruolo Website deve avere esclusivamente `SELECT` su proiezioni pubbliche.

---

# 0. Repository inventory

## File applicativi con contenuto disponibile

| File | Dimensione osservata | Ruolo |
|---|---:|---|
| `index.php` | ~193 KB | Front controller, data access, routing, rendering HTML, CSS e JavaScript |
| `config.php` | ~1.2 KB | URL Supabase, chiavi, SMTP e costanti applicative |
| `partner-convention.php` | ~2.1 KB | Generazione PDF convenzione partner |
| `privacy.html` | ~6.2 KB | Informativa privacy statica |
| `cookie.html` | ~2.7 KB | Cookie policy statica |
| `termini.html` | ~5.1 KB | Termini statici |
| `docs/partner-gdpr-authorization.sql` | ~3.8 KB | Migrazione/trigger autorizzazione sponsor |
| `docs/gdpr-operational-checklist.md` | ~4.2 KB | Checklist operativa |

## Componenti presenti ma non analizzabili

I seguenti file risultano da **0 byte** nel workspace. Sono inventariati, ma non è possibile attribuire loro logica, sicurezza o query:

- Routing/configurazione: `.htaccess`, `robots.txt`, `sitemap.xml`.
- API: `api/contact.php`, `api/events.php`, `api/health.php`, `api/images.php`, `api/pages.php`, `api/sponsors.php`, `api/uscite.php`.
- Librerie: `lib/security.php`, `lib/simple-pdf.php`.
- Voucher/partner: `download-voucher.php`, `voucher-verify.php`, `partner-confirm.php`.
- Frontend/assets: `styles.css`, `script.js`, `assets/logo.jpeg`, `assets/hero-moto-community.png`, `favicon.ico`, `logo.jpeg`.
- Pagine: `disclaimer-eventi.html`, pagine `errors/*.html`.
- Documentazione e SQL storici: tutti i file `docs/*` non elencati tra quelli non vuoti, `supabase_privacy_page.sql`, `supabase_site_pages_contact_email.sql`.
- Cache, log e rate limit sotto `data/`.

Questa incompletezza è un rischio di audit: `index.php` dipende da funzioni che dovrebbero trovarsi in `lib/security.php`, mentre `partner-convention.php` dipende anche da `lib/simple-pdf.php` (`config.php:23`, `partner-convention.php:4-5`).

## Dipendenze applicative osservate

Non sono presenti manifest `composer.json`, `package.json` o lock file.

| Dipendenza | Uso | Evidenza |
|---|---|---|
| PHP | rendering server-side e routing | `index.php`, `partner-convention.php` |
| estensione cURL PHP | richieste PostgREST | `index.php:541`, `index.php:582-602` |
| Supabase PostgREST | sorgente dati | `index.php:538-597` |
| Supabase anon key | autenticazione read | `config.php:5`, `index.php:591-594` |
| Supabase service role | configurata nel Website; uso effettivo non verificabile per libreria vuota | `config.php:17`, chiamata `supabase_rest_request(..., true)` in `partner-convention.php:31-37` |
| Google Maps | link e iframe differiti | `index.php:239-256`, `index.php:1927`, `index.php:3481` |
| Gmail SMTP | configurazione invio contatti | `config.php:9-15`; implementazione endpoint non disponibile |
| localStorage browser | preferenze privacy | `index.php:1126-1222` |
| filesystem locale | cache JSON | `index.php:524-630` |
| libreria PDF custom | PDF convenzione | `partner-convention.php:5`, `partner-convention.php:68` |

---

# 1. Pages Inventory

## Comportamento globale del front controller

Prima del routing, quasi ogni richiesta a `index.php` carica:

1. home page;
2. social home;
3. eventi;
4. tutte le uscite;
5. tappe per ogni uscita;
6. report;
7. sponsor.

Evidenza: `index.php:23-60`.

L’unica eccezione parziale è la modalità embed di una uscita, che evita home/eventi/report/sponsor ma carica comunque tutte le uscite prima di individuare quella richiesta (`index.php:18-21`, `index.php:36-49`).

Di conseguenza le query indicate sotto sono quelle necessarie alla pagina, ma lo stato attuale esegue normalmente anche il bootstrap globale sopra descritto.

## Mappa pagine dinamiche

Le route sono determinate dai parametri `seo_type`, `slug` e `seo_sitemap` (`index.php:2707-2737`). Il mapping da URL leggibili a tali parametri dovrebbe risiedere in `.htaccess`, ma il file è vuoto e non può essere verificato.

| Percorso pubblico osservato | Handler/funzione | Funzione | Dati/query |
|---|---|---|---|
| `/` | rendering finale di `index.php` | Homepage con eventi, uscite, sponsor, contatti | `public_site_pages`, `public_home_socials`, `public_events`, `public_rides`, `public_itinerary_stops`, `public_ride_reports`, `sponsors`; con fallback CRM descritti nella sezione Database |
| `/uscite` | `render_listing_page()` → `render_rides_catalog_page()` | Catalogo uscite | tutte le query globali; usa principalmente rides + stops |
| `/uscite/{slug}` | `render_detail_page('uscita', ...)` | Dettaglio uscita | tutte le query globali; usa rides, stops e reports |
| `/uscite/{slug}?embed=1` | `render_detail_page('uscita', ...)` | Dettaglio embed | tutte le rides + una query stops per l’uscita trovata |
| `/eventi` | `render_listing_page()` | Catalogo eventi | tutte le query globali; usa events |
| `/eventi/{slug}` | `render_detail_page('evento', ...)` | Dettaglio evento | tutte le query globali; usa events |
| `/sponsor` | `render_listing_page()` → `render_partner_catalog_page()` | Catalogo sponsor | tutte le query globali; usa direttamente `sponsors` |
| `/sponsor/{slug}` | `render_detail_page('sponsor', ...)` | Scheda sponsor | tutte le query globali; usa direttamente `sponsors` |
| `/report/{slug}` | `render_report_page()` | Report uscita | tutte le query globali; usa `public_ride_reports` con fallback `ride_reports` e rides |
| `/community` | `render_static_seo_page()` | Landing SEO community | pur essendo statica, il bootstrap globale avviene prima del routing |
| `/contatti` | `render_static_seo_page()` | Landing SEO contatti | pur essendo statica, il bootstrap globale avviene prima del routing |
| sitemap dinamica | ramo `seo_sitemap` | XML sitemap | tutte le query globali, poi rides/events/sponsors/reports |

Evidenze route: `index.php:2629-2703`, `index.php:2707-2737`.

## Pagine ed endpoint separati

| Percorso/file | Funzione | Query/nota |
|---|---|---|
| `/partner-convention.php?partner={slug}` | genera PDF convenzione | query diretta `sponsors`, max 100 record, poi ricerca slug in PHP (`partner-convention.php:31-68`) |
| `/download-voucher.php?id={uuid}` | download voucher referenziato dal frontend | file da 0 byte; comportamento/query non verificabili; link in `index.php:1660`, `index.php:2262`, `index.php:3709` |
| `/voucher-verify.php` | presumibile verifica voucher | file da 0 byte; non verificabile |
| `/partner-confirm.php` | presumibile conferma partner | file da 0 byte; non verificabile |
| `/privacy.html` | privacy statica | nessuna query |
| `/cookie.html` | cookie policy statica | nessuna query |
| `/termini.html` | termini statici | nessuna query |
| `/disclaimer-eventi.html` | disclaimer | file da 0 byte |

---

# 2. API Inventory

| Endpoint | Chiamante/evidenza | Stato audit |
|---|---|---|
| `POST /api/contact.php` | fetch JSON da `index.php:3930-3957` | file 0 byte; impossibile verificare validazione, CSRF, rate limit, email e persistenza |
| `/api/events.php` | nessun chiamante rilevato nel codice disponibile | file 0 byte |
| `/api/health.php` | nessun chiamante rilevato | file 0 byte |
| `/api/images.php` | nessun chiamante rilevato | file 0 byte |
| `/api/pages.php` | nessun chiamante rilevato | file 0 byte |
| `/api/sponsors.php` | nessun chiamante rilevato | file 0 byte |
| `/api/uscite.php` | nessun chiamante rilevato | file 0 byte |

Il form contatti invia `nome`, `email`, `motivo`, `messaggio`, `privacy`, `privacy_version`, honeypot, timestamp e token CSRF (`index.php:3748-3784`, `index.php:3941-3956`). Non è possibile confermare che il server verifichi questi valori.

---

# 3. Database Usage

## Client dati comune

`fetchSupabaseRows()` costruisce richieste GET a `/rest/v1/{table}`:

- allowlist statica delle tabelle (`index.php:545-559`);
- filtri e select URL-encoded (`index.php:564-580`);
- limite predefinito di 100 righe (`index.php:577-579`);
- autenticazione con anon key (`index.php:591-594`);
- cache filesystem di 5 minuti (`index.php:524-535`, `index.php:620-630`).

Non sono presenti query SQL concatenate nel codice disponibile. Il rischio SQL injection nel client comune è ridotto dall’allowlist e dall’encoding, ma la sicurezza effettiva dipende dalle policy RLS Supabase, non disponibili nel repository analizzabile.

## Query complete

| Origine | Tabella/view primaria | Fallback/violazione | Colonne lette | Filtri/ordine | Rischio |
|---|---|---|---|---|---|
| Home | `public_site_pages` | `site_pages` | `title, subtitle, description, followers_count, whatsapp_url, instagram_url, tiktok_url, contact_email, meta_title, meta_description` | `slug=home`; fallback anche `public_visible=true` | **CRITICO:** dipendenza esplicita da tabella CRM (`index.php:259-307`) |
| Social home | `public_home_socials`, poi `public_site_pages` | `site_pages` | `instagram_url, tiktok_url` | `slug=home`; fallback `public_visible=true` | **CRITICO:** fallback CRM (`index.php:319-363`) |
| Eventi | `public_events` | `events` | `id, title, event_date, start_datetime, location, meeting_point, description, info_url` | ordine `start_datetime.desc`; fallback `public_visible=true` | **CRITICO:** fallback CRM (`index.php:383-397`, `index.php:460-472`) |
| Uscite | `public_rides` | `rides` | `id, title, start_datetime, meeting_point, distance_km, duration_minutes, difficulty, description, itinerary, program_details, program_url, maps_url, image_url, route_url, gpx_url` | ordine `start_datetime.desc`; fallback `public_visible=true` | **CRITICO:** fallback CRM; possibili campi operativi/organizzativi (`index.php:400-415`) |
| Report | `public_ride_reports` | `ride_reports` | `id, ride_id, title, slug, report_date, description, route_done, km_done, participants_count, impressions, tips, gallery, video_url, instagram_reel_url, image_url` | ordine `report_date.desc`; fallback `public_visible=true` | **CRITICO:** fallback CRM (`index.php:417-431`) |
| Tappe | `public_itinerary_stops` | `itinerary_stops` | `itinerary_id, stop_order, name, address` | `itinerary_id=ride UUID`; `stop_order.asc` | **CRITICO:** fallback CRM; **ALTO:** N+1 (`index.php:434-457`, `index.php:788-798`) |
| Sponsor | nessuna view pubblica usata | `sponsors` sempre | `id, name, logo_url, partner_level, public_description, instagram_url, website_url, category, city, authorized_at, featured, display_order, publication_status, discount_active, discount_code, discount_description, discount_type, discount_url, discount_pdf_url` | `public_visible=true`, `authorized=true`, `publication_status=Pubblicato` | **CRITICO:** lettura diretta tabella master; espone al Website stato workflow (`authorized_at`, `publication_status`) (`index.php:801-817`) |
| Sponsor fallback | nessuna | `sponsors` | subset fino a `authorized_at` | `public_visible=true`, `authorized=true` | **CRITICO:** lettura diretta e criterio meno restrittivo, senza `publication_status=Pubblicato` (`index.php:819-832`) |
| PDF convenzione | nessuna | `sponsors` | `name, city, phone, contact_phone, public_description, discount_active, discount_code, discount_description, discount_type` | `public_visible=true`, `authorized=true`, `discount_active=true`, limite 100 | **CRITICO:** tabella CRM; **ALTO:** telefoni operativi letti dal Website (`partner-convention.php:31-37`) |

## Campi non adatti al contratto pubblico

Sulla base dell’uso osservato:

- `authorized_at`, `publication_status`, `authorized`, `public_visible` sono metadati di workflow CRM. Devono essere risolti nella view, non letti dal Website.
- `phone`, `contact_phone` sono dati operativi; il Website li legge per generare PDF ma non risultano parte di un modello pubblico dedicato.
- `authorization_sender_email`, `authorization_evidence_reference` e altri campi proposti da `docs/partner-gdpr-authorization.sql:5-16` sono prova privata e non devono risiedere nella proiezione pubblica.
- `discount_code` può essere pubblico soltanto se il business richiede un codice pubblicabile. La decisione deve avvenire nel CRM e la view deve esporre esclusivamente il valore approvato.
- `meeting_point`, `address` e `gpx_url` possono avere impatto operativo/privacy. Il Website oggi li tratta come pubblici; il CRM deve decidere esplicitamente cosa proiettare.

## Accoppiamento con logiche CRM

Il Website replica logiche di business che dovrebbero essere risolte a monte:

- pubblicabilità sponsor determinata da tre flag/stati (`index.php:810-814`);
- fallback sponsor meno restrittivo (`index.php:819-832`);
- tipologie di sconto ammesse (`index.php:892-894`);
- ranking partnership derivato da stringhe come Gold/Silver/Community (`index.php:1271-1291`);
- ordinamento editoriale tramite `featured`, `display_order` e livello (`index.php:1322-1347`);
- identificazione delle entità tramite slug calcolato dal nome/titolo anziché chiave pubblica stabile (`index.php:978-990`, `index.php:1406-1414`);
- ricerca PDF sponsor scaricando fino a 100 record e calcolando lo slug in PHP (`partner-convention.php:31-53`).

Queste dipendenze rendono il Website sensibile a convenzioni e stati interni del CRM.

---

# 4. Target Public Data Model

Questa sezione è una **proposta di contratto pubblico**, derivata esclusivamente dai campi effettivamente consumati dal Website. Non afferma che tali oggetti esistano già con questa struttura.

Regola generale:

- le view/materialized view leggono lo schema CRM privato;
- filtrano record pubblicabili e colonne autorizzate;
- il Website non riceve flag di autorizzazione, note, contatti interni o stati bozza;
- grant Website: solo `SELECT` sugli oggetti pubblici;
- nessun grant sulle tabelle CRM;
- nessuna `service_role` nel Website.

## `public_sponsors`

Colonne necessarie:

```text
id
name
logo_url
partner_level
public_description
instagram_url
website_url
category
city
featured
display_order
discount_active
```

I dettagli voucher/convenzione possono essere collegati da `public_vouchers`; evitare `authorized_at`, `publication_status`, `authorized`, `public_visible` e prove di autorizzazione.

La view deve già includere solo sponsor approvati e pubblicati. Il Website non deve conoscere la condizione interna usata per ottenerli.

## `public_events`

```text
id
title
event_date
start_datetime
location
meeting_point
description
info_url
```

Il CRM deve proiettare soltanto location/meeting point autorizzati alla pubblicazione.

## `public_rides`

```text
id
title
start_datetime
meeting_point
distance_km
duration_minutes
difficulty
description
itinerary
program_details
program_url
maps_url
image_url
route_url
gpx_url
```

Per eliminare l’N+1, aggiungere alla proiezione una struttura aggregata `stops` oppure creare una risorsa read-only `public_ride_stops` interrogabile in una singola richiesta per tutte le ride caricate. Il nome aggiuntivo è una proposta tecnica; i campi osservati sono `itinerary_id`, `stop_order`, `name`, `address`.

## `public_site_pages`

```text
slug
title
subtitle
description
content
followers_count
whatsapp_url
instagram_url
tiktok_url
contact_email
meta_title
meta_description
```

`public_home_socials` è ridondante rispetto a questa proiezione: il Website oggi effettua una seconda catena di query solo per due URL. Consolidare in `public_site_pages`.

## `public_vouchers`

Colonne derivate dai dati voucher effettivamente usati:

```text
id
sponsor_id
discount_type
discount_code
discount_description
discount_url
discount_pdf_url
```

La view deve contenere esclusivamente voucher attivi e pubblicabili. `discount_active` può essere eliminato se l’esistenza della riga implica attività, oppure mantenuto se richiesto dal contratto pubblico. Il codice deve essere presente soltanto se destinato alla pubblicazione.

Il PDF deve interrogare un singolo voucher pubblico per chiave/slug pubblico, non l’intera tabella sponsor.

## Risorse pubbliche ulteriori già richieste dal codice

Il Website consuma anche report pubblici:

```text
public_ride_reports:
id, ride_id, title, slug, report_date, description, route_done,
km_done, participants_count, impressions, tips, gallery,
video_url, instagram_reel_url, image_url
```

Senza una proiezione dedicata e obbligatoria, il fallback corrente torna a `ride_reports`.

---

# 5. Refactoring Plan

## CRITICO

### C1. Eliminare ogni accesso a tabelle CRM

Rimuovere da `index.php`:

```text
site_pages
events
rides
ride_reports
itinerary_stops
sponsors
```

Evidenza allowlist corrente: `index.php:545-559`.

Azioni:

1. rendere obbligatorie `public_site_pages`, `public_events`, `public_rides`, `public_ride_reports`, `public_ride_stops/public_itinerary_stops`, `public_sponsors`, `public_vouchers`;
2. eliminare `fallbackTable` e `fetchSupabaseRowsWithFallback()`;
3. fallire in modalità controllata se una view pubblica non è disponibile;
4. test automatico che vieti stringhe con nomi delle tabelle CRM nel codice Website.

### C2. Rimuovere credenziali privilegiate

- Revocare e ruotare la `service_role` presente in `config.php:17`.
- Revocare e ruotare la password SMTP presente in `config.php:13`.
- Il Website non deve possedere una service role neppure come variabile d’ambiente.
- Se serve inviare email, usare credenziale dedicata con scopo minimo, fuori dal repository.

### C3. Correggere XSS nell’azione “Condividi uscita”

`index.php:3590` inserisce `json_encode($uscita['title'])` e URL dentro un attributo HTML delimitato da doppi apici. Le virgolette JSON interrompono il contesto dell’attributo; un titolo controllato dal database può produrre markup/script.

Correzione:

- rimuovere l’handler inline;
- usare `data-share-title` e `data-share-url` con `e_attr`;
- collegare un listener nel JavaScript con nonce.

### C4. Spostare prove GDPR fuori dallo schema pubblico

Non applicare nel target architetturale `docs/partner-gdpr-authorization.sql` così com’è. I campi di prova devono stare nel CRM privato. `public_sponsors` deve esporre solo record già autorizzati, senza dati del mittente o riferimenti documentali.

## ALTO

### A1. Migrare sponsor e voucher

- sostituire le query `sponsors` di `index.php:801-833` con `public_sponsors`;
- sostituire `partner-convention.php:31-37` con query puntuale a `public_vouchers` + `public_sponsors`;
- rimuovere `phone` e `contact_phone` dal Website salvo esplicita colonna pubblica approvata;
- rimuovere il fallback sponsor che non verifica `publication_status`.

### A2. Eliminare N+1 tappe

`attach_stops_to_rides()` esegue una query per ogni uscita (`index.php:788-798`).

Alternative:

- view/materialized view `public_rides` con `stops` JSON ordinato;
- singola query `public_ride_stops` con filtro su più ride ID;
- endpoint pubblico read-only aggregato.

### A3. Query per route

Spostare il routing prima del caricamento dati. Ogni pagina deve richiedere solo il dataset necessario:

- dettaglio per slug/id, non tutte le righe;
- pagine statiche senza query;
- cataloghi paginati;
- sitemap tramite dataset minimo.

### A4. Definire grant e RLS verificabili

Il repository non contiene policy analizzabili perché i file SQL pertinenti sono vuoti. Creare una migrazione Website versionata che:

- concede `SELECT` al ruolo anon/authenticator solo sulle view pubbliche;
- revoca accesso alle tabelle CRM;
- impedisce INSERT/UPDATE/DELETE sulle proiezioni;
- usa `security_invoker` dove supportato o ownership/grant controllati;
- testa con la stessa anon key del Website.

### A5. Ripristinare snapshot completo

Recuperare i contenuti reali di `.htaccess`, API, librerie security/PDF, voucher e asset. Senza questi file non è possibile validare deploy, routing, CSRF, sessioni, SMTP, download e headers.

## MEDIO

### M1. Introdurre repository/data gateway

Separare:

```text
Routing
Controllers
PublicDataRepository
Templates
Assets
```

`index.php` oggi concentra tutte queste responsabilità.

### M2. Slug pubblico stabile

Esporre uno slug già approvato nelle view pubbliche. Oggi viene calcolato da titolo/nome e la ricerca avviene in memoria (`index.php:978-990`, `index.php:1406-1414`). Una variazione del nome cambia URL e può creare collisioni.

### M3. Paginazione

Il client applica `limit=100` solo in alcuni casi e nessuna paginazione (`index.php:577-579`). Per sponsor il limite è disabilitato (`index.php:815`, `index.php:830`), quindi può scaricare un catalogo illimitato.

### M4. Separare cache per contratto pubblico

Le cache devono contenere solo output delle view pubbliche, avere nomi coerenti e invalidazione esplicita. Eliminare cache storiche riferite a fallback operativi.

## BASSO

- Consolidare `public_home_socials` in `public_site_pages`.
- Spostare CSS e JavaScript inline in asset versionati.
- Aggiungere manifest delle dipendenze/runtime e documentazione di deploy.
- Aggiungere test di schema contract e smoke test delle route.

---

# 6. Security Report

## SQL Injection

**Stato osservato:** nessun SQL raw nel runtime disponibile. Le query PostgREST usano:

- allowlist tabella (`index.php:545-560`);
- `rawurlencode` per filtri/select/order (`index.php:564-580`);
- UUID validation per ride stops (`index.php:434-440`).

**Rischio residuo:** ALTO per autorizzazione, non injection. L’anon key può leggere tabelle CRM se RLS/grant lo consentono; il codice le richiede esplicitamente. Le policy non sono verificabili.

## XSS

**Positivo:** gran parte del rendering usa `html_escape`, `e_attr`, `e_url`, `e_href`; JSON-LD usa flag `JSON_HEX_*` (`index.php:1011-1013`).

**CRITICO:** handler inline vulnerabile/malformato in `index.php:3590`.

**Non verificabile:** implementazioni di `e`, `e_attr`, `e_url`, `e_href` sono in `lib/security.php`, file vuoto. Non è possibile confermare protocolli ammessi o escaping corretto.

## CSRF

Il form genera e invia un token (`index.php:3749`, `index.php:3955`).  
La verifica server non è auditabile perché `api/contact.php` è vuoto.  
`app_start_session()` e `csrf_token()` non sono auditabili perché `lib/security.php` è vuoto.

Classificazione: **ALTO — controllo dichiarato ma non dimostrabile**.

## Secrets e token

| Segreto | Evidenza | Gravità |
|---|---|---|
| Supabase service role JWT | `config.php:17` | **CRITICO** |
| Gmail SMTP app password | `config.php:13` | **CRITICO** |
| rate-limit secret statico | `config.php:20` | **ALTO** |
| Supabase anon key | `config.php:5` | Pubblicabile per natura, ma sicura solo con RLS/grant corretti |
| link invito WhatsApp con parametri | `config.php:6` | MEDIO: trattarlo come link pubblico revocabile |

La presenza della service role viola direttamente il principio consumer-only, indipendentemente dal fatto che sia usata o meno.

## Sessioni e headers

`index.php` chiama `app_send_security_headers(true)` e `app_start_session()` (`index.php:4-5`), ma le implementazioni non sono disponibili. Non sono verificabili:

- `Secure`, `HttpOnly`, `SameSite`;
- session fixation/regeneration;
- CSP effettiva e nonce;
- HSTS, frame policy, referrer policy;
- CORS;
- durata sessione.

La risposta usa `Cache-Control: private, no-store` (`index.php:6-9`), coerente con token CSRF ma penalizzante per performance.

## SSRF e URL esterni

Il client Supabase usa URL costante e forza HTTPS/protocolli cURL (`index.php:538-590`), positivo.

Gli URL di contenuto sono validati come HTTP/HTTPS (`index.php:908-916`), ma non bloccano host privati. Poiché vengono inviati al browser e non scaricati dal server nel codice osservato, non emerge SSRF diretto. Endpoint immagini/PDF non analizzabili potrebbero cambiare la valutazione.

## Filesystem e cache

La cache usa path determinati dal codice e UUID sanitizzato, scrittura con `LOCK_EX`, permessi `0600` (`index.php:442-449`, `index.php:626-629`), positivo.

La protezione HTTP di `data/` dipende da `data/.htaccess`, che è vuoto nel workspace. Se `data` è sotto document root e il server non ha regole esterne, cache/log/rate-limit potrebbero essere scaricabili. Gravità: **ALTO**.

---

# 7. Performance Report

## P1. N+1 sulle tappe — ALTO

Ogni richiesta non embed:

1. scarica tutte le rides;
2. itera tutte le rides;
3. esegue una query stops per ciascuna.

Evidenza: `index.php:36-38`, `index.php:52-56`, `index.php:788-798`.

Con `R` rides, il caricamento dati può arrivare ad almeno `6 + R` richieste/cache lookup prima del rendering.

## P2. Overfetch globale — ALTO

Il bootstrap avviene prima del routing (`index.php:23-60` contro routing `index.php:2707-2737`).

Effetti:

- `/community` e `/contatti` caricano dati non usati;
- `/sponsor/{slug}` carica tutte le rides, stops, eventi, report e sponsor;
- `/eventi/{slug}` carica dataset non necessari;
- sitemap e pagine dettaglio caricano interi cataloghi.

## P3. Dettagli risolti in memoria — ALTO

Le pagine dettaglio scaricano cataloghi e poi cercano lo slug in PHP (`index.php:1406-1414`, `index.php:2724-2736`). Il PDF sponsor scarica fino a 100 sponsor e cerca in PHP (`partner-convention.php:31-53`).

Target: query puntuale su slug pubblico indicizzato.

## P4. Cache applicativa — MEDIO

Aspetti positivi:

- TTL 5 minuti;
- lettura preventiva da cache filesystem ancora valida;
- lock in scrittura;
- timeout HTTP definiti.

Problemi:

- `$refreshParam` non viene usato e `$skipCache` è sempre `false` (`index.php:513-527`);
- invalidazione non osservabile;
- cache per ride stops moltiplica i file;
- risposta HTML `no-store` impedisce caching browser/CDN;
- cache dentro document root, con protezione non verificabile.

## P5. Payload e asset — MEDIO/ALTO

- `index.php` è monolitico (~193 KB).
- CSS homepage inline osservato: ~12.6 KB / 459 righe.
- JavaScript homepage inline osservato: ~11 KB / 301 righe.
- `styles.css`, `script.js` e immagini locali risultano 0 byte nel workspace.
- CSS/JS inline non beneficiano di cache asset indipendente.
- immagini remote usano in genere `loading="lazy"` e dimensioni dichiarate, positivo.
- logo/header non sempre lazy, appropriato above-the-fold.
- due immagini sono preloaded (`index.php:2741`), ma i file locali risultano vuoti nello snapshot.

## P6. Limite e paginazione — MEDIO

- limite standard 100 righe, senza paginazione;
- sponsor disabilita il limite;
- sitemap e cataloghi elaborano tutti i record in memoria;
- sorting e filtering avvengono client-side sui cataloghi completi.

## P7. Chiamate duplicate home/social — MEDIO

Home e social vengono caricati con due catene separate (`index.php:24-29`, `index.php:259-380`). Consolidare i social nella pagina home pubblica elimina richieste e fallback.

---

# 8. Migration Roadmap — Website → Public Schema Read Only

## Fase 0 — Contenimento immediato

1. Ruotare service role e password SMTP.
2. Rimuovere la service role dal Website.
3. Bloccare via grant/RLS l’accesso anon alle tabelle CRM.
4. Correggere XSS `onclick`.
5. Proteggere o spostare `data/` fuori dalla document root.
6. Ripristinare nel workspace i file da 0 byte e ripetere security review.

**Exit criteria:** la anon key non riesce a eseguire `SELECT` su nessuna tabella CRM.

## Fase 1 — Contratto pubblico

Il team CRM, fuori da questo repository, pubblica:

- `public_site_pages`
- `public_events`
- `public_rides`
- `public_ride_reports`
- `public_ride_stops` o stops aggregati
- `public_sponsors`
- `public_vouchers`

Il Website definisce test di contratto sulle sole colonne elencate nella sezione 4.

**Exit criteria:** ogni pagina funziona con grant esclusivamente sulle proiezioni pubbliche.

## Fase 2 — Rimozione fallback

Nel Website:

1. cancellare `fetchSupabaseRowsWithFallback`;
2. ridurre `allowedTables` ai soli nomi pubblici;
3. sostituire query sponsor e PDF;
4. eliminare ogni filtro CRM (`authorized`, `publication_status`, `public_visible`);
5. eliminare dal repository Website SQL che modifica tabelle CRM o salva prove private.

**Exit criteria automatizzabile:**

```text
rg -n "'(site_pages|events|rides|ride_reports|itinerary_stops|sponsors)'" --glob '*.php'
```

deve restituire zero accessi database operativi.

## Fase 3 — Repository read-only e query per route

Creare un `PublicDataRepository` con metodi:

```text
getHomePage()
listEvents()
getEventBySlug()
listRides()
getRideBySlug()
listSponsors()
getSponsorBySlug()
getVoucherByIdOrSlug()
listRideReports()
getRideReportBySlug()
```

Ogni metodo usa solo endpoint/view pubblici e richieste puntuali/paginate.

**Exit criteria:** pagine statiche eseguono zero query; dettagli eseguono una query principale più relazioni strettamente necessarie.

## Fase 4 — Performance

1. aggregare stops o fare batch;
2. paginare cataloghi;
3. estrarre CSS/JS versionati;
4. adottare cache pubblica per pagine prive di sessione;
5. separare il token CSRF in endpoint/form dedicato per rendere cacheabile il resto;
6. pre-generare o cacheare sitemap.

## Fase 5 — Governance

- CI con secret scanning.
- CI che impedisce nomi tabelle CRM nel Website.
- test RLS con anon key;
- schema contract versionato;
- inventario dipendenze;
- riesame periodico delle colonne pubbliche;
- audit trail della pipeline CRM → view pubbliche gestito nel CRM, non nel Website.

---

# 9. Architettura target

```text
┌──────────────────────────────┐
│ CRM interno                  │
│ schema privato / operativo   │
│ autorizzazioni e workflow    │
└──────────────┬───────────────┘
               │ publish/projection
               ▼
┌──────────────────────────────┐
│ Contratto pubblico read-only │
│ public_site_pages            │
│ public_events                │
│ public_rides                 │
│ public_ride_reports          │
│ public_ride_stops            │
│ public_sponsors              │
│ public_vouchers              │
└──────────────┬───────────────┘
               │ anon role: SELECT only
               ▼
┌──────────────────────────────┐
│ Website pubblico             │
│ nessuna service role         │
│ nessun nome tabella CRM      │
│ cache di soli dati pubblici  │
└──────────────────────────────┘
```

## Definition of done

La migrazione è conclusa soltanto quando:

- il Website non contiene service role;
- il Website non può leggere tabelle CRM neppure in fallback;
- tutte le query puntano a risorse pubbliche read-only;
- nessun dato di autorizzazione, contatto interno o workflow arriva al Website;
- voucher e sponsor hanno contratti pubblici dedicati;
- detail route e PDF usano query puntuali;
- N+1 stops è eliminato;
- policy/grant sono testati con la stessa identità usata in produzione;
- l’audit viene ripetuto sui file completi, non sui segnaposto da 0 byte.
