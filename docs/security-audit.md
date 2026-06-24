# Security audit 6CENTO TEAM

Data audit: 11 giugno 2026

## Ambito

Audit del codice disponibile nella document root: homepage PHP, API pubbliche, form contatti, pagine legali, flusso Partner, integrazione Supabase, cache, upload e configurazione Apache.

L'albero `Site/` contiene esclusivamente placeholder da 0 byte in questo workspace, inclusi endpoint staff, bootstrap, database SQLite e log. Non è quindi tecnicamente auditabile come applicazione. È stato bloccato integralmente via web.

## Vulnerabilità e correzioni

| Problema | Gravità | Stato | Correzione |
|---|---|---|---|
| `?debug` abilitava errori pubblici e dettagli interni | Critico | Risolto | Debug pubblico e commenti diagnostici rimossi |
| Regole server e directory private senza protezione | Critico | Risolto | `.htaccess` completo; `data`, `lib`, `docs`, `Site` e file sensibili negati |
| SQLite, log e SQL sotto document root | Critico | Mitigato | Accesso web negato; da spostare fuori dalla root in produzione |
| Form contatti senza CSRF e endpoint vuoto | Alto | Risolto | CSRF, sessione, Origin check, validazione e JSON sicuro |
| Nessun anti-spam/rate limit sul contatto | Alto | Risolto | Honeypot, tempo minimo e massimo, 5 invii/10 minuti |
| `partner-confirm.php` privo di implementazione | Alto | Risolto nel codice | Token hash, scadenza, revoca, monouso, CSRF e rate limit |
| Supabase con colonne eccessive e `select=*` | Alto | Risolto | Allowlist delle sole colonne pubbliche |
| Log Supabase con URL e body | Alto | Risolto | Logging strutturato e redatto |
| Security header e CSP assenti | Medio | Risolto | CSP, HSTS, SAMEORIGIN, nosniff, Referrer e Permissions Policy |
| Sessioni non irrigidite | Medio | Risolto | Strict mode, HttpOnly, Secure su HTTPS, SameSite e rigenerazione |
| URL dinamici senza escaping contestuale | Medio | Risolto | `e`, `e_attr`, `e_url`, `e_href` e blocco protocolli pericolosi |
| Input senza validatori condivisi | Medio | Risolto | Email, URL, telefono, Instagram, nome, UUID, token, checkbox e testi |
| API vuote con risposta implicita 200 | Medio | Risolto | Metodi, rate limit e JSON 404 controllato |
| Upload senza primitive sicure | Medio | Risolto preventivamente | MIME reale, firma, dimensione, JPEG/PNG/WebP e nome casuale |
| Possibile esecuzione nelle directory upload | Alto | Risolto | Handler PHP rimossi e file eseguibili/SVG negati |
| Email/header injection | Alto | Risolto | From fisso, Reply-To validato, CRLF bloccati e limiti |
| Privacy remota poteva sovrascrivere la policy locale | Medio | Risolto | Policy statica coerente con il sito |
| Cookie Policy non descriveva la sessione | Medio | Risolto | Documentati sessione CSRF e localStorage |
| Errori HTTP tecnici | Basso | Risolto | Pagine pulite 400, 403, 404, 429 e 500 |
| Cache con permessi predefiniti | Basso | Risolto | Nuove cache a `0600` e directory non pubblica |

## Modifiche principali

- Creato `lib/security.php` come bootstrap centralizzato.
- Configurazione centralizzata in `config.php`, protetto dall'accesso web tramite `.htaccess`.
- Nessuna `service_role` o chiave segreta viene inviata al browser.
- CSP della homepage con nonce per CSS e JavaScript inline.
- CSRF su tutti i POST attivi: contatto e autorizzazione Partner.
- Rate limit su contatto, Partner e API pubbliche.
- IP memorizzato solo come HMAC nei contatori temporanei.
- Log in `data/logs/app.log`, senza token, chiavi, body o PII non necessaria.
- API same-origin, senza CORS permissivo.
- Richieste Supabase solo HTTPS, TLS verificato, redirect disabilitati e colonne limitate.
- Migrazione Partner in `docs/supabase-partner-hardening.sql`.
- Privacy, Cookie, Termini/Copyright e Disclaimer eventi aggiornati.
- Albero legacy/incompleto `Site/` bloccato integralmente.

