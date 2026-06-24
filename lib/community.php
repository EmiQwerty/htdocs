<?php
declare(strict_types=1);

if (defined('COMMUNITY_BOOTSTRAPPED')) {
    return;
}
define('COMMUNITY_BOOTSTRAPPED', true);

function community_session_user(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        app_start_session();
    }

    $auth = isset($_SESSION['community_auth']) && is_array($_SESSION['community_auth'])
        ? $_SESSION['community_auth']
        : array();

    if (empty($auth['access_token']) || empty($auth['user']) || !is_array($auth['user'])) {
        return null;
    }

    $expiresAt = isset($auth['expires_at']) ? (int) $auth['expires_at'] : 0;
    if ($expiresAt > 0 && $expiresAt <= (time() + 60) && !empty($auth['refresh_token'])) {
        $refreshed = community_auth_refresh((string) $auth['refresh_token']);
        if ($refreshed['ok']) {
            community_store_auth($refreshed['data']);
            $auth = $_SESSION['community_auth'];
        }
    }

    if (!empty($auth['expires_at']) && (int) $auth['expires_at'] <= time()) {
        community_logout();
        return null;
    }

    return $auth;
}

function community_is_authenticated(): bool
{
    return community_session_user() !== null;
}

function community_user_email(): string
{
    $auth = community_session_user();
    if (!$auth) {
        return '';
    }

    $user = isset($auth['user']) && is_array($auth['user']) ? $auth['user'] : array();
    return trim((string) ($user['email'] ?? ''));
}

function community_access_token(): string
{
    $auth = community_session_user();
    return $auth ? (string) ($auth['access_token'] ?? '') : '';
}

function community_store_auth(array $payload): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        app_start_session();
    }

    $expiresIn = isset($payload['expires_in']) ? (int) $payload['expires_in'] : 3600;
    $_SESSION['community_auth'] = array(
        'access_token' => (string) ($payload['access_token'] ?? ''),
        'refresh_token' => (string) ($payload['refresh_token'] ?? ''),
        'expires_at' => time() + max(60, $expiresIn - 30),
        'user' => isset($payload['user']) && is_array($payload['user']) ? $payload['user'] : array(),
    );
}

function community_logout(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        app_start_session();
    }
    unset($_SESSION['community_auth']);
}

function community_auth_request(string $path, array $payload, ?string $bearer = null): array
{
    $url = defined('SUPABASE_URL') ? rtrim((string) SUPABASE_URL, '/') : '';
    $key = defined('SUPABASE_ANON_KEY') ? (string) SUPABASE_ANON_KEY : '';

    if ($url === '' || $key === '' || validate_http_url($url) === null || !function_exists('curl_init')) {
        return array('ok' => false, 'status' => 503, 'data' => null, 'message' => 'Servizio autenticazione non disponibile.');
    }

    $endpoint = $url . '/auth/v1/' . ltrim($path, '/');
    $headers = array(
        'apikey: ' . $key,
        'Authorization: Bearer ' . ($bearer ?: $key),
        'Accept: application/json',
        'Content-Type: application/json',
    );

    $curl = curl_init($endpoint);
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ));

    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($curl);
    curl_close($curl);

    $decoded = is_string($response) && $response !== '' ? json_decode($response, true) : array();
    if (!is_array($decoded)) {
        $decoded = array();
    }

    if ($curlError !== 0 || $status < 200 || $status >= 300) {
        $message = (string) ($decoded['msg'] ?? $decoded['message'] ?? $decoded['error_description'] ?? 'Operazione non riuscita.');
        app_log('warning', 'community_auth_failed', array('path' => $path, 'http_status' => $status, 'curl_code' => $curlError));
        return array('ok' => false, 'status' => $status ?: 503, 'data' => $decoded, 'message' => $message);
    }

    return array('ok' => true, 'status' => $status, 'data' => $decoded, 'message' => '');
}

function community_auth_sign_up(string $email, string $password): array
{
    return community_auth_request('signup', array(
        'email' => strtolower(trim($email)),
        'password' => $password,
    ));
}

function community_auth_sign_in(string $email, string $password): array
{
    return community_auth_request('token?grant_type=password', array(
        'email' => strtolower(trim($email)),
        'password' => $password,
    ));
}

function community_auth_recover(string $email): array
{
    return community_auth_request('recover', array(
        'email' => strtolower(trim($email)),
    ));
}

