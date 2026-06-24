-- Supporto social pubblico della homepage.
-- Dopo l'aggiunta delle colonne, includere instagram_url e tiktok_url nella view
-- public.public_site_pages usata dal sito.

alter table public.site_pages
  add column if not exists instagram_url text,
  add column if not exists tiktok_url text;

grant select (slug, public_visible, instagram_url, tiktok_url) on table public.site_pages to anon;

update public.site_pages
set
  instagram_url = 'https://www.instagram.com/6cento_team',
  tiktok_url = 'https://www.tiktok.com/@6cento_team'
where slug = 'home';
