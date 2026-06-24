<?php
declare(strict_types=1);

if (defined('SECURITY_BOOTSTRAPPED')) {
    return;
}
define('SECURITY_BOOTSTRAPPED', true);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$privateLogDir = dirname(__DIR__) . '/data/logs';
if ((is_dir($privateLogDir) || @mkdir($privateLogDir, 0700, true)) && is_writable($privateLogDir)) {
    ini_set('error_log', $privateLogDir . '/app.log');
}
unset($privateLogDir);

function app_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');
}

function app_security_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
    return $nonce;
}

function app_send_security_headers(bool $html = false): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('X-Permitted-Cross-Domain-Policies: none');

    if (app_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    if ($html) {
        $nonce = app_security_nonce();
        header(
            "Content-Security-Policy: default-src 'self'; "
            . "base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; "
            . "script-src 'self' 'nonce-{$nonce}'; style-src 'self' 'nonce-{$nonce}'; "
            . "img-src 'self' data: https:; font-src 'self' data: https:; "
            . "connect-src 'self'; frame-src https://www.google.com https://maps.google.com; "
            . "upgrade-insecure-requests"
        );
    }
}

function app_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_secure', app_is_https() ? '1' : '0');

    session_name('sixcento_session');
    session_set_cookie_params(array(
        'lifetime' => 0,
        'path' => '/',
        'secure' => app_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ));
    session_start();

    $now = time();
    $lastSeen = isset($_SESSION['_last_seen']) ? (int) $_SESSION['_last_seen'] : 0;
    if ($lastSeen > 0 && $lastSeen < ($now - 1800)) {
        session_unset();
        session_regenerate_id(true);
    }
    $_SESSION['_last_seen'] = $now;

    $createdAt = isset($_SESSION['_created_at']) ? (int) $_SESSION['_created_at'] : 0;
    if ($createdAt === 0) {
        $_SESSION['_created_at'] = $now;
    } elseif ($createdAt < ($now - 900)) {
        session_regenerate_id(true);
        $_SESSION['_created_at'] = $now;
    }
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function e_attr($value): string
{
    return e($value);
}

function e_url($value): string
{
    $url = validate_http_url($value);
    return $url === null ? '' : e_attr($url);
}

function e_href($value): string
{
    $href = normalize_text($value, 2048, false);
    if ($href === '') {
        return '';
    }
    if ($href[0] === '#' || ($href[0] === '/' && substr($href, 0, 2) !== '//')) {
        return e_attr($href);
    }
    return e_url($href);
}

function json_for_html($value): string
{
    return (string) json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
}

function normalize_text($value, int $maxLength = 1000, bool $multiline = true): string
{
    $text = str_replace("\0", '', (string) $value);
    $text = preg_replace('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    if ($multiline) {
        $text = preg_replace("/\r\n?/", "\n", $text) ?? '';
    } else {
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
    }
    $text = trim($text);
    return function_exists('mb_substr')
        ? mb_substr($text, 0, $maxLength, 'UTF-8')
        : substr($text, 0, $maxLength);
}

function validate_name($value): ?string
{
    $name = normalize_text($value, 100, false);
    return $name !== '' && preg_match("/^[\\p{L}\\p{M}][\\p{L}\\p{M}\\s.'-]{0,99}$/u", $name)
        ? $name
        : null;
}

