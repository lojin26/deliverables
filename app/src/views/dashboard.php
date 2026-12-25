<?php
/**
 * The dashboard — the workspace home (FR-37).
 *
 * Laid out to match reference/home.png: a page heading with the two primary actions, the
 * search bar, then the latest reports as cards three across (four on a wide desktop, which
 * meu.css does at 105rem without anything here changing).
 *
 * The counters the previous dashboard showed are kept, below the cards. They are genuinely
 * useful — "you have 2 matches waiting" is actionable — but they are not what somebody opens
 * this page to do, and the reference puts the listings first.
 *
 * @var array $counts
 * @var array $latest  The six most recent open reports. Public card fields only; the clue and
 *                     any protected photograph were never selected.
 */
$welcome = t('dash.welcome', ['name' => current_user()['Full_Name']]);
$title   = $welcome;

/**
 * An icon per category, so a card is scannable at a glance.
 *
 * Keyed by the English category name, which is the stored value — the Arabic name is a display
 * column, so keying on it would break the moment the interface language changed. An unknown
 * category falls back to a neutral box rather than to nothing.
 */
$categoryIcon = static function (?string $category): string {
    return match ($category) {
        'Electronics'    => 'laptop',
        'Bags'           => 'backpack',
        'Books'          => 'book-open',
        'Keys'           => 'key-round',
        'Cards & IDs'    => 'id-card',
        'Clothing'       => 'umbrella',
        'Accessories'    => 'watch',
        default          => 'package-search',
    };
};

$counters = [
    ['dash.active_reports', (int)($counts['active'] ?? 0),     'package-search', 'search'],
    ['dash.my_reports',     (int)($counts['my_reports'] ?? 0), 'clipboard-list', 'reports/mine'],
    ['dash.my_matches',     (int)($counts['my_matches'] ?? 0), 'package-check',  'matches/mine'],
    ['dash.unread',         (int)($counts['unread'] ?? 0),     'message-circle', 'matches/mine'],
];
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('app.name')) ?></h1>
    <p class="meu-muted"><?= e(t('dash.lead')) ?></p>
  </div>
  <div class="meu-tools">
    <?php /* The two things somebody comes here to do. Both are real routes; the report form
             asks which kind it is, so these are entry points rather than two different forms. */ ?>
    <a class="meu-button" href="<?= e(url('reports/new', ['type' => 'Lost'])) ?>">
      <?= meu_icon('scan-search') ?><span><?= e(t('desk.lost_something')) ?></span>
    </a>
    <a class="meu-button meu-button--soft" href="<?= e(url('reports/new', ['type' => 'Found'])) ?>">
      <?= meu_icon('package-check') ?><span><?= e(t('desk.found_something')) ?></span>
    </a>
  </div>
</div>

<?php /* A real GET form to the real search route: the toolbar is not decoration, and pressing
         Enter in the box searches. Filters live on the search page itself, where the whole set
         is visible; this button is a link to them rather than a second copy. */ ?>
<form class="meu-panel meu-toolbar meu-dash-search" method="get" action="<?= e(base_path()) ?>">
  <input type="hidden" name="r" value="search">
  <div class="meu-field">
    <?= meu_icon('search') ?>
    <label class="visually-hidden" for="dash-q"><?= e(t('search.keyword')) ?></label>
    <input id="dash-q" name="q" type="search" dir="auto"
           placeholder="<?= e(t('desk.search_placeholder')) ?>">
  </div>
  <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
    <?= meu_icon('sliders-horizontal') ?><span><?= e(t('desk.filters')) ?></span>
  </a>
  <button class="meu-button" type="submit"><?= e(t('search.go')) ?></button>
</form>

<section class="meu-dash-section">
  <div class="meu-section-head">
    <h2><?= e(t('desk.latest')) ?></h2>
    <a class="meu-card-link" href="<?= e(url('search')) ?>">
      <span><?= e(t('desk.view_all')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
    </a>
  </div>

  <?php if (!$latest): ?>
    <?php /* The empty state is a real state, not an oversight: a new installation has no
             reports, and the page must say so and offer the way out. */ ?>
    <div class="meu-note">
      <?= meu_icon('inbox') ?>
      <div>
        <strong><?= e(t('dash.empty_title')) ?></strong>
        <p class="meu-muted mb-0"><?= e(t('dash.empty_text')) ?></p>
      </div>
    </div>
  <?php else: ?>
    <div class="meu-report-grid">
      <?php foreach ($latest as $r): ?>
        <?php
        $isLost = ($r['Report_Type'] ?? '') === 'Lost';
        $loc    = ref_name($r, 'Location');
        $cat    = ref_name($r, 'Category');
        ?>
        <article class="meu-panel meu-card">
          <div class="meu-card-head">
            <span class="meu-tile"><?= meu_icon($categoryIcon($r['Category'] ?? null)) ?></span>
            <div class="meu-row-body">
              <span class="meu-card-title" dir="auto"><?= e($r['Title']) ?></span>
              <span class="meu-card-meta">
                <?= meu_icon('map-pin') ?>
                <?php /* Building codes such as M1 must stay readable in an Arabic sentence,
                         so the whole line takes its own direction from its content. */ ?>
                <span dir="auto"><?= e($loc) ?></span>
              </span>
            </div>
            <?php /* The status word carries the meaning; the colour only repeats it. */ ?>
            <span class="meu-badge <?= $isLost ? '' : 'meu-good' ?>">
              <?= e(t('type.' . ($r['Report_Type'] ?? 'Lost'))) ?>
            </span>
          </div>

          <div class="meu-card-foot">
            <span class="meu-card-meta">
              <?= meu_icon('clock-3') ?>
              <span><?= e($cat) ?></span>
            </span>
            <a class="meu-card-link" href="<?= e(url('reports/view', ['id' => (int)$r['Report_ID']])) ?>">
              <span><?= e(t('desk.details')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
            </a>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="meu-dash-section">
  <h2 class="visually-hidden"><?= e($welcome) ?></h2>
  <div class="meu-grid meu-counters">
    <?php foreach ($counters as [$key, $n, $icon, $route]): ?>
      <a class="meu-panel meu-counter" href="<?= e(url($route)) ?>">
        <span class="meu-tile"><?= meu_icon($icon) ?></span>
        <span class="meu-row-body">
          <strong class="meu-counter-value"><?= e(num($n)) ?></strong>
          <span class="meu-muted"><?= e(t($key)) ?></span>
        </span>
      </a>
    <?php endforeach; ?>
  </div>
</section>
