<?php
/** @var array $reports */
$title = t('myreports.title');

/* Report statuses are stored in English (Table 5.2) and translated only for display,
   so the raw value is what the pill's tone is chosen from. Anything added to the
   CHECK constraint later falls through to the neutral tone rather than losing its pill. */
$chipTone = static fn (string $status): string => match ($status) {
    'Active'    => '',
    'Matched'   => 'meu-wait',
    'Completed' => 'meu-good',
    default     => '',
};

/**
 * An icon per category, the same mapping the dashboard and the search results use, keyed
 * on the English category name because that is the stored value.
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
?>
<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('myreports.title')) ?></h1>
    <p class="meu-muted"><?= e(t('myreports.lead')) ?></p>
  </div>
  <div class="meu-tools">
    <?php if ($reports): ?>
      <span class="meu-badge"><?= e(t('myreports.count', ['n' => num(count($reports))])) ?></span>
    <?php endif; ?>
    <a class="meu-button" href="<?= e(url('reports/new')) ?>">
      <?= meu_icon('file-plus-2') ?><span><?= e(t('nav.report_item')) ?></span>
    </a>
  </div>
</div>

<?php if (!$reports): ?>
  <?php /* The empty state is a real state: a new account has filed nothing, and the page
           says so and offers the one thing to do next. */ ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div class="meu-row-body">
      <strong><?= e(t('myreports.empty_title')) ?></strong>
      <p class="meu-muted"><?= e(t('myreports.empty_text')) ?></p>
      <div class="meu-tools">
        <a class="meu-button" href="<?= e(url('reports/new')) ?>">
          <?= meu_icon('file-plus-2') ?><span><?= e(t('myreports.empty_action')) ?></span>
        </a>
      </div>
    </div>
  </div>
<?php else: ?>
  <div class="meu-report-grid">
    <?php foreach ($reports as $r): ?>
      <?php /* The whole card stays one link to the report, as the list rows were, so the
               "details" affordance inside it is a span rather than a nested anchor. */ ?>
      <a class="meu-panel meu-card" href="<?= e(url('reports/view', ['id' => (int)$r['Report_ID']])) ?>">
        <div class="meu-card-head">
          <span class="meu-tile"><?= meu_icon($categoryIcon($r['Category'] ?? null)) ?></span>
          <div class="meu-row-body">
            <span class="meu-card-title" dir="auto"><?= e($r['Title']) ?></span>
            <?php /* ref_name() shows the Arabic column of the seeded category and campus
                     location when the interface is Arabic, and the English one otherwise.
                     dir="auto" keeps a building code such as M1 readable in Arabic. */ ?>
            <span class="meu-card-meta">
              <?= meu_icon('map-pin') ?>
              <span dir="auto"><?= e(ref_name($r, 'Category')) ?> &middot; <?= e(ref_name($r, 'Location')) ?></span>
            </span>
          </div>
          <span class="meu-badge <?= $r['Report_Type'] === 'Lost' ? '' : 'meu-good' ?>">
            <?= e(t('type.' . $r['Report_Type'])) ?>
          </span>
        </div>

        <div class="meu-card-foot">
          <?php /* The status word carries the meaning; the tone only repeats it. */ ?>
          <span class="meu-badge <?= e($chipTone((string)$r['Status'])) ?>">
            <span class="visually-hidden"><?= e(t('common.status')) ?></span><?= e(t('status.' . $r['Status'])) ?>
          </span>
          <span class="meu-card-link">
            <span><?= e(t('common.details')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
          </span>
        </div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
