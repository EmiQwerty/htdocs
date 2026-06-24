<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

app_send_security_headers(true);
app_start_session();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

function partner_generic_error(int $status = 404): void
{
    http_response_code($status);
    unset($_SESSION['partner_authorization']);
}

function partner_load_by_session(): ?array
{
    $authorization = $_SESSION['partner_authorization'] ?? null;
    if (!is_array($authorization) || empty($authorization['id']) || empty($authorization['token_hash'])) {
        return null;
    }

    $id = validate_uuid($authorization['id']);
    $hash = normalize_text($authorization['token_hash'], 64, false);
    if ($id === null || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
        return null;
    }

    $result = supabase_rest_request('GET', 'sponsors', array(
        'id' => 'eq.' . $id,
        'authorization_token_hash' => 'eq.' . $hash,
        'select' => 'id,name,public_description,authorization_expires_at,authorization_revoked_at,authorized',
        'limit' => '1',
    ), null, true);

    if (!$result['ok'] || empty($result['data'][0]) || !is_array($result['data'][0])) {
        return null;
    }

    $partner = $result['data'][0];
    $expiresAt = isset($partner['authorization_expires_at']) ? strtotime((string) $partner['authorization_expires_at']) : false;
    if (!empty($partner['authorization_revoked_at']) || !empty($partner['authorized']) || !$expiresAt || $expiresAt < time()) {
        return null;
    }
    return $partner;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$message = '';
$partner = null;

if ($method === 'GET' && isset($_GET['token'])) {
    $limit = rate_limit('partner_token', 10, 900);
    if (empty($limit['available'])) {
        partner_generic_error(503);
    } elseif (!$limit['allowed']) {
        header('Retry-After: ' . (string) $limit['retry_after']);
        partner_generic_error(429);
    } else {
        $token = validate_authorization_token($_GET['token']);
        if ($token !== null) {
            $tokenHash = hash('sha256', $token);
            $result = supabase_rest_request('GET', 'sponsors', array(
                'authorization_token_hash' => 'eq.' . $tokenHash,
                'select' => 'id,authorization_expires_at,authorization_revoked_at,authorized',
                'limit' => '1',
            ), null, true);

            if ($result['ok'] && !empty($result['data'][0]['id'])) {
                $candidate = $result['data'][0];
                $expiresAt = isset($candidate['authorization_expires_at'])
                    ? strtotime((string) $candidate['authorization_expires_at'])
                    : false;
                if (empty($candidate['authorization_revoked_at']) && empty($candidate['authorized']) && $expiresAt && $expiresAt >= time()) {
                    session_regenerate_id(true);
                    $_SESSION['partner_authorization'] = array(
                        'id' => (string) $candidate['id'],
                        'token_hash' => $tokenHash,
                        'created_at' => time(),
                    );
                    header('Location: partner-confirm.php', true, 303);
                    exit;
                }
            }
        }
        partner_generic_error();
    }
} elseif ($method === 'POST') {
    if (!request_origin_is_same_site()) {
        partner_generic_error(403);
    } else {
        $limit = rate_limit('partner_confirm', 5, 3600);
        if (empty($limit['available'])) {
            partner_generic_error(503);
        } elseif (!$limit['allowed']) {
            header('Retry-After: ' . (string) $limit['retry_after']);
            partner_generic_error(429);
        } elseif (!csrf_is_valid($_POST['_csrf'] ?? '')) {
            partner_generic_error(403);
        } elseif (!validate_checkbox($_POST['authorization'] ?? null)) {
            $message = 'Per proseguire devi confermare l’autorizzazione.';
            $partner = partner_load_by_session();
        } else {
            $partner = partner_load_by_session();
            if ($partner !== null) {
                $id = validate_uuid($partner['id'] ?? '');
                $update = array(
                    'authorized' => true,
                    'authorized_at' => gmdate('c'),
                    'authorization_token_hash' => null,
                );
                if (PARTNER_AUDIT_TECHNICAL_HASHES) {
                    $update['authorized_ip_hash'] = client_ip_hash();
                    $update['authorized_user_agent_hash'] = hash(
                        'sha256',
                        normalize_text($_SERVER['HTTP_USER_AGENT'] ?? '', 512, false)
                    );
                }
                $result = $id === null ? array('ok' => false) : supabase_rest_request('PATCH', 'sponsors', array(
                    'id' => 'eq.' . $id,
                    'authorization_token_hash' => 'eq.' . (string) $_SESSION['partner_authorization']['token_hash'],
                    'authorized' => 'eq.false',
                ), $update, true, 'minimal');

                if (!empty($result['ok'])) {
                    unset($_SESSION['partner_authorization']);
                    csrf_rotate();
                    $message = 'Autorizzazione registrata correttamente.';
                    $partner = null;
                } else {
                    $message = 'Operazione temporaneamente non disponibile. Riprova più tardi.';
                }
            } else {
                partner_generic_error();
            }
        }
    }
} elseif ($method !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
}

if ($partner === null && $message === '' && http_response_code() < 400) {
    $partner = partner_load_by_session();
    if ($partner === null) {
        partner_generic_error();
    }
}
?><!doctype html>
<html lang="it">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    <title>Autorizzazione Partner | 6CENTO TEAM</title>
    <link rel="stylesheet" href="styles.css">
  </head>
  <body class="legal-page">
    <main class="legal-document">
      <a class="back-link" href="index.php">Torna al sito</a>
      <h1>Autorizzazione Partner</h1>

      <?php if ($message !== ''): ?>
        <div class="legal-callout"><p><?= e($message) ?></p></div>
      <?php endif; ?>

      <?php if ($partner !== null): ?>
        <p>Stai autorizzando la pubblicazione sul sito delle informazioni del Partner <strong><?= e($partner['name'] ?? '') ?></strong>.</p>
        <?php if (!empty($partner['public_description'])): ?>
          <p><?= e($partner['public_description']) ?></p>
        <?php endif; ?>
        <form method="post" action="partner-confirm.php">
          <input type="hidden" name="_csrf" value="<?= e_attr(csrf_token()) ?>">
          <label class="checkbox">
            <input type="checkbox" name="authorization" value="1" required>
            <span>Confermo di essere autorizzato e acconsento alla pubblicazione delle informazioni del Partner indicate sopra.</span>
          </label>
          <button class="button dark" type="submit">Conferma autorizzazione</button>
        </form>
      <?php elseif ($message === ''): ?>
        <p>Il collegamento non è valido, è scaduto oppure è già stato utilizzato.</p>
      <?php endif; ?>
    </main>
  </body>
</html>
