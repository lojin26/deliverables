<?php
/**
 * Resolve disputes — the administrator's decision queue (FR-21).
 *
 * One panel per dispute, newest and still-open first (the controller does the ordering).
 * A dispute that is still Open or Under_Review carries its decision form; a decided one
 * shows the outcome note instead, because the controller refuses a second decision and a
 * form that cannot succeed would be a purely visual control.
 *
 * @var array $disputes
 */
$title = t('admin.resolve_disputes');

/**
 * The badge tint and the icon for a stored status.
 *
 * The status word carries the meaning and the tint only repeats it — so each state also
 * gets its own icon, and the four stay distinguishable in a monochrome or forced-colours
 * rendering. The tints follow the previous chips: decided-well is green, in-progress and
 * dismissed are neutral, and a dispute still waiting on the administrator is amber.
 */
$statusLook = static fn(string $s): array => match ($s) {
    'Resolved'     => ['meu-good', 'circle-check'],
    'Dismissed'    => ['',         'x'],
    'Under_Review' => ['',         'eye'],
    default        => ['meu-wait', 'circle-alert'],
};
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('admin.resolve_disputes')) ?></h1>
    <p class="meu-muted"><?= e(t('admin.disputes_lead')) ?></p>
  </div>
</div>

<?php if (!$disputes): ?>
  <?php /* An empty queue is the healthy state, not an oversight: it is what a campus with
           no contested handover looks like, and the text says where a dispute comes from
           so the administrator knows this page is working rather than broken. */ ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div>
      <strong><?= e(t('admin.disputes_empty_title')) ?></strong>
      <p class="meu-muted mb-0"><?= e(t('admin.disputes_empty_text')) ?></p>
    </div>
  </div>
<?php endif; ?>

<?php if ($disputes): ?>
<div class="meu-stack">
<?php foreach ($disputes as $d): ?>
  <?php
  // The dispute status is stored in English and translated only for display.
  [$badgeTint, $badgeIcon] = $statusLook((string)$d['Status']);
  $id = (int)$d['Dispute_ID'];
  ?>
  <article class="meu-panel meu-card">
    <div class="meu-card-head">
      <span class="meu-tile"><?= meu_icon('shield-alert') ?></span>
      <div class="meu-row-body">
        <h2 class="meu-card-title"><?= e(t('admin.dispute_number', ['id' => $id])) ?></h2>
        <?php /* A name a person typed may be Arabic or Latin, so the line takes its own
                 direction from its content rather than from the page. */ ?>
        <span class="meu-card-meta">
          <?= meu_icon('user-round') ?>
          <span dir="auto"><?= e(t('admin.raised_by', ['name' => $d['Raiser']])) ?></span>
        </span>
      </div>
      <span class="meu-badge <?= $badgeTint ?>">
        <?= meu_icon($badgeIcon) ?><span><?= e(t('status.' . $d['Status'])) ?></span>
      </span>
    </div>

    <?php /* What a person typed may be Arabic or Latin: dir="auto" lets the browser follow
             its first letter, so neither is re-ordered in the other language. */ ?>
    <p class="mb-0 text-break" dir="auto"><?= nl2br(e($d['Description'])) ?></p>

    <?php if (!empty($d['Resolution_Note'])): ?>
      <?php /* The decision, as the participant who raised the dispute also sees it on
               their My matches page. */ ?>
      <div class="meu-note" role="note">
        <?= meu_icon('circle-check') ?>
        <div>
          <strong><?= e(t('admin.outcome_prefix')) ?></strong>
          <span class="text-break" dir="auto"><?= e($d['Resolution_Note']) ?></span>
        </div>
      </div>
    <?php endif; ?>

    <?php if (in_array($d['Status'], ['Open', 'Under_Review'], true)): ?>
      <form method="post" action="<?= e(url('admin/disputes')) ?>" class="meu-toolbar">
        <?= Csrf::field() ?>
        <input type="hidden" name="dispute_id" value="<?= $id ?>">
        <div class="meu-field">
          <?= meu_icon('pencil') ?>
          <label class="visually-hidden" for="note-<?= $id ?>"><?= e(t('admin.resolution_note', ['id' => $id])) ?></label>
          <input id="note-<?= $id ?>" name="note" dir="auto"
                 aria-describedby="note-<?= $id ?>-help"
                 placeholder="<?= e(t('admin.resolution_ph')) ?>" maxlength="500" required>
        </div>
        <?php /* Both decisions stay POST buttons carrying their own name/value, in the
                 original order, so the first one is still what Enter submits. */ ?>
        <button name="action" value="Resolved" class="meu-button">
          <?= meu_icon('circle-check') ?><span><?= e(t('admin.resolve')) ?></span>
        </button>
        <button name="action" value="Dismissed" class="meu-button meu-button--soft">
          <?= meu_icon('x') ?><span><?= e(t('admin.dismiss')) ?></span>
        </button>
      </form>
      <p class="meu-help mb-0" id="note-<?= $id ?>-help"><?= e(t('admin.resolution_help')) ?></p>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
</div>
<?php endif; ?>