function validate_email_address($value): ?string
{
    $email = strtolower(normalize_text($value, 254, false));
    if ($email === '' || preg_match('/[\r\n]/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    return $email;
}

function validate_phone($value): ?string
{
    $phone = normalize_text($value, 32, false);
    return $phone !== '' && preg_match('/^\+?[0-9][0-9 .()\/-]{5,30}$/', $phone)
        ? $phone
        : null;
}

function normalize_instagram_username($value): ?string
{
    $username = ltrim(normalize_text($value, 30, false), '@');
    $username = preg_replace('/[^A-Za-z0-9._]/', '', $username) ?? '';
    return $username !== '' && preg_match('/^[A-Za-z0-9._]{1,30}$/', $username)
        ? $username
        : null;
}

function validate_http_url($value): ?string
{
    $url = normalize_text($value, 2048, false);
    if ($url === '' || preg_match('/^(?:javascript|data|vbscript|file):/i', $url)) {
        return null;
    }

    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    if (!in_array(strtolower((string) $parts['scheme']), array('http', 'https'), true)) {
        return null;
    }
    return filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
}

function validate_uuid($value): ?string
{
    $uuid = strtolower(normalize_text($value, 36, false));
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid)
        ? $uuid
        : null;
}

function validate_authorization_token($value): ?string
{
    $token = normalize_text($value, 128, false);
    return preg_match('/^[A-Za-z0-9_-]{43,128}$/', $token) ? $token : null;
}

function generate_authorization_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function validate_checkbox($value): bool
{
    return in_array($value, array(true, 1, '1', 'on', 'yes', 'true'), true);
}

function csrf_token(): string
{
    app_start_session();
    if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_rotate(): string
{
    app_start_session();
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['_csrf'];
}

function csrf_is_valid($provided): bool
{
    app_start_session();
    return is_string($provided)
        && isset($_SESSION['_csrf'])
        && is_string($_SESSION['_csrf'])
        && hash_equals($_SESSION['_csrf'], $provided);
}

function request_csrf_token(array $payload = array()): string
{
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        return (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    return isset($payload['_csrf']) ? (string) $payload['_csrf'] : '';
}

function request_json(int $maxBytes = 16384): array
{
    $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    if ($length > $maxBytes) {
        api_error('Richiesta troppo grande.', 413);
    }

    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if (!is_string($raw) || strlen($raw) > $maxBytes) {
        api_error('Richiesta troppo grande.', 413);
    }

    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        api_error('Richiesta non valida.', 400);
    }
    return $payload;
}

function api_json(array $payload, int $status = 200, string $cacheControl = 'no-store'): void
{
    app_send_security_headers(false);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: ' . $cacheControl);
    header('X-Robots-Tag: noindex, nofollow');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(string $message, int $status = 400): void
{
    api_json(array('error' => $message), $status);
}

function require_method(array $allowed): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        api_error('Metodo non consentito.', 405);
    }
}

function request_origin_is_same_site(): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return true;
    }
    $originHost = parse_url($origin, PHP_URL_HOST);
    $host = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    return is_string($originHost)
        && $host !== ''
        && hash_equals(strtolower($host), strtolower($originHost));
}

function client_ip_hash(): string
{
    $ip = normalize_text($_SERVER['REMOTE_ADDR'] ?? 'unknown', 64, false);
    $secret = defined('RATE_LIMIT_SECRET') ? (string) RATE_LIMIT_SECRET : __DIR__;
    return hash_hmac('sha256', $ip, $secret);
}

function rate_limit(string $bucket, int $limit, int $windowSeconds): array
{
    $safeBucket = preg_replace('/[^a-z0-9_-]/i', '_', $bucket) ?: 'default';
    $directory = dirname(__DIR__) . '/data/rate-limit';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        app_log('warning', 'rate_limit_storage_unavailable', array('bucket' => $safeBucket));
        return array('allowed' => false, 'retry_after' => 60, 'available' => false);
    }

    $path = $directory . '/' . hash('sha256', $safeBucket . '|' . client_ip_hash()) . '.json';
    $handle = @fopen($path, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return array('allowed' => false, 'retry_after' => 60, 'available' => false);
    }

    $now = time();
    $raw = stream_get_contents($handle);
    $state = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($state)
        || !isset($state['start'], $state['count'])
        || (int) $state['start'] <= ($now - $windowSeconds)
    ) {
        $state = array('start' => $now, 'count' => 0);
    }

    $state['count'] = (int) $state['count'] + 1;
    $allowed = $state['count'] <= $limit;
    $retryAfter = max(1, ((int) $state['start'] + $windowSeconds) - $now);

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    @chmod($path, 0600);

    return array(
        'allowed' => $allowed,
        'retry_after' => $allowed ? 0 : $retryAfter,
        'available' => true,
    );
}

function enforce_rate_limit(string $bucket, int $limit, int $windowSeconds): void
{
    $result = rate_limit($bucket, $limit, $windowSeconds);
    if (empty($result['available'])) {
        api_error('Servizio temporaneamente non disponibile.', 503);
    }
    if (!$result['allowed']) {
        header('Retry-After: ' . (string) $result['retry_after']);
        api_error('Troppe richieste, riprova tra qualche minuto.', 429);
    }
}

function mask_email(string $email): string
{
    $parts = explode('@', $email, 2);
    return count($parts) === 2 ? substr($parts[0], 0, 1) . '***@' . $parts[1] : '[invalid-email]';
}