## Configurazione produzione

L'hosting non supporta variabili d'ambiente: le costanti sono definite direttamente in `config.php`, che deve restare protetto dall'accesso HTTP.

- Conservare una copia privata e cifrata della configurazione.
- Non pubblicare `config.php` in repository, ticket, email o screenshot.
- Usare un valore lungo e casuale per `RATE_LIMIT_SECRET`.
- Impostare `PARTNER_AUDIT_TECHNICAL_HASHES` a `true` solo con necessità documentata.
- Ruotare immediatamente password SMTP e `SUPABASE_SERVICE_ROLE_KEY` in caso di esposizione.

## Supabase

1. Eseguire `docs/supabase-partner-hardening.sql` dopo un backup.
2. Verificare RLS su tutte le tabelle.
3. Consentire ad `anon` solo le righe pubbliche.
4. Negare ad `anon` token hash, scadenze, revoche e dati tecnici.
5. Generare token con almeno 32 byte casuali e salvare solo SHA-256.
6. Impostare scadenza breve e revoca dal CRM.
7. Ruotare ogni chiave eventualmente apparsa in frontend, repository, log o email.

## GDPR

- Formalizzare titolare/referente e contatti.
- Verificare accordi con hosting, provider email e Supabase.
- Configurare retention email coerente con i 12 mesi dichiarati.
- Gestire accesso, cancellazione, opposizione e revoca Partner.
- Informare i partecipanti prima di foto/video e gestire minori e primi piani.
- Conservare prova dell'autorizzazione Partner e della revoca.
- Non abilitare hash tecnici Partner senza necessità documentata.
- Rivalutare cookie/consenso prima di analytics, pixel, video o nuovi embed.

## Rischi residui

| Rischio | Gravità |
|---|---|
| Migrazione e policy RLS devono essere applicate sul Supabase reale | Alto |
| `.htaccess`, mod_rewrite e mod_headers devono essere provati sull'hosting | Alto |
| I placeholder da 0 byte sotto `Site/` non sono auditabili | Alto |
| Il token Partner iniziale può apparire nel primo access log HTTP | Medio |
| Il rate limit su file non è distribuito tra più server | Medio |
| SPF, DKIM, DMARC e sicurezza della casella email sono esterni | Medio |
| Senza GD l'upload non rimuove i metadati EXIF | Medio |
| Rotazione e retention del log vanno configurate sull'hosting | Basso |
| Serve una revisione legale professionale dei testi | Medio |

## Checklist finale produzione

- [ ] PHP 8.1+ e `php -l` su tutti i file.
- [ ] `display_errors=Off`, `log_errors=On`, `expose_php=Off`.
- [ ] HTTPS forzato e certificato valido.
- [ ] HSTS confermato per tutti i sottodomini.
- [ ] `.htaccess` senza errori 500.
- [ ] `.git`, `data`, `lib`, `docs`, `Site`, SQL, SQLite, log e backup non accessibili.
- [ ] `config.php` non accessibile via HTTP e chiavi assenti dal frontend.
- [ ] `RATE_LIMIT_SECRET` casuale configurato.
- [ ] Invio email testato con SPF, DKIM e DMARC.
- [ ] `data/logs` e `data/rate-limit` scrivibili solo da PHP.
- [ ] Rotazione log e backup fuori document root.
- [ ] Migrazione Partner e RLS verificate con `anon` e `service_role`.
- [ ] Token Partner casuali, scadibili e revocabili.
- [ ] Test CSRF, XSS, URL pericolosi, CRLF, spam e rate limit.
- [ ] Test upload prima di collegare un endpoint.
- [ ] CSP verificata nel browser.
- [ ] Privacy, retention, fornitori e immagini approvati dal referente.

## Verifiche eseguite

- Ricerca statica di chiavi, password e debug.
- Verifica degli input diretti e di tutti i form POST disponibili.
- Verifica JavaScript inline tramite Node.
- Verifica bilanciamento CSS.
- Verifica degli URL dinamici e dell'escaping contestuale.
- Verifica assenza di chiavi Supabase hardcoded.

Non è stato possibile eseguire `php -l` o test HTTP locali perché il runtime PHP non è installato in questo ambiente.
