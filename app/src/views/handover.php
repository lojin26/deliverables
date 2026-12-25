<?php
/**
 * Handover confirmation (FR-15..FR-17).
 *
 * `$status` comes from HandoverService::status(), whose `label` is ALREADY translated —
 * it must not be passed through t() a second time. `state` is the raw English status
 * value from Table 5.2, so it drives both the comparisons and `t('status.' . …)`.
 *
 * Rebuilt for the supervised handover (FR-23 … FR-27). The two confirmations no longer
 * authorise a return — Campus Security does that — so this page's job changed: it has to
 * tell each person, at a glance, where the ITEM is, what THEY must do next, and whether
 * that means going to the security office. The confirmation button therefore appears
 * only once security has recorded the release, and before that the page explains why.
 *
 * Re-dressed for the desktop shell (FR-37). Nothing about the rule changed: the first
 * valid confirmation starts the one-hour window, the other participant must confirm
 * inside it, and an expiry never completes the case. "Found at" and "Collection point"
 * remain two separately labelled rows, because they are two different places and reading
 * one as the other would send somebody to the wrong side of the campus.
 *
 * @var array  $match       Match_ID + Title of the found report.
 * @var array  $status      state, label, and seconds_left while awaiting the second confirmation.
 * @var string $other_name  The other participant's full name.
 * @var array  $case        The custody row (reference, status, timestamps), or null.
 * @var array  $stage       CustodyService::stage() — the derived position in the workflow.
 * @var bool   $is_finder   Is the viewer the person who found the item?
 * @var string $found_at    The location the item was found, in the viewer's language.
 */
$title = t('handover.title');
$matchId = (int)$match['Match_ID'];
$state = (string)($status['state'] ?? '');
/** Badge tone. The state WORD is always inside the badge, so colour only repeats it. */
$tone = match ($state) {
    'Completed'       => 'meu-good',
    'Awaiting_Second' => 'meu-wait',
    'Expired'         => 'meu-bad',
    default           => '',
};
/** `none` is not a stored status, so only a real attempt gets a chip. */
$hasChip = in_array($state, ['Awaiting_First', 'Awaiting_Second', 'Completed', 'Expired'], true);
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('handover.title')) ?></h1>
    <?php /* dir="auto" — the line embeds the item title and the other person's name. */ ?>
    <p class="meu-muted" dir="auto">
      <?= e(t('handover.item_with', ['item' => $match['Title'], 'name' => $other_name])) ?>
    </p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('chat', ['match_id' => $matchId])) ?>">
      <?= meu_icon('message-circle') ?><span><?= e(t('handover.back_to_chat')) ?></span>
    </a>
  </div>
</div>

<div class="meu-grid">
  <div class="meu-panel meu-stack">
    <div class="meu-row">
      <h2 class="meu-panel-title"><?= e(t('handover.status')) ?></h2>
      <?php if ($hasChip): ?>
        <span class="meu-badge <?= e($tone) ?>"><?= e(t('status.' . $state)) ?></span>
      <?php endif; ?>
    </div>
    <p class="mb-0"><?= e($status['label']) ?></p>
    <?php if ($state === 'Awaiting_Second' && isset($status['seconds_left'])): ?>
      <?php /* The window is counting. The clock is NOT marked meu-directional: a clock
               face is not mirrored in an Arabic interface. */ ?>
      <p class="meu-card-meta mb-0">
        <?= meu_icon('clock-3') ?>
        <span><?= e(t('handover.time_left', [
              'min' => (int)floor((int)$status['seconds_left'] / 60),
              'sec' => (int)$status['seconds_left'] % 60,
            ])) ?></span>
      </p>
    <?php endif; ?>
  </div>

  <?php if ($case !== null): ?>
    <div class="meu-panel meu-stack">
      <div class="meu-row">
        <h2 class="meu-panel-title"><?= e(t('common.details')) ?></h2>
      </div>
      <dl class="meu-defs">
        <dt><?= e(t('handover.reference')) ?></dt>
        <dd><code dir="ltr"><?= e((string)$case['Reference']) ?></code></dd>
        <?php /* The place it was FOUND and the place it is COLLECTED are different things
                 and are labelled as such, so neither can be mistaken for the other.
                 dir="auto" keeps a building code such as M1 readable in Arabic. */ ?>
        <dt><?= e(t('handover.found_at')) ?></dt>
        <dd dir="auto"><?= e($found_at) ?></dd>
        <dt><?= e(t('handover.collection_point')) ?></dt>
        <dd dir="auto"><?= e(security_office_name()) ?></dd>
      </dl>
      <p class="meu-help mb-0"><?= e(t('handover.ref_note')) ?></p>
    </div>
  <?php endif; ?>
</div>

<?php
/* The progress timeline. Six stages, derived from the four stored facts by
   CustodyService::stage() — nothing here is a stored "display status" that could drift
   away from the data it describes. */