function app_log(string $level, string $event, array $context = array()): void
{
    $blockedTerms = array('token', 'authorization', 'password', 'secret', 'key', 'body', 'message');
    $safeContext = array();

    foreach ($context as $name => $value) {
        $lowerName = strtolower((string) $name);
        $sensitive = false;
        foreach ($blockedTerms as $term) {
            if (strpos($lowerName, $term) !== false) {
                $sensitive = true;
                break;
            }
        }

        if ($sensitive) {
            $safeContext[$name] = '[redacted]';
        } elseif (strpos($lowerName, 'email') !== false && is_string($value)) {
            $safeContext[$name] = mask_email($value);
        } elseif (is_scalar($value) || $value === null) {
            $safeContext[$name] = normalize_text((string) $value, 200, false);
        }
    }

    error_log('6CENTO ' . json_encode(array(
        'level' => $level,
        'event' => $event,
        'context' => $safeContext,
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function smtp_read_response($socket): array
{
    $response = '';

    while (!feof($socket)) {
        $line = fgets($socket, 515);
        if ($line === false) {
            break;
        }

        $response .= $line;
        if (strlen($line) >= 4 && substr($line, 3, 1) === ' ') {
            break;
        }
    }

    $code = (int) substr($response, 0, 3);
    return array($code, $response);
}

function smtp_send_command($socket, string $command, array $expectedCodes): bool
{
    if (fwrite($socket, $command . "\r\n") === false) {
        return false;
    }

    list($code, $response) = smtp_read_response($socket);
    if (!in_array($code, $expectedCodes, true)) {
        app_log('error', 'smtp_command_failed', array('code' => (string) $code, 'response' => $response));
        return false;
    }

    return true;
}

function smtp_escape_message(string $message): string
{
    $message = str_replace(array("\r\n", "\r"), "\n", $message);
    $lines = explode("\n", $message);

    foreach ($lines as &$line) {
        if (isset($line[0]) && $line[0] === '.') {
            $line = '.' . $line;
        }
    }
    unset($line);

    return implode("\r\n", $lines);
}

function contact_email_html_body(string $name, string $email, string $reason, string $message): string
{
    $safeName = e($name);
    $safeEmail = e($email);
    $safeReason = e($reason);
    $safeMessage = nl2br(e($message), false);
    $submittedAt = e(date('d/m/Y H:i'));
    $siteUrl = 'https://6centoteam.it';

    return '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
        . '<body style="margin:0;padding:0;background:#f1e9de;font-family:Arial,Helvetica,sans-serif;color:#17130e;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f1e9de;padding:28px 12px;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:680px;background:#fffaf4;border:1px solid #e3d8c9;border-radius:14px;overflow:hidden;box-shadow:0 18px 46px rgba(23,19,14,0.12);">'
        . '<tr><td style="background:#0b0b0b;padding:0;"><div style="height:6px;background:#e22620;"></div><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'
        . '<td style="padding:24px 26px;"><div style="color:#ff4b43;font-size:12px;font-weight:800;letter-spacing:1px;text-transform:uppercase;">Nuova richiesta dal sito</div>'
        . '<h1 style="margin:8px 0 0;color:#ffffff;font-size:28px;line-height:1.15;font-weight:900;">6CENTO TEAM</h1>'
        . '<p style="margin:6px 0 0;color:#bdb7ad;font-size:14px;">Roma Motor Community</p></td>'
        . '<td align="right" style="padding:24px 26px;color:#ffffff;font-size:13px;font-weight:700;">' . $submittedAt . '</td>'
        . '</tr></table></td></tr>'
        . '<tr><td style="padding:26px 26px 8px;">'
        . '<h2 style="margin:0 0 12px;color:#17130e;font-size:23px;line-height:1.25;">Richiesta: ' . $safeReason . '</h2>'
        . '<p style="margin:0;color:#5d554d;font-size:15px;line-height:1.6;">Un utente ha inviato una richiesta dal modulo contatti pubblico di 6CENTOTEAM.</p>'
        . '</td></tr>'
        . '<tr><td style="padding:14px 26px 4px;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:separate;border-spacing:0 10px;">'
        . '<tr><td style="width:120px;padding:13px 14px;background:#17130e;color:#ffffff;border-radius:10px 0 0 10px;font-size:13px;font-weight:800;text-transform:uppercase;">Nome</td><td style="padding:13px 14px;background:#f4efe8;border-radius:0 10px 10px 0;font-size:16px;font-weight:800;">' . $safeName . '</td></tr>'
        . '<tr><td style="width:120px;padding:13px 14px;background:#17130e;color:#ffffff;border-radius:10px 0 0 10px;font-size:13px;font-weight:800;text-transform:uppercase;">Email</td><td style="padding:13px 14px;background:#f4efe8;border-radius:0 10px 10px 0;font-size:16px;font-weight:800;"><a href="mailto:' . $safeEmail . '" style="color:#ce1212;text-decoration:none;">' . $safeEmail . '</a></td></tr>'
        . '<tr><td style="width:120px;padding:13px 14px;background:#17130e;color:#ffffff;border-radius:10px 0 0 10px;font-size:13px;font-weight:800;text-transform:uppercase;">Motivo</td><td style="padding:13px 14px;background:#f4efe8;border-radius:0 10px 10px 0;font-size:16px;font-weight:800;">' . $safeReason . '</td></tr>'
        . '</table></td></tr>'
        . '<tr><td style="padding:12px 26px 22px;">'
        . '<div style="padding:20px;background:#ffffff;border:1px solid #eadfce;border-left:5px solid #e22620;border-radius:12px;">'
        . '<div style="margin:0 0 10px;color:#7a7168;font-size:12px;font-weight:900;letter-spacing:1px;text-transform:uppercase;">Messaggio</div>'
        . '<div style="color:#17130e;font-size:17px;line-height:1.65;">' . $safeMessage . '</div>'
        . '</div></td></tr>'
        . '<tr><td style="padding:0 26px 24px;">'
        . '<a href="mailto:' . $safeEmail . '?subject=Re:%20Richiesta%20sito%206CENTO%20TEAM" style="display:inline-block;padding:13px 18px;background:#e22620;color:#ffffff;border-radius:8px;font-size:14px;font-weight:900;text-decoration:none;">Rispondi al contatto</a>'
        . '<a href="' . $siteUrl . '" style="display:inline-block;margin-left:10px;padding:12px 18px;border:1px solid #d8cbbb;color:#17130e;border-radius:8px;font-size:14px;font-weight:900;text-decoration:none;">Apri il sito</a>'
        . '</td></tr>'
        . '<tr><td style="padding:20px 26px;background:#f4efe8;border-top:1px solid #e3d8c9;">'
        . '<p style="margin:0 0 12px;color:#5d554d;font-size:13px;line-height:1.55;"><strong style="color:#17130e;">Disclaimer.</strong> Questa comunicazione è stata generata automaticamente dal modulo contatti del sito 6CENTOTEAM. I dati ricevuti sono destinati esclusivamente alla gestione della richiesta e non devono essere condivisi con soggetti non autorizzati.</p>'
        . '<p style="margin:0;color:#5d554d;font-size:13px;line-height:1.55;">Le attività, le uscite e gli eventi della community sono momenti informali tra appassionati: ogni partecipante resta responsabile della propria guida, del proprio mezzo e del rispetto del Codice della Strada.</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:18px;"><tr><td style="padding-top:16px;border-top:1px solid #ded2c2;">'
        . '<div style="color:#17130e;font-size:17px;font-weight:900;">6CENTO TEAM</div>'
        . '<div style="margin-top:4px;color:#7a7168;font-size:13px;font-weight:700;">Roma Motor Community</div>'
        . '<div style="margin-top:8px;color:#7a7168;font-size:13px;">' . e(CONTACT_EMAIL) . ' · ' . e($siteUrl) . '</div>'
        . '</td></tr></table>'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function email_mime_message(string $textBody, string $htmlBody, string $boundary): string
{
    return "--{$boundary}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . $textBody . "\r\n\r\n"
        . "--{$boundary}\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . $htmlBody . "\r\n\r\n"
        . "--{$boundary}--";
}

function send_contact_email_via_smtp(string $to, string $from, string $replyTo, string $subject, string $textBody, string $htmlBody): bool
{
    if (!defined('SMTP_ENABLED') || SMTP_ENABLED !== true) {
        return false;
    }

    $host = defined('SMTP_HOST') ? trim((string) SMTP_HOST) : '';
    $port = defined('SMTP_PORT') ? (int) SMTP_PORT : 0;
    $user = validate_email_address(defined('SMTP_USER') ? SMTP_USER : '');
    $password = defined('SMTP_APP_PASSWORD') ? trim((string) SMTP_APP_PASSWORD) : '';

    if ($host === '' || $port <= 0 || $user === null || $password === '' || !function_exists('stream_socket_client')) {
        app_log('error', 'smtp_configuration_invalid');
        return false;
    }

    $remote = ($port === 465 ? 'ssl://' : '') . $host . ':' . $port;
    $socket = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT);
    if (!is_resource($socket)) {
        app_log('error', 'smtp_connection_failed', array('errno' => (string) $errno, 'error' => $errstr));
        return false;
    }

    stream_set_timeout($socket, 12);
    list($code, $response) = smtp_read_response($socket);
    if ($code !== 220) {
        app_log('error', 'smtp_greeting_failed', array('code' => (string) $code, 'response' => $response));
        fclose($socket);
        return false;
    }

    $serverName = isset($_SERVER['SERVER_NAME']) ? preg_replace('/[^a-zA-Z0-9.-]/', '', (string) $_SERVER['SERVER_NAME']) : '6centoteam.it';
    $ok = smtp_send_command($socket, 'EHLO ' . ($serverName !== '' ? $serverName : '6centoteam.it'), array(250));

    if ($ok && $port !== 465) {
        $ok = smtp_send_command($socket, 'STARTTLS', array(220));
        if ($ok && function_exists('stream_socket_enable_crypto')) {
            $ok = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true;
        }
        if ($ok) {
            $ok = smtp_send_command($socket, 'EHLO ' . ($serverName !== '' ? $serverName : '6centoteam.it'), array(250));
        }
    }

    $boundary = 'sixcento_' . bin2hex(random_bytes(12));
    $messageBody = email_mime_message($textBody, $htmlBody, $boundary);
    $message = "MIME-Version: 1.0\r\n"
        . "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n"
        . "From: 6CENTO TEAM <{$from}>\r\n"
        . "Reply-To: {$replyTo}\r\n"
        . "Subject: {$subject}\r\n"
        . "To: {$to}\r\n"
        . "\r\n"
        . $messageBody;

    if ($ok) {
        $ok = smtp_send_command($socket, 'AUTH LOGIN', array(334))
            && smtp_send_command($socket, base64_encode($user), array(334))
            && smtp_send_command($socket, base64_encode($password), array(235))
            && smtp_send_command($socket, 'MAIL FROM:<' . $from . '>', array(250))
            && smtp_send_command($socket, 'RCPT TO:<' . $to . '>', array(250, 251))
            && smtp_send_command($socket, 'DATA', array(354));
    }

    if ($ok) {
        $ok = fwrite($socket, smtp_escape_message($message) . "\r\n.\r\n") !== false;
        if ($ok) {
            list($dataCode, $dataResponse) = smtp_read_response($socket);
            $ok = $dataCode === 250;
            if (!$ok) {
                app_log('error', 'smtp_data_failed', array('code' => (string) $dataCode, 'response' => $dataResponse));
            }
        }
    }

    smtp_send_command($socket, 'QUIT', array(221, 250));
    fclose($socket);

    return $ok;
}

function send_contact_email(string $name, string $email, string $reason, string $message): bool
{
    $to = validate_email_address(defined('CONTACT_EMAIL') ? CONTACT_EMAIL : '');
    $from = validate_email_address(defined('CONTACT_FROM_EMAIL') ? CONTACT_FROM_EMAIL : '');
    if ($to === null || $from === null) {
        app_log('error', 'contact_mail_configuration_invalid');
        return false;
    }

    $safeReason = normalize_text($reason, 80, false);
    $subject = str_replace(array("\r", "\n"), '', 'Richiesta sito 6CENTO TEAM: ' . $safeReason);
    $body = "Nuova richiesta dal sito 6CENTO TEAM\n"
        . "Data: " . date('d/m/Y H:i') . "\n\n"
        . "Nome: {$name}\nEmail: {$email}\nMotivo: {$safeReason}\n\n"
        . "Messaggio:\n{$message}\n\n"
        . "---\n"
        . "Disclaimer: questa comunicazione è stata generata automaticamente dal modulo contatti del sito 6CENTOTEAM. I dati ricevuti sono destinati esclusivamente alla gestione della richiesta e non devono essere condivisi con soggetti non autorizzati.\n\n"
        . "6CENTO TEAM\nRoma Motor Community\n"
        . (defined('CONTACT_EMAIL') ? CONTACT_EMAIL : '') . "\nhttps://6centoteam.it\n";
    $htmlBody = contact_email_html_body($name, $email, $safeReason, $message);

    if (send_contact_email_via_smtp($to, $from, $email, $subject, $body, $htmlBody)) {
        return true;
    }

    if (!function_exists('mail')) {
        app_log('error', 'contact_mail_function_unavailable');
        return false;
    }

    $headers = array(
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: 6CENTO TEAM <' . $from . '>',
        'Reply-To: ' . $email,
        'X-Mailer: PHP/' . PHP_MAJOR_VERSION,
    );
    return @mail($to, $subject, $htmlBody, implode("\r\n", $headers));
}

function secure_image_upload(array $file, string $destinationDir, int $maxBytes = 5242880): array
{
    if (!isset($file['error'], $file['size'], $file['tmp_name'])
        || (int) $file['error'] !== UPLOAD_ERR_OK
        || (int) $file['size'] < 1
        || (int) $file['size'] > $maxBytes
        || !is_uploaded_file((string) $file['tmp_name'])
    ) {
        throw new RuntimeException('File non valido o troppo grande.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file((string) $file['tmp_name']);
    $allowed = array(
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    );
    if (!is_string($mime) || !isset($allowed[$mime]) || @getimagesize((string) $file['tmp_name']) === false) {
        throw new RuntimeException('Formato immagine non consentito.');
    }

    if (!is_dir($destinationDir) && !mkdir($destinationDir, 0750, true) && !is_dir($destinationDir)) {
        throw new RuntimeException('Archivio immagini non disponibile.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $destination = rtrim($destinationDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
        throw new RuntimeException('Impossibile salvare l’immagine.');
    }
    @chmod($destination, 0640);

    return array(
        'filename' => $filename,
        'mime' => $mime,
        'size' => (int) filesize($destination),
    );
}

function supabase_rest_request(
    string $method,
    string $table,
    array $query = array(),
    ?array $body = null,
    bool $useServiceRole = false,
    string $returnMode = 'representation',
    bool $logErrors = true
): array {
    $url = defined('SUPABASE_URL') ? (string) SUPABASE_URL : '';
    $key = $useServiceRole && defined('SUPABASE_SERVICE_ROLE_KEY')
        ? (string) SUPABASE_SERVICE_ROLE_KEY
        : (defined('SUPABASE_ANON_KEY') ? (string) SUPABASE_ANON_KEY : '');

    if (validate_http_url($url) === null
        || parse_url($url, PHP_URL_SCHEME) !== 'https'
        || $key === ''
        || !function_exists('curl_init')
        || !preg_match('/^[a-z][a-z0-9_]{0,62}$/', $table)
    ) {
        return array('ok' => false, 'status' => 503, 'data' => null);
    }

    $queryParts = array();
    foreach ($query as $name => $value) {
        if (!preg_match('/^[a-z][a-z0-9_]*$/', (string) $name) || !is_scalar($value)) {
            return array('ok' => false, 'status' => 400, 'data' => null);
        }
        $queryParts[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
    }

    $endpoint = rtrim($url, '/') . '/rest/v1/' . rawurlencode($table);
    if ($queryParts) {
        $endpoint .= '?' . implode('&', $queryParts);
    }

    $headers = array(
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Accept: application/json',
        'Content-Type: application/json',
    );
    if (!in_array($returnMode, array('representation', 'minimal'), true)) {
        return array('ok' => false, 'status' => 400, 'data' => null);
    }
    if (in_array(strtoupper($method), array('POST', 'PATCH', 'DELETE'), true)) {
        $headers[] = 'Prefer: return=' . $returnMode;
    }

    $options = array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
    );
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    $curl = curl_init($endpoint);
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($curl);
    curl_close($curl);

    if ($curlError !== 0
        || !is_string($response)
        || strlen($response) > 1048576
        || $status < 200
        || $status >= 300
    ) {
        if ($logErrors) {
            app_log('warning', 'supabase_server_request_failed', array(
                'table' => $table,
                'method' => strtoupper($method),
                'http_status' => $status,
                'curl_code' => $curlError,
            ));
        }
        return array('ok' => false, 'status' => $status ?: 503, 'data' => null);
    }

    $decoded = $response === '' ? array() : json_decode($response, true);
    return array(
        'ok' => is_array($decoded),
        'status' => $status,
        'data' => is_array($decoded) ? $decoded : null,
    );
}

set_exception_handler(function (Throwable $error): void {
    app_log('error', 'uncaught_exception', array(
        'type' => get_class($error),
        'code' => $error->getCode(),
    ));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo 'Si è verificato un errore. Riprova più tardi.';
});
