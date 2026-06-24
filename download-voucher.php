<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function voucher_not_found(): void
{
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');

    $page = __DIR__ . '/errors/404.html';
    if (is_file($page)) {
        readfile($page);
        exit;
    }

    echo '<!doctype html><html lang="it"><meta charset="utf-8"><title>Voucher non trovato</title><body><h1>Voucher non trovato</h1><p>Il voucher richiesto non è disponibile.</p></body></html>';
    exit;
}

function voucher_filename(string $partnerName): string
{
    $name = trim($partnerName);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if (is_string($converted) && $converted !== '') {
            $name = $converted;
        }
    }

    $name = preg_replace('/[^A-Za-z0-9]+/', '_', $name) ?? '';
    $name = trim($name, '_');
    if ($name === '') {
        $name = 'Partner';
    }

    return 'Voucher_' . substr($name, 0, 80) . '_6CENTO_TEAM.pdf';
}

function voucher_storage_url(string $value): ?string
{
    $url = validate_http_url($value);
    $supabaseUrl = validate_http_url(defined('SUPABASE_URL') ? (string) SUPABASE_URL : '');
    if ($url === null || $supabaseUrl === null) {
        return null;
    }

    $parts = parse_url($url);
    $supabaseParts = parse_url($supabaseUrl);
    if (!is_array($parts)
        || !is_array($supabaseParts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($supabaseParts['host'] ?? ''))
        || strpos((string) ($parts['path'] ?? ''), '/storage/v1/object/') !== 0
    ) {
        return null;
    }

    return $url;
}

app_send_security_headers(false);
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');

$sponsorId = validate_uuid($_GET['id'] ?? '');
if ($sponsorId === null) {
    voucher_not_found();
}

$result = supabase_rest_request('GET', 'sponsors', array(
    'id' => 'eq.' . $sponsorId,
    'public_visible' => 'eq.true',
    'authorized' => 'eq.true',
    'publication_status' => 'eq.Pubblicato',
    'discount_active' => 'eq.true',
    'select' => 'id,name,discount_pdf_url',
    'limit' => '1',
), null, false, 'representation', false);

if (!$result['ok']) {
    $result = supabase_rest_request('GET', 'sponsors', array(
        'id' => 'eq.' . $sponsorId,
        'public_visible' => 'eq.true',
        'authorized' => 'eq.true',
        'discount_active' => 'eq.true',
        'select' => 'id,name,discount_pdf_url',
        'limit' => '1',
    ), null, false, 'representation', false);
}

$sponsor = $result['ok'] && is_array($result['data']) && isset($result['data'][0]) && is_array($result['data'][0])
    ? $result['data'][0]
    : null;

if (!is_array($sponsor)) {
    voucher_not_found();
}

$voucherUrl = voucher_storage_url((string) ($sponsor['discount_pdf_url'] ?? ''));
if ($voucherUrl === null || !function_exists('curl_init')) {
    voucher_not_found();
}

$pdf = '';
$maxBytes = 15 * 1024 * 1024;
$curl = curl_init($voucherUrl);
curl_setopt_array($curl, array(
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_HTTPHEADER => array('Accept: application/pdf'),
    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$pdf, $maxBytes): int {
        if (strlen($pdf) + strlen($chunk) > $maxBytes) {
            return 0;
        }
        $pdf .= $chunk;
        return strlen($chunk);
    },
));

$downloaded = curl_exec($curl);
$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
$contentType = strtolower((string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
$curlError = curl_errno($curl);
curl_close($curl);

if ($downloaded === false
    || $curlError !== 0
    || $status !== 200
    || $pdf === ''
    || strlen($pdf) > $maxBytes
    || strncmp($pdf, '%PDF-', 5) !== 0
    || ($contentType !== ''
        && strpos($contentType, 'application/pdf') === false
        && strpos($contentType, 'application/octet-stream') === false)
) {
    voucher_not_found();
}

$filename = voucher_filename((string) ($sponsor['name'] ?? 'Partner'));
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
