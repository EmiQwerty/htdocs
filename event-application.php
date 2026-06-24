<?php
declare(strict_types=1);

require_once __DIR__ . '/community-layout.php';

if (!community_is_authenticated()) {
    header('Location: /auth.php?mode=login', true, 302);
    exit;
}

$eventId = isset($_GET['event_id']) ? trim((string) $_GET['event_id']) : '';
if ($eventId === '' && isset($_POST['event_id'])) {
    $eventId = trim((string) $_POST['event_id']);
}

$eventResult = $eventId !== ''
    ? community_rest_request('GET', 'public_events', array(
        'select' => 'id,title,event_date,start_datetime,description,image_url,use_candidature,max_participants,candidature_deadline',
        'id' => 'eq.' . $eventId,
        'limit' => '1',
    ))
    : array('ok' => false, 'data' => array());
$event = $eventResult['ok'] && !empty($eventResult['data'][0]) && is_array($eventResult['data'][0]) ? $eventResult['data'][0] : array();

if (!$event || empty($event['use_candidature'])) {
    http_response_code(404);
    community_page_head('Evento non disponibile | 6CENTO TEAM');
    community_page_header();
    ?><main class="community-main"><section class="community-hero"><h1>Evento non disponibile</h1><p>La candidatura non è attiva per questo evento.</p><a class="community-button" href="/eventi">Torna agli eventi</a></section></main><?php
    community_page_footer();
    exit;
}

$profile = community_current_profile();
$auth = community_session_user();
$user = $auth && isset($auth['user']) && is_array($auth['user']) ? $auth['user'] : array();
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid(request_csrf_token($_POST))) {
        $error = 'Sessione scaduta. Riprova.';
    } else {
        $payload = array(
            'event_id' => $eventId,
            'applicant_user_id' => (string) ($user['id'] ?? ''),
            'first_name' => trim((string) ($_POST['first_name'] ?? '')),
            'last_name' => trim((string) ($_POST['last_name'] ?? '')),
            'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
            'phone' => trim((string) ($_POST['phone'] ?? '')) ?: null,
            'motorcycle_model' => trim((string) ($_POST['motorcycle_model'] ?? '')) ?: null,
            'instagram' => trim((string) ($_POST['instagram'] ?? '')) ?: null,
            'status' => 'PENDING',
        );

        if ($payload['first_name'] === '' || $payload['last_name'] === '' || !filter_var($payload['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Nome, cognome ed email sono obbligatori.';
        } else {
            $result = community_rest_request('POST', 'event_applications', array(), $payload, 'representation');
            if ($result['ok']) {
                $message = 'Candidatura inviata. La troverai nella tua dashboard con stato “In attesa”.';
            } else {
                $error = 'Non è stato possibile inviare la candidatura. Potrebbe essere già presente una richiesta per questo evento o il termine potrebbe essere scaduto.';
            }
        }
    }
}

community_page_head('Candidatura evento | 6CENTO TEAM', 'Invio candidatura evento 6CENTO TEAM.');
community_page_header();
?>
<main class="community-main">
  <section class="community-hero">
    <p class="eyebrow">Evento su candidatura</p>
    <h1><?= e($event['title'] ?? 'Evento') ?></h1>
    <p><?= e($event['description'] ?? 'Compila la candidatura per partecipare all’evento.') ?></p>
    <p>
      <span class="community-badge community-badge--red">Evento su candidatura</span>
      <?php if (!empty($event['max_participants'])): ?><span class="community-badge"><?= e((string) $event['max_participants']) ?> posti disponibili</span><?php endif; ?>
      <?php if (!empty($event['candidature_deadline'])): ?><span class="community-badge">Termine: <?= e(format_public_date($event['candidature_deadline'])) ?></span><?php endif; ?>
    </p>
  </section>

  <?php if ($message !== ''): ?><div class="community-alert community-alert--ok"><?= e($message) ?> <a href="/dashboard">Vai alla dashboard</a></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="community-alert community-alert--error"><?= e($error) ?></div><?php endif; ?>

  <?php if ($message === ''): ?>
  <form class="community-form" method="post" action="/event-application.php">
    <input type="hidden" name="_csrf" value="<?= e_attr(csrf_token()) ?>">
    <input type="hidden" name="event_id" value="<?= e_attr($eventId) ?>">
    <div class="community-grid">
      <label>Nome * <input name="first_name" value="<?= e_attr($profile['first_name'] ?? '') ?>" required></label>
      <label>Cognome * <input name="last_name" value="<?= e_attr($profile['last_name'] ?? '') ?>" required></label>
      <label>Email * <input type="email" name="email" value="<?= e_attr($profile['email'] ?? community_user_email()) ?>" required></label>
      <label>Telefono <input name="phone" value="<?= e_attr($profile['phone'] ?? '') ?>"></label>
      <label>Moto <input name="motorcycle_model" value="<?= e_attr($profile['motorcycle_model'] ?? '') ?>"></label>
      <label>Instagram <input name="instagram" value="<?= e_attr($profile['instagram'] ?? '') ?>"></label>
    </div>
    <div class="community-actions">
      <button class="community-button" type="submit">Invia candidatura</button>
      <a class="community-button community-button--ghost" href="/eventi">Annulla</a>
    </div>
  </form>
  <?php endif; ?>
</main>
<?php community_page_footer(); ?>
