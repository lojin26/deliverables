<?php
$title = t('search.title');
/**
 * Search — the page the whole system is built around (FR-37 desktop restyle).
 *
 * The filter toolbar is a real GET form carrying the four filters the controller reads:
 * type, category_id, location_id and q. None of them may be renamed or dropped — the
 * bilingual partial match depends on `q` arriving under that exact name, and the
 * pagination links below rebuild the same set.
 *
 * @var array $categories @var array $locations @var array $results @var array $filters
 * @var float $timing_ms  @var int $total @var int $page @var int $pages @var int $per_page
 * @var bool  $relaxed    @var bool $capped @var int $scanned @var int $scan_limit
 * @var array $highlight  @var array $understood
 */

// The search query aliases only the English reference columns (`c.Name AS Category`), so
// the Arabic names are taken from the seeded rows this view already receives for the
// filters. ref_name() picks the right column for the current language.
$catNames = [];
foreach ($categories as $c) { $catNames[(int)$c['Category_ID']] = ref_name($c); }
$locNames = [];
foreach ($locations as $l) { $locNames[(int)$l['Location_ID']] = ref_name($l); }

$hasFilters = $filters['type'] !== '' || $filters['category_id'] !== ''
           || $filters['location_id'] !== '' || $filters['q'] !== '';

/** Keep every current filter when building a link to another page. */
$pageUrl = static function (int $n) use ($filters): string {
    $p = ['page' => $n];
    foreach (['type' => 'type', 'category_id' => 'category_id', 'location_id' => 'location_id', 'q' => 'q'] as $k => $v) {
        if ($filters[$k] !== '') { $p[$v] = $filters[$k]; }
    }
    return url('search', $p);
};

/**
 * An icon per category, so a result card is scannable at a glance.
 *
 * The same mapping the dashboard uses, and keyed the same way: on the English category
 * name, which is the stored value. Keying on the Arabic display column would break the
 * moment the interface language changed.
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

/**
 * Escape text for HTML, then wrap the words the search matched in <mark>.
 *
 * Order matters: the text is escaped FIRST and the markup is added afterwards, so a
 * report whose title contains "<script>" can never produce a tag here. Matching is done
 * on the normalised form of each word, which is why a search typed in Arabic highlights
 * the English word it actually matched.
 */
$mark = static function (string $raw, array $terms): string {
    $safe = e($raw);
    if ($terms === []) {
        return $safe;
    }
    // Split the escaped string into words and compare each word's normalised form.
    return (string)preg_replace_callback(
        '/[\p{L}\p{N}]+/u',
        static function (array $m) use ($terms): string {
            $n = MeuSearchNormalizer::normalize($m[0]);
            if ($n === '') {
                return $m[0];
            }
            foreach ($terms as $term) {
                if (str_contains($term, ' ')) {
                    continue;                       // phrases are handled word by word
                }
                if ($n === $term || (mb_strlen($term, 'UTF-8') >= 3 && str_contains($n, $term))) {
                    return '<mark>' . $m[0] . '</mark>';
                }
            }
            return $m[0];
        },
        $safe
    );
};
?>
<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('search.title')) ?></h1>
    <p class="meu-muted"><?= e(t('search.lead')) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('reports/new')) ?>">
      <?= meu_icon('file-plus-2') ?><span><?= e(t('nav.report_item')) ?></span>
    </a>
  </div>
</div>

<?php /* The filter toolbar. A real GET form: pressing Enter in the box searches, and every
         control is one of the four filters the controller reads. The hidden `r` carries the
         route, exactly as the dashboard's search bar does. */ ?>
