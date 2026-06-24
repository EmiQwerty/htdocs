# Audit completo pre go-live — sito pubblico 6CENTO TEAM

Data audit: 23 giugno 2026  
Ambito: codice PHP custom, pagine pubbliche, endpoint API pubblici, configurazione Apache `.htaccess`, documenti legali, integrazione Supabase, store esterno Fourthwall, comportamento osservabile in produzione su `https://6centoteam.it`.

> Nota legale: questo documento è una revisione tecnica e privacy/compliance operativa. Non sostituisce il parere di un avvocato, DPO o consulente privacy formalmente incaricato.

## Executive summary

Il sito ha una base funzionale buona per una community: rendering server-side, pagine SEO, cookie banner granulare, CSP con nonce, CSRF sui form, escaping diffuso, rate limit locale e separazione concettuale tra sito pubblico e CRM.

Però, allo stato attuale, **non è pronto per un go-live professionale**. I rischi principali sono:

1. **Segreti applicativi nel webroot**: `config.php` contiene credenziali operative, inclusa service role Supabase e password SMTP. Anche se l’accesso HTTP diretto a `config.php` risulta bloccato, il file è nel progetto e nel flusso FTP/sorgente.
2. **File runtime e documentazione tecnica accessibili pubblicamente**: log, cache, rate-limit e documenti interni risultano servibili da URL pubblici o non protetti localmente.
3. **Service role Supabase usata in pagine pubbliche**: `partner-confirm.php` e `partner-convention.php` usano chiavi elevate in entrypoint accessibili dal web.
4. **Policy Supabase/RLS non versionate nel codice**: il sito dipende da permessi e viste nel CRM privato, ma le policy effettive non sono tracciate né verificabili dal repository.
5. **Compliance GDPR incompleta**: privacy e termini sono migliorati, ma mancano ancora identità/accordo essenziale dei contitolari, registro operativo dei trattamenti, retention reale, gestione DSAR, fornitori/trasferimenti e coerenza su Google Maps/eventi.
6. **Produzione fragile**: hosting gratuito con challenge anti-bot, cache privata su tutte le pagine, asset locali a 0 byte, nessuna pipeline di deploy/test/rollback.

Decisione consigliata: **go-live solo dopo remediation dei CRITICAL e HIGH bloccanti**.

## Metodologia e limiti

Controlli eseguiti:

- revisione statica di `index.php`, `lib/security.php`, `.htaccess`, API, pagine legali, flussi partner/voucher;
- inventario file e dimensioni locali;
- verifica di routing, header e URL pubblici già osservati in produzione;
- verifica anonima Supabase tramite il comportamento pubblico del sito e degli endpoint;
- confronto con riferimenti ufficiali Supabase, OWASP, WCAG, Google Search e GDPR/Garante.

Limiti:

- non era disponibile un runtime PHP locale per `php -l`;
- non è stato possibile eseguire Lighthouse/axe in browser reale;
- non ho accesso amministrativo al progetto Supabase, quindi RLS/policies/Auth/Storage sono valutati da codice, documenti e prove anonime;
- non ho accesso al CRM interno privato, backup, log server completi, pannello hosting/DNS o contratti con fornitori.

## 1. Architettura

### Stack tecnologico

- PHP custom server-side, senza framework.
- Supabase REST/PostgREST come backend dati.
- CRM proprietario a monte del database.
- HTML/CSS/JavaScript vanilla.
- Apache `.htaccess` per routing.
- Store esterno Fourthwall per catalogo/merchandising.
- Hosting osservato: InfinityFree/Aruba DNS.

### Organizzazione del codice

- `index.php`: monolite principale, circa 211 KB. Contiene bootstrap, fetch dati, normalizzazione, SEO, rendering, sezioni HTML, CSS inline critico e JavaScript inline.
- `styles.css`: circa 122 KB, foglio globale.
- `lib/security.php`: helper sicurezza, sessioni, header, email, Supabase REST, rate limit, download sicuro.
- `api/contact.php`, `api/pages.php`, `api/health.php`: endpoint attivi.
- `api/events.php`, `api/images.php`, `api/sponsors.php`, `api/uscite.php`: endpoint disabilitati/404 controllati.
- `partner-confirm.php`, `partner-convention.php`, `voucher-verify.php`, `download-voucher.php`: flussi pubblici extra.
- `privacy.html`, `termini.html`, `cookie.html`, `disclaimer-eventi.html`: documenti statici.

### Routing

Routing principale in `.htaccess`:

- `/` → `index.php`;
- `/uscite`, `/eventi`, `/sponsor`, `/partner`, `/community`, `/contatti`;
- dettagli: `/uscite/{slug}`, `/eventi/{slug}`, `/sponsor/{slug}`, `/report/{slug}`;
- `/sitemap.xml` → sitemap dinamica;
- `/voucher/verify/{id}` → verifica voucher;
- `/catalogo` e `/catalogo.php` → redirect Fourthwall.

