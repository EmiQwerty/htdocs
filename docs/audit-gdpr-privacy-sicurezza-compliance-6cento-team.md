# Audit GDPR, Privacy, Sicurezza e Compliance — 6CENTO TEAM

**Data dell’audit:** 21 giugno 2026  
**Ambito:** sito pubblico, configurazione Apache/PHP, API, Supabase condiviso con CRM, Supabase Auth, Storage, documenti privacy e flussi partner/voucher.  
**Modalità:** audit read-only; nessuna modifica al codice, al database o alla configurazione.  
**Contesto dichiarato:** il CRM utilizza lo stesso progetto Supabase del sito ed è destinato esclusivamente ai tre founder autorizzati.

> Questo documento è una valutazione tecnica di conformità e rischio, non un parere legale. Le basi giuridiche indicate sono proposte da validare con un professionista privacy sulla base dei rapporti reali, della natura giuridica del titolare e dei contratti effettivi.

## 0. Sintesi dell’audit

Il sistema dispone di diverse misure applicative valide: CSRF, session hardening, rate limit, validazione input, escaping, CSP, query con allowlist, token partner hashati e viste pubbliche Supabase. La separazione tra sito e CRM, tuttavia, poggia sullo stesso progetto database e su configurazioni che non risultano ancora sufficientemente governate.

Le evidenze più rilevanti sono:

1. credenziali privilegiate Supabase e SMTP sono presenti in chiaro in un file tracciato da Git;
2. Supabase Auth dichiara `disable_signup=false`: la registrazione non risulta disabilitata a livello progetto, in contrasto con il requisito di soli tre founder;
3. la chiave legacy `service_role`, che bypassa RLS, è usata dal sito e risulta esposta nel repository;
4. la tabella CRM `contacts` contiene dati personali estesi, note, scoring e disponibilità per attività;
5. la tabella `sponsors` combina dati CRM privati, pubblicazione, autorizzazione e voucher nello stesso oggetto;
6. le viste pubbliche sono accessibili ad `anon`, ma il sito legge anche colonne pubbliche direttamente da `sponsors`;
7. il bucket `partner-logos` è pubblico, senza limite file o allowlist MIME configurati; al momento dell’audit è vuoto;
8. Privacy e Cookie Policy sono una buona base, ma identificazione del titolare, destinatari, trasferimenti, Auth/Twilio, retention e meccanismo Google Maps richiedono correzioni;
9. non esiste una procedura di data breach, un registro trattamenti operativo, una retention automatica o un sistema di audit/alerting centralizzato verificabile;
10. trigger, funzioni SQL non esposte, policy Storage, backup, configurazione MFA e log Auth non sono verificabili con gli accessi disponibili.

## Metodologia e limiti

### Evidenze analizzate

- codice PHP, HTML, JavaScript e CSS;
- `.htaccess`, sessioni, header e controlli applicativi;
- file SQL e documentazione del repository;
- introspezione OpenAPI PostgREST con accesso server read-only;
- test anon con richieste a zero record;
- impostazioni pubbliche Supabase Auth;
- metadati e contenuto aggregato dei bucket Storage;
- fonti ufficiali UE, Garante e documentazione Supabase.

### Oggetti PostgREST verificati

```text
contacts
events
itinerary_stops
public_events
public_home_socials
public_itinerary_stops
public_rides
public_site_pages
public_sponsors
public_voucher_verifications
rides
site_pages
sponsors
```

Non risultano endpoint `/rpc/*` nello schema OpenAPI esposto.

### Limiti

Non è stato possibile verificare direttamente:

- definizioni SQL complete delle viste, salvo `public_home_socials`;
- policy RLS effettive di tutte le tabelle;
- policy su `storage.objects`;
- trigger, funzioni interne ed eventuali cron job;
- utenti Auth, MFA, password policy, sessioni founder e audit log;
- backup Supabase e hosting;
- codice del CRM;
- contratti/DPA e sub-responsabili;
- log di accesso e incident history.

L’assenza di un oggetto dall’API PostgREST non prova la sua assenza dal database.

---

## 1. Mappatura dati personali

### Matrice dei punti di trattamento

