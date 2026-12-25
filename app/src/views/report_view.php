<?php
$title = t('common.details');
/**
 * One report, and whatever this particular viewer is allowed to do with it (FR-29 … FR-34).
 *
 * The interaction area below is CONTEXTUAL: what it offers depends on the report's type
 * and status, on whether the viewer owns it, on whether they have already responded, and
 * on how far any ownership verification has got. Every one of those decisions was made
 * in the controller; this file only renders the answer.
 *
 * ON `<details>` RATHER THAN A MODAL. The response form is a native disclosure widget,
 * not a Bootstrap modal. A modal needs JavaScript to open, and a form that cannot be
 * opened without JavaScript is worse than one that looks slightly less fashionable — this
 * is the only route by which a student can say "I found your wallet". `<details>` opens
 * with no script at all, is keyboard-accessible and announced correctly by screen
 * readers, and is styled here as the kit's button with the panel beneath it.
 *
 * @var array  $report @var array $images @var bool $is_owner
 * @var ?array $my_claim @var bool $can_claim @var ?array $my_response
 * @var int    $response_count @var string $respond_refusal
 * @var array  $my_found_reports @var array $my_lost_reports @var array $locations
 * @var string $max_upload
 */
$answerMax = 255;

// Status colour is decoration only: every pill also carries the translated status word, so
// the state is never conveyed by colour alone.
$statusChips = [
    'Active'    => '',
    'Matched'   => 'meu-wait',
    'Completed' => 'meu-good',
    'Closed'    => '',
];
$statusChip = $statusChips[$report['Status']] ?? '';
?>
<?php /* "Back" points towards the start of the line: the left in English, the right in
         Arabic. meu-directional mirrors the arrow with the page direction, so there is no
         physical left/right anywhere in this view. */ ?>
<nav class="mb-3" aria-label="<?= e(t('view.back_to_search')) ?>">
  <a class="meu-card-link" href="<?= e(url('search')) ?>">
    <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('view.back_to_search')) ?></span>
  </a>
</nav>

<div class="meu-page-head">
  <div>
    <?php /* dir="auto" on everything the reporter typed: the browser takes the direction
             from the text itself, so an English title inside the Arabic interface (or the
             reverse) still shows its punctuation on the correct side. */ ?>
    <h1 class="meu-title" dir="auto"><?= e($report['Title']) ?></h1>
    <p class="meu-card-meta">
      <?= meu_icon('map-pin') ?>
      <?php /* Where it was REPORTED. The handover place is a separate thing and is never
               mixed into this line. Building codes such as M1 stay readable in Arabic. */ ?>
      <span dir="auto">
        <?= e(ref_name($report, 'Category')) ?> &middot;
        <?= e(ref_name($report, 'Location')) ?> &middot;
        <?= e(ref_name($report, 'Campus_Area')) ?>
      </span>
    </p>
  </div>
  <div class="meu-tools">
    <span class="meu-badge <?= $report['Report_Type'] === 'Lost' ? '' : 'meu-good' ?>"><?= e(t('type.' . $report['Report_Type'])) ?></span>
    <span class="meu-badge <?= e($statusChip) ?>"><?= e(t('status.' . $report['Status'])) ?></span>
  </div>
</div>

<div class="meu-panel meu-stack">
  <h2 class="meu-card-title"><?= e(t('common.description')) ?></h2>
  <?php /* The PUBLIC description. The private ownership clue is never rendered here —
           not to the owner, not to a claimant, not to an administrator. */ ?>
  <p class="mb-0" dir="auto"><?= nl2br(e($report['Description'])) ?></p>

  <?php if ($images): ?>
    <div class="meu-report-grid">
      <?php foreach ($images as $img): ?>
        <img class="img-fluid rounded border"
             alt="<?= e(t('view.image_alt', ['title' => $report['Title']])) ?>"
             src="<?= e(url('image', ['id' => (int)$img['Image_ID']])) ?>">
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if (!empty($has_protected_hidden)): ?>
    <?php /* The kit's padlock symbol rather than the padlock emoji, for the reason
             layout.php gives for the brand mark: an emoji is an empty box wherever no
             emoji font is installed, which includes the lab machines and every headless
             browser. The symbol is symmetrical, so it needs no mirroring in Arabic. */ ?>
    <div class="meu-note">
      <?= meu_icon('lock-keyhole') ?>
      <div class="meu-row-body"><?= e(t('view.protected_hidden')) ?></div>
    </div>
  <?php endif; ?>