### Componenti

Il sito ha componenti riutilizzati solo a livello di funzioni/rendering PHP, non come moduli isolati:

- hero/home;
- card uscite/eventi;
- partner/sponsor grid;
- modali/mappe;
- cookie banner;
- form contatti;
- pagine dettagli;
- SEO/schema rendering.

### Servizi

- Supabase REST con chiave anon/public e, in alcuni flussi, service role.
- SMTP Gmail per modulo contatti.
- Google Maps caricato con consenso ai contenuti esterni.
- Instagram/TikTok/WhatsApp come link esterni.
- Fourthwall come store esterno.

### Dipendenze

Non risultano dependency manager o lockfile:

- nessun Composer operativo;
- nessun `package.json`;
- nessuna build pipeline;
- nessun test suite;
- nessun file migrazione affidabile e completo.

### Build e deployment

Deployment apparentemente manuale/FTP verso hosting. Criticità:

- asset locali `assets/logo.jpeg`, `assets/hero-moto-community.png`, `logo.jpeg`, `favicon.ico`, `script.js`, `errors/404.html` risultano a 0 byte;
- produzione ha alcuni asset non vuoti: quindi locale e produzione divergono;
- nessuna procedura documentata di deploy/rollback;
- nessuna separazione staging/production;
- segreti nel webroot;
- documentazione interna pubblicabile per errore.

## 2. Database

### Tabelle e viste usate dal sito

Da codice risultano usate o richiamate:

- `site_pages`
- `public_site_pages`
- `public_home_socials`
- `events`
- `public_events`
- `rides`
- `public_rides`
- `ride_reports`
- `public_ride_reports`
- `itinerary_stops`
- `public_itinerary_stops`
- `sponsors`
- `public_sponsors`
- `public_voucher_verifications`
- `catalog_collections`
- `catalog_products`

### Relazioni

Relazioni desumibili:

- `itinerary_stops.itinerary_id` → `rides.id`;
- `ride_reports.ride_id` → `rides.id`;
- `catalog_products.collection_id` → `catalog_collections.id` con `on delete cascade`, come da SQL fornito;
- sponsor/voucher sembrano concentrati nella tabella `sponsors`, con campi pubblici, autorizzativi, sconti e PDF.

### Integrità dati e normalizzazione

Punti positivi:

- catalogo progettato con FK tra collezioni e prodotti;
- uso di UUID;
- indici su active/sort per catalogo;
- normalizzazione lato PHP con allowlist dei campi.

Problemi:

- `sponsors` sembra contenere dati pubblici, dati CRM, contatti, autorizzazioni, voucher, PDF e stati: modello troppo concentrato;
- gli slug pubblici sono derivati dai nomi, non risultano campi slug stabili per eventi/uscite/sponsor;
- non risultano vincoli/versioni schema su stati, URL, date, lunghezze, `updated_at`;
- assenza di migrazioni versionate affidabili;
- cache locale può mantenere per alcuni minuti contenuti revocati o modificati;
- fallback dalle viste pubbliche alle tabelle operative riduce il confine tra pubblico e CRM.

### Campi sensibili

Campi potenzialmente sensibili/personali:

- contatti form: nome, email, motivo, messaggio;
- referenti partner: email, telefono, ruolo, eventuali contatti professionali;
- sponsor: telefono, contact phone, autorizzazioni, token hash, voucher;
- log e rate-limit: timestamp, endpoint, hash IP/sessione;
- email di autorizzazione partner e prove documentali;
- eventuali foto/video eventi, se persone riconoscibili.

### Possibili problemi futuri

- crescita dati → N+1 query per tappe e sitemap più lenta;
- più admin CRM → rischio ACL insufficiente;
- più partner/voucher → necessità di modello separato `partners`, `partner_contacts`, `partner_authorizations`, `vouchers`, `voucher_redemptions`;
- più canali social/store → vendor inventory e privacy più complessi;
- autorizzazioni foto/minori/eventi → serve processo documentato, non solo disclaimer.

## 3. Supabase

### Auth

Evidenza pubblica osservata:

- signup email risulta abilitato;
- anonymous users risultano abilitati.

Impatto:

- se il CRM o tabelle usano ruolo `authenticated`, account non autorizzati potrebbero ottenere più permessi dell’utente `anon`;
- va verificato subito dal dashboard Supabase.

### RLS e policies

Supabase raccomanda RLS su tutte le tabelle in schema esposto `public`; le tabelle create via SQL richiedono attenzione esplicita. Inoltre le secret/service role bypassano RLS. Riferimenti: Supabase API keys e RLS docs.

Stato audit:

- non risultano migrazioni RLS affidabili nel repository;
- alcuni file SQL sono vuoti o documentali;
- il sito legge alcune viste pubbliche ma conserva fallback su tabelle operative;
- catalogo raw `catalog_collections`/`catalog_products` risulta leggibile anonimamente con `select=*`;
- `public_voucher_verifications` risulta interrogabile anonimamente.

### Storage

Non ho evidenza versionata delle policy Storage.

Osservazioni:

- download voucher passa da `download-voucher.php`, che applica controlli su host Supabase, path, MIME/PDF magic e dimensione;
- bucket/oggetti effettivi, policy e permessi anon non sono verificabili dal codice;
- se i PDF sono pubblici o linkabili direttamente, i controlli PHP vengono aggirati.

### Edge Functions

Non risultano Edge Functions usate dal sito pubblico.

### Secret management

Stato attuale non accettabile:

- `config.php` contiene segreti in chiaro;
- chiave service role legacy presente;
- password app Gmail presente;
- chiave di rate limit statica e debole;
- file nel webroot e nel flusso FTP.

## 4. Security — findings

### CRITICAL

| ID | Descrizione | Impatto | Rischio | Soluzione consigliata | Priorità |
|---|---|---|---|---|---|
| C-01 | Segreti applicativi in `config.php`: Supabase service role, SMTP app password e configurazioni sensibili sono nel webroot/repo locale. | Compromissione DB, email, spoofing, accesso elevato ai dati. | Molto alto: la service role bypassa RLS; la password SMTP consente invio email. | Ruotare subito service role/secret e password Gmail; rimuovere segreti dal repo; usare variabili ambiente o file fuori webroot; creare chiavi separate per componenti; aggiungere secret scanning. | P0 |
| C-02 | File runtime e documenti interni accessibili via HTTP: `/data/logs/app.log`, cache JSON, rate-limit JSON, `/docs/*`, `README.md`, report audit/SQL. | Esposizione informazioni operative, hash pseudonimi, struttura DB, endpoint, errori, possibili dati personali o metadati. | Molto alto: facilita attacchi e può diventare data breach. | Spostare `data/`, `docs/`, report, SQL e log fuori webroot; aggiungere deny server-level per directory/file sensibili; svuotare/ruotare log esposti; verificare con curl. | P0 |
| C-03 | Uso della service role in pagine pubbliche `partner-confirm.php` e `partner-convention.php`. | Una vulnerabilità in questi endpoint può diventare accesso completo al database. | Molto alto: broken access control e privilege escalation. | Eliminare service role dagli entrypoint pubblici; usare RPC SECURITY DEFINER minimali o endpoint backend isolato con controlli stretti; usare solo chiavi least-privilege. | P0 |
| C-04 | Verifica voucher interrogabile anonimamente e senza rate-limit applicativo evidente. | Enumerazione di voucher/codici/sconti, scraping, abuso promozioni. | Alto/molto alto se i codici hanno valore economico. | Non esporre vista bulk; usare RPC `verify_voucher(voucher_id)` che restituisce solo un record; aggiungere rate limit server-side; ID ad alta entropia non sequenziali; non mostrare codici se non necessario. | P0 |
| C-05 | Policy Supabase/RLS/Auth non versionate e non auditabili dal repository. | Il go-live dipende da configurazioni manuali invisibili; regressioni o permessi eccessivi non rilevati. | Molto alto perché il DB è condiviso con CRM privato. | Esportare schema/policies; versionare migrazioni; abilitare RLS su tutte le tabelle public; verificare grants `anon`/`authenticated`; bloccare signup/anonymous se non necessari. | P0 |

### HIGH