| Punto | Stato | Dati trattati | Finalità | Database/archivio | Endpoint | Base giuridica suggerita |
|---|---|---|---|---|---|---|
| Form contatti | attivo | nome, email, motivo, messaggio, lettura privacy, timestamp, IP trasformato in HMAC, dati tecnici | rispondere alle richieste, sicurezza anti-abuso | email; file rate limit/log; non Supabase secondo il codice | `POST /api/contact.php` | art. 6(1)(b) per richieste precontrattuali; art. 6(1)(f) per comunicazioni generali e sicurezza |
| Registrazione utenti sito | assente nel frontend | nessuno nel sito | n/a | n/a | nessuno | n/a |
| Registrazione Supabase Auth | tecnicamente abilitata | email, credenziali, metadati Auth se utilizzata | accesso CRM | schema `auth`, non esposto via PostgREST | `/auth/v1/signup` potenzialmente disponibile | art. 6(1)(f)/(b), ma l’accesso dovrebbe essere solo su invito |
| Login CRM | esterno al repository | email/identificativo founder, password, token, IP, user agent, log accesso | autenticazione dei tre founder | Supabase Auth e log provider | Auth API | art. 6(1)(f), sicurezza e gestione organizzativa |
| Recupero password | non nel sito; disponibile come capacità Auth | email, token recovery, log | recupero accesso CRM | Supabase Auth, provider email | Auth recovery | art. 6(1)(f) |
| Newsletter | assente | nessuno | n/a | n/a | nessuno | n/a |
| Candidature partner | tramite form contatti e CRM | nome, email, messaggio; nel CRM anche telefono, social, città, note, scoring | valutare e gestire collaborazioni | email; `contacts`; `sponsors` | contact API; CRM non incluso | art. 6(1)(b) per candidatura spontanea; art. 6(1)(f) per gestione contatti professionali; consenso solo per marketing autonomo |
| Autorizzazione partner | attivo | identità/nome pubblico, descrizione, token hash, data autorizzazione; opzionalmente hash IP/UA | prova della volontà di pubblicazione | `sponsors`, sessione PHP | `GET/POST /partner-confirm.php` | art. 6(1)(a) se configurata come consenso revocabile; in alternativa art. 6(1)(b) se parte di accordo, da formalizzare |
| Upload immagini sito | funzione presente ma nessun endpoint attivo | file immagine, metadati EXIF potenziali | futura pubblicazione | filesystem `/uploads` | nessuno attivo | dipende dal contenuto; consenso/accordo e legittimo interesse con informativa |
| Upload CRM/Storage | bucket presente | logo partner e potenzialmente altri file | pubblicazione partner | bucket pubblico `partner-logos` | Storage API/CRM | art. 6(1)(b)/(f); autorizzazione per immagini personali |
| Eventi e uscite | attivo | luogo, orari, organizzatore, immagini, descrizioni; possibili nomi/volti/targhe nei media | organizzazione e comunicazione eventi | `events`, `rides`, `itinerary_stops`, eventuale Storage/URL esterni | PostgREST, pagine pubbliche | art. 6(1)(f)/(b); consenso o altra base adeguata per primi piani e usi promozionali |
| Convenzioni | attivo | nome partner, contatti, indirizzo, codici, condizioni | offrire benefit alla community | `sponsors` | PostgREST, download voucher | art. 6(1)(b)/(f) |
| Voucher | attivo | voucher ID, partner, condizioni, stato, verifica timestamp nel CRM | generazione e verifica benefit | `sponsors`, view `public_voucher_verifications`, Storage/URL PDF | `/voucher/verify/*`, `/download-voucher.php` | art. 6(1)(b)/(f) |
| Profili utente pubblici | assenti | nessuno | n/a | n/a | nessuno | n/a |
| Profili founder CRM | presenti fuori repo | account Auth e `user_id` sulle tabelle | ownership/audit dei record | `auth.users` + colonne `user_id` | Auth/CRM | art. 6(1)(f) |
| API pubbliche contenuti | attive | contenuti editoriali; alcuni dati partner professionali; luoghi eventi | pubblicazione sito | viste pubbliche e `sponsors` con colonne grantate | PostgREST | art. 6(1)(f)/(b); autorizzazione alla pubblicazione |
| Log applicativi | attivi | eventi tecnici, status, tipo errore; email mascherata; IP non scritto in chiaro dal logger | sicurezza e diagnosi | `data/logs/app.log` | server-side | art. 6(1)(f) |
| Rate limiting | attivo | HMAC dell’IP, bucket, contatore, finestra | prevenzione abusi | `data/rate-limit/*.json` | server-side | art. 6(1)(f) |
| Cookie sessione | attivo | ID sessione pseudonimo | CSRF e flusso partner | cookie browser + session storage server PHP | tutte le pagine con sessione | art. 6(1)(f); cookie tecnico necessario |
| localStorage notice | attivo | flag `6cento_notice_ack=1` | ricordare presa visione | browser utente | JavaScript homepage | art. 6(1)(f)/strumento tecnico |
| Google Maps | attivo su apertura scheda | IP, user agent, dati tecnici e interazione presso Google | visualizzare percorsi | Google | iframe/link Maps | consenso preventivo se il caricamento non è strettamente necessario; valutazione ePrivacy richiesta |
| WhatsApp | link esterno | dati account e messaggi forniti dall’utente | ingresso gruppo/comunicazione | Meta/WhatsApp | link esterno | rapporto diretto con provider; informativa e trasparenza |
| Instagram/TikTok | link esterni | dati navigazione/account presso provider | social | Meta/TikTok | link esterni | rapporto diretto con provider |
| SMTP Gmail | attivo | nome, email, messaggio, metadati email | consegna contatto | Gmail | SMTP | art. 6 come form; Google quale responsabile/sub-responsabile da contrattualizzare |
| Twilio | configurato in Supabase Auth | potenziale numero telefono e metadati SMS | autenticazione telefonica, se utilizzata | Supabase Auth/Twilio | Auth SMS | nessun uso provato; disabilitare se non necessario o documentare base/fornitore |

### Dati particolari e giudiziari

Il sistema non richiede intenzionalmente categorie particolari ex art. 9 o dati giudiziari. I campi liberi `message`, `notes`, `description` e `organizer_contact` possono però riceverli incidentalmente. Devono essere accompagnati da:

- istruzioni di non inserire dati sensibili non necessari;
- accesso ristretto;
- retention;
- procedura di cancellazione;
- minimizzazione delle note CRM.

### Dati relativi a minori

Non sono presenti verifiche età. Foto/video di eventi possono coinvolgere minori. Occorre una procedura specifica per informazione, autorizzazione del titolare della responsabilità genitoriale e rimozione.

---

## 2. Analisi Database Supabase

### Matrice tabelle e viste

| Oggetto | Tipo | Dati personali | Finalità | Retention suggerita | Eccedenze/rischi | Criticità |
|---|---|---|---|---|---|---|
| `contacts` | tabella CRM | nome, username/social, email, telefono, città/regione, sito, note, date contatto, scoring, disponibilità | gestione prospect, creator, partner e collaborazioni | contatto attivo + 12/24 mesi di inattività; revisione semestrale | note libere e scoring possono essere eccedenti o profilanti; molte disponibilità booleane | alta |
| `sponsors` | tabella CRM/pubblica | nome/referente, email, telefono, social, indirizzo, note, scoring, stato, token, hash tecnici, dati autorizzazione, voucher | CRM partner, pubblicazione, convenzioni | rapporto + termine documentato per contestazioni; lead non attivi 12/24 mesi; token scaduti puliti rapidamente | tabella molto ampia; unisce CRM privato e dati pubblici; campo legacy `authorization_token` raw ancora presente | critica |
| `events` | tabella | `user_id`, organizer contact, luoghi, immagini e contenuti | gestione eventi | evento + 24/36 mesi; media secondo policy separata | organizer contact e immagini possono essere personali | media |
| `rides` | tabella | `user_id`, organizer contact, meeting point, immagini | gestione uscite | uscita + 24/36 mesi; archiviazione storica minimizzata | luoghi/organizzatore e immagini | media |
| `itinerary_stops` | tabella | `user_id`, indirizzi, coordinate e place ID | itinerari | finché l’itinerario è pubblicato/utile | coordinate di luoghi privati se inserite impropriamente | bassa/media |
| `site_pages` | tabella | email contatto e link social | contenuti sito | finché pubblicati + versioni minime | rischio basso | bassa |
| `public_events` | vista | luoghi, descrizione, eventuali riferimenti | pubblicazione eventi | deriva dalla fonte | OpenAPI mostra metodi write con service role; grant anon GET verificata | media |
| `public_rides` | vista | meeting point, descrizione, URL/immagini | pubblicazione uscite | deriva dalla fonte | verificare che filtri solo `public_visible=true` | media |
| `public_itinerary_stops` | vista | nomi/indirizzi tappe | pubblicazione itinerari | deriva dalla fonte | GET-only osservato; verificare esclusione coordinate non necessarie | bassa/media |
| `public_site_pages` | vista | contact email e social | homepage | deriva dalla fonte | include `contact_email` | bassa |
| `public_home_socials` | vista | link social organizzazione | homepage | deriva dalla fonte | definizione SQL coerente e security barrier | bassa |
| `public_sponsors` | vista | nome, logo, descrizione, social, città | pubblicazione partner | deriva dalla fonte | non include convenzioni; verificare filtro autorizzazione | media |
| `public_voucher_verifications` | vista | partner, voucher ID, codice/condizioni, stato | verifica voucher | durata voucher + periodo contestazioni | voucher ID e codici pubblicamente interrogabili; rischio enumerazione/abuso | alta |

