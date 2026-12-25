<?php
/**
 * The Campus Security desk (FR-24).
 *
 * Laid out as a counter would work it: the six numbers an officer needs at a glance, a
 * reference-number box because that is how a student arrives ("I'm here for MEU-LF-
 * 2026-000123"), then the queues in the order of the workflow.
 *
 * Nothing on this page shows a secret ownership clue or a private message. The queries
 * behind it (CustodyService::dashboard) never join those tables.
 *
 * Nothing here states opening hours, a building or a room either: the only thing the
 * application knows about the office is the name an administrator typed on the settings
 * page, which is what security_office_name() returns. Anything more would be invented.
 *
 * @var array $officer @var array $data @var string $ref
 */
$title = t('security.title');
$c = $data['counts'];

/** One queue, rendered as a table. */
$queue = static function (array $rows, string $heading, string $icon, string $emptyKey = 'security.no_cases') {
    ?>
    <section class="meu-dash-section">
      <div class="meu-section-head">
        <h2 class="meu-row">
          <span class="meu-tile meu-tile--sm"><?= meu_icon($icon) ?></span>
          <span><?= e($heading) ?></span>
        </h2>
      </div>
      <?php if (!$rows): ?>
        <?php /* An empty queue is the normal, good state at a lost-and-found desk, so it is
                 stated plainly rather than left as a blank space. */ ?>
        <div class="meu-note">
          <?= meu_icon('inbox') ?>
          <div><?= e(t($emptyKey)) ?></div>
        </div>
      <?php else: ?>
        <div class="meu-table-wrap">
          <table>
            <thead><tr>
              <th scope="col"><?= e(t('handover.reference')) ?></th>
              <th scope="col"><?= e(t('common.item')) ?></th>
              <th scope="col"><?= e(t('common.category')) ?></th>
              <th scope="col"><?= e(t('handover.found_at')) ?></th>
              <th scope="col"><?= e(t('security.claimant')) ?></th>
              <th scope="col"></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
              <tr>
                <?php /* The reference reads the same in both languages, so it is pinned to
                         left-to-right rather than taking the page's direction. */ ?>
                <td><code class="meu-ref" dir="ltr"><?= e((string)$r['Reference']) ?></code></td>
                <td dir="auto"><?= e((string)$r['Title']) ?></td>
                <td><?= e(ref_name($r, 'Category')) ?></td>
                <?php /* Where it was FOUND. The collection point is the security office and is
                         named on the case page, so the two are never confused here. */ ?>
                <td dir="auto"><?= e(ref_name($r, 'Location')) ?></td>
                <td dir="auto"><?= e((string)$r['Claimant_Name']) ?></td>
                <td>
                  <a class="meu-card-link"
                     href="<?= url('security/case', ['id' => (int)$r['Custody_ID']]) ?>">
                    <span><?= e(t('security.case')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
    <?php
};
?>
<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('security.title')) ?></h1>
    <p class="meu-muted" dir="auto"><?= e(t('security.subtitle', ['office' => security_office_name()])) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= url('security/history') ?>">
      <?= meu_icon('clipboard-list') ?><span><?= e(t('security.act.history')) ?></span>
    </a>
  </div>
</div>

<?php /* How a student actually arrives at the desk: with a reference number and nothing else.
         A real GET form to this same route — the controller looks the reference up and
         redirects to the case, so pressing Enter in the box opens it. */ ?>
<form class="meu-panel meu-dash-search" method="get" role="search">
  <input type="hidden" name="r" value="security">
  <label class="meu-label" for="f-ref"><?= e(t('security.search_ref')) ?></label>
  <div class="meu-toolbar">
    <div class="meu-field">
      <?= meu_icon('search') ?>
      <input type="search" id="f-ref" name="ref" dir="ltr" maxlength="40"
             placeholder="<?= e(t('security.search_ref_ph')) ?>" value="<?= e($ref) ?>" autocomplete="off">
    </div>
    <button class="meu-button" type="submit">
      <?= meu_icon('scan-search') ?><span><?= e(t('security.find')) ?></span>
    </button>
  </div>
</form>

<?php /* The six counters. Each number sits above the word it counts, so the tone of the tile
         only repeats what the label already says — four of the six have their queue in full
         further down the page, which is why none of them is a link to somewhere else. */ ?>
<div class="meu-grid meu-counters meu-sec-counters">
  <?php foreach ([
      ['security.q.awaiting',       $c['awaiting'],       'package-search', 'meu-wait'],
      ['security.q.held',           $c['held'],           'shield-check',   ''],
      ['security.q.identity_pending', $c['ready'],        'id-card',        ''],
      ['security.q.released_today', $c['released_today'], 'package-check',  'meu-good'],
      ['security.q.completed',      $c['completed'],      'circle-check',   'meu-good'],
      ['security.q.attention',      $c['attention'],      'triangle-alert', $c['attention'] > 0 ? 'meu-wait' : ''],
  ] as [$key, $n, $icon, $tone]): ?>
    <div class="meu-panel meu-counter">
      <span class="meu-tile <?= e($tone) ?>"><?= meu_icon($icon) ?></span>
      <span class="meu-row-body">
        <strong class="meu-counter-value"><?= e(num((int)$n)) ?></strong>
        <span class="meu-muted"><?= e(t($key)) ?></span>
      </span>
    </div>
  <?php endforeach; ?>
</div>

<?php
$queue($data['awaiting'], t('security.q.awaiting'), 'package-search');
/*
 * Each queue under the label that names IT.
 *
 * These were crossed. "Ready for collection" headed $data['ready'] — cases deposited but whose
 * claimant has NOT been identity-checked, which is precisely the set that is not ready — and
 * "Held by security" headed $data['identity_done'], a subset. So while one case sat received
 * and unchecked, the "Held by security" TILE read 1 while the "Held by security" TABLE directly
 * beneath it said "Nothing in this queue", and the same case was also counted as ready to hand
 * over. An officer reading the page could not tell which number to believe.
 *
 * The sets themselves were right and are untouched. The two tables are the two halves of the
 * held total, so the tile above them is now the sum of what is listed below it.
 */
$queue($data['ready'],         t('security.q.identity_pending'), 'id-card');
$queue($data['identity_done'], t('security.q.ready'), 'shield-check');
$queue($data['released_today'], t('security.q.released_today'), 'package-check');
