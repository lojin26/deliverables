<?php
/**
 * My matches (FR-13, FR-14, FR-21).
 *
 * Three sections: the claims this user started, the verified claims other people made on
 * this user's own found reports, and the disputes this user raised with the outcome the
 * administrator recorded.
 *
 * Statuses are stored in English (Table 5.2) and translated only for display, so the raw
 * value drives the comparisons and `t('status.' . …)` drives the label.
 *
 * Re-dressed for the desktop shell (FR-37). The actions are unchanged: chat and handover
 * are still offered only where they were before, and raising a dispute is still the same
 * POST inside the same Bootstrap collapse — the restyle touched the classes on the
 * trigger, never what it opens or where the form goes.
 *
 * @var array $as_claimant
 * @var array $as_owner
 * @var array $my_disputes
 */
$title = t('matches.title');

/**
 * Badge tone for a match status.
 *
 * The status WORD is always printed inside the badge, so the colour only repeats what the
 * text already says — nobody has to see the difference between amber and green to read
 * the page.
 */
$matchTone = static function (string $s): string {
    return match ($s) {
        'Verified' => 'meu-good',
        'Pending'  => 'meu-wait',
        'Rejected' => 'meu-bad',
        default    => '',
    };
};
/** Badge tone for a dispute status. */
$disputeTone = static function (string $s): string {
    return match ($s) {
        'Resolved'     => 'meu-good',
        'Under_Review' => 'meu-wait',
        'Dismissed'    => '',
        default        => 'meu-wait',
    };
};
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('matches.title')) ?></h1>
    <p class="meu-muted"><?= e(t('matches.lead')) ?></p>
  </div>
</div>

