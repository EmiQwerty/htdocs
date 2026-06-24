<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/simple-pdf.php';

app_send_security_headers(false);
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');

$slug = isset($_GET['partner']) ? strtolower(trim((string) $_GET['partner'])) : '';
if ($slug === '' || !preg_match('/^[a-z0-9-]{1,120}$/', $slug)) {
    http_response_code(404);
    exit;
}

function partner_convention_slug(string $value): string
{
    $slugValue = trim($value);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slugValue);
        if (is_string($converted) && $converted !== '') {
            $slugValue = $converted;
        }
    }
    $slugValue = strtolower($slugValue);
    $slugValue = preg_replace('/[^a-z0-9]+/', '-', $slugValue) ?? '';
    return trim($slugValue, '-');
}

$result = supabase_rest_request('GET', 'sponsors', array(
    'public_visible' => 'eq.true',
    'authorized' => 'eq.true',
    'discount_active' => 'eq.true',
    'select' => 'name,city,phone,contact_phone,public_description,discount_active,discount_code,discount_description,discount_type',
    'limit' => '100',
), null, true);

if (!$result['ok'] || !is_array($result['data'])) {
    http_response_code(503);
    exit;
}

$partner = null;
foreach ($result['data'] as $candidate) {
    if (!is_array($candidate)) {
        continue;
    }
    $candidateSlug = partner_convention_slug((string) ($candidate['name'] ?? ''));
    if ($candidateSlug === $slug) {
        $partner = $candidate;
        break;
    }
}

if (!is_array($partner) || empty($partner['discount_active'])) {
    http_response_code(404);
    exit;
}

$type = (string) ($partner['discount_type'] ?? '');
if (!in_array($type, array('offline_code', 'custom'), true)) {
    http_response_code(404);
    exit;
}

$filename = 'convenzione-' . $slug . '-6centoteam.pdf';
$pdf = pdf_build_partner_convention($partner, __DIR__ . '/assets/logo.jpeg');

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