| ID | Descrizione | Impatto | Rischio | Soluzione consigliata | Priorità |
|---|---|---|---|---|---|
| H-01 | Supabase Auth: signup e anonymous users risultano abilitati. | Possibile accesso non previsto al ruolo `authenticated` o creazione account non autorizzata. | Alto finché RLS authenticated non è verificata. | Disabilitare signup/anonymous se non usati; audit utenti; MFA per admin CRM; policy separate per `anon` e `authenticated`. | P0 |
| H-02 | Fallback da viste pubbliche a tabelle operative (`site_pages`, `sponsors`, `ride_reports`, `itinerary_stops`). | Confine pubblico/CRM meno netto; una grant errata espone dati non destinati al pubblico. | Alto. | Usare solo viste/RPC pubbliche stabili; rimuovere fallback diretti; testare anon grants in CI. | P1 |
| H-03 | Catalogo raw `catalog_collections` e `catalog_products` leggibile anonimamente con tutti i campi. | Esposizione di bozze, stati, timestamp, provider e URL non finali se policy permissive. | Alto/medio secondo contenuti CRM. | Creare `public_catalog_*` views con soli campi pubblici e `is_active=true`; revocare grant anon sulle tabelle raw. | P1 |
| H-04 | XSS/HTML injection potenziale in inline event handler `onclick` con `json_encode()` dentro attributo HTML e `style=` dinamici per background image. | Dati CRM malevoli possono rompere markup o tentare injection; CSP blocca parte dell’esecuzione ma rompe anche funzionalità. | Alto. | Rimuovere inline handlers/style dinamici; usare `data-*` escapati e script nonce; per immagini usare `<img>` o CSS custom property sicura; usare `JSON_HEX_*` e contesto corretto. | P1 |
| H-05 | CSP incompatibile con il codice attuale: `style-src` con nonce blocca style attributes, `script-src` con nonce blocca `onclick`. | Hero/background e condivisione possono non funzionare; sicurezza e UX incoerenti. | Alto. | Eliminare inline style/event handler oppure allineare CSP in modo controllato; evitare `unsafe-inline`. | P1 |
| H-06 | Partner authorization: checkbox/flusso non prova in modo completo identità, ruolo, documento accettato, contenuti esatti e versioni. | Contestazioni partner, pubblicazioni non autorizzate, rischio privacy/IP. | Alto. | Salvare evidenza completa: versione termini/privacy, IP hash, user-agent, timestamp, contenuti autorizzati, ruolo, email originale/Message-ID o firma. | P1 |
| H-07 | Token partner in URL query. | Token può finire in log server, cronologia, screenshot, strumenti analytics/proxy. | Alto/medio. | Token breve, monouso, revoca; pagina iniziale che scambia token e ripulisce URL; evitare logging query; usare POST quando possibile. | P1 |
| H-08 | `partner-convention.php` legge sponsor con service role e include `phone/contact_phone`. | Possibile esposizione o abuso di dati contatto se endpoint manipolato. | Alto. | Limitare colonne pubbliche via view/RPC; rimuovere service role; rate limit; log sicuro. | P1 |
| H-09 | Produzione su hosting gratuito con challenge anti-bot prima della pagina. | SEO, accessibilità, bot crawler, performance e affidabilità possono degradare. | Alto per go-live pubblico. | Spostare a hosting professionale con PHP supportato, HTTPS stabile, log privati, env vars, backup, WAF leggero. | P1 |
| H-10 | Snapshot locale non riproducibile: asset e error pages a 0 byte, produzione divergente. | Deploy accidentale può rompere logo, hero, favicon, errori e UX. | Alto. | Ricostruire artefatto sorgente completo; recuperare asset; aggiungere manifest deploy e controllo dimensioni minime. | P1 |
| H-11 | README e audit precedenti sono obsoleti e in parte pericolosi. | Operatori futuri possono seguire istruzioni errate o pubblicare credenziali/default. | Alto. | Archiviare o riscrivere README; rimuovere documenti interni dal webroot; mantenere runbook privato. | P1 |
| H-12 | Assenza di CI/test/lint/deploy rollback. | Regressioni non intercettate; rischio alto su sito monolitico. | Alto. | Aggiungere almeno: `php -l`, smoke test rotte, secret scan, controllo `.htaccess`, HTML check, link check, deploy checklist. | P1 |
| H-13 | `download-voucher.php` e `voucher-verify.php` non mostrano rate limit dedicato robusto. | Scraping/DoS/download ripetuti; abuso voucher. | Alto/medio. | Rate limit per IP/sessione/voucher; cache controllata; log privato; soglie e blocchi progressivi. | P1 |
| H-14 | Privacy policy incompleta per contitolarità: non identifica i tre amministratori né l’essenza dell’accordo Art. 26. | Informativa Art. 13/26 potenzialmente insufficiente. | Alto. | Inserire identità dei contitolari o assetto formalizzato compatibile; descrivere ruoli, responsabilità e punto di contatto; conservare accordo interno. | P1 |
| H-15 | Disallineamento documenti: disclaimer eventi dice che Google Maps può essere caricato automaticamente e cita “Ho capito”; il sito invece blocca con consenso granulare. | Informativa errata o fuorviante. | Alto. | Aggiornare disclaimer: Maps caricato solo dopo consenso “Contenuti esterni” o click su link esterno. | P1 |
| H-16 | Non esiste registro operativo di retention/cancellazione. | Impossibile dimostrare cancellazione di email, log, cache, autorizzazioni, dati partner. | Alto. | Definire retention reali e procedure: email, CRM, Supabase, log, cache, backup, voucher, media eventi. | P1 |
| H-17 | API `pages.php` ha header cache conflittuali e fallback a tabella operativa. | Comportamenti cache imprevedibili; rischio esposizione per grant errate. | Alto/medio. | Uniformare header; rimuovere fallback; endpoint solo per contenuti pubblici via view. | P1 |
| H-18 | Tutte le pagine PHP avviano sessione/no-store, inclusa sitemap. | Peggiora cache/performance/SEO; Set-Cookie inutile a crawler. | Alto/medio. | Avviare sessione solo quando serve; sitemap senza sessione e cache pubblica breve; separare GET anonime da form. | P1 |