### Dettaglio `contacts`

Colonne verificate:

```text
id, user_id, sponsor_id, name, instagram_username, instagram_url,
category, followers, city, region, contact_type, status, interest_level,
potential_score, email, phone, website, last_contact_date,
next_follow_up_date, notes, available_for_events, available_for_reels,
available_for_posts, available_for_sponsorships,
available_for_conventions, available_for_photo_video, creator_partner,
created_at, updated_at
```

Valutazione:

- `notes`, `interest_level` e `potential_score` costituiscono valutazioni sul soggetto e richiedono criteri oggettivi, trasparenza e accesso ristretto;
- i flag di disponibilità non devono essere interpretati come consenso permanente;
- `sponsor_id` collega il contatto al partner;
- `user_id` dovrebbe garantire ownership o audit, ma la relativa policy non è stata verificata;
- evitare duplicazione di email/telefono tra `contacts` e `sponsors` senza regole di sincronizzazione e cancellazione.

### Dettaglio `sponsors`

Oltre ai dati pubblici, contiene:

```text
email, phone, followers, engagement, fit, activity, collaboration,
budget_potential, status, notes, last_contact, next_follow_up,
next_action, visibility, authorization_email, contact_phone,
contact_email, partner_address, partner_phone, token e hash tecnici,
voucher source fingerprint e metadata voucher
```

Criticità:

- separazione insufficiente tra scheda CRM e proiezione pubblica;
- campo `authorization_token` raw ancora presente accanto a `authorization_token_hash`;
- potenziale duplicazione recapiti;
- scoring commerciale/personale non menzionato con sufficiente precisione nella Privacy Policy;
- `visibility` JSON può creare regole parallele difficili da auditare;
- service role del sito può accedere a tutta la tabella se compromessa.

Raccomandazione architetturale:

- separare `sponsor_private`, `sponsor_publication`, `partner_authorizations` e `voucher_records`;
- consentire al sito soltanto accesso alle view pubbliche;
- spostare il flusso privilegiato in una funzione/RPC `SECURITY DEFINER` strettamente parametrizzata o in un backend isolato, senza distribuire `service_role` generale al sito.

### Relazioni verificate

- `contacts.sponsor_id` → `sponsors.id`;
- `itinerary_stops.itinerary_id` → `rides.id`;
- `events.user_id`, `rides.user_id`, `itinerary_stops.user_id`, `contacts.user_id`, `sponsors.user_id` presumibilmente riferiti agli utenti founder/Auth, ma il vincolo non è documentato nell’OpenAPI;
- relazione logica tra voucher e sponsor nella stessa tabella.

### Grant anon osservate

Test `SELECT` con zero record:

| Oggetto | Esito anon |
|---|---|
| `contacts` | 401 |
| `events` | 401 |
| `itinerary_stops` | 401 |
| `rides` | 401 |
| `site_pages` con `select=*` | 401 |
| `sponsors` con `select=*` | 401 |
| `sponsors` con sole colonne pubbliche usate dal sito | 200 |
| tutte le view `public_*` | 200 |

Questo conferma grant a livello oggetto/colonna, ma non dimostra che le policy RLS filtrino correttamente le righe.

### Viste

Solo `public_home_socials` ha definizione nel repository. Le altre devono essere esportate e versionate. L’OpenAPI, con service role, elenca metodi `POST/PATCH/DELETE` per molte viste; ciò non significa che anon possa scrivere, ma richiede verifica di:

- updatability della vista;
- grant per `authenticated`;
- eventuali trigger `INSTEAD OF`;
- `security_invoker`/`security_barrier`;
- ownership della vista;
- possibilità di bypass RLS tramite view create da ruoli privilegiati.

### Bucket Storage

| Bucket | Pubblico | Limite file | MIME consentiti | Oggetti al 21/06/2026 | Criticità |
|---|---:|---|---|---:|---|
| `partner-logos` | sì | non configurato | non configurati | 0 | alta |

Rischi:

- upload di formati attivi o file arbitrari se una policy di scrittura fosse troppo ampia;
- file pubblici accessibili senza autenticazione;
- metadati EXIF e nomi file contenenti dati personali;
- uso improprio dello stesso bucket per voucher PDF;
- assenza di retention e limiti tecnici nel bucket.

Azioni:

- lasciare pubblico solo se strettamente necessario;
- upload esclusivamente founder/ruolo backend;
- allowlist `image/jpeg`, `image/png`, `image/webp`;
- limite dimensione;
- nomi casuali, rimozione EXIF, scansione;
- bucket privato separato per voucher con signed URL o proxy;
- verificare policy `storage.objects`.

### Funzioni, trigger e RPC

- nessuna RPC è esposta da PostgREST;
- `pgcrypto` è richiesto dalla migrazione;
- non sono presenti definizioni di trigger nel repository;
- funzioni e trigger non esposti non sono ispezionabili con l’API disponibile.

Verifica amministrativa obbligatoria:

```sql
select * from pg_policies order by schemaname, tablename, policyname;
select * from information_schema.routines
where routine_schema not in ('pg_catalog', 'information_schema');
select event_object_schema, event_object_table, trigger_name, action_statement
from information_schema.triggers;
select id, name, public, file_size_limit, allowed_mime_types
from storage.buckets;
select * from storage.objects limit 0;
```

---

## 3. Analisi Sicurezza

### Autenticazione CRM

Il CRM non è incluso, quindi UI, gestione token e sessioni founder non sono auditabili.

Impostazioni Auth pubbliche osservate:

| Impostazione | Valore |
|---|---|
| Registrazione disabilitata | **no** (`disable_signup=false`) |
| Provider email | abilitato |
| Autoconferma email | disabilitata |
| Autoconferma telefono | disabilitata |
| Provider SMS configurato | Twilio |

Il requisito “solo tre founder” non è soddisfatto a livello di configurazione Auth finché il signup rimane abilitato. Anche se RLS impedisse l’accesso ai dati, account non autorizzati potrebbero essere creati.

Azioni:

- disabilitare signup pubblico;
- creare utenti soltanto su invito amministrativo;
- verificare che siano presenti esattamente i tre founder;
- revocare sessioni e account non riconosciuti;
- abilitare MFA obbligatoria;
- applicare password policy robusta e protezione contro password compromesse;
- limitare redirect URL e domini;
- disabilitare Twilio/phone auth se inutilizzato;
- alert su login anomali e modifiche account;
- account nominativi, mai condivisi.

### Autorizzazioni e RLS

Aspetti positivi:

- tabelle CRM non leggibili con `select=*` da anon;
- view pubbliche leggibili;
- grant colonna pubblica su `sponsors`;
- SQL previsto per abilitare RLS sponsor;
- token e hash tecnici esplicitamente revocati ad anon/authenticated nella migrazione.

Rischi:

- stato effettivo RLS non esportato;
- view pubbliche non versionate;
- fallback applicativi verso tabelle base;
- grant colonna su `sponsors` amplia la superficie rispetto a una sola view;
- ruolo `authenticated` non testato;
- service role bypassa tutte le policy;
- assenza di test automatici “founder A non vede record di founder B”, se l’ownership è prevista.

### JWT e chiavi API

- il sito usa una chiave anon/publishable per letture;
- usa una chiave legacy `service_role` per autorizzazione partner;
- la service role ha `BYPASSRLS`;
- la credenziale è in `config.php`, dentro il repository.

Questa è una vulnerabilità critica e un potenziale incidente di sicurezza. Devono essere verificati log e accessi per stabilire se si configuri un data breach.

### Sessioni sito pubblico

Misure:

- cookie `sixcento_session`;
- HttpOnly, SameSite=Lax, Secure su HTTPS;
- strict mode e cookie-only;
- timeout inattività 30 minuti;
- rigenerazione ogni 15 minuti e dopo token partner.

Criticità:

- homepage marcata `Cache-Control: public, max-age=3600` pur creando sessione e CSRF;
- nessun prefisso cookie `__Host-`;
- nessun server-side session store distribuito;
- sessioni e rate limit dipendono dal filesystem hosting.

### Reset password

Non implementato nel sito. Supabase Auth email implica una capacità di recovery. Verificare:

- template email;
- scadenza e monouso link;
- redirect allowlist;
- revoca sessioni dopo reset;
- rate limit;
- assenza di user enumeration;
- log e alert.

### Rate limiting

| Flusso | Limite |
|---|---|
| form contatti | 5 / 10 minuti |
| token partner | 10 / 15 minuti |
| conferma partner | 5 / ora |

Punti deboli:

- nessun limite su verifica e download voucher;
- file-based, non distribuito;
- nessuna pulizia automatica;
- nessuna protezione esplicita Auth a livello applicativo;
- nessun WAF/edge protection rilevato.

### CSRF

Valido sui due POST attivi:

- token casuale in sessione;
- `hash_equals`;
- rotazione;
- Origin same-host.

Correggere la cache pubblica e valutare controllo completo `scheme + host + port`.

### XSS

Buone misure:

- escaping HTML centralizzato;
- URL validator;
- JSON encoding sicuro;
- CSP con nonce;
- blocco protocolli pericolosi.

Rischi:

- handler `onclick` inline e style attribute dinamici possono essere bloccati dalla CSP;
- campi liberi CRM richiedono sempre escaping in ogni futuro consumer;
- nessuna sanitizzazione HTML perché i contenuti sono trattati come testo: approccio corretto finché resta così.

### SQL Injection

Nessun SQL dinamico applicativo. PostgREST usa:

- tabelle in allowlist;
- nomi query validati;
- valori URL-encoded;
- body JSON.

Rischio basso nel sito; il CRM non è auditato.

### Protezione API

| API | Valutazione |
|---|---|
| contatti | buona protezione, salvo cache CSRF e assenza controllo Content-Type |
| partner confirm | buona logica token/scadenza/CSRF; service role troppo potente |
| download voucher | controlli SSRF/PDF validi; manca rate limit/streaming |
| voucher verify | noindex e campi ridotti; manca rate limit e resistenza enumerazione |
| PostgREST | grant anon parzialmente corretti; RLS e ruolo authenticated da provare |
| endpoint PHP vuoti | risposta implicita ambigua; rimuovere o restituire 404/410 |

### Secret management

Criticità:

- service role, password SMTP e secret HMAC nel repository;
- file sotto document root;
- protezione dipendente da `.htaccess`;
- possibile presenza nella cronologia Git, backup e sincronizzazioni FTP.

Azioni immediate:

1. trattare i segreti come compromessi;
2. ruotare service role/secret key e SMTP;
3. passare a secret key Supabase separata per componente;
4. rimuovere i valori da Git e dalla cronologia;
5. spostare configurazione fuori document root;
6. verificare access log Supabase/Gmail;
7. avviare valutazione formale di data breach.

---

## 4. Analisi Privacy Policy

### Parti corrette

- descrive form contatti e dati raccolti;
- chiarisce che il checkbox è presa visione, non consenso marketing;
- dichiara che il form invia email e non salva automaticamente in Supabase;
- menziona dati tecnici, sessione e hash IP;
- descrive il CRM e fonti pubbliche dei contatti;
- indica finalità generali e basi giuridiche;
- cita hosting, email, Supabase, Maps e social;
- indica Supabase Frankfurt EU;
- contiene una retention di 12 mesi per le email;
- elenca i principali diritti;
- tratta foto/video e richieste di rimozione.

### Parti mancanti

1. **Identità giuridica del titolare.** “6CENTO TEAM, community indipendente” può non identificare una persona fisica o giuridica responsabile. Servono nome/cognome o denominazione legale, indirizzo/contatto e ruolo dei founder.
2. **Contitolari/responsabili.** Va chiarito se i tre founder agiscono sotto un unico titolare, come contitolari ex art. 26 o come autorizzati.
3. **DPO.** Indicare che non è nominato, se non obbligatorio, o fornire contatto.
4. **Categorie destinatari complete.** Mancano identificazione/ruolo di Google Workspace/Gmail, hosting, Twilio se attivo, Supabase e relativi sub-responsabili.
5. **Trasferimenti extra SEE.** La regione Frankfurt non esclude supporto, subprocessor, Auth, email o Maps fuori SEE. Indicare strumenti di trasferimento e rinvio alle garanzie.
6. **Dati Auth founder.** Login, recovery, log e account CRM non sono descritti.
7. **Scoring CRM.** `interest_level`, `potential_score`, `fit`, `engagement`, `budget_potential` e note non sono spiegati.
8. **Criteri retention precisi.** “Per il tempo necessario” non basta come regola operativa per contatti, partner, token, log, backup e media.
9. **Fonte e art. 14.** Per dati raccolti da fonti pubbliche occorre valutare informativa ex art. 14, inclusa fonte e categorie.
10. **Obbligatorietà e conseguenze.** Specificare quali campi sono necessari e cosa accade se non forniti.
11. **Processi decisionali automatizzati.** Dichiarare se scoring non produce decisioni automatizzate; se le produce, servono informazioni aggiuntive.
12. **Diritto di reclamo.** È citato il Garante, ma è opportuno aggiungere link e modalità.
13. **Termine di risposta ai diritti.** Indicare normalmente un mese.
14. **Voucher.** Spiegare visibilità di voucher ID, codice e condizioni.
15. **Minori.** Inserire policy eventi/media.

