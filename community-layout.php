<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/community.php';

app_send_security_headers(true);
app_start_session();
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

if (!function_exists('format_public_date')) {
    function format_public_date($value)
    {
        if (!$value) {
            return '';
        }
        $timestamp = strtotime((string) $value);
        return $timestamp ? date('d/m/Y H:i', $timestamp) : (string) $value;
    }
}

if (!function_exists('seo_slug')) {
    function seo_slug($value)
    {
        $slug = strtolower(trim((string) $value));
        $slug = preg_replace('/[^a-z0-9]+/i', '-', $slug);
        $slug = trim((string) $slug, '-');
        return $slug !== '' ? $slug : 'elemento';
    }
}

if (!function_exists('is_public_http_url')) {
    function is_public_http_url($value)
    {
        return validate_http_url($value) !== null;
    }
}

function community_page_head(string $title, string $description = ''): void
{
    ?><!doctype html>
<html lang="it">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,follow">
  <title><?= e($title) ?></title>
  <meta name="description" content="<?= e_attr($description ?: 'Area community 6CENTO TEAM') ?>">
  <link rel="stylesheet" href="/styles.css">
  <style nonce="<?= e_attr(app_security_nonce()) ?>">
    .community-shell{min-height:100vh;background:#0b0b0d;color:#f6f2ed}
    .community-main{max-width:1120px;margin:0 auto;padding:clamp(28px,6vw,72px) 20px 88px}
    .community-hero{display:grid;gap:1rem;margin-bottom:2rem;padding:clamp(24px,5vw,44px);border:1px solid rgba(255,255,255,.13);border-radius:28px;background:linear-gradient(135deg,rgba(227,52,47,.2),rgba(255,255,255,.05))}
    .community-hero h1{margin:0;font-size:clamp(2rem,7vw,4.5rem);line-height:.95;text-transform:uppercase}
    .community-hero p{max-width:760px;margin:0;color:#d8d3ca;font-size:1.08rem}
    .community-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem}
    .community-card,.community-form{padding:1.25rem;border:1px solid rgba(255,255,255,.12);border-radius:22px;background:#151517;box-shadow:0 18px 55px rgba(0,0,0,.22)}
    .community-form{display:grid;gap:1rem;max-width:760px}
    .community-form label{display:grid;gap:.35rem;color:#ddd;font-weight:700}
    .community-form input,.community-form textarea{width:100%;box-sizing:border-box;min-height:46px;padding:.8rem 1rem;border:1px solid #3a3a3f;border-radius:12px;background:#0d0d0f;color:#fff;font:inherit}
    .community-form small{color:#aaa;font-weight:400}
    .community-actions{display:flex;flex-wrap:wrap;gap:.75rem;align-items:center}
    .community-button{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:.78rem 1.05rem;border:1px solid #e3342f;border-radius:999px;background:#e3342f;color:#fff;text-decoration:none;font-weight:800;cursor:pointer}
    .community-button--ghost{background:transparent;color:#fff;border-color:#555}
    .community-alert{padding:1rem;border-radius:16px;border:1px solid rgba(255,255,255,.16);background:#1b1b1e}
    .community-alert--ok{border-color:rgba(84,214,133,.55)}
    .community-alert--error{border-color:rgba(227,52,47,.75)}
    .community-table{width:100%;border-collapse:collapse;overflow:hidden;border-radius:18px}
    .community-table th,.community-table td{padding:.9rem;border-bottom:1px solid rgba(255,255,255,.12);text-align:left;vertical-align:top}
    .community-table th{color:#aaa;font-size:.85rem;text-transform:uppercase;letter-spacing:.06em}
    .community-badge{display:inline-flex;align-items:center;gap:.35rem;padding:.35rem .65rem;border:1px solid rgba(255,255,255,.18);border-radius:999px;background:rgba(255,255,255,.07);font-size:.83rem;font-weight:800}
    .community-badge--red{border-color:rgba(227,52,47,.65);background:rgba(227,52,47,.15);color:#ffb6b1}
    .community-muted{color:#aaa}
    @media(max-width:720px){.community-table,.community-table tbody,.community-table tr,.community-table td{display:block}.community-table thead{display:none}.community-table td{padding:.8rem 0}.community-table tr{display:grid;padding:1rem;border-bottom:1px solid rgba(255,255,255,.12)}}
  </style>
</head>
<body class="community-shell"><?php
}

function community_page_header(): void
{
    ?><header class="site-header" aria-label="Navigazione principale">
      <a class="brand" href="/">
        <img class="brand-logo" src="/assets/logo.jpeg" alt="" width="46" height="46">
        <span><strong>6 Cento Team</strong><small>Roma Motor Community</small></span>
      </a>
      <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="menu" aria-label="Apri menu"><span></span><span></span><span></span></button>
      <nav id="menu" class="nav-links">
        <?php foreach (community_public_nav_links() as $link): ?><a href="<?= e_attr($link[0]) ?>"><?= e($link[1]) ?></a><?php endforeach; ?>
      </nav>
    </header><?php
}

function community_page_footer(): void
{
    ?><script nonce="<?= e_attr(app_security_nonce()) ?>">
      (function(){var b=document.querySelector('.nav-toggle');var m=document.getElementById('menu');if(!b||!m)return;b.addEventListener('click',function(){var o=b.getAttribute('aria-expanded')==='true';b.setAttribute('aria-expanded',o?'false':'true');m.classList.toggle('is-open',!o);document.body.classList.toggle('nav-open',!o);});m.querySelectorAll('a').forEach(function(a){a.addEventListener('click',function(){b.setAttribute('aria-expanded','false');m.classList.remove('is-open');document.body.classList.remove('nav-open');});});})();
    </script>
</body>
</html><?php
}
