<?php
declare(strict_types=1);

require_once __DIR__ . '/community-layout.php';

if (!community_is_authenticated()) {
    header('Location: /auth.php?mode=login', true, 302);
    exit;
}

$profile = community_current_profile();
$message = isset($_GET['welcome']) ? 'Benvenuto nel 6CENTO TEAM. Completa il tuo profilo per candidature e convenzioni.' : '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid(request_csrf_token($_POST))) {
        $error = 'Sessione scaduta. Riprova.';
    } else {
        $payload = community_profile_payload($_POST);
        $result = community_update_profile($payload);
        if ($result['ok']) {
            $message = 'Profilo aggiornato.';
            $profile = community_current_profile();
        } else {
            $error = 'Non è stato possibile salvare il profilo.';
        }
    }
}

community_page_head('Profilo | 6CENTO TEAM', 'Profilo personale community 6CENTO TEAM.');
community_page_header();
?>
<main class="community-main">
  <section class="community-hero">
    <p class="eyebrow">Profilo membro</p>
    <h1>Il tuo garage</h1>
    <p>Questi dati vengono usati per la tua area personale e per precompilare le candidature agli eventi.</p>
  </section>

  <?php if ($message !== ''): ?><div class="community-alert community-alert--ok"><?= e($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="community-alert community-alert--error"><?= e($error) ?></div><?php endif; ?>

  <form class="community-form" method="post" action="/profilo">
    <input type="hidden" name="_csrf" value="<?= e_attr(csrf_token()) ?>">
    <label>Email
      <input type="email" value="<?= e_attr($profile['email'] ?? community_user_email()) ?>" readonly>
      <small>L’email di accesso è gestita da Supabase Auth.</small>
    </label>
    <div class="community-grid">
      <label>Nome <input name="first_name" value="<?= e_attr($profile['first_name'] ?? '') ?>" autocomplete="given-name"></label>
      <label>Cognome <input name="last_name" value="<?= e_attr($profile['last_name'] ?? '') ?>" autocomplete="family-name"></label>
      <label>Username <input name="username" value="<?= e_attr($profile['username'] ?? '') ?>" autocomplete="nickname"></label>
      <label>Telefono <input name="phone" value="<?= e_attr($profile['phone'] ?? '') ?>" autocomplete="tel"></label>
      <label>Moto <input name="motorcycle_model" value="<?= e_attr($profile['motorcycle_model'] ?? '') ?>" placeholder="Es. Yamaha MT-07"></label>
      <label>Città <input name="city" value="<?= e_attr($profile['city'] ?? '') ?>" autocomplete="address-level2"></label>
      <label>Instagram <input name="instagram" value="<?= e_attr($profile['instagram'] ?? '') ?>" placeholder="@username"></label>
    </div>
    <div class="community-actions">
      <button class="community-button" type="submit">Salva profilo</button>
      <a class="community-button community-button--ghost" href="/dashboard">Vai alla dashboard</a>
    </div>
  </form>
</main>
<?php community_page_footer(); ?>