### Parti da correggere

#### Google Maps

La policy afferma che “Ho capito” equivale ad accettare il caricamento, ma il codice:

- salva soltanto una presa visione;
- non offre “Rifiuta”;
- non conserva una scelta granulare;
- non blocca tecnicamente Maps in base alla preferenza;
- carica Maps quando viene aperta una scheda.

Se Maps deposita o legge strumenti non tecnici o effettua trattamento non strettamente necessario, il meccanismo non soddisfa un consenso valido. Soluzioni:

- bloccare iframe fino a click specifico “Carica Google Maps”;
- non trattare il banner informativo come consenso;
- offrire alternativa link esterno;
- verificare tecnicamente cookie/storage generati da Maps.

#### Supabase

La localizzazione Frankfurt va presentata come regione primaria, non come garanzia assoluta di assenza di trasferimenti. Verificare DPA, subprocessor e SCC.

#### Pubblicazione partner

La policy usa “autorizzazione” senza fissare chiaramente:

- base giuridica;
- contenuti esatti;
- durata;
- modalità di revoca;
- effetti della revoca;
- prova conservata.

Se la base è consenso, deve essere libero, specifico, informato, inequivocabile e revocabile senza pregiudicare la liceità precedente.

#### Retention

La frase “devono essere sottoposti” indica un obiettivo, non un controllo implementato. Una policy pubblica dovrebbe descrivere il comportamento effettivo.

---

## 5. Analisi Cookie e storage browser

### Elenco completo osservato

| Nome/strumento | Tipo | Origine | Durata | Finalità | Consenso |
|---|---|---|---|---|---|
| `sixcento_session` | cookie tecnico first-party | PHP | sessione browser; dati server timeout 30 min | CSRF e partner authorization | non richiesto se strettamente necessario |
| `6cento_notice_ack` | localStorage first-party | JS sito | persistente finché cancellato | non riproporre notice | non richiesto se mera preferenza tecnica; va descritta durata |
| sessionStorage | nessuno rilevato | — | — | — | — |
| analytics | nessuno rilevato | — | — | — | — |
| marketing/pixel | nessuno rilevato | — | — | — | — |
| Google Maps | possibile storage/cookie third-party al caricamento iframe | Google | dipende da Google | mappa e servizi Google | richiede verifica tecnica e, se non tecnico, consenso preventivo |
| WhatsApp/Instagram/TikTok | nessun cookie sul sito finché sono semplici link; provider dopo click | terzi | provider | servizio esterno | gestito sui domini esterni |

### Valutazione Cookie Policy

Corretta nel dichiarare:

- assenza di analytics/marketing nel codice;
- cookie tecnico;
- localStorage;
- link esterni.

Da correggere:

- non chiamare “accettazione” una presa visione che non controlla il caricamento;
- indicare durata del localStorage o meccanismo di reset;
- chiarire che l’apertura della scheda può contattare Google;
- aggiungere un controllo “Carica mappa” se necessario;
- verificare periodicamente il comportamento reale con browser pulito.

Il Garante prevede che, in presenza dei soli cookie tecnici o strumenti analoghi, possa bastare l’informativa senza banner. Un banner diventa necessario se occorre consenso per strumenti non tecnici; in tal caso deve consentire rifiuto e impostazioni coerenti.

---

## 6. Analisi CRM condiviso

### Dati del sito accessibili dal CRM

Il CRM, usando lo stesso database e account founder, può presumibilmente accedere a:

- pagine sito;
- eventi, uscite e tappe;
- partner e pubblicazione;
- autorizzazioni;
- convenzioni e voucher;
- log Auth e ownership `user_id`;
- dati `contacts`.

Il form contatti non salva nel database: i messaggi sono accessibili via casella email, non automaticamente dal CRM.

### Dati CRM accessibili dal sito

Il sito usa:

- view `public_*`;
- colonne pubbliche grantate direttamente su `sponsors`;
- service role per leggere/aggiornare token autorizzazione sponsor;
- view voucher.

Con la service role, il processo PHP ha tecnicamente accesso molto più ampio di quanto richieda il flusso. Una compromissione del sito può quindi esporre il CRM.

### Matrice rischi sito–CRM

| Rischio | Causa | Impatto | Probabilità | Livello | Contromisura |
|---|---|---|---|---|---|
| compromissione totale DB dal sito | service role nel repository/web server | accesso a contatti, note, recapiti, voucher | alta finché non ruotata | critico | secret key nuova e backend/RPC a privilegi minimi |
| signup account non founder | `disable_signup=false` | account estranei e tentativi accesso | medio-alta | critica | disable signup, invite-only, audit utenti |
| esposizione dati CRM via view | view/policy errata | pubblicazione note/contatti privati | media | alta | versionare view, test anon automatici |
| esposizione via grant colonne sponsor | accesso diretto alla tabella | nuove colonne accidentalmente grantate o policy debole | media | alta | usare solo view dedicata |
| accesso cross-founder | policy authenticated non verificata | founder vede/modifica dati non previsti | da valutare | media/alta | definire modello: accesso collegiale o ownership; policy esplicite |
| duplicazione dati | contacts + sponsors | cancellazione/rettifica incompleta | alta | alta | data model normalizzato e workflow diritti |
| bucket pubblico | policy Storage/URL pubblici | loghi/media accessibili indefinitamente | media | alta | bucket e policy per finalità |
| token partner nei log | token nella prima URL | presa di possesso autorizzazione | media | media | scadenza breve, redazione log, fragment/exchange token |
| abuso voucher | ID/codici pubblici e no rate limit | enumerazione e uso non autorizzato | media | media/alta | ID ad alta entropia, rate limit, expiry |
| cancellazione incompleta | stesso soggetto in più tabelle/email/storage/backup | violazione diritti | alta | alta | indice dati e procedura DSAR |
| errore founder | tre account privilegiati senza MFA provata | modifica/esfiltrazione | media | critica | MFA, least privilege, audit e alert |

### Separazione logica raccomandata

Livello minimo:

```text
CRM founders
  -> authenticated + MFA
  -> tabelle private con RLS

Sito pubblico
  -> anon
  -> sole view security-invoker pubbliche

Operazioni privilegiate sito
  -> funzione/RPC limitata
  -> nessuna service role generale nel document root

Storage
  -> bucket pubblico loghi
  -> bucket privato voucher
  -> policy separate
```

Opzione più robusta: progetto Supabase separato per sito pubblico o replica/proiezione pubblica, eliminando il blast radius sul CRM.

---

## 7. Bozza Registro dei Trattamenti

### RT-01 — Gestione richieste dal sito

- **Finalità:** rispondere a richieste di partecipazione, eventi, partnership e informazioni.
- **Interessati:** visitatori.
- **Dati:** nome, email, motivo, messaggio, timestamp, metadati email.
- **Base:** art. 6(1)(b) e/o 6(1)(f).
- **Destinatari:** tre founder autorizzati, hosting, provider email.
- **Conservazione:** massimo 12 mesi salvo rapporto successivo o tutela.
- **Misure:** TLS, CSRF, rate limit, validazione, account email protetti, accesso ristretto.

### RT-02 — Sicurezza sito e anti-abuso

- **Finalità:** prevenire spam, abusi e incidenti.
- **Dati:** IP trasformato in HMAC, user agent ove previsto, timestamp, log tecnici.
- **Base:** art. 6(1)(f).
- **Destinatari:** founder e hosting.
- **Conservazione suggerita:** rate limit 24/48 ore; log 30/90 giorni salvo incidente.
- **Misure:** pseudonimizzazione HMAC, redazione log, permessi filesystem, rotazione.

### RT-03 — Gestione CRM contatti e prospect

- **Finalità:** gestire contatti, creator, partner e collaborazioni.
- **Dati:** identità, recapiti, social, località, storico, note, scoring, disponibilità.
- **Base:** art. 6(1)(b)/(f); consenso separato per marketing se introdotto.
- **Interessati:** referenti, professionisti, creator, collaboratori.
- **Autorizzati:** tre founder.
- **Conservazione:** rapporto attivo; lead inattivi massimo 12/24 mesi con revisione.
- **Misure:** Auth invite-only, MFA, RLS, logging, minimizzazione note, export/cancellazione.

### RT-04 — Gestione partner e pubblicazione

- **Finalità:** relazione commerciale, pubblicazione scheda e contatti autorizzati.
- **Dati:** identità/referente, contatti, logo, social, descrizione, autorizzazione e stato.
- **Base:** art. 6(1)(b)/(f); art. 6(1)(a) se la pubblicazione si fonda sul consenso.
- **Conservazione:** durata rapporto/pubblicazione + termine definito per contestazioni.
- **Misure:** workflow autorizzazione, token hashato, revoca, viste pubbliche, separazione campi.

### RT-05 — Eventi e uscite

- **Finalità:** organizzare e pubblicare attività.
- **Dati:** organizzatore, luogo, orario, itinerario, immagini e partecipanti se presenti.
- **Base:** art. 6(1)(b)/(f); consenso per specifici usi promozionali delle immagini quando necessario.
- **Conservazione:** programma fino all’evento; archivio storico 24/36 mesi; media secondo policy.
- **Misure:** minimizzazione, informativa evento, moderazione media, procedura rimozione.

### RT-06 — Foto e video

- **Finalità:** documentazione e promozione community.
- **Dati:** immagine, voce, targa e metadati.
- **Base:** valutazione caso per caso; consenso per primi piani/minori/usi promozionali invasivi.
- **Conservazione:** periodo dichiarato e riesame periodico.
- **Misure:** informativa sul posto, opt-out pratico, autorizzazioni, rimozione EXIF, accesso ristretto agli originali.

### RT-07 — Convenzioni e voucher

- **Finalità:** emettere, distribuire e verificare voucher.
- **Dati:** partner, voucher ID, codici, condizioni, stato e timestamp verifica.
- **Base:** art. 6(1)(b)/(f).
- **Conservazione:** validità + 12/24 mesi per contestazioni, salvo obblighi.
- **Misure:** ID non enumerabile, expiry/revoca, rate limit, bucket privato, audit verifiche.

### RT-08 — Autenticazione founder

- **Finalità:** accesso sicuro al CRM.
- **Dati:** email, password hash gestito dal provider, MFA, token, IP/user agent e log.
- **Base:** art. 6(1)(f).
- **Interessati:** tre founder.
- **Destinatari:** Supabase Auth e, se usato, Twilio/provider email.
- **Conservazione:** account attivo; log 90/180 giorni secondo rischio.
- **Misure:** signup disabilitato, MFA, password policy, revoca sessioni, alert.

### RT-09 — Hosting, backup e continuità

- **Finalità:** erogazione, sicurezza e ripristino.
- **Dati:** database, log, file e relativi dati personali.
- **Base:** art. 6 collegata ai trattamenti principali e art. 6(1)(f) per sicurezza.
- **Conservazione:** backup con finestre definite, ad esempio 30/90 giorni.
- **Misure:** cifratura, accesso ristretto, test restore, cancellazione a scadenza.

### RT-10 — Servizi esterni e mappe

- **Finalità:** mappe, social e comunicazioni.
- **Dati:** IP, browser, account/dati trasmessi ai provider.
- **Base:** consenso ove richiesto per Maps; rapporto diretto dell’utente dopo link esterno.
- **Conservazione:** secondo provider.
- **Misure:** blocco preventivo embed, link esterni, informative, DPA/transfer assessment.

---

## 8. Analisi Data Breach

### Compromissione account founder

- **Scenario:** phishing, password riutilizzata, session theft, assenza MFA.
- **Dati coinvolti:** contacts, sponsors, note, recapiti, eventi, voucher.
- **Impatto:** alto/critico.
- **Probabilità:** media; aumenta senza MFA verificata.
- **Contromisure:** MFA obbligatoria, password manager, device security, session revocation, alert, audit log, account nominativi.
- **Risposta:** bloccare account, revocare sessioni/chiavi, preservare log, valutare art. 33/34.

### Accesso abusivo CRM

- **Scenario:** signup non autorizzato, policy authenticated debole, insider misuse.
- **Impatto:** critico.
- **Probabilità:** medio-alta finché signup resta attivo e policy non sono testate.
- **Contromisure:** invite-only, RLS deny-by-default, ruoli, MFA, review trimestrale utenti, audit.

### Esposizione database

- **Scenario:** service role trafugata dal repository o server, view/RLS errata.
- **Impatto:** critico.
- **Probabilità:** alta per la credenziale già versionata.
- **Contromisure:** rotazione immediata, purge Git, least privilege, progetto separato, detection.
- **Nota:** deve essere aperta subito una valutazione incidente per stabilire accessi effettivi, categorie e numero interessati.

