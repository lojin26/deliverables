<?php
/**
 * Monitor reports (FR-19), in the desktop kit.
 *
 * A read-only listing: it carries no action, and it shows only the public columns the
 * administrator needs for monitoring. The secret ownership clue and any protected photograph
 * were never selected by the controller and are not surfaced here.
 *
 * The campus location column is where the item was reported — not where it is collected.
 * The collection point is always the Campus Security desk, and that is stated on the report
 * itself, so this table does not repeat it under a heading that could be mistaken for it.
 *
 * @var array $reports
 */
$title = t('admin.monitor_reports');
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('admin.monitor_reports')) ?></h1>
    <p class="meu-muted"><?= e(t('admin.reports_lead')) ?></p>
  </div>
  <div class="meu-tools">
    <span class="meu-badge">
      <?= meu_icon('clipboard-list') ?><?= e(t('admin.reports_total', ['n' => num(count($reports))])) ?>
    </span>
    <a class="meu-button meu-button--soft" href="<?= e(url('admin')) ?>">
      <?= meu_icon('chevron-left', 'meu-directional') ?><span><?= e(t('admin.title')) ?></span>
    </a>
  </div>
</div>

<?php if (!$reports): ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div><strong><?= e(t('admin.reports_empty')) ?></strong></div>
  </div>
<?php else: ?>
  <?php /* The wrapper scrolls, so a wide table never pushes the page sideways. */ ?>
  <div class="meu-table-wrap">
    <table>
      <caption class="visually-hidden"><?= e(t('admin.reports_caption')) ?></caption>
      <thead>
        <tr>
          <th scope="col">#</th>
          <th scope="col"><?= e(t('search.type')) ?></th>
          <th scope="col"><?= e(t('common.title')) ?></th>
          <th scope="col"><?= e(t('common.category')) ?></th>
          <th scope="col"><?= e(t('common.location')) ?></th>
          <th scope="col"><?= e(t('admin.reports_by')) ?></th>
          <th scope="col"><?= e(t('common.status')) ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($reports as $r): ?>
        <?php
        // Report type and status are stored in English and translated only for display.
        $isLost      = $r['Report_Type'] === 'Lost';
        $statusBadge = match ($r['Status']) {
            'Active'    => 'meu-badge',
            'Matched'   => 'meu-badge meu-wait',
            'Completed' => 'meu-badge meu-good',
            default     => 'meu-badge',
        };
        $statusIcon = match ($r['Status']) {
            'Active'    => 'scan-search',
            'Matched'   => 'clock-3',
            'Completed' => 'circle-check',
            default     => 'info',
        };
        ?>
        <tr>
          <td class="meu-muted"><?= e(num((int)$r['Report_ID'])) ?></td>
          <?php /* The same pill the dashboard cards use, so "Found" means the same green in
                   both places. The word carries the meaning; the colour only repeats it. */ ?>
          <td><span class="meu-badge <?= $isLost ? '' : 'meu-good' ?>"><?= e(t('type.' . $r['Report_Type'])) ?></span></td>
          <?php /* A title or a name a person typed may be Arabic or Latin: dir="auto" lets the
                   browser follow its first letter, so neither is re-ordered in the other language. */ ?>
          <td><a class="meu-card-link" dir="auto" href="<?= e(url('reports/view', ['id' => (int)$r['Report_ID']])) ?>"><?= e($r['Title']) ?></a></td>
          <?php /* Seeded reference rows carry an Arabic column; ref_name() picks the right one. */ ?>
          <td><?= e(ref_name($r, 'Category')) ?></td>
          <?php /* Building codes such as M1 must stay readable in an Arabic sentence, so the
                   whole line takes its own direction from its content. */ ?>
          <td><span class="meu-card-meta" dir="auto"><?= meu_icon('map-pin') ?><span><?= e(ref_name($r, 'Location')) ?></span></span></td>
          <td><span class="meu-card-meta" dir="auto"><?= meu_icon('user-round') ?><span><?= e($r['Owner']) ?></span></span></td>
          <td><span class="<?= e($statusBadge) ?>"><?= meu_icon($statusIcon) ?><?= e(t('status.' . $r['Status'])) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