### MEDIUM

| ID | Descrizione | Impatto | Rischio | Soluzione consigliata | Priorità |
|---|---|---|---|---|---|
| M-01 | `data/.htaccess` locale è vuoto. | Protezione directory assente se caricata così. | Medio/alto. | Popolare deny completo o spostare directory fuori webroot. | P1 |
| M-02 | `.htaccess` protegge solo `config.php`, `.env`, composer; non protegge SQL, Markdown, logs, cache, backup, `.git`. | Pubblicazione accidentale di file interni. | Medio/alto. | Aggiungere blocchi per directory e pattern sensibili; verificare su hosting. | P1 |
| M-03 | Health check restituisce solo `{"status":"ok"}`. | Non rileva DB, email, storage, permessi. | Medio. | Health interno protetto con controlli dependency; health pubblico minimale separato. | P2 |
| M-04 | N+1 query per tappe itinerari e caricamento globale di dataset. | Latenza e carico Supabase aumentano con i contenuti. | Medio. | Fetch batch per tappe; caricamento lazy per sezione; cache non pubblica. | P2 |
| M-05 | Hero immagine live circa 2.5 MB e logo live circa 137 KB. | LCP e mobile performance deboli. | Medio. | WebP/AVIF, dimensioni responsive, preload solo asset ottimizzato, compressione. | P2 |
| M-06 | `styles.css` 122 KB globale e duplicazioni/legacy. | CSS non critico su tutte le pagine, manutenzione difficile. | Medio. | Splitting leggero o pulizia mirata post-go-live, senza refactor massivo. | P3 |
| M-07 | Modali/sheet senza focus trap completo. | Navigazione tastiera e screen reader problematiche. | Medio. | Focus trap, Escape, restore focus, `inert`/aria-hidden background. | P2 |
| M-08 | Card uscite cliccabili con `role=button` e contenuti interattivi annidati. | Esperienza tastiera/screen reader confusa. | Medio. | Usare link/card semantiche o azioni separate senza nesting interattivo. | P2 |
| M-09 | Banner privacy non è gestito come dialog e può non avere focus management completo. | WCAG e usabilità tastiera. | Medio. | Dialog/modal semantics o pannello non modale chiaramente navigabile; focus iniziale e ritorno. | P2 |
| M-10 | Errori form non collegati ai campi con `aria-invalid`/`aria-describedby`. | Accessibilità e comprensione errori ridotte. | Medio. | Errori inline per campo e live region associata. | P2 |
| M-11 | Documenti statici hanno CSS inline e header sicurezza diversi dal PHP. | CSP/headers non uniformi; manutenzione duplicata. | Medio. | Servirli tramite template PHP o aggiungere header server-level; CSS comune. | P2 |
| M-12 | Privacy table non ha wrapper responsive. | Overflow mobile. | Medio. | `overflow-x:auto` e layout card mobile. | P2 |
| M-13 | Sitemap dinamica dipende da query DB e sessione. | Se Supabase è lento, la sitemap degrada; crawler riceve cookie/no-store. | Medio. | Sitemap cache pubblica generata periodicamente o endpoint leggero. | P2 |
| M-14 | Structured data non validato con strumenti Google. | Rich result non garantiti o warning. | Medio. | Test Rich Results/Search Console; validare Event, Organization, Breadcrumb, ItemList. | P2 |
| M-15 | Store Fourthwall: ruoli privacy/seller/resi non verificati contrattualmente. | Ambiguità verso utenti su acquisti e titolare/responsabile. | Medio. | Verificare contratto Fourthwall, merchant of record, privacy role, refund policy e link nello store. | P2 |
| M-16 | HSTS `includeSubDomains` attivo. | Può bloccare sottodomini non HTTPS corretti. | Medio. | Tenerlo solo dopo verifica di tutti i sottodomini; evitare preload finché DNS/store non stabile. | P2 |
| M-17 | Rate-limit su filesystem senza cleanup/retention visibile. | Crescita file e dati pseudonimi conservati oltre il necessario. | Medio. | Pulizia periodica; TTL coerente privacy; directory privata. | P2 |
| M-18 | Form contatti invia `privacy_version` dal client ma non risulta prova persistente robusta lato server. | Difficile dimostrare informativa presentata al momento dell’invio. | Medio/alto GDPR. | Inserire versione privacy nei log privati/email/CRM; calcolare server-side versione corrente. | P2 |
| M-19 | Slug generati dai nomi. | Collisioni, URL che cambiano, SEO instabile. | Medio. | Campi slug stabili in CRM con uniqueness. | P3 |
| M-20 | API disabilitate restituiscono 404 ma restano file pubblici. | Superficie inutile. | Medio/basso. | Rimuovere file o bloccare endpoint non usati. | P3 |

