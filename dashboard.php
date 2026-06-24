<?php
declare(strict_types=1);

require_once __DIR__ . '/community-layout.php';

if (!community_is_authenticated()) {
    header('Location: /auth.php?mode=login', true, 302);
    exit;
}

$profile = community_current_profile();
$auth = community_session_user();
$user = $auth && isset($auth['user']) && is_array($auth['user']) ? $auth['user'] : array();
$userId = (string) ($user['id'] ?? '');

$applicationsResult = community_rest_request('GET', 'event_applications', array(
    'select' => 'id,event_id,first_name,last_name,email,status,created_at',
    'applicant_user_id' => 'eq.' . $userId,
    'order' => 'created_at.desc',
    'limit' => '50',
));
$applications = $applicationsResult['ok'] && is_array($applicationsResult['data']) ? $applicationsResult['data'] : array();

$eventTitles = array();
if ($applications) {
    $ids = array();
    foreach ($applications as $application) {
        if (!empty($application['event_id'])) {
            $ids[] = (string) $application['event_id'];
        }
    }
    $ids = array_values(array_unique($ids));
    if ($ids) {
        $eventsResult = community_rest_request('GET', 'public_events', array(
            'select' => 'id,title,start_datetime,event_date',
            'id' => 'in.(' . implode(',', $ids) . ')',
        ));
        if ($eventsResult['ok'] && is_array($eventsResult['data'])) {
            foreach ($eventsResult['data'] as $event) {
                if (is_array($event) && !empty($event['id'])) {
                    $eventTitles[(string) $event['id']] = $event;
                }
            }
        }
    }
}

$conventionsResult = community_rest_request('GET', 'sponsors', array(
    'select' => 'id,name,public_description,logo_url,category,city,discount_active,discount_code,discount_description,discount_type,discount_url,discount_pdf_url,membership_visibility',
    'public_visible' => 'eq.true',
    'authorized' => 'eq.true',
    'publication_status' => 'eq.Pubblicato',
    'membership_visibility' => 'in.(PUBLIC,MEMBER)',
    'order' => 'name.asc',
    'limit' => '50',
));
$conventions = $conventionsResult['ok'] && is_array($conventionsResult['data']) ? $conventionsResult['data'] : array();

community_page_head('Dashboard | 6CENTO TEAM', 'Dashboard membro 6CENTO TEAM.');
community_page_header();
?>
<main class="community-main">
  <section class="community-hero">
    <p class="eyebrow">Dashboard membro</p>
    <h1>Ciao <?= e(trim((string) ($profile['first_name'] ?? '')) ?: 'rider') ?></h1>
    <p>Il tuo spazio per profilo, candidature agli eventi e convenzioni riservate.</p>
  </section>

  <section class="community-grid" aria-label="Riepilogo dashboard">
    <article class="community-card">
      <span class="community-badge">Profilo</span>
      <h2><?= e(trim((string) (($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''))) ?: community_user_email()) ?></h2>
      <p class="community-muted"><?= e($profile['motorcycle_model'] ?? 'Moto non indicata') ?><?= !empty($profile['city']) ? ' • ' . e($profile['city']) : '' ?></p>
      <a class="community-button community-button--ghost" href="/profilo">Modifica profilo</a>
    </article>
    <article class="community-card">
      <span class="community-badge community-badge--red">Candidature</span>
      <h2><?= e((string) count($applications)) ?></h2>
      <p class="community-muted">Eventi a cui hai inviato candidatura.</p>
      <a class="community-button community-button--ghost" href="/eventi">Scopri eventi</a>
    </article>
  </section>

  <section class="community-card" aria-labelledby="applications-title">
    <h2 id="applications-title">Le mie candidature</h2>
    <?php if ($applications): ?>
      <table class="community-table">
        <thead><tr><th>Evento</th><th>Data evento</th><th>Stato</th><th>Data candidatura</th></tr></thead>
        <tbody>
          <?php foreach ($applications as $application): ?>
            <?php
              $event = $eventTitles[(string) ($application['event_id'] ?? '')] ?? array();
              $eventDate = !empty($event['start_datetime']) ? $event['start_datetime'] : ($event['event_date'] ?? '');
            ?>
            <tr>
              <td><?= e($event['title'] ?? 'Evento') ?></td>
              <td><?= e(format_public_date($eventDate) ?: 'Da confermare') ?></td>
              <td><span class="community-badge"><?= e(community_status_label((string) ($application['status'] ?? 'PENDING'))) ?></span></td>
              <td><?= e(format_public_date($application['created_at'] ?? '') ?: '') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <p class="community-muted">Non hai ancora candidature. Quando trovi un evento su candidatura, entra nella scheda evento e invia la richiesta.</p>
    <?php endif; ?>
  </section>

  <section class="community-card" aria-labelledby="conventions-title">
    <h2 id="conventions-title">Convenzioni disponibili</h2>
    <?php if ($conventions): ?>
      <div class="community-grid">
        <?php foreach ($conventions as $sponsor): ?>
          <article class="community-card">
            <span class="community-badge<?= strtoupper((string) ($sponsor['membership_visibility'] ?? 'PUBLIC')) === 'MEMBER' ? ' community-badge--red' : '' ?>"><?= strtoupper((string) ($sponsor['membership_visibility'] ?? 'PUBLIC')) === 'MEMBER' ? 'Riservato ai membri' : 'Pubblica' ?></span>
            <h3><?= e($sponsor['name'] ?? 'Partner') ?></h3>
            <p><?= e($sponsor['discount_description'] ?? $sponsor['public_description'] ?? 'Convenzione 6CENTO TEAM.') ?></p>
            <?php if (!empty($sponsor['discount_code'])): ?><p><strong>Codice:</strong> <?= e($sponsor['discount_code']) ?></p><?php endif; ?>
            <div class="community-actions">
              <?php if (!empty($sponsor['discount_url']) && is_public_http_url((string) $sponsor['discount_url'])): ?><a class="community-button" href="<?= e_url($sponsor['discount_url']) ?>" target="_blank" rel="noopener noreferrer">Apri convenzione ↗</a><?php endif; ?>
              <?php if (!empty($sponsor['id'])): ?><a class="community-button community-button--ghost" href="/sponsor/<?= e_attr(seo_slug($sponsor['name'] ?? 'partner')) ?>">Scheda partner</a><?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="community-muted">Le convenzioni saranno visibili qui appena pubblicate dal CRM.</p>
    <?php endif; ?>
  </section>
</main>
<?php community_page_footer(); ?>
