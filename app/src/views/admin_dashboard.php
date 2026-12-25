<?php
/**
 * The administrator dashboard (FR-18..FR-22), in the desktop kit.
 *
 * Re-dressed, not re-scoped: the same four counters and the same seven destinations as before.
 *
 * The counters are deliberately NOT links. Each one is a total across the whole installation
 * and no single screen lists exactly that set, so a link would have to invent a destination —
 * the one thing the brief forbids. The seven real destinations are the cards below, and every
 * one of them is a route that already exists in src/routes.php.
 *
 * Icons come from the local Lucide sprite through meu_icon(), never from an emoji: an emoji
 * renders as an empty box wherever no emoji font is installed, which includes most lab PCs.
 * None of the ids used here is directional, so the same markup is correct in Arabic.
 *
 * @var array $stats
 */
$title = t('admin.title');

/** Counter tiles: the key in $stats, its label key, and the icon that stands for it. */
$counters = [
    ['users',         'admin.stat_users',    'users-round'],
    ['reports',       'admin.stat_reports',  'clipboard-list'],
    ['verified',      'admin.stat_verified', 'badge-check'],
    ['open_disputes', 'admin.stat_disputes', 'landmark'],
];

/** The administration areas: route, icon, heading key, description key. */
$areas = [
    ['admin/users',    'users-round',    'admin.manage_users',     'admin.dash_users_desc'],
    ['admin/reports',  'clipboard-list', 'admin.monitor_reports',  'admin.dash_reports_desc'],
    ['admin/disputes', 'landmark',       'admin.resolve_disputes', 'admin.dash_disputes_desc'],
    ['admin/activity', 'notebook-tabs',  'admin.activity_log',     'admin.dash_activity_desc'],
    // Reported interactions. An officer or a student can flag a response or a chat message;
    // this is where those land.
    ['admin/abuse',    'triangle-alert', 'abuse.admin_title',      'admin.dash_abuse_desc'],
    // The Campus Security office name and collection instructions. They are settings rather
    // than constants because they are facts about the university that the university must be
    // able to correct without a developer.
    ['admin/settings', 'settings',       'admin.settings',         'admin.dash_settings_desc'],
    // An administrator can also work the security desk — they grant the role and must be able
    // to unstick a case. An officer sees only this page, not the rest.
    ['security',       'shield-check',   'security.title',         'admin.dash_security_desc'],
];
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('admin.title')) ?></h1>
    <p class="meu-muted"><?= e(t('admin.dash_lead')) ?></p>
  </div>
</div>

<div class="meu-dash-section">
  <div class="meu-grid meu-counters">
    <?php foreach ($counters as [$key, $label, $icon]): ?>
      <div class="meu-panel meu-counter">
        <span class="meu-tile"><?= meu_icon($icon) ?></span>
        <span class="meu-row-body">
          <strong class="meu-counter-value"><?= e(num((int)($stats[$key] ?? 0))) ?></strong>
          <span class="meu-muted"><?= e(t($label)) ?></span>
        </span>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<section class="meu-dash-section">
  <div class="meu-section-head">
    <h2><?= e(t('admin.dash_sections')) ?></h2>
  </div>

  <div class="meu-grid">
    <?php foreach ($areas as [$route, $icon, $heading, $desc]): ?>
      <a class="meu-panel meu-row meu-admin-link" href="<?= e(url($route)) ?>">
        <span class="meu-tile"><?= meu_icon($icon) ?></span>
        <span class="meu-row-body">
          <strong class="meu-card-title"><?= e(t($heading)) ?></strong>
          <span class="meu-muted"><?= e(t($desc)) ?></span>
        </span>
        <?= meu_icon('chevron-right', 'meu-directional') ?>
      </a>
    <?php endforeach; ?>
  </div>
</section>