### LOW

| ID | Descrizione | Impatto | Rischio | Soluzione consigliata | Priorità |
|---|---|---|---|---|---|
| L-01 | `meta keywords`/pratiche SEO legacy. | Nessun beneficio SEO moderno. | Basso. | Rimuovere o ignorare. | P4 |
| L-02 | `script.js` e `favicon.ico` locali a 0 byte. | Rumore/deploy fragile. | Basso/medio. | Eliminare se inutili o ripristinare. | P3 |
| L-03 | Error pages locali a 0 byte. | UX errori povera se deploy locale sovrascrive produzione. | Basso/medio. | Creare pagine errore reali coerenti. | P3 |
| L-04 | Testi con piccoli refusi: es. “viabilita”, “attivita”. | Professionalità percepita. | Basso. | Correggere accenti e copy. | P4 |
| L-05 | Link esterni `target="_blank"` non sempre annunciati visivamente come esterni. | UX/accessibilità minore. | Basso. | Aggiungere testo/aria “apre in nuova scheda” dove utile. | P4 |
| L-06 | Catalogo interno rimasto nel monolite anche se redirecta a Fourthwall. | Debito tecnico e confusione. | Basso/medio. | Rimuovere fetch/render catalogo interno quando store esterno è definitivo. | P3 |

## 5. OWASP Top 10 mapping

- A01 Broken Access Control: service role su endpoint pubblici, RLS non verificata, voucher/public views.
- A02 Cryptographic Failures: segreti nel repo/webroot; protezione TLS presente ma secret management debole.
- A03 Injection: basso rischio SQL diretto perché si usa PostgREST; rischio HTML/XSS in contesti inline.
- A04 Insecure Design: confine CRM/pubblico non formalizzato, fallback tabelle operative, prove autorizzative insufficienti.
- A05 Security Misconfiguration: file interni servibili, `.htaccess` incompleto, Auth signup/anonymous da verificare.
- A06 Vulnerable/Outdated Components: dipendenze minime, ma hosting/runtime non governati e senza lock.
- A07 Identification/Auth Failures: CRM non auditabile; flussi partner tokenizzati ma token in URL.
- A08 Software/Data Integrity Failures: deploy manuale, asset divergenti, documentazione obsoleta.
- A09 Security Logging/Monitoring Failures: log pubblici/locali, nessun alert/retention/incident runbook.
- A10 SSRF: rischio contenuto; download voucher valida host/path e non segue redirect, buon controllo.

## 6. GDPR e privacy

### Dati raccolti

- Nome/email/messaggio dal modulo contatti.
- Dati tecnici: cookie sessione, preferenze privacy in `localStorage`, log, rate limit.
- Dati partner/sponsor: contatti professionali, descrizioni, loghi, immagini, link, voucher.
- Dati evento/community: foto/video potenzialmente identificativi.
- Dati store: trattati da Fourthwall dopo uscita dal sito.

### Base giuridica

La privacy policy usa basi plausibili:

- art. 6.1.b per richieste/precontrattuale/partner;
- art. 6.1.f per sicurezza e rapporti professionali;
- art. 6.1.a quando serve consenso su contenuti identificativi;
- art. 122 Codice Privacy per preferenze tecniche.

Gap:

- legittimo interesse non bilanciato/documentato;
- consenso media/foto non processato operativamente;
- contitolarità Art. 26 non completata con identità/accordo essenziale.

### Conservazione dati

Indicata in modo “di massima”, ma mancano:

- retention tecnica implementata;
- cancellazione log/cache/rate-limit;
- policy email Gmail;
- backup retention;
- conservazione prove partner;
- procedura revoca/rimozione media.

### Cookie, tracking, analytics

Punti positivi:

- Google Maps appare bloccato da consenso ai contenuti esterni;
- nessuna analytics invasiva rilevata nel codice;
- cookie banner granulare e durata 6 mesi.

Gap:

- disclaimer eventi non coerente con comportamento reale;
- static legal pages non sempre versionate/coerenti;
- serve verifica runtime che Maps non venga caricato prima del consenso.

### Form contatti

Punti positivi:

- CSRF, honeypot, rate limit, validazione email, escaping email HTML.

Gap:

- privacy version inviata dal client ma non prova server-side completa;
- nessuna persistenza controllata/registro richieste;
- email come archivio principale non è sufficiente senza retention e access control.

### Sponsor, eventi, social

Gap principali:

- sponsor: prova autorizzazione non abbastanza forte;
- eventi: foto/video/minori richiedono policy operativa;
- social: link esterni ok, ma va esplicitata autonomia dei titolari;
- WhatsApp/TikTok/Instagram vanno in vendor inventory.