<form class="meu-panel meu-toolbar meu-filters" method="get" role="search" aria-label="<?= e(t('search.title')) ?>">
  <input type="hidden" name="r" value="search">

  <div>
    <label class="meu-label" for="f-q"><?= e(t('search.keyword')) ?></label>
    <div class="meu-field">
      <?= meu_icon('search') ?>
      <?php /* dir="auto" so the box reads right-to-left as soon as the first Arabic
               letter is typed, and left-to-right for English, whatever the page
               language is. */ ?>
      <input type="search" id="f-q" name="q" dir="auto"
             placeholder="<?= e(t('search.keyword_ph')) ?>" maxlength="80"
             list="search-suggestions" autocomplete="off"
             aria-describedby="search-help" value="<?= e($filters['q'] ?? '') ?>">
      <?php if ($filters['q'] !== ''): ?>
        <?php /* Clearing the keyword keeps the other three filters, so the link is built
                 from them rather than from the bare route. */ ?>
        <a class="meu-icon-button meu-icon-button--quiet" href="<?= e(url('search', array_filter([
               'type' => $filters['type'], 'category_id' => $filters['category_id'],
               'location_id' => $filters['location_id'],
           ]))) ?>" aria-label="<?= e(t('search.clear_keyword')) ?>"
           title="<?= e(t('search.clear_keyword')) ?>"><?= meu_icon('x') ?></a>
      <?php endif; ?>
    </div>
    <?php /* Suggestions are the seeded category names in both languages: a short,
             public, offline list that shows the search works in either one. */ ?>
    <datalist id="search-suggestions">
      <?php foreach ($categories as $c): ?>
        <option value="<?= e((string)$c['Name']) ?>"></option>
        <?php if (!empty($c['Name_Ar'])): ?><option value="<?= e((string)$c['Name_Ar']) ?>"></option><?php endif; ?>
      <?php endforeach; ?>
    </datalist>
  </div>

  <div>
    <label class="meu-label" for="f-type"><?= e(t('search.type')) ?></label>
    <?php /* The option values stay English because that is how reports.Report_Type is stored. */ ?>
    <div class="meu-field">
      <?= meu_icon('filter') ?>
      <select id="f-type" name="type">
        <option value=""><?= e(t('common.any')) ?></option>
        <option value="Lost"  <?= ($filters['type'] ?? '') === 'Lost' ? 'selected' : '' ?>><?= e(t('type.Lost')) ?></option>
        <option value="Found" <?= ($filters['type'] ?? '') === 'Found' ? 'selected' : '' ?>><?= e(t('type.Found')) ?></option>
      </select>
    </div>
  </div>

  <div>
    <label class="meu-label" for="f-category"><?= e(t('common.category')) ?></label>
    <div class="meu-field">
      <?= meu_icon('package-search') ?>
      <select id="f-category" name="category_id"><option value=""><?= e(t('common.any')) ?></option>
        <?php foreach ($categories as $c): ?><option value="<?= (int)$c['Category_ID'] ?>" <?= ($filters['category_id'] ?? '') == $c['Category_ID'] ? 'selected' : '' ?>><?= e(ref_name($c)) ?></option><?php endforeach; ?>
      </select>
    </div>
  </div>

  <div>
    <label class="meu-label" for="f-location"><?= e(t('common.location')) ?></label>
    <div class="meu-field">
      <?= meu_icon('map-pin') ?>
      <select id="f-location" name="location_id"><option value=""><?= e(t('common.any')) ?></option>
        <?php foreach ($locations as $l): ?><option value="<?= (int)$l['Location_ID'] ?>" <?= ($filters['location_id'] ?? '') == $l['Location_ID'] ? 'selected' : '' ?>><?= e(ref_name($l)) ?></option><?php endforeach; ?>
      </select>
    </div>
  </div>

  <?php /* meu-filters (styles.css) sizes each labelled block and keeps this button group
           at its natural width, the same shape the security history filters use. */ ?>
  <div class="meu-tools">
    <button class="meu-button" type="submit">
      <?= meu_icon('search') ?><span><?= e(t('search.go')) ?></span>
    </button>
    <?php if ($hasFilters): ?>
      <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
        <?= meu_icon('rotate-ccw') ?><span><?= e(t('search.reset')) ?></span>
      </a>
    <?php endif; ?>
  </div>

  <?php /* w-100 puts the help on its own line under the toolbar. It stays inside the form
           and keeps the id that the keyword box points at with aria-describedby. */ ?>
  <p class="meu-help w-100 mb-0" id="search-help"><?= e(t('search.help')) ?></p>
</form>

<div class="meu-section-head">
  <h2><?= e(t('search.results_heading')) ?></h2>
  <?php /* The count and the measured time, kept from the previous page: the search
           performance test reads this figure and a marker asks about it. */ ?>
  <p class="meu-muted mb-0" aria-live="polite">
    <?= e(t('search.results_count', ['count' => num($total), 'ms' => number_format($timing_ms, 1)])) ?>
    <?php if ($pages > 1): ?>
      <span><?= e(t('search.page_of', ['page' => num($page), 'pages' => num($pages)])) ?></span>
    <?php endif; ?>
  </p>
</div>

<?php /* Show how the query was read, including any spelling the search corrected. This
         is what makes a cross-language result understandable rather than surprising. */ ?>