$steps = [
    'verified'         => 'stage.verified',
    'awaiting_deposit' => 'stage.awaiting_deposit',
    'received'         => 'stage.received',
    'released'         => 'stage.released',
    'confirming'       => 'stage.confirming',
    'completed'        => 'stage.completed',
];
$atIndex = (int)($stage['index'] ?? 0);
?>
<div class="meu-panel meu-stack meu-handover-stage">
  <div class="meu-row">
    <h2 class="meu-panel-title"><?= e(t('handover.timeline')) ?></h2>
  </div>
  <ol class="meu-timeline">
    <?php $i = 0; foreach ($steps as $key => $label): ?>
      <?php
      $done = $i < $atIndex;
      $here = $i === $atIndex;
      $cls  = $done ? 'meu-step-done' : ($here ? 'meu-step-here' : 'meu-step-todo');
      $i++;
      ?>
      <li class="meu-step <?= e($cls) ?>">
        <span class="meu-step-mark" aria-hidden="true"><?= $done
              ? meu_icon('check')
              : ($here ? meu_icon('clock-3') : meu_icon('ellipsis')) ?></span>
        <div class="meu-row-body">
          <span class="meu-step-text"><?= e(t($label)) ?></span>
          <?php if ($here): ?>
            <span class="visually-hidden"><?= e(t('handover.status')) ?></span>
            <span class="meu-muted meu-step-actor"><?= e(t('stage.actor.' . ($stage['actor'] ?? 'none'))) ?></span>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ol>
</div>

<div class="meu-stack meu-handover-notices">
  <?php if (!empty($stage['disputed'])): ?>
    <div class="meu-note" role="status">
      <?= meu_icon('triangle-alert') ?>
      <div><?= e(t('stage.disputed')) ?></div>
    </div>
  <?php endif; ?>

  <?php
  /* What this person must do now. Each notice is addressed to one of the two roles: the
     finder is told to deposit the item, the claimant to wait and then to collect. Neither
     is ever told to meet the other. */
  $custodyStatus = $case === null ? null : (string)$case['Status'];
  ?>
  <?php if ($state !== 'Completed' && $custodyStatus === CustodyService::AWAITING): ?>
    <div class="meu-note <?= $is_finder ? 'meu-note--wait' : 'meu-note--plain' ?>" role="status">
      <?= $is_finder ? meu_icon('shield-alert') : meu_icon('clock-3') ?>
      <div><?= e($is_finder
            ? t('handover.deliver_notice', ['office' => security_office_name()])
            : t('handover.wait_notice')) ?></div>
    </div>
  <?php elseif ($state !== 'Completed' && $custodyStatus === CustodyService::RECEIVED): ?>
    <div class="meu-note <?= $is_finder ? 'meu-note--plain' : 'meu-note--good' ?>" role="status">
      <?= $is_finder ? meu_icon('package-check') : meu_icon('circle-check') ?>
      <div>
        <div><?= e($is_finder ? t('notify.deposit_recorded', ['ref' => (string)$case['Reference']])
                              : t('handover.ready_notice')) ?></div>
        <?php if (!$is_finder && security_office_instructions() !== ''): ?>
          <p class="meu-help mb-0"><?= e(security_office_instructions()) ?></p>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <?php if (in_array($state, ['Completed'], true)): ?>
    <div class="meu-note meu-note--good" role="status">
      <?= meu_icon('circle-check') ?>
      <div>
        <strong><?= e(t('handover.complete_banner')) ?></strong>
        <p class="meu-muted mb-0"><?= e(t('handover.complete_note')) ?></p>
      </div>
    </div>
  <?php elseif ($custodyStatus === CustodyService::RELEASED): ?>
    <?php /* Only now. The wording is the one the requirement specifies, and it differs by
             role: the finder confirms a delivery, the claimant confirms a collection. */ ?>
    <div class="meu-panel meu-stack">
      <form method="post" action="<?= e(url('handover/confirm', ['match_id' => $matchId])) ?>">
        <?= Csrf::field() ?>
        <p class="meu-muted">
          <?= e($is_finder ? t('handover.confirm_finder') : t('handover.confirm_claimant')) ?>
        </p>
        <button class="meu-button" type="submit">
          <?= meu_icon('circle-check') ?><span><?= e(t('handover.confirm_button')) ?></span>
        </button>
      </form>
    </div>
  <?php else: ?>
    <?php /* The button is absent, and the reason is given. The server refuses the action
             as well (HandoverService returns 'awaiting_security'), so this is the
             explanation, not the enforcement. */ ?>
    <div class="meu-note meu-note--plain" role="status">
      <?= meu_icon('lock-keyhole') ?>
      <div><?= e(t('handover.awaiting_security')) ?></div>
    </div>
  <?php endif; ?>
</div>