## 7. SEO

Punti positivi:

- URL puliti;
- sitemap dinamica;
- robots presente;
- meta title/description/canonical;
- Open Graph/Twitter card;
- JSON-LD per Organization/Event/Breadcrumb/ItemList/FAQ;
- pagine dettaglio SEO-friendly.

Problemi:

- challenge anti-bot hosting può ostacolare crawler e performance;
- sitemap avvia sessione, `no-store`, e dipende dal DB;
- local `sitemap.xml` statico è diverso dalla sitemap live generata via rewrite;
- error pages locali vuote;
- canonical hardcoded a `https://6centoteam.it`;
- structured data non validato;
- privacy indicizzata mentre termini/disclaimer hanno logiche diverse: decidere strategia.

## 8. Accessibility

Punti positivi:

- `lang="it"`;
- skip link;
- molte label/aria-label;
- focus-visible globale;
- semantic sections/headings;
- alt text diffuso;
- riduzione animazioni parzialmente presente.

Problemi:

- modali/sheet senza focus trap pieno;
- card cliccabili con ruoli interattivi complessi;
- banner privacy migliorabile come dialog/pannello accessibile;
- errori form non collegati ai campi;
- table privacy non responsive;
- contrasto e focus da misurare con axe/manuale.

Obiettivo minimo pre go-live: test tastiera completo, VoiceOver mobile/desktop su home, form contatti, cookie banner, mappa, sponsor e voucher.

## 9. Performance

Problemi principali:

- hero image live pesante;
- logo live pesante rispetto alla dimensione visuale;
- CSS globale grande;
- HTML home grande;
- session/no-store su pagine cacheabili;
- query Supabase multiple e sequenziali;
- N+1 tappe itinerari;
- caching locale in directory pubblica;
- hosting con challenge anti-bot;
- mancata pipeline immagini WebP/AVIF.

Priorità performance:

1. spostare cache privata fuori webroot;
2. sessione solo dove serve;
3. ottimizzare hero/logo;
4. batch query tappe;
5. misurare Lighthouse mobile reale.

## 10. Compliance legale

### Privacy Policy

Buona base, ma da completare:

- identificazione contitolari o struttura legalmente sostenibile;
- essenza accordo Art. 26;
- fornitori e ruoli;
- trasferimenti reali;
- retention operativa;
- DSAR workflow;
- eventi/media/minori;
- store Fourthwall con ruoli verificati.

### Cookie Policy

Impostazione buona se Maps è davvero bloccato prima del consenso. Va verificata live e mantenuta coerente con disclaimer.

### Termini

Buona base per community e partner. Da chiarire:

- identità/ruolo degli operatori;
- store Fourthwall: merchant, resi, assistenza;
- eventi: responsabilità senza clausole eccessive o fuorvianti;
- partner: proof process da allineare al flusso tecnico.

### Footer/contatti

Contatto email presente. Per contitolarità e diritti privacy serve punto di contatto comune già indicato; mancano identità/assetto formale.

### Disclaimer eventi

Da aggiornare subito su Google Maps e consenso, più copy con accenti/refusi.

## 11. Produzione

### Rischi attuali

- segreti operativi nel codice;
- file interni pubblici;
- servizio hosting non adeguato a produzione professionale;
- RLS/Auth non dimostrabili;
- pipeline assente;
- asset non riproducibili;
- log/caches pubblici;
- documentazione obsoleta accessibile;
- mancanza monitoraggio e backup testati.

### Debito tecnico

- monolite molto grande;
- fetch e rendering accoppiati;
- catalogo interno morto;
- CSS globale grande;
- duplicazione legal pages;
- route e fallback storici;
- assenza test.

### Problemi da risolvere prima del go-live

Bloccanti:

1. rotazione segreti;
2. rimozione service role da endpoint pubblici;
3. protezione/spostamento `data/`, `docs/`, SQL, report, README, `.git`;
4. audit Supabase RLS/Auth/Storage;
5. chiusura voucher enumeration;
6. fix privacy/Art. 26/disclaimer Maps;
7. snapshot deploy riproducibile.

## Checklist Go-Live

### P0 — Security bloccante

- [ ] Ruotare Supabase service role/secret.
- [ ] Ruotare password app Gmail.
- [ ] Rimuovere ogni segreto dal repository e dal webroot.
- [ ] Configurare segreti fuori webroot o environment.
- [ ] Eliminare service role da `partner-confirm.php` e `partner-convention.php`.
- [ ] Implementare RPC/endpoint least-privilege per conferma partner e voucher.
- [ ] Spostare `data/` fuori webroot.
- [ ] Bloccare HTTP a `/docs`, `*.sql`, `*.md`, `.git`, cache, log, backup.
- [ ] Verificare che `/data/logs/app.log`, `/data/cache/*`, `/data/rate-limit/*`, `/README.md`, `/docs/*`, `/*.sql` non siano più accessibili.
- [ ] Svuotare/ruotare log e file esposti.
- [ ] Disabilitare Supabase signup/anonymous se non necessari.
- [ ] Audit completo grants/RLS per `anon` e `authenticated`.