<?php $corrections = array_values(array_filter($understood, static fn($u) => !empty($u['corrected']))); ?>
<?php if ($corrections || $relaxed || $capped): ?>
  <div class="meu-stack mb-4">
    <?php if ($corrections): ?>
      <div class="meu-note">
        <?= meu_icon('info') ?>
        <div>
          <strong><?= e(t('search.corrected')) ?></strong>
          <p class="meu-muted mb-0">
            <?php foreach ($corrections as $c): ?>
              <span dir="auto"><code dir="auto"><?= e($c['label']) ?></code> <?= meu_icon('arrow-right', 'meu-directional') ?> <strong dir="auto"><?= e($c['corrected']) ?></strong></span>
            <?php endforeach; ?>
          </p>
        </div>
      </div>
    <?php endif; ?>
    <?php if ($relaxed): ?>
      <div class="meu-note">
        <?= meu_icon('triangle-alert') ?>
        <div><?= e(t('search.relaxed')) ?></div>
      </div>
    <?php endif; ?>
    <?php if ($capped): ?>
      <div class="meu-note">
        <?= meu_icon('triangle-alert') ?>
        <div><?= e(t('search.capped_scan', ['n' => num($scan_limit)])) ?></div>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if (!$results): ?>
  <?php /* The empty state is a real state: it says why nothing matched and offers both
           ways out — widen the search, or file the report yourself. */ ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div class="meu-row-body">
      <strong><?= e(t('search.empty_title')) ?></strong>
      <p class="meu-muted"><?= e(t('search.empty_text')) ?></p>
      <?php if ($filters['q'] !== ''): ?>
        <p class="meu-muted"><?= e(t('search.empty_tips')) ?></p>
      <?php endif; ?>
      <div class="meu-tools">
        <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
          <?= meu_icon('rotate-ccw') ?><span><?= e(t('search.clear')) ?></span>
        </a>
        <a class="meu-button" href="<?= e(url('reports/new')) ?>">
          <?= meu_icon('file-plus-2') ?><span><?= e(t('nav.report_item')) ?></span>
        </a>
      </div>
    </div>
  </div>
