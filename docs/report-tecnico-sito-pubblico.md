# Report tecnico sito pubblico 6CENTO TEAM

Data aggiornamento: 19 giugno 2026

## Architettura

Il sito usa PHP procedurale, Apache `mod_rewrite`, Supabase/PostgREST, HTML,
CSS e JavaScript vanilla. `index.php` gestisce homepage, cataloghi, dettagli
SEO e sitemap.

I riferimenti social pubblici supportati sono Instagram e TikTok. Gli URL
vengono letti dalla pagina `home` su Supabase; Instagram dispone anche di un
fallback configurato, mentre TikTok viene mostrato solo quando è presente un
URL ufficiale valido.

Route principali:

- `/`
- `/uscite` e `/uscite/{slug}`
- `/eventi` e `/eventi/{slug}`
- `/report/{slug}`
- `/partner`, `/sponsor` e relativi dettagli
- `/voucher/verify/{voucher_id}`
- `/community`, `/contatti` e `/sitemap.xml`

## Partner

La query pubblica partner richiede:

```text
public_visible=true
authorized=true
publication_status=Pubblicato
```

La homepage mostra massimo 8 partner ordinati per:

1. `featured=true`;
2. livello Gold, Silver, Community Partner, Sponsor;
3. `display_order`;
4. nome.

Il catalogo offre ricerca, filtri, ordinamento e pagine dettaglio.

Instagram e TikTok sono collegati nella sezione contatti, nel footer e nel
campo `sameAs` dei dati strutturati Organization.

## Convenzioni e download

Le convenzioni dipendono da `discount_active`, `discount_type`,
`discount_code`, `discount_description`, `discount_url` e `discount_pdf_url`.

Il PDF viene generato dal CRM. Il sito usa il proxy:

```text
/download-voucher.php?id={sponsor_id}
```

Il proxy verifica pubblicazione, autorizzazione, convenzione attiva, origine
Supabase, MIME e firma PDF.

## Verifica voucher

La route:

```text
/voucher/verify/{voucher_id}
```

interroga esclusivamente la view:

```text
public.public_voucher_verifications
```

La view espone soltanto:

```text
voucher_id
partner_name
discount_type
discount_code
discount_description
discount_service_codes
voucher_status
```

Il sito non legge direttamente i metadati voucher dalla tabella `sponsors`.
Quando `discount_service_codes` contiene elementi, la pagina mostra servizio,
codice e condizione ufficiale per ciascuna voce. In assenza di codici multipli
vengono mostrati `discount_code` e `discount_description`.

Stati supportati:

- `active`: Voucher autentico;
- `revoked`: Voucher revocato;
- record assente o stato sconosciuto: HTTP 404, Voucher non trovato.

Il CRM mantiene autonomamente `voucher_verified_at` e
`voucher_expiration_date`; questi campi non sono richiesti o esposti dalla
pagina pubblica. Attualmente non viene gestito uno stato scaduto.

## Sicurezza

La grant anon sulla tabella `sponsors` esclude i metadati di verifica voucher.
La view `public_voucher_verifications` riceve una grant `SELECT` separata.

Token, email interne, note CRM, fingerprint e altri dati privati non vengono
richiesti dalla pagina di verifica.

Sono inoltre presenti CSRF, rate limit sui form, validazione input, escaping
output, security header e blocchi Apache per file privati.

## Limiti attuali

- Il download voucher non applica rate limiting.
- Il PDF viene caricato in memoria.
- Il catalogo partner non usa paginazione.
- `has_discount`, contatti aggiuntivi e gallery non sono ancora usati.
