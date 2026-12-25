<?php
/**
 * Reported interactions, for the administrator (FR-34).
 *
 * The page shows WHAT was reported and WHY, and links to the report it concerns. It does
 * not reproduce a private message or an attachment inline: an administrator who needs to
 * see those opens the case deliberately, which keeps a casual scroll through the queue
 * from being a tour of other people's conversations.
 *
 * Three things on each card are load-bearing and stay: who reported it, what it was about,
 * and the reason in the reporter's own words — quoted, not summarised, because the decision
 * controls below it are an administrator acting on that wording.
 *
 * @var array $rows
 */
$title = t('abuse.admin_title');

/**
 * The badge tint and the icon for a stored status.
 *
 * The status word carries the meaning on its own; the tint and the icon only repeat it, so
 * the queue is still readable in a monochrome or forced-colours rendering. Open is the only
 * state that needs the administrator, so it is the only amber one.
 */
$tone = static fn(string $s): array => match ($s) {
    'Open'      => ['meu-wait', 'circle-alert'],
    'Actioned'  => ['',         'shield-alert'],
    'Dismissed' => ['',         'x'],
    default     => ['meu-good', 'circle-check'],
};
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('abuse.admin_title')) ?></h1>
    <p class="meu-muted"><?= e(t('abuse.admin_lead')) ?></p>
  </div>
</div>

<?php /* Stated on the page, not only in the comment above, because it is what makes the
         queue safe to read: the message itself is not here, and nothing on this page is
         sent to the account that was reported. */ ?>
<div class="meu-note mb-3">
  <?= meu_icon('lock-keyhole') ?>
  <div>
    <strong><?= e(t('abuse.admin_privacy_title')) ?></strong>
    <p class="meu-muted mb-0"><?= e(t('abuse.admin_privacy')) ?></p>
  </div>
</div>

<?php if (!$rows): ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <p class="mb-0"><?= e(t('abuse.admin_none')) ?></p>
  </div>
<?php else: ?>
  <div class="meu-stack">
    <?php foreach ($rows as $a): ?>
      <?php [$badgeTint, $badgeIcon] = $tone((string)$a['Status']); ?>
      <article class="meu-panel meu-card">
        <div class="meu-card-head">
          <span class="meu-tile"><?= meu_icon('flag') ?></span>
          <div class="meu-row-body">
            <?php /* What was reported: a response to a report, or a private chat message.
                     The wording comes from whichever id the row carries. */ ?>
            <h2 class="meu-card-title">
              <?= e($a['Response_ID'] !== null ? t('abuse.subject_response') : t('abuse.subject_message')) ?>
            </h2>
            <span class="meu-card-meta">
              <?php /* A timestamp is machine data and never mirrors, so no meu-directional. */ ?>
              <?= meu_icon('clock-3') ?>
              <span dir="ltr"><?= e(local_time($a['Created_At'])) ?></span>
            </span>
          </div>
          <span class="meu-badge <?= $badgeTint ?>">
            <?= meu_icon($badgeIcon) ?><span><?= e(t('abuse.status.' . $a['Status'])) ?></span>
          </span>
        </div>

        <dl class="meu-grid mb-0">
          <div>
            <dt class="meu-label"><?= e(t('abuse.reported_by')) ?></dt>
            <?php /* A name a person typed may be Arabic or Latin. */ ?>
            <dd class="mb-0 text-break" dir="auto"><?= e((string)$a['Reporter_Name']) ?></dd>
          </div>
          <?php /* The subject is the card heading above, so this row carries the one thing
                   it does not: the way through to the report the interaction sits on. A
                   reported chat message has no report behind it, and then there is nothing
                   to link to and the row is not rendered at all. */ ?>
          <?php if ($a['Subject_Report_ID'] !== null): ?>
            <div>
              <dt class="meu-label"><?= e(t('abuse.subject')) ?></dt>
              <dd class="mb-0">
                <a class="meu-card-link" href="<?= e(url('reports/view', ['id' => (int)$a['Subject_Report_ID']])) ?>">
                  <span><?= e(t('search.view')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
                </a>
              </dd>
            </div>
          <?php endif; ?>
        </dl>

        <?php /* The reason, quoted as it was written. dir="auto" so an Arabic sentence is
                 not re-ordered inside the English interface, or the other way round. */ ?>
        <div class="meu-note">
          <?= meu_icon('message-circle') ?>
          <div>
            <strong><?= e(t('abuse.reason_label')) ?></strong>
            <blockquote class="mb-0 text-break" dir="auto"><?= e((string)$a['Reason']) ?></blockquote>
          </div>
        </div>

        <?php if ((string)$a['Status'] === 'Open'): ?>
          <form method="post" action="<?= e(url('admin/abuse')) ?>" class="meu-stack">
            <?= Csrf::field() ?>
            <input type="hidden" name="abuse_id" value="<?= (int)$a['Abuse_ID'] ?>">
            <div>
              <label class="meu-label" for="note-<?= (int)$a['Abuse_ID'] ?>"><?= e(t('admin.note')) ?></label>
              <div class="meu-field">
                <?= meu_icon('pencil') ?>
                <input id="note-<?= (int)$a['Abuse_ID'] ?>" name="note" maxlength="500" dir="auto">
              </div>
            </div>
            <?php /* The three decisions, in their original order, each still a POST button
                     carrying its own name/value. None of them is styled as the default: the
                     administrator picks one deliberately. */ ?>
            <div class="meu-tools">
              <button name="action" value="review" class="meu-button meu-button--soft">
                <?= meu_icon('circle-check') ?><span><?= e(t('abuse.act.review')) ?></span>
              </button>
              <button name="action" value="dismiss" class="meu-button meu-button--soft">
                <?= meu_icon('x') ?><span><?= e(t('abuse.act.dismiss')) ?></span>
              </button>
              <button name="action" value="action" class="meu-button meu-button--soft">
                <?= meu_icon('shield-alert') ?><span><?= e(t('abuse.act.action')) ?></span>
              </button>
            </div>
          </form>
        <?php else: ?>
          <?php /* Already decided: the controller refuses a second decision, so the card
                   records who decided it and when instead of offering the buttons again. */ ?>
          <?php if ($a['Reviewer_Name'] || $a['Reviewed_At']): ?>
          <div class="meu-card-foot">
            <?php if ($a['Reviewer_Name']): ?>
              <span class="meu-card-meta">
                <?= meu_icon('user-round') ?>
                <span dir="auto"><?= e(t('abuse.reviewed_by', ['name' => (string)$a['Reviewer_Name']])) ?></span>
              </span>
            <?php endif; ?>
            <?php if ($a['Reviewed_At']): ?>
              <span class="meu-card-meta">
                <?= meu_icon('clock-3') ?>
                <span dir="ltr"><?= e((string)$a['Reviewed_At']) ?></span>
              </span>
            <?php endif; ?>
          </div>
          <?php endif; ?>
          <?php if (!empty($a['Review_Note'])): ?>
            <?php /* dir="auto" sits on the note itself, not on the paragraph: the label in
                     front of it would otherwise decide the direction of somebody else's
                     sentence. */ ?>
            <p class="meu-muted mb-0 text-break">
              <strong><?= e(t('abuse.review_note')) ?></strong>
              <span dir="auto"><?= e((string)$a['Review_Note']) ?></span>
            </p>
          <?php endif; ?>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
