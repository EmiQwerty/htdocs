<?php
declare(strict_types=1);

const SUPABASE_URL = 'https://pqhjflfcvurvirpgpkvn.supabase.co';
const SUPABASE_ANON_KEY = 'sb_publishable_yNU-SLXiddAedTbS2gocxw_tV_vi_ds';
const PUBLIC_WHATSAPP_URL = 'https://chat.whatsapp.com/Jfq1RXmHGmfBG5UYNC0ECW?s=cl&p=i&ilr=4&utm_source=ig&utm_medium=social&utm_content=link_in_bio&fbclid=PAZXh0bgNhZW0CMTEAc3J0YwZhcHBfaWQPOTM2NjE5NzQzMzkyNDU5AAGnZTiHxIgrIGP-UE6_7knIB6Lawbk3SdqSozg6NctXw81N34WCsr_FsJ4aTRM_aem_dPIu5Qcq2drVrpG9BfE4BQ';
const PUBLIC_TIKTOK_URL = 'https://www.tiktok.com/@6cento_team';
const CONTACT_EMAIL = '6centoteam.info@gmail.com';

const SMTP_ENABLED = true;
const SMTP_HOST = 'smtp.gmail.com';
const SMTP_PORT = 465;
const SMTP_USER = '6centoteam.info@gmail.com';
const SMTP_APP_PASSWORD = 'xeha hoed mdou wwwz';
const CONTACT_FROM_EMAIL = SMTP_USER;
const CONTACT_REPLY_TO = '6centoteam.info@gmail.com';

const SUPABASE_SERVICE_ROLE_KEY = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6InBxaGpmbGZjdnVydmlycGdwa3ZuIiwicm9sZSI6InNlcnZpY2Vfcm9sZSIsImlhdCI6MTc4MDMxNzg1NSwiZXhwIjoyMDk1ODkzODU1fQ.RmpMri5Y80xDryL-iMVUZoK6KydnpVhtz24U9L78GTk';

const APP_ENV = 'production';
const RATE_LIMIT_SECRET = '6cento-team-rate-limit-2026';
const PARTNER_AUDIT_TECHNICAL_HASHES = false;

require_once __DIR__ . '/lib/security.php';