function community_auth_refresh(string $refreshToken): array
{
    return community_auth_request('token?grant_type=refresh_token', array(
        'refresh_token' => $refreshToken,
    ));
}

function community_rest_request(string $method, string $table, array $query = array(), ?array $body = null, string $returnMode = 'representation'): array
{
    $url = defined('SUPABASE_URL') ? (string) SUPABASE_URL : '';
    $anonKey = defined('SUPABASE_ANON_KEY') ? (string) SUPABASE_ANON_KEY : '';
    $token = community_access_token();

    if ($url === '' || $anonKey === '' || $token === '' || validate_http_url($url) === null || !function_exists('curl_init')) {
        return array('ok' => false, 'status' => 401, 'data' => null);
    }

    $allowedTables = array('profiles', 'event_applications', 'sponsors', 'public_events');
    if (!in_array($table, $allowedTables, true)) {
        return array('ok' => false, 'status' => 400, 'data' => null);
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
        'apikey: ' . $anonKey,
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
        'Content-Type: application/json',
    );
    if (in_array(strtoupper($method), array('POST', 'PATCH', 'DELETE'), true)) {
        $headers[] = 'Prefer: return=' . (in_array($returnMode, array('representation', 'minimal'), true) ? $returnMode : 'representation');
    }

    $curl = curl_init($endpoint);
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
    ));
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($curl);
    curl_close($curl);

    $decoded = is_string($response) && $response !== '' ? json_decode($response, true) : array();
    if (!is_array($decoded)) {
        $decoded = array();
    }

    if ($curlError !== 0 || $status < 200 || $status >= 300) {
        app_log('warning', 'community_rest_failed', array('table' => $table, 'method' => strtoupper($method), 'http_status' => $status, 'curl_code' => $curlError));
        return array('ok' => false, 'status' => $status ?: 503, 'data' => $decoded);
    }

    return array('ok' => true, 'status' => $status, 'data' => $decoded);
}

function community_current_profile(): array
{
    $auth = community_session_user();
    $user = $auth && isset($auth['user']) && is_array($auth['user']) ? $auth['user'] : array();
    $userId = (string) ($user['id'] ?? '');

    if ($userId === '') {
        return array();
    }

    $result = community_rest_request('GET', 'profiles', array(
        'select' => 'id,first_name,last_name,username,email,motorcycle_model,city,instagram,phone,created_at,updated_at',
        'id' => 'eq.' . $userId,
        'limit' => '1',
    ));

    if (!$result['ok'] || empty($result['data'][0]) || !is_array($result['data'][0])) {
        return array(
            'id' => $userId,
            'email' => community_user_email(),
        );
    }

    return $result['data'][0];
}

function community_profile_payload(array $source): array
{
    $fields = array('first_name', 'last_name', 'username', 'motorcycle_model', 'city', 'instagram', 'phone');
    $payload = array();
    foreach ($fields as $field) {
        $value = isset($source[$field]) ? trim((string) $source[$field]) : '';
        $payload[$field] = $value === '' ? null : $value;
    }
    return $payload;
}

function community_update_profile(array $payload): array
{
    $auth = community_session_user();
    $user = $auth && isset($auth['user']) && is_array($auth['user']) ? $auth['user'] : array();
    $userId = (string) ($user['id'] ?? '');
    if ($userId === '') {
        return array('ok' => false, 'message' => 'Accesso richiesto.');
    }

    return community_rest_request('PATCH', 'profiles', array('id' => 'eq.' . $userId), $payload, 'representation');
}

function community_status_label(string $status): string
{
    $map = array(
        'PENDING' => 'In attesa',
        'APPROVED' => 'Approvata',
        'REJECTED' => 'Rifiutata',
        'WAITLIST' => 'Lista d’attesa',
    );
    return $map[$status] ?? $status;
}

function community_public_nav_links(): array
{
    if (community_is_authenticated()) {
        return array(
            array('/', 'Home'),
            array('/eventi', 'Eventi'),
            array('/sponsor', 'Convenzioni'),
            array('/dashboard', 'Dashboard'),
            array('/profilo', 'Profilo'),
            array('/auth.php?action=logout', 'Logout'),
        );
    }

    return array(
        array('/', 'Home'),
        array('/eventi', 'Eventi'),
        array('/sponsor', 'Convenzioni'),
        array('/auth.php?mode=login', 'Login'),
        array('/auth.php?mode=register', 'Registrati'),
    );
}
