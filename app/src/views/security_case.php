<?php
/**
 * One handover case, as an officer sees it (FR-24, FR-26, FR-27).
 *
 * The page offers exactly ONE action at a time — whichever the workflow is actually
 * waiting for. Showing Release next to Receive would invite an officer to click the
 * wrong one; the server refuses it either way, but an interface that cannot express the
 * mistake is better than one that catches it afterwards.
 *
 * Each action is a POST with a CSRF token behind a native confirm dialog, because these
 * record physical custody of someone else's property.
 *
 * @var array $officer @var array $case @var array $events @var string $refusal @var array $handover
 */
$title = t('security.case') . ' ' . $case['Reference'];
$status = (string)$case['Status'];
$mayAct = $refusal === '';
$identityDone = $case['Identity_Verified_At'] !== null;

/** The badge tone. The badge always carries the translated word, so colour only repeats it. */
$tone = match ($status) {
    CustodyService::RELEASED => 'meu-good',
    CustodyService::RECEIVED => '',
    default                  => 'meu-wait',
};
/** Which single action is this case waiting for? */
$next = match (true) {
    $status === CustodyService::AWAITING => 'receive',
    $status === CustodyService::RECEIVED && !$identityDone => 'verify',
    $status === CustodyService::RECEIVED => 'release',
    default => 'none',
};
// local_time() converts the stored UTC into the display timezone and returns '—' for
// a timestamp that has not happened, which is what this closure used to do by hand.
$fmt = static fn(?string $t): string => local_time($t);

/**
 * An icon per audit entry, so the trail is scannable without reading every line.
 *
 * Keyed by the stored Action token. An action added to CustodyService later falls back to
 * a neutral clock rather than to nothing.
 */
$eventIcon = static fn(string $a): string => match ($a) {
    'CASE_OPENED'       => 'file-plus-2',
    'RECEIVED'          => 'package-check',
    'IDENTITY_VERIFIED' => 'id-card',
    'RELEASED'          => 'door-open',
    default             => 'clock-3',
};

/**
 * The translated name of an audit entry's action.
 *
 * The four tokens CustodyService writes each have a key. Anything added later shows its
 * raw token — which is what this page did for every action before — rather than letting a
 * missing key reach the screen as "custody.event.SOMETHING".
 */
$actionLabel = static function (string $a): string {
    $key = 'custody.event.' . $a;
    return has_translation($key, lang()) ? t($key) : $a;
};
?>
<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><code class="meu-ref" dir="ltr"><?= e((string)$case['Reference']) ?></code></h1>
    <p class="meu-muted">
      <span class="meu-badge <?= e($tone) ?>"><?= e(t('custody.' . $status)) ?></span>
    </p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= url('security') ?>">
      <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('security.title')) ?></span>
    </a>
  </div>
</div>

<?php if (!$mayAct): ?>
  <?php /* The case stays visible — an officer must be able to see that it exists and why
           they cannot touch it — but every action below is withheld. */ ?>
  <div class="meu-note">
    <?= meu_icon('shield-alert') ?>
    <div><?= e($refusal === 'own_case' ? t('error.own_case') : t('error.security_only')) ?></div>
  </div>
<?php endif; ?>

