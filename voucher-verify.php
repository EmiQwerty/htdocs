<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function voucher_verify_id($value): ?string
{
    $id = normalize_text($value, 128, false);
    return preg_match('/^[A-Za-z0-9_-]{12,128}$/', $id) ? $id : null;
}

function voucher_service_codes($value): array
{
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        $value = json_last_error() === JSON_ERROR_NONE ? $decoded : array();
    }

    if (!is_array($value)) {
        return array();
    }

    $singleItemKeys = array('service', 'servizio', 'name', 'label', 'code', 'codice', 'description', 'descrizione', 'condition', 'condizione');
    foreach ($singleItemKeys as $key) {
        if (array_key_exists($key, $value)) {
            $value = array($value);
            break;
        }
    }

    $items = array();
    foreach ($value as $itemKey => $item) {
        if (!is_array($item)) {
            continue;
        }

        $service = normalize_text(
            $item['service'] ?? $item['servizio'] ?? $item['service_name'] ?? $item['name'] ?? $item['label'] ?? '',
            120,
            false
        );
        if ($service === '' && is_string($itemKey) && !ctype_digit($itemKey)) {
            $service = normalize_text($itemKey, 120, false);
        }
        $code = normalize_text(
            $item['code'] ?? $item['codice'] ?? $item['service_code'] ?? $item['discount_code'] ?? '',
            120,
            false
        );
        $description = normalize_text(
            $item['description']
                ?? $item['descrizione']
                ?? $item['condition']
                ?? $item['condizione']
                ?? $item['discount_description']
                ?? '',
            500,
            false
        );

        if ($service === '' && $code === '' && $description === '') {
            continue;
        }

        $items[] = array(
            'service' => $service !== '' ? $service : 'Servizio',
            'code' => $code,
            'description' => $description,
        );
    }

    return array_slice($items, 0, 50);
}