</div>

<?php /* ---------------- the owner's own report ---------------- */ ?>
<?php if ($is_owner): ?>
  <div class="meu-panel meu-stack mt-4">
    <h2 class="meu-card-title"><?= e(t('card.manage')) ?></h2>
    <p class="meu-muted mb-0">
      <?= e($response_count > 0 ? t('respond.hidden_until') : t('respond.none_help')) ?>
    </p>
    <div class="meu-tools">
      <a class="meu-button" href="<?= e(url('reports/responses', ['id' => (int)$report['Report_ID']])) ?>">
        <?= meu_icon('message-square-text') ?><span><?= e(t('respond.count', ['n' => num($response_count)])) ?></span>
      </a>
      <?php if (in_array($report['Status'], ['Active','Matched'], true)): ?>
        <?php /* Still a POST with its CSRF field and its confirmation prompt. */ ?>
        <form method="post" action="<?= e(url('reports/close', ['id' => (int)$report['Report_ID']])) ?>"
              data-confirm="<?= e(t('view.close_confirm')) ?>">
          <?= Csrf::field() ?>
          <button class="meu-button meu-button--soft" type="submit">
            <?= meu_icon('x') ?><span><?= e(t('view.close_report')) ?></span>
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php /* ---- somebody else's LOST report: offer to say you found it ---- */ ?>
<?php if (!$is_owner && $report['Report_Type'] === 'Lost'): ?>
  <div class="meu-stack mt-4">
  <?php if ($my_response !== null): ?>
    <?php
    $st = (string)$my_response['Status'];
    $tone = match ($st) {
        'Verified' => 'meu-good', 'Rejected', 'Dismissed' => '',
        'Cancelled' => '', default => 'meu-wait',
    };
    $toneIcon = match ($st) {
        'Verified' => 'circle-check', 'Rejected', 'Dismissed' => 'circle-alert',
        'Cancelled' => 'info', default => 'clock-3',
    };
    ?>
    <div class="meu-panel meu-stack">
      <div class="meu-row">
        <span class="meu-tile"><?= meu_icon($toneIcon) ?></span>
        <div class="meu-row-body">
          <span class="meu-badge <?= e($tone) ?>"><?= e(t('respond.status.' . $st)) ?></span>
          <p class="meu-muted mb-0"><?= e(t('respond.hidden_until')) ?></p>
        </div>
      </div>
      <?php if ($st === 'Verified' && $my_response['Match_ID'] !== null): ?>
        <div class="meu-tools">
          <a class="meu-button" href="<?= e(url('chat', ['match_id' => (int)$my_response['Match_ID']])) ?>">
            <?= meu_icon('message-circle') ?><span><?= e(t('respond.act.chat')) ?></span>
          </a>
          <a class="meu-button meu-button--soft" href="<?= e(url('handover', ['match_id' => (int)$my_response['Match_ID']])) ?>">
            <?= meu_icon('package-check') ?><span><?= e(t('respond.act.handover')) ?></span>
          </a>
        </div>
      <?php endif; ?>
    </div>
  <?php elseif ($respond_refusal !== ''): ?>
    <div class="meu-note">
      <?= meu_icon('info') ?>
      <div class="meu-row-body"><?= e(t('respond.refuse.' . $respond_refusal)) ?></div>
    </div>
  <?php else: ?>
    <details class="clf-respond">
      <summary class="meu-button">
        <?= meu_icon('search') ?><span><?= e(t('respond.found_it')) ?></span>
      </summary>
      <div class="meu-panel meu-stack mt-3">
        <h2 class="meu-card-title"><?= e(t('respond.found_it_title')) ?></h2>
        <p class="meu-muted mb-0"><?= e(t('respond.message_help')) ?></p>
        <form method="post" action="<?= e(url('reports/respond')) ?>" enctype="multipart/form-data"
              class="clf-once meu-stack">
          <?= Csrf::field() ?>
          <input type="hidden" name="report_id" value="<?= (int)$report['Report_ID'] ?>">

          <?php /* Either an existing Found report of theirs, or this form creates one —
                   so the same facts are never typed twice. */ ?>
          <div>
            <label class="meu-label" for="existing_found_id"><?= e(t('respond.existing_found')) ?></label>
            <div class="meu-field">
              <?= meu_icon('clipboard-list') ?>
              <select id="existing_found_id" name="existing_found_id">
                <option value=""><?= e(t('respond.existing_none')) ?></option>
                <?php foreach ($my_found_reports as $fr): ?>
                  <option value="<?= (int)$fr['Report_ID'] ?>"><?= e((string)$fr['Title']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="meu-grid">
            <div>
              <label class="meu-label" for="location_id"><?= e(t('respond.where')) ?></label>
              <div class="meu-field">
                <?= meu_icon('map-pin') ?>
                <select id="location_id" name="location_id">
                  <option value=""><?= e(t('common.any')) ?></option>
                  <?php foreach ($locations as $loc): ?>
                    <option value="<?= (int)$loc['Location_ID'] ?>"><?= e(ref_name($loc)) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div>
              <label class="meu-label" for="found_on"><?= e(t('respond.when')) ?></label>
              <div class="meu-field">
                <?= meu_icon('calendar-days') ?>
                <input type="date" id="found_on" name="found_on">
              </div>
            </div>
          </div>

          <div>
            <label class="meu-label" for="clue"><?= e(t('respond.clue')) ?></label>
            <div class="meu-field">
              <?= meu_icon('key-round') ?>
              <input id="clue" name="clue" maxlength="255" dir="auto" autocomplete="off"
                     placeholder="<?= e(t('respond.clue_ph')) ?>" aria-describedby="clue-help">
            </div>
            <p class="meu-help" id="clue-help"><?= e(t('respond.clue_help')) ?></p>
          </div>
          <div>
            <label class="meu-label" for="clue_prompt"><?= e(t('respond.clue_prompt')) ?></label>
            <div class="meu-field">
              <?= meu_icon('badge-help') ?>
              <?php /* 150, because found_item_security.Clue_Prompt is VARCHAR(150) on MySQL. This said
                 255, so a hint of 151-255 characters passed the browser, passed the server
                 (which applies no length rule of its own here) and then threw an uncaught
                 PDOException at the INSERT — a blank HTTP 500 on MySQL, stored fine on
                 SQLite. The other form that writes this column already used 150. */ ?>
              <input id="clue_prompt" name="clue_prompt" maxlength="150" dir="auto"
                     placeholder="<?= e(t('respond.clue_prompt_ph')) ?>">
            </div>
          </div>

          <div>
            <label class="meu-label" for="message"><?= e(t('respond.message')) ?></label>
            <textarea class="meu-input" id="message" name="message" rows="3" maxlength="2000" dir="auto"
                      placeholder="<?= e(t('respond.message_ph')) ?>"></textarea>
          </div>

          <?php /* The image control, shared with the claim form below. `capture` lets a
                   phone open the camera directly; a desktop browser ignores it. */ ?>
          <div>
            <label class="meu-label" for="image-found"><?= e(t('respond.image')) ?></label>
            <div class="meu-field">
              <?= meu_icon('image-plus') ?>
              <input class="clf-image-input" type="file" id="image-found" name="image"
                     accept="image/jpeg,image/png,image/webp" capture="environment"
                     aria-describedby="image-found-help">
            </div>
            <p class="meu-help" id="image-found-help"><?= e(t('respond.image_help', ['max' => $max_upload])) ?></p>
            <div class="clf-image-preview mt-2 d-none">
              <img alt="<?= e(t('respond.image_preview')) ?>" class="clf-preview-img rounded border">
              <button type="button" class="meu-button meu-button--soft clf-image-clear">
                <?= meu_icon('trash-2') ?><span><?= e(t('respond.image_remove')) ?></span>
              </button>
            </div>
          </div>

          <div class="meu-tools">
            <button class="meu-button" type="submit" data-busy="<?= e(t('respond.submitting')) ?>">
              <?= meu_icon('send') ?><span><?= e(t('respond.submit')) ?></span>
            </button>
          </div>
        </form>
      </div>
    </details>
  <?php endif; ?>
  </div>
<?php endif; ?>

<?php /* ------- somebody else's FOUND report: the ownership claim ------- */ ?>
<?php if ($report['Report_Type'] === 'Found' && !$is_owner): ?>
  <div class="meu-stack mt-4">
  <?php if ($my_claim && $my_claim['Status'] === 'Verified'): ?>
    <div class="meu-note">
      <?= meu_icon('circle-check') ?>
      <div class="meu-row-body"><?= e(t('view.verified_banner')) ?></div>
    </div>
    <div class="meu-tools">
      <a class="meu-button" href="<?= e(url('chat', ['match_id' => (int)$my_claim['Match_ID']])) ?>">
        <?= meu_icon('message-circle') ?><span><?= e(t('view.open_chat')) ?></span>
      </a>
      <a class="meu-button meu-button--soft" href="<?= e(url('handover', ['match_id' => (int)$my_claim['Match_ID']])) ?>">
        <?= meu_icon('package-check') ?><span><?= e(t('view.handover')) ?></span>
      </a>
    </div>

  <?php elseif ($my_claim && $my_claim['Status'] === 'Rejected'): ?>
    <div class="meu-note">
      <?= meu_icon('circle-alert') ?>
      <div class="meu-row-body">
        <strong><?= e(t('view.claim_closed_title')) ?></strong>
        <p class="meu-muted mb-0"><?= e(t('view.claim_closed_text')) ?></p>
      </div>
    </div>
    <div class="meu-tools">
      <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
        <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('view.back_to_search')) ?></span>
      </a>
    </div>

  <?php elseif ($my_claim && $my_claim['Status'] === 'Cancelled'): ?>
    <?php /* The route to My matches is kept as its own button: the sentence is one
             translated string, so a link cannot be threaded through the middle of it. */ ?>
    <div class="meu-note">
      <?= meu_icon('info') ?>
      <div class="meu-row-body">
        <strong><?= e(t('view.claim_cancelled_title')) ?></strong>
        <p class="meu-muted mb-0"><?= e(t('view.claim_cancelled_text')) ?></p>
      </div>
    </div>
    <div class="meu-tools">
      <a class="meu-button meu-button--soft" href="<?= e(url('matches/mine')) ?>">
        <?= meu_icon('package-check') ?><span><?= e(t('nav.my_matches')) ?></span>
      </a>
    </div>

  <?php elseif ($can_claim): ?>
    <?php /* "This might be mine". The ownership answer is still the only thing that
             decides the outcome — the message and the photograph travel with the claim
             but cannot influence it, and the answer itself is never stored. The form
             posts to reports/respond so the attempt is RECORDED as a response, which
             is what gives the finder a history to look at and an administrator
             something to review. */ ?>
    <details class="clf-respond" <?= !empty($verify_feedback) ? 'open' : '' ?>>
      <summary class="meu-button">
        <?= meu_icon('pencil') ?><span><?= e(t('respond.mine')) ?></span>
      </summary>
      <div class="meu-panel meu-stack mt-3">
        <h2 class="meu-card-title"><?= e(t('view.prove_title')) ?></h2>
        <?php if (!empty($clue_prompt)): ?>
          <?php /* The finder's public hint. It is a prompt, never the clue itself. */ ?>
          <p class="meu-muted mb-0" dir="auto"><em><?= e($clue_prompt) ?></em></p>
        <?php endif; ?>
        <?php if (!empty($verify_feedback)): ?>
          <?php /* Already translated by the controller. The type is one of the four the
                   claim controllers emit: success, danger, warning or secondary. */ ?>
          <div class="meu-note" role="alert">
            <?= meu_icon(match ($verify_feedback['type']) {
                   'danger' => 'circle-alert', 'warning' => 'triangle-alert',
                   'success' => 'circle-check', default => 'info',
               }) ?>
            <div class="meu-row-body <?= $verify_feedback['type'] === 'danger' ? 'meu-error' : '' ?>"><?= e($verify_feedback['msg']) ?></div>
          </div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('reports/respond')) ?>" enctype="multipart/form-data"
              class="clf-once meu-stack">
          <?= Csrf::field() ?>
          <input type="hidden" name="report_id" value="<?= (int)$report['Report_ID'] ?>">
          <div>
            <label class="meu-label" for="answer"><?= e(t('view.answer_label')) ?></label>
            <div class="meu-field">
              <?= meu_icon('fingerprint') ?>
              <input id="answer" name="answer" required maxlength="<?= $answerMax ?>" dir="auto" autocomplete="off"
                     aria-describedby="answer-help">
            </div>
            <p class="meu-help" id="answer-help"><?= e(t('respond.answer_help')) ?></p>
          </div>
          <div>
            <label class="meu-label" for="message-mine"><?= e(t('respond.message')) ?></label>
            <textarea class="meu-input" id="message-mine" name="message" rows="3" maxlength="2000" dir="auto"
                      placeholder="<?= e(t('respond.message_ph')) ?>" aria-describedby="message-mine-help"></textarea>
            <p class="meu-help" id="message-mine-help"><?= e(t('respond.message_help')) ?></p>
          </div>
          <div>
            <label class="meu-label" for="image-mine"><?= e(t('respond.image')) ?></label>
            <div class="meu-field">
              <?= meu_icon('image-plus') ?>
              <input class="clf-image-input" type="file" id="image-mine" name="image"
                     accept="image/jpeg,image/png,image/webp" capture="environment"
                     aria-describedby="image-mine-help">
            </div>
            <p class="meu-help" id="image-mine-help"><?= e(t('respond.image_help', ['max' => $max_upload])) ?></p>
            <div class="clf-image-preview mt-2 d-none">
              <img alt="<?= e(t('respond.image_preview')) ?>" class="clf-preview-img rounded border">
              <button type="button" class="meu-button meu-button--soft clf-image-clear">
                <?= meu_icon('trash-2') ?><span><?= e(t('respond.image_remove')) ?></span>
              </button>
            </div>
          </div>
          <?php /* Linking a Lost report is EXPLICIT. An earlier version attached one
                   automatically whenever the user had exactly one open report in the
                   same category — which is precisely "associating unrelated reports
                   because they share a category". The choice is now theirs, and
                   "do not link" is a real option. */ ?>
          <?php if ($my_lost_reports): ?>
            <div>
              <label class="meu-label" for="linked_lost_id"><?= e(t('respond.link_lost')) ?></label>
              <div class="meu-field">
                <?= meu_icon('clipboard-list') ?>
                <select id="linked_lost_id" name="linked_lost_id">
                  <option value=""><?= e(t('respond.link_none')) ?></option>
                  <?php foreach ($my_lost_reports as $lr): ?>
                    <option value="<?= (int)$lr['Report_ID'] ?>"><?= e((string)$lr['Title']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          <?php endif; ?>
          <div class="meu-tools">
            <button class="meu-button" type="submit" data-busy="<?= e(t('respond.submitting')) ?>">
              <?= meu_icon('shield-check') ?><span><?= e(t('view.verify_button')) ?></span>
            </button>
          </div>
        </form>
      </div>
    </details>

  <?php else: ?>
    <div class="meu-note">
      <?= meu_icon('info') ?>
      <div class="meu-row-body">
        <strong><?= e(t('view.not_open_title')) ?></strong>
        <p class="meu-muted mb-0">
          <?= e(t('view.not_open_status', ['status' => t('status.' . $report['Status'])])) ?>
          <?php if ($report['Status'] === 'Completed'): ?>
            <?= e(t('view.not_open_completed')) ?>
          <?php elseif ($report['Status'] === 'Closed'): ?>
            <?= e(t('view.not_open_closed')) ?>
          <?php endif; ?>
        </p>
      </div>
    </div>
    <div class="meu-tools">
      <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
        <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('view.back_to_search')) ?></span>
      </a>
    </div>
  <?php endif; ?>
  </div>

<?php endif; ?>
