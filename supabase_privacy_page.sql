insert into public.site_pages (
  slug,
  public_visible,
  title,
  description,
  content,
  contact_email,
  meta_title,
  meta_description,
  created_at,
  updated_at
)
values (
  'privacy',
  true,
  'Privacy Policy',
  'Questa informativa descrive come 6cento Team, community informale di motociclisti, gestisce i dati inviati tramite il sito.',
  '{
    "sections": [
      {
        "title": "Referente contatti",
        "body": "6cento Team, Roma. Email di contatto: {{contact_email}}."
      },
      {
        "title": "Dati trattati",
        "body": "Nome, email, motivo della richiesta e messaggio inviati volontariamente tramite modulo o canali di contatto."
      },
      {
        "title": "Finalita e base giuridica",
        "body": "I dati sono usati per rispondere a richieste di partecipazione, eventi, sponsor o informazioni. La base giuridica e il consenso dell''utente."
      },
      {
        "title": "Conservazione",
        "body": "I dati sono conservati per il tempo necessario a gestire la richiesta e comunque non oltre 12 mesi, salvo obblighi di legge o rapporti successivi."
      },
      {
        "title": "Diritti dell''interessato",
        "body": "L''utente puo chiedere accesso, rettifica, cancellazione, limitazione, opposizione e portabilita scrivendo al referente dei contatti."
      }
    ]
  }',
  '6centoteam.info@gmail.com',
  'Privacy Policy | 6cento Team',
  'Informativa privacy del sito 6cento Team.',
  now(),
  now()
)
on conflict (slug) do update
set
  public_visible = excluded.public_visible,
  title = excluded.title,
  description = excluded.description,
  content = excluded.content,
  contact_email = excluded.contact_email,
  meta_title = excluded.meta_title,
  meta_description = excluded.meta_description,
  updated_at = now();