function voucher_verify_render(array $view): void
{
    $status = $view['status'];
    $isFound = $status !== 'not-found';
    $title = $status === 'valid'
        ? 'Voucher autentico'
        : ($status === 'revoked' ? 'Voucher revocato' : 'Voucher non trovato');
    $symbol = $status === 'valid' ? '✓' : '×';
    $description = $status === 'valid'
        ? 'Questo voucher è autentico e corrisponde alle condizioni ufficiali registrate da 6CENTO TEAM.'
        : ($status === 'revoked'
            ? 'Questo voucher non è più valido.'
            : 'Il codice richiesto non corrisponde a un voucher pubblico verificabile.');

    if (!$isFound) {
        http_response_code(404);
    }

    ?><!doctype html>
<html lang="it">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="theme-color" content="#090909">
    <title><?= e($title) ?> | 6CENTO TEAM</title>
    <link rel="icon" href="/favicon.ico">
    <link rel="stylesheet" href="/styles.css?v=<?= e_attr((string) filemtime(__DIR__ . '/styles.css')) ?>">
  </head>
  <body class="voucher-verify-page">
    <header class="site-header">
      <a class="brand" href="/" aria-label="6CENTO TEAM home">
        <img class="brand-logo" src="/assets/logo.jpeg" alt="" width="46" height="46">
        <span><strong>6 Cento Team</strong><small>Roma Motor Community</small></span>
      </a>
      <nav class="nav-links" aria-label="Navigazione principale">
        <a href="/sponsor">Partner</a>
        <a href="/#contatti">Contatti</a>
      </nav>
    </header>

    <main class="voucher-verification">
      <section class="voucher-verification__card voucher-verification__card--<?= e_attr($status) ?>">
        <div class="voucher-verification__status" aria-hidden="true"><?= e($symbol) ?></div>
        <p class="eyebrow">Verifica ufficiale voucher</p>
        <h1><?= e($title) ?></h1>
        <p class="voucher-verification__lead"><?= e($description) ?></p>

        <?php if ($isFound): ?>
          <dl class="voucher-verification__details">
            <div><dt>Partner</dt><dd><?= e($view['partner_name']) ?></dd></div>
            <div><dt>Tipo</dt><dd><?= e($view['discount_type'] ?: 'Convenzione partner') ?></dd></div>
            <div><dt>Voucher ID</dt><dd><code><?= e($view['voucher_id']) ?></code></dd></div>
            <div><dt>Stato</dt><dd><strong><?= e($view['state_label']) ?></strong></dd></div>
          </dl>

          <?php if (!empty($view['service_codes'])): ?>
            <section class="voucher-verification__conditions" aria-labelledby="voucher-codes-title">
              <div class="voucher-verification__section-heading">
                <p>Condizioni registrate nel CRM</p>
                <h2 id="voucher-codes-title">Codici ufficiali</h2>
              </div>
              <div class="voucher-service-codes">
                <?php foreach ($view['service_codes'] as $serviceCode): ?>
                  <article class="voucher-service-code">
                    <h3><?= e($serviceCode['service']) ?></h3>
                    <code><?= e($serviceCode['code'] !== '' ? $serviceCode['code'] : 'Codice non previsto') ?></code>
                    <p><?= e($serviceCode['description'] !== '' ? $serviceCode['description'] : 'Condizione disponibile presso il partner.') ?></p>
                  </article>
                <?php endforeach; ?>
              </div>
            </section>
          <?php else: ?>
            <section class="voucher-verification__conditions" aria-labelledby="voucher-conditions-title">
              <div class="voucher-verification__section-heading">
                <p>Condizioni registrate nel CRM</p>
                <h2 id="voucher-conditions-title">Condizioni ufficiali</h2>
              </div>
              <dl class="voucher-verification__official-terms">
                <div>
                  <dt>Codice ufficiale</dt>
                  <dd><code><?= e($view['discount_code'] ?: 'Non previsto') ?></code></dd>
                </div>
                <div>
                  <dt>Condizioni ufficiali</dt>
                  <dd><?= e($view['discount_description'] ?: 'Condizioni disponibili presso il partner.') ?></dd>
                </div>
              </dl>
            </section>
          <?php endif; ?>
        <?php endif; ?>

        <aside class="voucher-verification__official">
          <img src="/assets/logo.jpeg" alt="Logo 6CENTO TEAM" width="46" height="46">
          <p>Le condizioni mostrate in questa pagina sono quelle ufficiali salvate da 6CENTO TEAM. In caso di differenze con il PDF mostrato dall’utente, fa fede questa pagina.</p>
        </aside>

        <div class="voucher-verification__actions">
          <a href="/sponsor">Scopri i partner</a>
          <a href="/">Torna alla homepage</a>
        </div>
      </section>
    </main>
  </body>
</html><?php
    exit;
}

app_send_security_headers(true);
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');

$voucherId = voucher_verify_id($_GET['voucher_id'] ?? '');
if ($voucherId === null) {
    voucher_verify_render(array('status' => 'not-found'));
}

$result = supabase_rest_request('GET', 'public_voucher_verifications', array(
    'voucher_id' => 'eq.' . $voucherId,
    'select' => 'voucher_id,partner_name,discount_type,discount_code,discount_description,discount_service_codes,voucher_status',
    'limit' => '1',
), null, false, 'representation', false);

$voucher = $result['ok'] && is_array($result['data']) && isset($result['data'][0]) && is_array($result['data'][0])
    ? $result['data'][0]
    : null;

if (!is_array($voucher)) {
    voucher_verify_render(array('status' => 'not-found'));
}

$voucherStatus = strtolower(trim((string) ($voucher['voucher_status'] ?? '')));
if ($voucherStatus === 'revoked') {
    $status = 'revoked';
    $stateLabel = 'Revocato';
} elseif ($voucherStatus === 'active') {
    $status = 'valid';
    $stateLabel = 'Attivo';
} else {
    voucher_verify_render(array('status' => 'not-found'));
}

voucher_verify_render(array(
    'status' => $status,
    'partner_name' => trim((string) ($voucher['partner_name'] ?? 'Partner 6CENTO TEAM')),
    'discount_description' => trim((string) ($voucher['discount_description'] ?? '')),
    'discount_code' => trim((string) ($voucher['discount_code'] ?? '')),
    'discount_type' => trim((string) ($voucher['discount_type'] ?? '')),
    'voucher_id' => trim((string) ($voucher['voucher_id'] ?? $voucherId)),
    'service_codes' => voucher_service_codes($voucher['discount_service_codes'] ?? array()),
    'state_label' => $stateLabel,
));
