<?php
/**
 * The responses this user has sent (FR-31).
 *
 * Re-dressed for the desktop kit. The Bootstrap table became the same report cards the
 * dashboard uses: this is a short list of records, each with exactly one next action,
 * and a card gives that action room on a wide screen.
 *
 * Nothing about WHEN an action appears changed. The private chat is still offered only
 * for a response that is Verified AND carries a match, and withdrawing a response is
 * still a CSRF-protected POST — never a link, because a link is a GET that any page
 * could trigger.
 *
 * @var array $rows
 */
$title = t('respond.my_responses');

/**
 * The badge class for a response status.
 *
 * The kit ships three pills, so the seven statuses map onto them by meaning rather than
 * by mood: Verified is the one finished-and-good outcome (meu-good); the three states
 * ResponseService calls OPEN_STATES — New, Awaiting_Verification and
 * Verification_In_Progress — all mean "somebody still has something to do", so they
 * share meu-wait; the three settled ones (Rejected, Dismissed, Cancelled) keep the plain
 * pill. In every case the status WORD carries the meaning and the colour only repeats
 * it, which is why a reader who cannot see colour loses nothing.
 */
$badge = static fn(string $s): string => match ($s) {
    'Verified' => 'meu-badge meu-good',
    'New', 'Awaiting_Verification', 'Verification_In_Progress' => 'meu-badge meu-wait',
    default => 'meu-badge',
};
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('respond.my_responses')) ?></h1>
    <p class="meu-muted"><?= e(t('respond.mine_lead')) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
      <?= meu_icon('search') ?><span><?= e(t('nav.search')) ?></span>
    </a>
  </div>
</div>

<?php if (!$rows): ?>
  <?php /* The empty state is a real state: a student who has never answered a report
           sees this, and it has to say why the page is empty and where to go next. */ ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div>
      <strong><?= e(t('respond.mine_none')) ?></strong>
      <p class="meu-muted mb-0"><?= e(t('respond.mine_none_help')) ?></p>
    </div>
  </div>
<?php else: ?>
  <div class="meu-report-grid">
    <?php foreach ($rows as $r): ?>
      <?php
      $st     = (string)$r['Status'];
      $isLost = ($r['Report_Type'] ?? '') === 'Lost';
      ?>
      <article class="meu-panel meu-card">
        <div class="meu-card-head">
          <span class="meu-tile"><?= meu_icon($isLost ? 'package-search' : 'package-check') ?></span>
          <div class="meu-row-body">
            <?php /* dir="auto" so a Latin title inside an Arabic page reads correctly. */ ?>
            <a class="meu-card-title" dir="auto"
               href="<?= e(url('reports/view', ['id' => (int)$r['Report_ID']])) ?>"><?= e((string)$r['Title']) ?></a>
            <span class="meu-card-meta"><?= e(t('type.' . $r['Report_Type'])) ?></span>
          </div>
          <span class="<?= e($badge($st)) ?>"><?= e(t('respond.status.' . $st)) ?></span>
        </div>

        <div class="meu-card-foot">
          <span class="meu-card-meta">
            <?= meu_icon('clock-3') ?>
            <span><?= e(t('respond.received')) ?>:</span>
            <span dir="auto"><?= e(local_time($r['Created_At'])) ?></span>
          </span>

          <?php if ($st === 'Verified' && $r['Match_ID'] !== null): ?>
            <a class="meu-card-link" href="<?= e(url('chat', ['match_id' => (int)$r['Match_ID']])) ?>">
              <span><?= e(t('respond.act.chat')) ?></span><?= meu_icon('chevron-right', 'meu-directional') ?>
            </a>
          <?php elseif (in_array($st, ['New','Awaiting_Verification','Verification_In_Progress'], true)): ?>
            <form method="post" action="<?= e(url('responses/cancel')) ?>"
                  data-confirm="<?= e(t('respond.confirm.cancel')) ?>">
              <?= Csrf::field() ?>
              <input type="hidden" name="response_id" value="<?= (int)$r['Response_ID'] ?>">
              <button class="meu-button meu-button--soft" type="submit">
                <?= meu_icon('x') ?><span><?= e(t('respond.act.cancel')) ?></span>
              </button>
            </form>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