<section class="meu-dash-section">
  <div class="meu-section-head">
    <h2><?= e(t('matches.as_claimant')) ?></h2>
  </div>

  <?php if (!$as_claimant): ?>
    <?php /* The empty state keeps its way forward: searching is how a claim starts. */ ?>
    <div class="meu-note meu-note--plain">
      <?= meu_icon('package-search') ?>
      <div>
        <p class="meu-muted"><?= e(t('matches.as_claimant_empty')) ?></p>
        <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
          <?= meu_icon('search') ?><span><?= e(t('nav.search')) ?></span>
        </a>
      </div>
    </div>
  <?php else: ?>
    <div class="meu-stack">
      <?php foreach ($as_claimant as $m): ?>
        <?php $mid = (int)$m['Match_ID']; $st = (string)$m['Status']; ?>
        <article class="meu-panel meu-card">
          <div class="meu-card-head">
            <span class="meu-tile"><?= meu_icon('package-check') ?></span>
            <div class="meu-row-body">
              <span class="meu-card-title" dir="auto"><?= e($m['Title']) ?></span>
              <span class="meu-card-meta">
                <?= meu_icon('clipboard-list') ?>
                <span><?= e(t('matches.found_item')) ?></span>
              </span>
            </div>
            <span class="meu-badge <?= e($matchTone($st)) ?>"><?= e(t('status.' . $st)) ?></span>
          </div>

          <div class="meu-card-foot">
            <div class="meu-tools">
              <?php if ($st === 'Verified'): ?>
                <a class="meu-button meu-button--soft" href="<?= e(url('chat', ['match_id' => $mid])) ?>">
                  <?= meu_icon('message-circle') ?><span><?= e(t('matches.chat')) ?></span>
                </a>
                <a class="meu-button" href="<?= e(url('handover', ['match_id' => $mid])) ?>">
                  <?= meu_icon('shield-check') ?><span><?= e(t('matches.handover')) ?></span>
                </a>
                <button class="meu-button meu-button--danger" type="button" data-bs-toggle="collapse"
                        data-bs-target="#dispute-c-<?= $mid ?>" aria-expanded="false"
                        aria-controls="dispute-c-<?= $mid ?>">
                  <?= meu_icon('triangle-alert') ?><span><?= e(t('matches.raise_dispute')) ?></span>
                </button>
              <?php elseif ($st === 'Pending'): ?>
                <a class="meu-button meu-button--soft" href="<?= e(url('reports/view', ['id' => (int)$m['Found_Report_ID']])) ?>">
                  <?= meu_icon('arrow-right', 'meu-directional') ?><span><?= e(t('matches.continue_claim')) ?></span>
                </a>
              <?php elseif ($st === 'Rejected'): ?>
                <span class="meu-muted meu-card-meta"><?= e(t('matches.rejected_note')) ?></span>
              <?php elseif ($st === 'Cancelled'): ?>
                <span class="meu-muted meu-card-meta"><?= e(t('matches.cancelled_note')) ?></span>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($st === 'Verified'): ?>
            <div class="collapse" id="dispute-c-<?= $mid ?>">
              <?= dispute_form($mid, 'c') ?>
            </div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="meu-dash-section">
  <div class="meu-section-head">
    <h2><?= e(t('matches.as_owner')) ?></h2>
  </div>

  <?php if (!$as_owner): ?>
    <div class="meu-note meu-note--plain">
      <?= meu_icon('inbox') ?>
      <div><p class="meu-muted mb-0"><?= e(t('common.none_yet')) ?></p></div>
    </div>
  <?php else: ?>
    <div class="meu-stack">
      <?php foreach ($as_owner as $m): ?>
        <?php $mid = (int)$m['Match_ID']; $st = (string)$m['Status']; ?>
        <article class="meu-panel meu-card">
          <div class="meu-card-head">
            <span class="meu-tile"><?= meu_icon('user-round-check') ?></span>
            <div class="meu-row-body">
              <span class="meu-card-title" dir="auto"><?= e($m['Title']) ?></span>
              <?php /* dir="auto" because the claimant's name is inside the sentence. */ ?>
              <span class="meu-card-meta" dir="auto">
                <?= meu_icon('circle-user-round') ?>
                <span><?= e(t('matches.claimed_by', ['name' => $m['Claimant_Name']])) ?></span>
              </span>
            </div>
            <span class="meu-badge <?= e($matchTone($st)) ?>"><?= e(t('status.' . $st)) ?></span>
          </div>

          <div class="meu-card-foot">
            <div class="meu-tools">
              <a class="meu-button meu-button--soft" href="<?= e(url('chat', ['match_id' => $mid])) ?>">
                <?= meu_icon('message-circle') ?><span><?= e(t('matches.chat')) ?></span>
              </a>
              <a class="meu-button" href="<?= e(url('handover', ['match_id' => $mid])) ?>">
                <?= meu_icon('shield-check') ?><span><?= e(t('matches.handover')) ?></span>
              </a>
              <button class="meu-button meu-button--danger" type="button" data-bs-toggle="collapse"
                      data-bs-target="#dispute-o-<?= $mid ?>" aria-expanded="false"
                      aria-controls="dispute-o-<?= $mid ?>">
                <?= meu_icon('triangle-alert') ?><span><?= e(t('matches.raise_dispute')) ?></span>
              </button>
            </div>
          </div>

          <div class="collapse" id="dispute-o-<?= $mid ?>">
            <?= dispute_form($mid, 'o') ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="meu-dash-section">
  <div class="meu-section-head">
    <h2><?= e(t('matches.my_disputes')) ?></h2>
  </div>

  <?php if (!$my_disputes): ?>
    <div class="meu-note meu-note--plain">
      <?= meu_icon('shield-check') ?>
      <div><p class="meu-muted mb-0"><?= e(t('matches.my_disputes_empty')) ?></p></div>
    </div>
  <?php else: ?>
    <div class="meu-table-wrap">
      <table>
        <caption class="visually-hidden"><?= e(t('matches.disputes_caption')) ?></caption>
        <thead><tr><th scope="col">#</th>
                   <th scope="col"><?= e(t('matches.case')) ?></th>
                   <th scope="col"><?= e(t('matches.raised')) ?></th>
                   <th scope="col"><?= e(t('common.status')) ?></th>
                   <th scope="col"><?= e(t('matches.outcome')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($my_disputes as $d): ?>
          <?php $dst = (string)$d['Status']; ?>
          <tr>
            <td><?= e(num((int)$d['Dispute_ID'])) ?></td>
            <td dir="auto"><?= e((string)($d['Title'] ?? '—')) ?></td>
            <td class="meu-muted"><span dir="ltr"><?= e(local_time($d['Created_At'])) ?></span></td>
            <td><span class="meu-badge <?= e($disputeTone($dst)) ?>"><?= e(t('status.' . $dst)) ?></span></td>
            <td>
              <?php if ((string)($d['Resolution_Note'] ?? '') !== ''): ?>
                <span dir="auto"><?= e((string)$d['Resolution_Note']) ?></span>
              <?php else: ?>
                <span class="meu-muted"><?= e(t('matches.awaiting_admin')) ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php
/** The dispute form shown under a verified match. $slot keeps ids unique per list. */
function dispute_form(int $matchId, string $slot): string
{
    $id = 'dispute-text-' . $slot . '-' . $matchId;
    ob_start(); ?>
    <form method="post" action="<?= e(url('dispute/new')) ?>" class="meu-panel meu-dispute">
      <?= Csrf::field() ?>
      <input type="hidden" name="match_id" value="<?= $matchId ?>">
      <label class="meu-label" for="<?= e($id) ?>"><?= e(t('dispute.what_wrong')) ?></label>
      <textarea class="meu-input" id="<?= e($id) ?>" name="description" rows="3" maxlength="1000"
                required dir="auto" aria-describedby="<?= e($id) ?>-help"
                placeholder="<?= e(t('dispute.placeholder')) ?>"></textarea>
      <p class="meu-help" id="<?= e($id) ?>-help"><?= e(t('dispute.hint')) ?></p>
      <button class="meu-button meu-button--danger" type="submit">
        <?= meu_icon('triangle-alert') ?><span><?= e(t('dispute.submit')) ?></span>
      </button>
    </form>
    <?php
    return (string)ob_get_clean();
}
