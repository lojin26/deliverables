<?php
/**
 * Handover history for Campus Security (FR-24).
 *
 * Read-only by construction: there is no action on this page and no route that edits a
 * custody row's past. Filters narrow it; nothing here can change a record.
 *
 * @var array $officer @var array $rows @var array $filters
 */
$title = t('security.history');
$statuses = [CustodyService::AWAITING, CustodyService::RECEIVED, CustodyService::RELEASED];

/**
 * The badge tone for a custody status.
 *
 * The badge always carries the translated word, so the colour only repeats what is
 * already written — nothing on this page depends on being able to see it.
 */
$statusTone = static fn(string $s): string => match ($s) {
    CustodyService::RELEASED => 'meu-good',
    CustodyService::RECEIVED => '',
    default                  => 'meu-wait',
};
?>
<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('security.history')) ?></h1>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= url('security') ?>">
      <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('security.title')) ?></span>
    </a>
  </div>
</div>

<form class="meu-panel meu-dash-search" method="get">
  <input type="hidden" name="r" value="security/history">
  <div class="meu-toolbar meu-filters">
    <div>
      <label class="meu-label" for="f-st"><?= e(t('common.status')) ?></label>
      <div class="meu-field">
        <?= meu_icon('filter') ?>
        <select id="f-st" name="status">
          <option value=""><?= e(t('common.any')) ?></option>
          <?php foreach ($statuses as $st): ?>
            <option value="<?= e($st) ?>" <?= $filters['status'] === $st ? 'selected' : '' ?>><?= e(t('custody.' . $st)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div>
      <label class="meu-label" for="f-from"><?= e(t('common.from')) ?></label>
      <div class="meu-field">
        <?= meu_icon('calendar-days') ?>
        <input type="date" id="f-from" name="from" value="<?= e($filters['from']) ?>">
      </div>
    </div>
    <div>
      <label class="meu-label" for="f-to"><?= e(t('common.to')) ?></label>
      <div class="meu-field">
        <?= meu_icon('calendar-days') ?>
        <input type="date" id="f-to" name="to" value="<?= e($filters['to']) ?>">
      </div>
    </div>
    <div class="meu-tools">
      <button class="meu-button" type="submit">
        <?= meu_icon('search') ?><span><?= e(t('search.go')) ?></span>
      </button>
      <?php /* Reset is a link back to the unfiltered route, not a form control: it clears the
               query string rather than submitting an empty one. */ ?>
      <a class="meu-button meu-button--soft" href="<?= url('security/history') ?>">
        <?= meu_icon('rotate-ccw') ?><span><?= e(t('search.reset')) ?></span>
      </a>
    </div>
  </div>
</form>

<p class="meu-muted"><?= e(t('search.results_count', ['count' => num(count($rows)), 'ms' => '0.0'])) ?></p>

<?php if (!$rows): ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div><?= e(t('security.no_cases')) ?></div>
  </div>
<?php else: ?>
  <div class="meu-table-wrap">
    <table>
      <thead><tr>
        <th scope="col"><?= e(t('handover.reference')) ?></th>
        <th scope="col"><?= e(t('common.item')) ?></th>
        <th scope="col"><?= e(t('common.status')) ?></th>
        <th scope="col"><?= e(t('security.deposited_at')) ?></th>
        <th scope="col"><?= e(t('security.released_at')) ?></th>
        <th scope="col"></th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><code class="meu-ref" dir="ltr"><?= e((string)$r['Reference']) ?></code></td>
          <td dir="auto"><?= e((string)$r['Title']) ?></td>
          <td>
            <span class="meu-badge <?= e($statusTone((string)$r['Status'])) ?>"><?= e(t('custody.' . $r['Status'])) ?></span>
          </td>
          <td class="meu-muted" dir="ltr"><?= e((string)($r['Received_At'] ?? '—')) ?></td>
          <td class="meu-muted" dir="ltr"><?= e((string)($r['Released_At'] ?? '—')) ?></td>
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