<?php else: ?>
  <div class="meu-report-grid">
    <?php foreach ($results as $r): ?>
      <?php $isLost = $r['Report_Type'] === 'Lost'; ?>
      <article class="meu-panel meu-card">
        <div class="meu-card-head">
          <span class="meu-tile"><?= meu_icon($categoryIcon($r['Category'] ?? null)) ?></span>
          <div class="meu-row-body">
            <?php /* dir="auto" on everything the reporter typed: an English title inside an
                     Arabic page (or the reverse) otherwise shows its punctuation on the wrong
                     side. The browser takes the direction from the text itself.
                     $mark() has already escaped the text and may only add <mark>. */ ?>
            <h3 class="meu-card-title" dir="auto"><?= $mark((string)$r['Title'], $highlight) ?></h3>
            <span class="meu-card-meta">
              <?= meu_icon('map-pin') ?>
              <?php /* Building codes such as M1 must stay readable in an Arabic sentence,
                       so the whole line takes its own direction from its content. */ ?>
              <span dir="auto"><?= e($catNames[(int)$r['Category_ID']] ?? ref_name($r, 'Category')) ?>
                &middot; <?= e($locNames[(int)$r['Location_ID']] ?? ref_name($r, 'Location')) ?></span>
            </span>
          </div>
          <?php /* The status word carries the meaning; the colour only repeats it. */ ?>
          <span class="meu-badge <?= $isLost ? '' : 'meu-good' ?>">
            <?= e(t('type.' . $r['Report_Type'])) ?>
          </span>
        </div>

        <?php /* A found item often carries a photograph that only a verified claimant may
                 see. Saying so is better than an empty space: a searcher can tell the
                 evidence exists without being shown it. */ ?>
        <?php if (!empty($r['_hidden_image'])): ?>
          <div class="meu-note">
            <?= meu_icon('lock-keyhole') ?>
            <div class="meu-row-body">
              <strong><?= e(t('card.protected_image')) ?></strong>
              <p class="meu-muted mb-0"><?= e(t('card.protected_image_help')) ?></p>
            </div>
          </div>
        <?php endif; ?>

        <p class="meu-muted mb-0" dir="auto"><?= $mark(mb_strimwidth((string)$r['Description'], 0, 120, '…'), $highlight) ?></p>

        <?php /* The response counter is shown ONLY to the person whose report it is.
                 To anyone else, how many people are interested is not their business
                 and is a nudge towards a race. */ ?>
        <?php if ((!empty($r['_is_mine']) && (int)$r['_responses'] > 0) || !empty($r['_my_response'])): ?>
          <div class="meu-tools">
            <?php if (!empty($r['_is_mine']) && (int)$r['_responses'] > 0): ?>
              <span class="meu-badge meu-wait"><?= e(t('card.responses', ['n' => num((int)$r['_responses'])])) ?></span>
            <?php endif; ?>
            <?php if (!empty($r['_my_response'])): ?>
              <span class="meu-badge"><?= e(t('respond.status.' . $r['_my_response']['Status'])) ?></span>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="meu-card-foot">
          <span class="meu-card-meta">
            <?= meu_icon('clock-3') ?>
            <span><?= e(t('card.reported_on', ['date' => local_time($r['Created_At'], 'Y-m-d')])) ?></span>
          </span>
          <a class="meu-card-link" href="<?= e(url('reports/view', ['id' => (int)$r['Report_ID']])) ?>">
            <span><?= e(t('search.view')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
          </a>
        </div>

        <?php /* Contextual actions. The button a person sees depends on whose report it
                 is, which direction it points, and whether they have already answered —
                 the same decision the report page makes, so the two never disagree. */ ?>
        <?php if (!empty($r['_is_mine'])): ?>
          <a href="<?= e(url('reports/responses', ['id' => (int)$r['Report_ID']])) ?>"
             class="meu-button meu-button--soft">
            <?= meu_icon('message-square-text') ?><span><?= e(t('respond.count', ['n' => num((int)$r['_responses'])])) ?></span>
          </a>
        <?php elseif (empty($r['_my_response'])): ?>
          <?php /* The form itself lives on the report page, so this link opens it there
                   rather than duplicating a file upload inside a results card. */ ?>
          <a href="<?= e(url('reports/view', ['id' => (int)$r['Report_ID']])) ?>"
             class="meu-button meu-button--soft">
            <?= meu_icon($r['Report_Type'] === 'Lost' ? 'package-check' : 'hand-heart') ?>
            <span><?= e($r['Report_Type'] === 'Lost' ? t('respond.found_it') : t('respond.mine')) ?></span>
          </a>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($pages > 1): ?>
  <?php /* The same page window as before — a short run of links around the current page,
           each one rebuilt with every active filter. A disabled end is a <span>, so it is
           neither focusable nor a link to nowhere. */ ?>
  <nav class="meu-toolbar justify-content-center mt-4" aria-label="<?= e(t('search.pagination')) ?>">
    <?php if ($page <= 1): ?>
      <span class="meu-button meu-button--soft" aria-disabled="true">
        <?= meu_icon('chevron-left', 'meu-directional') ?><span><?= e(t('search.previous')) ?></span>
      </span>
    <?php else: ?>
      <a class="meu-button meu-button--soft" href="<?= e($pageUrl($page - 1)) ?>">
        <?= meu_icon('chevron-left', 'meu-directional') ?><span><?= e(t('search.previous')) ?></span>
      </a>
    <?php endif; ?>

    <?php
    // A short window around the current page, so a thousand results do not print a
    // thousand links.
    $from = max(1, $page - 2);
    $to = min($pages, $page + 2);
    if ($from > 1): ?>
      <a class="meu-icon-button" href="<?= e($pageUrl(1)) ?>"><?= e(num(1)) ?></a>
      <?php if ($from > 2): ?><span class="meu-muted" aria-hidden="true">…</span><?php endif; ?>
    <?php endif; ?>
    <?php for ($i = $from; $i <= $to; $i++): ?>
      <?php if ($i === $page): ?>
        <a class="meu-button" href="<?= e($pageUrl($i)) ?>" aria-current="page"><?= e(num($i)) ?></a>
      <?php else: ?>
        <a class="meu-icon-button" href="<?= e($pageUrl($i)) ?>"><?= e(num($i)) ?></a>
      <?php endif; ?>
    <?php endfor; ?>
    <?php if ($to < $pages): ?>
      <?php if ($to < $pages - 1): ?><span class="meu-muted" aria-hidden="true">…</span><?php endif; ?>
      <a class="meu-icon-button" href="<?= e($pageUrl($pages)) ?>"><?= e(num($pages)) ?></a>
    <?php endif; ?>

    <?php if ($page >= $pages): ?>
      <span class="meu-button meu-button--soft" aria-disabled="true">
        <span><?= e(t('search.next')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
      </span>
    <?php else: ?>
      <a class="meu-button meu-button--soft" href="<?= e($pageUrl($page + 1)) ?>">
        <span><?= e(t('search.next')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
      </a>
    <?php endif; ?>
  </nav>
<?php endif; ?>