<div class="meu-case-grid">
  <div class="meu-stack">
    <div class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile"><?= meu_icon('package-search') ?></span>
        <h2 class="meu-card-title" dir="auto"><?= e((string)$case['Title']) ?></h2>
      </div>
      <p dir="auto"><?= e((string)$case['Description']) ?></p>
      <dl class="meu-facts">
        <dt><?= meu_icon('clipboard-list') ?><span><?= e(t('common.category')) ?></span></dt>
        <dd><?= e(ref_name($case, 'Category')) ?></dd>

        <?php /* The place the item was FOUND is not the place it is collected from.
                 Both are shown, labelled, so neither is mistaken for the other. */ ?>
        <dt><?= meu_icon('map-pin') ?><span><?= e(t('handover.found_at')) ?></span></dt>
        <dd dir="auto"><?= e(ref_name($case, 'Location')) ?></dd>

        <dt><?= meu_icon('building-2') ?><span><?= e(t('handover.collection_point')) ?></span></dt>
        <dd dir="auto"><?= e(security_office_name()) ?></dd>

        <dt><?= meu_icon('user-round') ?><span><?= e(t('security.finder')) ?></span></dt>
        <dd dir="auto"><?= e((string)$case['Finder_Name']) ?></dd>

        <dt><?= meu_icon('circle-user-round') ?><span><?= e(t('security.claimant')) ?></span></dt>
        <dd dir="auto"><?= e((string)$case['Claimant_Name']) ?></dd>

        <dt><?= meu_icon('package-check') ?><span><?= e(t('security.deposited_at')) ?></span></dt>
        <dd><span dir="ltr"><?= e($fmt($case['Received_At'])) ?></span>
          <?= $case['Received_By_Name'] ? '<span class="meu-muted" dir="auto">(' . e((string)$case['Received_By_Name']) . ')</span>' : '' ?></dd>

        <dt><?= meu_icon('id-card') ?><span><?= e(t('security.identity_at')) ?></span></dt>
        <dd><span dir="ltr"><?= e($fmt($case['Identity_Verified_At'])) ?></span>
          <?= $case['Identity_By_Name'] ? '<span class="meu-muted" dir="auto">(' . e((string)$case['Identity_By_Name']) . ')</span>' : '' ?></dd>

        <dt><?= meu_icon('door-open') ?><span><?= e(t('security.released_at')) ?></span></dt>
        <dd><span dir="ltr"><?= e($fmt($case['Released_At'])) ?></span>
          <?= $case['Released_By_Name'] ? '<span class="meu-muted" dir="auto">(' . e((string)$case['Released_By_Name']) . ')</span>' : '' ?></dd>
      </dl>
    </div>

    <?php if ($mayAct && $next !== 'none'): ?>
      <div class="meu-panel">
        <?php if ($next === 'receive'): ?>
          <div class="meu-panel-head">
            <span class="meu-tile meu-tile--sm"><?= meu_icon('package-check') ?></span>
            <h2 class="meu-card-title"><?= e(t('security.act.receive')) ?></h2>
          </div>
          <form method="post" action="<?= url('security/receive') ?>" class="meu-stack"
                data-confirm="<?= e(t('security.confirm.receive')) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="custody_id" value="<?= (int)$case['Custody_ID'] ?>">
            <div>
              <label class="meu-label" for="note-r"><?= e(t('security.note')) ?></label>
              <div class="meu-field">
                <?= meu_icon('pencil') ?>
                <input id="note-r" name="note" maxlength="255" dir="auto"
                       placeholder="<?= e(t('security.note_ph')) ?>">
              </div>
            </div>
            <div class="meu-tools">
              <button class="meu-button" type="submit">
                <?= meu_icon('package-check') ?><span><?= e(t('security.act.receive')) ?></span>
              </button>
            </div>
          </form>

        <?php elseif ($next === 'verify'): ?>
          <div class="meu-panel-head">
            <span class="meu-tile meu-tile--sm"><?= meu_icon('id-card') ?></span>
            <h2 class="meu-card-title"><?= e(t('security.act.verify')) ?></h2>
          </div>
          <div class="meu-note">
            <?= meu_icon('info') ?>
            <div><?= e(t('security.identity_help')) ?></div>
          </div>
          <form method="post" action="<?= url('security/verify') ?>" class="meu-tools"
                data-confirm="<?= e(t('security.confirm.verify')) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="custody_id" value="<?= (int)$case['Custody_ID'] ?>">
            <button class="meu-button" type="submit">
              <?= meu_icon('user-round-check') ?><span><?= e(t('security.act.verify')) ?></span>
            </button>
          </form>

        <?php else: ?>
          <div class="meu-panel-head">
            <span class="meu-tile meu-tile--sm"><?= meu_icon('door-open') ?></span>
            <h2 class="meu-card-title"><?= e(t('security.act.release')) ?></h2>
          </div>
          <form method="post" action="<?= url('security/release') ?>" class="meu-stack"
                data-confirm="<?= e(t('security.confirm.release')) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="custody_id" value="<?= (int)$case['Custody_ID'] ?>">
            <div>
              <label class="meu-label" for="note-x"><?= e(t('security.note')) ?></label>
              <div class="meu-field">
                <?= meu_icon('pencil') ?>
                <input id="note-x" name="note" maxlength="255" dir="auto"
                       placeholder="<?= e(t('security.note_ph')) ?>">
              </div>
            </div>
            <div class="meu-tools">
              <button class="meu-button" type="submit">
                <?= meu_icon('door-open') ?><span><?= e(t('security.act.release')) ?></span>
              </button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php /* Reporting a problem goes into the administrator's existing dispute queue
             rather than a second escalation path nobody watches. */ ?>
    <div class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('flag') ?></span>
        <h2 class="meu-card-title"><?= e(t('security.act.issue')) ?></h2>
      </div>
      <form method="post" action="<?= url('security/issue') ?>" class="meu-stack">
        <?= Csrf::field() ?>
        <input type="hidden" name="custody_id" value="<?= (int)$case['Custody_ID'] ?>">
        <label class="visually-hidden" for="issue-text"><?= e(t('security.act.issue')) ?></label>
        <textarea class="meu-input" id="issue-text" name="description" rows="2" maxlength="1000" dir="auto"
                  placeholder="<?= e(t('security.issue_ph')) ?>" required></textarea>
        <div class="meu-tools">
          <button class="meu-button meu-button--soft" type="submit">
            <?= meu_icon('send') ?><span><?= e(t('security.act.issue')) ?></span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <div class="meu-stack">
    <div class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('clipboard-list') ?></span>
        <h2 class="meu-card-title"><?= e(t('security.events')) ?></h2>
      </div>
      <?php /* The audit trail. Append-only: nothing in the application updates or deletes
               a row here, so a completed handover's history cannot be edited. The page
               therefore offers no edit or delete control — there is nothing behind one. */ ?>
      <div class="meu-note">
        <?= meu_icon('lock-keyhole') ?>
        <div><?= e(t('security.events_note')) ?></div>
      </div>
      <ol class="meu-trail">
        <?php foreach ($events as $ev): ?>
          <li>
            <span class="meu-tile meu-tile--sm <?= $ev['To_Status'] === CustodyService::RELEASED ? 'meu-good' : '' ?>">
              <?= meu_icon($eventIcon((string)$ev['Action'])) ?>
            </span>
            <div class="meu-row-body">
              <strong><?= e($actionLabel((string)$ev['Action'])) ?></strong>
              <span class="meu-muted"><?= e(t('custody.' . $ev['To_Status'])) ?></span>
              <span class="meu-card-meta">
                <?= meu_icon('clock-3') ?>
                <span dir="ltr"><?= e(local_time($ev['Created_At'])) ?></span>
                <?= $ev['Actor_Name'] ? '<span dir="auto">· ' . e((string)$ev['Actor_Name']) . '</span>' : '' ?>
              </span>
              <?php if ($ev['Note']): ?>
                <?php /* A system note is stored as a translation key, so it renders in the
                         language being read; an officer's own note is printed as they typed
                         it. The prefix tells them apart, and an unknown key would fall back
                         to itself rather than to a blank line. */ ?>
                <?php $note = (string)$ev['Note']; ?>
                <span dir="auto"><?= e(str_starts_with($note, 'custody.note.') ? t($note) : $note) ?></span>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>
    </div>

    <div class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('clock-3') ?></span>
        <h2 class="meu-card-title"><?= e(t('handover.status')) ?></h2>
      </div>
      <p class="meu-muted mb-0"><?= e((string)($handover['label'] ?? '')) ?></p>
    </div>
  </div>
</div>