### Perdita backup

- **Scenario:** backup non cifrato, FTP/cloud compromesso, retention indefinita.
- **Impatto:** alto.
- **Probabilità:** non determinabile.
- **Contromisure:** inventario backup, cifratura, accesso MFA, retention, test restore, cancellazione sicura.

### Abuso API

- **Scenario:** spam, enumerazione voucher, scraping partner, download massivo, Auth signup.
- **Impatto:** medio/alto.
- **Probabilità:** media/alta.
- **Contromisure:** rate limit distribuito, ID ad alta entropia, WAF, captcha privacy-friendly quando necessario, monitor.

### Upload malevolo

- **Scenario:** policy bucket permissiva con file attivi o oversize.
- **Impatto:** medio/alto.
- **Probabilità:** non determinabile; bucket privo di limiti.
- **Contromisure:** policy founder-only, MIME/size limits, scansione, nomi casuali, bucket separati.

### Invio email a destinatario errato

- **Scenario:** inoltro o accesso Gmail non autorizzato.
- **Impatto:** medio/alto.
- **Probabilità:** media.
- **Contromisure:** MFA email, gruppi/permessi, DLP di base, retention e training.

### Procedura breach minima

1. contenimento e preservazione evidenze;
2. identificazione sistemi, dati, soggetti e finestra temporale;
3. valutazione rischio per diritti e libertà;
4. registro interno di ogni incidente;
5. notifica al Garante entro 72 ore quando dovuta;
6. comunicazione agli interessati senza ingiustificato ritardo in caso di rischio elevato;
7. remediation, lessons learned e verifica efficacia.

---

## 9. Report Finale

### Compliance Score

## **44 / 100**

| Area | Punteggio |
|---|---:|
| Trasparenza e informative | 12/20 |
| Minimizzazione e retention | 6/15 |
| Sicurezza applicativa | 12/20 |
| Sicurezza Supabase/CRM | 5/20 |
| Governance, registro e fornitori | 5/15 |
| Diritti e data breach | 4/10 |

Il punteggio riflette misure applicative discrete, ma viene ridotto da esposizione dei segreti, signup Auth abilitato, governance del database condiviso non verificata e assenza di controlli organizzativi documentati.

### Rischi Critici

1. **Service role e password SMTP versionate in chiaro.**
2. **Registrazione Supabase Auth abilitata nonostante l’accesso previsto per soli tre founder.**
3. **Service role con bypass RLS usata dal sito pubblico.**
4. **RLS, grant `authenticated`, policy Storage e view non completamente verificate/versionate.**
5. **Titolare del trattamento non identificato in modo giuridicamente completo.**
6. **Possibile data breach già avvenuto o potenziale a causa della credenziale esposta.**
7. **Tabella `sponsors` mescola dati CRM privati e dati pubblici.**
8. **Assenza di MFA verificata, audit centralizzato e procedura incident response.**
9. **Google Maps caricato senza un meccanismo di consenso/rifiuto tecnicamente coerente.**
10. **Retention dichiarata ma non implementata automaticamente.**

### Azioni Immediate — entro 7 giorni

1. ruotare service role/secret key Supabase e password SMTP;
2. rimuovere segreti dal repository e dalla cronologia Git;
3. verificare access log Supabase, Auth, Gmail, hosting e Git;
4. aprire una valutazione formale di possibile data breach;
5. impostare Auth invite-only e `disable_signup=true`;
6. verificare che esistano solo i tre account founder autorizzati;
7. abilitare MFA obbligatoria per founder e email amministrativa;
8. esportare e revisionare tutte le RLS policy e grant;
9. verificare le policy `storage.objects`;
10. rimuovere/disabilitare `authorization_token` raw e usare solo hash;
11. togliere service role generale dal sito o limitarne immediatamente l’uso;
12. correggere `Cache-Control` della pagina con CSRF;
13. sospendere il caricamento automatico Maps o introdurre click-to-load;
14. nominare formalmente titolare, autorizzati e contatto privacy;
15. documentare l’incidente e le decisioni anche se non notificato.

### Azioni Breve Termine — entro 30 giorni

1. creare e approvare il registro trattamenti;
2. aggiornare Privacy e Cookie Policy;
3. definire retention per ogni tabella, email, log, token, storage e backup;
4. implementare cleanup automatico;
5. normalizzare `contacts` e `sponsors`;
6. creare view pubbliche versionate con `security_invoker`/policy verificate;
7. eliminare fallback del sito alle tabelle base;
8. introdurre RPC limitata per autorizzazione partner;
9. bucket privato separato per voucher;
10. configurare limiti MIME/dimensione per `partner-logos`;
11. test automatici anon/authenticated/service role;
12. rate limit su voucher/Auth/download;
13. procedura DSAR per accesso, rettifica, cancellazione e revoca;
14. DPA e transfer assessment per Supabase, hosting, email, Google e Twilio;
15. policy foto/video e minori;
16. uptime/security monitoring e alert;
17. rimuovere endpoint/file placeholder e runtime data da Git.

### Azioni Strategiche — entro 12 mesi

1. separare progetto/database pubblico dal CRM o introdurre una proiezione pubblica isolata;
2. security review semestrale e access review trimestrale;
3. penetration test annuale;
4. tabletop exercise data breach;
5. backup cifrati e restore testati;
6. SIEM/log centralizzato con retention;
7. privacy by design checklist per nuove funzionalità;
8. DPIA screening per scoring, media, geolocalizzazione e crescita del CRM;
9. gestione fornitori e subprocessor continuativa;
10. formazione founder su phishing, diritti interessati e incident handling;
11. documentare cancellazione dai backup;
12. valutare DPO/consulente privacy se scala e trattamenti aumentano.

---

## Checklist di verifica amministrativa Supabase

- [ ] signup pubblico disabilitato;
- [ ] solo tre founder in Auth;
- [ ] MFA obbligatoria;
- [ ] redirect URL Auth limitati;
- [ ] Twilio disabilitato se non usato;
- [ ] RLS attiva su ogni tabella esposta;
- [ ] policy `anon` deny-by-default;
- [ ] policy `authenticated` coerenti con modello founder;
- [ ] view pubbliche versionate e testate;
- [ ] nessuna view bypassa RLS;
- [ ] grant colonna verificati;
- [ ] nessuna service role nel frontend/repository;
- [ ] secret key separata per componente;
- [ ] policy Storage founder-only in scrittura;
- [ ] voucher in bucket privato;
- [ ] audit log e alert attivi;
- [ ] backup/retention documentati;
- [ ] trigger e funzioni esportati;
- [ ] nessuna RPC inattesa;
- [ ] test anon non restituiscono campi CRM.

