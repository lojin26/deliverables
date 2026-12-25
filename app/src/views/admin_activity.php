<?php
/**
 * The activity log (FR-22).
 *
 * A long table, so it sits in meu-table-wrap: the wrapper is what scrolls sideways on a
 * narrow or zoomed window, which keeps the shell's own width intact instead of pushing the
 * whole page out.
 *
 * The existing paging is unchanged — the controller reads the newest entries with a fixed
 * LIMIT and this page shows exactly that set, newest first. The count below is the size of
 * the set the controller handed over, so it tells the truth whether the cap was reached or
 * not; no pager is invented here, because there is no second page to send anybody to.
 *
 * @var array $logs
 */
$title = t('admin.activity_log');
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('admin.activity_log')) ?></h1>
    <p class="meu-muted"><?= e(t('admin.activity_lead')) ?></p>
  </div>
  <div class="meu-tools">
    <span class="meu-badge">
      <?= meu_icon('clipboard-list') ?>
      <span><?= e(t('admin.activity_count', ['n' => num(count($logs))])) ?></span>
    </span>
  </div>
</div>

<div class="meu-table-wrap mb-3">
<table>
  <caption class="visually-hidden"><?= e(t('admin.activity_caption')) ?></caption>
  <thead><tr><th scope="col"><?= e(t('admin.activity_when')) ?></th>
             <th scope="col"><?= e(t('admin.activity_user')) ?></th>
             <th scope="col"><?= e(t('admin.activity_action')) ?></th>
             <th scope="col"><?= e(t('admin.activity_entity')) ?></th>
             <th scope="col"><?= e(t('common.details')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($logs as $l): ?>
    <?php
    /* Timestamps, audit codes and entity references are Latin-script machine data, so each
       keeps dir="ltr" and is not re-ordered inside an Arabic page. The action codes are the
       audit trail itself and are deliberately never translated. A name a person typed may be
       Arabic or Latin, so it gets dir="auto" and the browser follows its first letter. */
    $entity  = trim(($l['Entity_Type'] ?? '') . ' ' . ($l['Entity_ID'] ?? ''));
    $details = (string)($l['Details'] ?? '');
    ?>
    <tr>
      <td class="meu-muted small"><span dir="ltr"><?= e(local_time($l['Created_At'])) ?></span></td>
      <td class="text-break">
        <?php if (($l['User'] ?? null) !== null): ?>
          <span dir="auto"><?= e($l['User']) ?></span>
        <?php else: ?>
          <?php /* No account behind the event: the log records it as a system action. */ ?>
          <code class="small" dir="ltr">system</code>
        <?php endif; ?>
      </td>
      <td><code class="small" dir="ltr"><?= e($l['Action']) ?></code></td>
      <td class="meu-muted small"><?php if ($entity !== ''): ?><span dir="ltr"><?= e($entity) ?></span><?php endif; ?></td>
      <td class="meu-muted small text-break"><?php if ($details !== ''): ?><span dir="ltr"><?= e($details) ?></span><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$logs): ?>
    <tr><td colspan="5" class="meu-muted text-center py-4"><?= e(t('admin.activity_empty')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>

<?php /* Why the table is as thin as it is: the log exists to monitor the system, not to
         re-read what people wrote to each other. */ ?>
<div class="meu-note">
  <?= meu_icon('info') ?>
  <p class="mb-0"><?= e(t('admin.activity_note')) ?></p>
</div>