### P1 — Supabase/Data

- [ ] Versionare schema corrente.
- [ ] Versionare tutte le RLS policies.
- [ ] Creare viste pubbliche dedicate per catalogo.
- [ ] Revocare accesso anon alle tabelle raw non pubbliche.
- [ ] Rimuovere fallback a tabelle operative nel sito.
- [ ] Verificare policy Storage bucket immagini/voucher.
- [ ] Creare test anon-read per ogni tabella/vista pubblica.
- [ ] Separare dati partner pubblici da contatti/autorizzazioni/voucher.

### P1 — GDPR/Legal

- [ ] Formalizzare contitolarità dei tre amministratori.
- [ ] Integrare privacy con identità/essenza accordo Art. 26 o struttura alternativa validata.
- [ ] Aggiornare disclaimer eventi su Google Maps.
- [ ] Definire retention reale per email, log, cache, CRM, backup, voucher, media.
- [ ] Creare procedura DSAR e rimozione dati.
- [ ] Aggiornare vendor inventory: Supabase, hosting, Gmail/Google, Fourthwall, Instagram, TikTok, WhatsApp.
- [ ] Verificare contratto/ruolo Fourthwall.
- [ ] Allineare form contatti e prova privacy version.
- [ ] Definire processo foto/video eventi e minori.

### P1 — Deployment

- [ ] Recuperare asset non vuoti nel repository sorgente.
- [ ] Creare manifest file di produzione.
- [ ] Creare procedura deploy e rollback.
- [ ] Introdurre staging.
- [ ] Aggiungere secret scan pre-deploy.
- [ ] Aggiungere smoke test route principali.
- [ ] Aggiungere `php -l` su tutti i PHP in CI.
- [ ] Aggiornare README privato e rimuovere documentazione pubblica.

### P2 — Security hardening

- [ ] Rimuovere inline `onclick`.
- [ ] Rimuovere `style=` dinamici o gestirli in modo CSP-safe.
- [ ] Validare CSP in browser.
- [ ] Rate limit voucher verify/download.
- [ ] Token partner monouso con URL scrub.
- [ ] Log privati con mascheramento e retention.
- [ ] Verificare `.git` non pubblica.
- [ ] Valutare hosting professionale.

### P2 — SEO/Performance

- [ ] Ottimizzare hero/logo in WebP/AVIF.
- [ ] Aggiungere dimensioni responsive/srcset.
- [ ] Evitare sessione sulle pagine solo lettura.
- [ ] Rendere sitemap cacheabile e senza cookie.
- [ ] Validare sitemap in Search Console.
- [ ] Validare structured data con Rich Results Test.
- [ ] Lighthouse mobile: Performance, SEO, Accessibility, Best Practices.
- [ ] Ridurre N+1 Supabase.

### P2 — Accessibility

- [ ] Test tastiera completo.
- [ ] Focus trap modali/sheet.
- [ ] Errori form collegati ai campi.
- [ ] Privacy banner accessibile.
- [ ] Test VoiceOver/Safari iOS.
- [ ] Test contrasto WCAG AA.
- [ ] Table legal responsive.

### P3/P4 — Qualità

- [ ] Rimuovere catalogo interno morto se Fourthwall è definitivo.
- [ ] Pulire CSS legacy gradualmente.
- [ ] Correggere refusi.
- [ ] Ripristinare favicon/error pages.
- [ ] Uniformare stile legal pages.
- [ ] Aggiornare documentazione tecnica privata.

## Fonti normative e tecniche consultate

- Supabase, API keys e service/secret key: https://supabase.com/docs/guides/getting-started/api-keys
- Supabase, Row Level Security: https://supabase.com/docs/guides/database/postgres/row-level-security
- OWASP Top 10: https://owasp.org/www-project-top-ten/
- OWASP Secrets Management Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Secrets_Management_Cheat_Sheet.html
- WCAG 2.2 Quick Reference: https://www.w3.org/WAI/WCAG22/quickref/
- Google Search Central, sitemap: https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap
- Google Search Central, structured data: https://developers.google.com/search/docs/appearance/structured-data/intro-structured-data
- web.dev, Core Web Vitals: https://web.dev/articles/vitals
- GDPR, Regolamento UE 2016/679: https://eur-lex.europa.eu/legal-content/IT/TXT/?uri=CELEX:32016R0679
- Garante Privacy, esercizio dei diritti: https://www.garanteprivacy.it/home/diritti/come-agire-per-tutelare-i-tuoi-dati-personali

