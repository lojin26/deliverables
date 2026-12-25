<?php
/**
 * "Responses to my report" (FR-31).
 *
 * The privacy rule of this whole feature is visible here: for a response that is NOT yet
 * verified the page shows a system-written summary and nothing else — no message, no
 * photograph, no name. The controller decided that; this file prints what it was given
 * and has no access to the hidden fields at all.
 *
 * That survived the desktop restyle untouched. $v['who'] is the only identity this file
 * ever prints, and before verification the controller has already replaced it with
 * t('respond.from_someone'); $v['message'] is null and $v['image_id'] is null, so there
 * is nothing to reveal even by accident. The restyle adds no new field, no alt text
 * built from a name, and no thumbnail outside the verified branch.
 *
 * @var array $report @var array $responses @var bool $is_lost
 */
$title = t('respond.title');

/**
 * The badge class for a response status.
 *
 * Three pills for seven statuses, mapped by meaning: Verified is the one finished-and-good
 * outcome (meu-good); the three ResponseService::OPEN_STATES — New, Awaiting_Verification
 * and Verification_In_Progress — all mean "somebody still has something to do" and share
 * meu-wait; Rejected, Dismissed and Cancelled are settled and keep the plain pill. The
 * status WORD carries the meaning; the colour only repeats it.
 */
$badge = static fn(string $s): string => match ($s) {
    'Verified' => 'meu-badge meu-good',
    'New', 'Awaiting_Verification', 'Verification_In_Progress' => 'meu-badge meu-wait',
    default => 'meu-badge',
};
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('respond.title')) ?></h1>
    <?php /* The report this list belongs to. dir="auto" so a Latin title reads correctly
             inside an Arabic page. */ ?>
    <p class="meu-muted" dir="auto"><?= e((string)$report['Title']) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('reports/view', ['id' => (int)$report['Report_ID']])) ?>">
      <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('search.view')) ?></span>
    </a>
  </div>
</div>

<?php if (!$responses): ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div>
      <strong><?= e(t('respond.none')) ?></strong>
      <p class="meu-muted mb-0"><?= e(t('respond.none_help')) ?></p>
    </div>
  </div>
<?php else: ?>
  <div class="meu-stack">
    <?php foreach ($responses as $v): ?>
      <?php $r = $v['row']; $st = (string)$r['Status']; ?>
      <article class="meu-panel meu-stack">
        <div class="meu-card-head">
          <?php /* The tile repeats what the badge and the note below already say: before
                   verification this response is sealed. It reveals nothing on its own. */ ?>
          <span class="meu-tile"><?= meu_icon($v['verified'] ? 'badge-check' : 'lock-keyhole') ?></span>
          <div class="meu-row-body">
            <span class="meu-card-title" dir="auto"><?= e($v['who']) ?></span>
            <span class="meu-card-meta">
              <?= meu_icon('clock-3') ?>
              <span><?= e(t('respond.received')) ?>:</span>
              <span dir="auto"><?= e(local_time($r['Created_At'])) ?></span>
            </span>
          </div>
          <span class="<?= e($badge($st)) ?>"><?= e(t('respond.status.' . $st)) ?></span>
        </div>

        <?php /* Before verification: the summary only. */ ?>
        <p class="mb-0"><?= e($v['summary']) ?></p>

        <?php if (!$v['verified']): ?>
          <div class="meu-note">
            <?= meu_icon('lock-keyhole') ?>
            <p class="mb-0"><?= e(t('respond.hidden_until')) ?></p>
          </div>
        <?php else: ?>
          <?php if (($v['message'] ?? '') !== ''): ?>
            <blockquote class="meu-note mb-0" dir="auto">
              <?= meu_icon('message-circle') ?>
              <p class="mb-0"><?= e((string)$v['message']) ?></p>
            </blockquote>
          <?php endif; ?>
          <?php if ($v['image_id'] !== null): ?>
            <a href="<?= e(url('attachment', ['id' => (int)$v['image_id']])) ?>" target="_blank" rel="noopener"
               class="d-inline-block">
              <img class="img-thumbnail clf-att-thumb" src="<?= e(url('attachment', ['id' => (int)$v['image_id']])) ?>"
                   alt="<?= e(t('respond.image_preview')) ?>">
            </a>
          <?php endif; ?>
        <?php endif; ?>

        <div class="meu-tools">
          <?php /* Each action appears only in the state it makes sense in. */ ?>
          <?php if ($is_lost && in_array($st, ['New','Awaiting_Verification','Verification_In_Progress'], true)): ?>
            <a class="meu-button" href="<?= e(url('responses/verify', ['id' => (int)$r['Response_ID']])) ?>">
              <?= meu_icon('shield-check') ?><span><?= e(t('respond.act.verify')) ?></span>
            </a>
          <?php endif; ?>

          <?php if ($st === 'Verified' && $r['Match_ID'] !== null): ?>
            <a class="meu-button" href="<?= e(url('chat', ['match_id' => (int)$r['Match_ID']])) ?>">
              <?= meu_icon('message-circle') ?><span><?= e(t('respond.act.chat')) ?></span>
            </a>
            <a class="meu-button meu-button--soft" href="<?= e(url('handover', ['match_id' => (int)$r['Match_ID']])) ?>">
              <?= meu_icon('package-check') ?><span><?= e(t('respond.act.handover')) ?></span>
            </a>
          <?php endif; ?>

          <?php if (in_array($st, ['New','Awaiting_Verification','Verification_In_Progress'], true)): ?>
            <?php /* Still a POST with its CSRF field and its confirmation prompt. */ ?>
            <form method="post" action="<?= e(url('responses/dismiss')) ?>"
                  data-confirm="<?= e(t('respond.confirm.dismiss')) ?>">
              <?= Csrf::field() ?>
              <input type="hidden" name="response_id" value="<?= (int)$r['Response_ID'] ?>">
              <button class="meu-button meu-button--soft" type="submit">
                <?= meu_icon('x') ?><span><?= e(t('respond.act.dismiss')) ?></span>
              </button>
            </form>
          <?php endif; ?>
        </div>

        <?php /* "Report suspicious" keeps its native <details>: a form that cannot be
                 opened without JavaScript is worse than one that is less fashionable.
                 It sits on its own row so the textarea gets the full panel width. */ ?>
        <details class="clf-respond">
          <summary class="meu-button meu-button--soft">
            <?= meu_icon('flag') ?><span><?= e(t('respond.act.abuse')) ?></span>
          </summary>
          <form method="post" action="<?= e(url('abuse/report')) ?>" class="meu-stack mt-3">
            <?= Csrf::field() ?>
            <input type="hidden" name="response_id" value="<?= (int)$r['Response_ID'] ?>">
            <?php /* With the report id: without it the redirect reached ?r=reports/responses with
                     no id and answered 404, after saving the report correctly. */ ?>
            <input type="hidden" name="back" value="reports/responses?id=<?= (int)$report['Report_ID'] ?>">
            <div>
              <label class="meu-label" for="reason-<?= (int)$r['Response_ID'] ?>"><?= e(t('abuse.reason')) ?></label>
              <textarea class="meu-input" id="reason-<?= (int)$r['Response_ID'] ?>"
                        name="reason" rows="3" maxlength="1000" dir="auto"
                        placeholder="<?= e(t('abuse.reason_ph')) ?>" required></textarea>
            </div>
            <div>
              <button class="meu-button meu-button--soft" type="submit">
                <?= meu_icon('send') ?><span><?= e(t('abuse.submit')) ?></span>
              </button>
            </div>
          </form>
        </details>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
