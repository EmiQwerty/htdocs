# 6cento Team website

Sito PHP + MySQL per community motociclistica informale. Include vetrina, calendario eventi, uscite, community, sponsor, contatti, area staff e pagine privacy/cookie/termini.

Prima della pubblicazione sostituisci:

- Date, percorsi e descrizioni degli eventi.
- Sponsor reali e materiali autorizzati.
- Link WhatsApp/Instagram se cambiano.
- Configurazione staff, database e SMTP: modifica `config.php` oppure aggiorna la tabella `settings` per la password staff.

Nota legale: il sito e impostato per una community informale, non per un'attivita commerciale. Se in futuro raccoglie dati in modo strutturato, usa analytics, newsletter, pagamenti o accordi sponsor formalizzati, conviene far verificare privacy, cookie e disclaimer.

Immagine hero generata con AI e salvata in `assets/hero-moto-community.png`.
Logo ufficiale usato dal sito: `assets/logo.jpeg`.

Deploy:

- Carica tutti i file su hosting PHP con estensione PDO MySQL abilitata.
- Home page: `index.php`.
- Area staff: `/area-6cento-staff-7429.php`.
- Login staff: username `staff`, password `cambia-subito-6cento`.
- Il database MySQL viene creato/aggiornato automaticamente usando `data/schema.sql`.
- Puoi anche importare manualmente `data/schema.sql` da phpMyAdmin.

Cambiare percorso staff:

Rinomina `area-6cento-staff-7429.php` con un nome non pubblico, per esempio `area-moto-privata-2026.php`. Non linkarlo dal sito pubblico.

Cambiare password staff:

```bash
php -r "echo hash_pbkdf2('sha256', 'NUOVA_PASSWORD', '6centoteam-staff-v1', 120000, 64), PHP_EOL;"
```

Poi aggiorna da phpMyAdmin:

```sql
UPDATE settings
SET setting_value = 'HASH_GENERATO'
WHERE setting_key = 'staff_password_hash';
```

Per Gmail senza variabili ambiente, inserisci una password per app in `SMTP_APP_PASSWORD` dentro `config.php` e imposta `SMTP_ENABLED` a `true`. Non pubblicare quel file su repository pubblici.
