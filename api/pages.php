<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

require_method(array('GET'));
enforce_rate_limit('api_pages', 30, 60);

$slug = isset($_GET['slug']) ? trim((string) $_GET['slug']) : '';
$allowedSlugs = array('home', 'privacy', 'cookie', 'termini');

if (!in_array($slug, $allowedSlugs, true)) {
    api_error('Pagina non valida.', 400);
}

if (!function_exists('curl_init') || validate_http_url(SUPABASE_URL) === null || SUPABASE_ANON_KEY === '') {
    api_error('Servizio temporaneamente non disponibile.', 503);
}

$viewQuery = array(
    'slug' => 'eq.' . $slug,
    'select' => 'slug,title,description,content,contact_email,meta_title,meta_description',
    'limit' => '1',
);

$response = supabase_rest_request('GET', 'public_site_pages', $viewQuery, null, false, 'representation', false);
if (!$response['ok']) {
    $fallbackQuery = $viewQuery;
    $fallbackQuery['public_visible'] = 'eq.true';
    $response = supabase_rest_request('GET', 'site_pages', $fallbackQuery);
}

if (!$response['ok']) {
    api_error('Pagina temporaneamente non disponibile.', 503);
}

$rows = $response['data'];
$page = is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;

if (!$page) {
    api_error('Pagina non trovata.', 404);
}

$result = array();
foreach (array('slug', 'title', 'description', 'content', 'contact_email', 'meta_title', 'meta_description') as $field) {
    $result[$field] = isset($page[$field]) && is_scalar($page[$field])
        ? trim((string) $page[$field])
        : '';
}

if ($result['contact_email'] !== '' && !filter_var($result['contact_email'], FILTER_VALIDATE_EMAIL)) {
    $result['contact_email'] = '';
}

api_json(array('page' => $result), 200, 'public, max-age=60, stale-while-revalidate=120');