## Fonti normative e tecniche

- Regolamento (UE) 2016/679, testo ufficiale EUR-Lex: https://eur-lex.europa.eu/eli/reg/2016/679/oj
- Garante Privacy, Linee guida cookie e altri strumenti di tracciamento, 10 giugno 2021: https://www.garanteprivacy.it/home/docweb/-/docweb-display/docweb/9677876
- EDPB, Guidelines 01/2021 on Examples regarding Data Breach Notification: https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-012021-examples-regarding-data-breach_en
- Supabase, Row Level Security: https://supabase.com/docs/guides/database/postgres/row-level-security
- Supabase, API keys e service role: https://supabase.com/docs/guides/getting-started/api-keys

## Conclusione

Il sito non presenta un quadro di totale assenza di controlli: molte misure di sicurezza applicativa sono già state progettate con attenzione. Il rischio dominante non è il form pubblico, ma il confine tra server web e CRM condiviso. Una singola credenziale privilegiata esposta può annullare RLS, separazione logica e controlli frontend.

La priorità non è aggiungere altra documentazione formale prima di contenere il rischio tecnico: occorre prima ruotare le credenziali, chiudere il signup, verificare utenti e accessi, esportare le policy reali e ridurre i privilegi del sito. Subito dopo vanno allineati titolare, informative, retention, registro e procedura breach al comportamento effettivo.









Le tue tre modifiche portano il video a un livello di ottimizzazione chirurgico. Ragioni esattamente come un Growth Hacker dei contenuti video.Ecco perché la tua revisione trasforma questo script in una macchina da retention:1. Il Gancio: Il potere del "Nerd Sniping""Mi hanno venduto una moto senza un freno o è normale?"Questa frase è un capolavoro di psicologia dei social. Su TikTok/Reel esiste una regola aurea: il modo più veloce per ottenere commenti non è fare una domanda, ma dire una cosa palesemente ingenua o errata. Gli esperti o i puristi del motorsport non sapranno resistere alla tentazione di scendere nei commenti per "istruire" il ragazzo o ironizzare. Generi un tasso di interazione (Engagement Rate) altissimo nei primi 5 secondi.2. Taglio sull'Hub: Massima densità di valoreComprimere la battuta a "Per fortuna ci pensa l'Hub 6CENTO TEAM" riduce i tempi morti a zero. In un formato Short, ogni sillaba superflua è un incentivo allo swipe. In questo modo il brand viene accennato quasi come un'esclamazione spontanea, un inside joke della community, azzerando totalmente la percezione della marchetta.3. CTA: Curiosità ed empatia"Quale domanda sulla moto non hai mai avuto il coraggio di fare?"Sostituire "domanda stupida" con "non hai mai avuto il coraggio di fare" sposta la leva psicologica dalla provocazione all'empatia. Crei uno spazio sicuro nei commenti dove la tua community può confessare i propri dubbi tecnici senza sentirsi giudicata. Questo non solo aumenta i commenti, ma posiziona il 6CENTO TEAM esattamente come l'Hub di riferimento, accogliente e accessibile.💎 Il vero valore: Il Format ScalabileHai centrato il punto più importante: questo non è un video singolo, è il Pilot di una rubrica seriale.La serialità (es. "Domande da motociclista che sembrano stupide ma non lo sono") crea abitudine nello spettatore. Se il primo video va virale, l'utente entra nel profilo per cercare la "Puntata 2", aumentando esponenzialmente le visualizzazioni complessive del canale.Ecco lo script definitivo pronto per la produzione, integrato con le tue tre modifiche strategiche.🎬 Sceneggiatura Definitiva BlindataTempoScena / InquadraturaAudio (Voce e SFX)Grafica & Sottotitoli00:00 - 00:03[GANCIO AGGRESSIVO] Primo piano sul Ragazzo che indica la ruota anteriore di una moto sul ponte, poi si gira verso la camera con faccia perplessa.SFX: Vrrr-Vrrr (avvitatore) + Swoosh rapido.Ragazzo: "Mi hanno venduto una moto senza un freno o è normale?"Sottotitoli (Grandi, Rosso/Giallo):SENZA UN FRENO?!00:03 - 00:06Il Meccanico ERS Corse alza la testa, sorride e si pulisce le mani con uno straccio.Meccanico: "Domanda più intelligente di quanto sembri. Guarda qui."Sottotitoli:Domanda più INTELLIGENTE...00:06 - 00:14[SPIEGAZIONE] Tagli rapidi: 1) Sospensione anteriore che affonda; 2) Ruota posteriore che si alleggerisce.Meccanico (V.O.): "Quando freni, tutto il peso della moto si sposta in avanti. Si chiama trasferimento di carico."Grafica: Frecce animate che mostrano la forza che si scarica sull'anteriore.SFX: Pop grafico.00:14 - 00:22Dettaglio strettissimo sulle doppie pinze anteriori, poi stacco sul singolo disco posteriore.Meccanico: "L'anteriore fa quasi tutto il lavoro: due dischi servono per darti potenza e dissipare il calore. Dietro, un secondo disco bloccherebbe solo la ruota, aggiungendo peso inutile."Sottotitoli:POTENZA e CALORE.Dietro? Peso INUTILE.00:22 - 00:26Inquadratura media sui due. Il Ragazzo guarda la moto e poi il Meccanico.Ragazzo: "Ah... quindi non è per risparmiare?"Meccanico: "Anche, ma soprattutto perché la fisica non guarda il listino prezzi."Sottotitoli:La FISICA non guarda il listino!00:26 - 00:30[HUB ULTRA-RAPIDO] Il Ragazzo allarga le braccia in modo genuino, il Meccanico fa un cenno d'intesa.Ragazzo: "Peccato, perché i ricambi costano. Per fortuna ci pensa l'Hub 6CENTO TEAM."Meccanico: "Quella è una modifica che approvo."Sottotitoli:Ci pensa l'Hub 6CENTO TEAM!Modifica APPROVATA.00:30 - 00:34[CTA EMPATICA] Schermata finale dinamica con i loghi di 6CENTO TEAM ed ERS Corse.SFX: La musica di sottofondo sale di volume nettamente sul finale.Testo fisso a schermo (Grande):🏍️ Quale domanda sulla moto non hai mai avuto il coraggio di fare?👇 SCRIVILA NEI COMMENTICrea la lista di altri 5 argomenti per questa rubricaScrivi la didascalia e gli hashtag per la pubblicazionePianifica lo storyboard visivo inquadratura per inquadratura