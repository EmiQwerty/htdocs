<?php
declare(strict_types=1);

require_once __DIR__ . '/community-layout.php';

$mode = isset($_GET['mode']) ? (string) $_GET['mode'] : 'login';
$mode = in_array($mode, array('login', 'register', 'recover'), true) ? $mode : 'login';
$message = '';
$error = '';

if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    community_logout();
    header('Location: /?logout=1', true, 302);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid(request_csrf_token($_POST))) {
        $error = 'Sessione scaduta. Riprova.';
    } else {
        $mode = isset($_POST['mode']) ? (string) $_POST['mode'] : $mode;
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Inserisci una email valida.';
        } elseif ($mode !== 'recover' && strlen($password) < 8) {
            $error = 'La password deve contenere almeno 8 caratteri.';
        } elseif ($mode === 'register') {
            $result = community_auth_sign_up($email, $password);
            if ($result['ok']) {
                if (!empty($result['data']['access_token'])) {
                    community_store_auth($result['data']);
                    header('Location: /profilo?welcome=1', true, 302);
                    exit;
                }
                $message = 'Registrazione ricevuta. Controlla la tua email se Supabase richiede la conferma.';
            } else {
                $error = 'Registrazione non riuscita: ' . $result['message'];
            }
        } elseif ($mode === 'recover') {
            $result = community_auth_recover($email);
            $message = $result['ok']
                ? 'Se l’email è registrata, riceverai le istruzioni di recupero password.'
                : 'Non è stato possibile inviare il recupero password. Riprova più tardi.';
        } else {
            $result = community_auth_sign_in($email, $password);
            if ($result['ok'] && !empty($result['data']['access_token'])) {
                community_store_auth($result['data']);
                header('Location: /dashboard', true, 302);
                exit;
            }
            $error = 'Login non riuscito: ' . ($result['message'] ?: 'controlla email e password.');
        }
    }
}

$title = $mode === 'register' ? 'Registrati | 6CENTO TEAM' : ($mode === 'recover' ? 'Recupero password | 6CENTO TEAM' : 'Login | 6CENTO TEAM');
community_page_head($title, 'Accesso community 6CENTO TEAM.');
community_page_header();
?>
<main class="community-main">
  <section class="community-hero">
    <p class="eyebrow">Community access</p>
    <h1><?= e($mode === 'register' ? 'Registrati' : ($mode === 'recover' ? 'Recupero password' : 'Login')) ?></h1>
    <p>Accedi alla community per gestire il profilo, candidarti agli eventi e vedere le convenzioni riservate ai membri.</p>
  </section>

  <?php if ($message !== ''): ?><div class="community-alert community-alert--ok"><?= e($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="community-alert community-alert--error"><?= e($error) ?></div><?php endif; ?>

  <form class="community-form" method="post" action="/auth.php">
    <input type="hidden" name="_csrf" value="<?= e_attr(csrf_token()) ?>">
    <input type="hidden" name="mode" value="<?= e_attr($mode) ?>">
    <label>Email
      <input type="email" name="email" autocomplete="email" required>
    </label>
    <?php if ($mode !== 'recover'): ?>
      <label>Password
        <input type="password" name="password" autocomplete="<?= $mode === 'register' ? 'new-password' : 'current-password' ?>" minlength="8" required>
      </label>
    <?php endif; ?>
    <div class="community-actions">
      <button class="community-button" type="submit"><?= e($mode === 'register' ? 'Crea account' : ($mode === 'recover' ? 'Invia recupero' : 'Entra')) ?></button>
      <?php if ($mode !== 'login'): ?><a class="community-button community-button--ghost" href="/auth.php?mode=login">Ho già un account</a><?php endif; ?>
      <?php if ($mode !== 'register'): ?><a class="community-button community-button--ghost" href="/auth.php?mode=register">Registrati</a><?php endif; ?>
      <?php if ($mode !== 'recover'): ?><a class="community-button community-button--ghost" href="/auth.php?mode=recover">Password dimenticata?</a><?php endif; ?>
    </div>
    <?php if ($mode === 'register'): ?>
      <small>Creando un account accetti i <a href="/termini.html">Termini</a> e confermi di aver letto la <a href="/privacy.html">Privacy Policy</a>. Il profilo viene creato automaticamente da Supabase tramite trigger CRM.</small>
    <?php endif; ?>
  </form>
</main>
<?php community_page_footer(); ?>
