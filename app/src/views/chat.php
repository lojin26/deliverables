<?php
/**
 * Private chat between the two verified participants of a match (FR-14).
 *
 * BIDIRECTIONAL: the author's own messages are moved to the inline END edge by
 * `.chat-msg.msg-me` in the stylesheet (margin-inline-start + text-align: end), which is
 * the right in English and the left in Arabic. Nothing here may add `text-end`,
 * `float-end` or a margin utility of its own — that would be correct in one language and
 * wrong in the other.
 *
 * Re-dressed for the desktop shell (FR-37). The conversation keeps the class names the
 * stylesheet and app.js already know — `.chat-log` (the auto-scroll target, by id too),
 * `.chat-msg`, `.msg-me`, `.bubble`, `.chat-sender`, `.chat-time` — and the desktop look
 * is applied to those same hooks in styles.css. Renaming them would have silently broken
 * both the right-to-left alignment and the scroll-to-newest.
 *
 * NOT added, deliberately: anything that suggests the two of them meet to hand the item
 * over. Every route out of this page goes to the supervised handover.
 *
 * @var array  $match       Match_ID + Title of the found report.
 * @var array  $messages    Conversation history, oldest first, each with its attachment.
 * @var string $max_upload  The largest image this server will actually accept.
 * @var string $other_name  The other participant's full name.
 */
$title = t('chat.title');
$matchId = (int)$match['Match_ID'];
$meId = (int)current_user()['User_ID'];
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('chat.title')) ?></h1>
    <?php /* dir="auto" — the line embeds the other person's name and the item title. */ ?>
    <p class="meu-muted" dir="auto">
      <?= e(t('chat.with', ['name' => $other_name, 'item' => $match['Title']])) ?>
    </p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('handover', ['match_id' => $matchId])) ?>">
      <?= meu_icon('shield-check') ?><span><?= e(t('chat.to_handover')) ?></span>
    </a>
  </div>
</div>

<?php /* The safety notice (FR-27). It is PERSISTENT — rendered on every load, above the
         conversation, not dismissible — because the whole point is that it is in view
         while the two of them are talking about meeting. The rule it states is enforced
         on the server regardless of what they agree here: HandoverService refuses a
         confirmation until Campus Security has recorded the release. */ ?>
<div class="meu-note meu-note--wait meu-chat-safety" role="note">
  <?= meu_icon('shield-alert') ?>
  <div>
    <div><?= e(t('chat.safety_notice')) ?></div>
    <a class="meu-button meu-button--soft" href="<?= e(url('handover', ['match_id' => $matchId])) ?>">
      <?= meu_icon('package-check') ?><span><?= e(t('chat.to_handover')) ?></span>
    </a>
  </div>
</div>

<?php
// The first unread of the other person's messages, so the page can mark where the
// conversation was left. Computed before the loop because the rows are marked read by
// the controller the moment the page is opened — by the time this renders, Is_Read is
// already 1 and the information would otherwise be gone.
$unread = 0;
foreach ($messages as $m) {
    if ((int)$m['Sender_ID'] !== $meId && (int)$m['Is_Read'] === 0) {
        $unread++;
    }
}
?>
<?php if ($unread > 0): ?>
  <p class="meu-chat-unread" aria-live="polite">
    <span class="meu-badge meu-wait"><?= e(num($unread)) ?></span>
    <span class="meu-muted"><?= e(t('chat.unread', ['n' => num($unread)])) ?></span>
  </p>
<?php endif; ?>

<?php /* id so the small script at the bottom can scroll it to the newest message. */ ?>
<div class="chat-log" id="chat-log">
  <?php foreach ($messages as $msg): ?>
    <?php
    $mine = (int)$msg['Sender_ID'] === $meId;
    $hasImage = $msg['Attachment_ID'] !== null;
    $text = trim((string)$msg['Message_Text']);
    ?>
    <div class="chat-msg<?= $mine ? ' msg-me' : '' ?>">
      <div class="chat-sender"><?= $mine ? e(t('chat.you')) : e($other_name) ?></div>
      <?php /* dir="auto" so a message typed in Arabic reads correctly inside the English
               interface and vice versa; the bubble's own alignment is unaffected. */ ?>
      <?php if ($text !== '' || !$hasImage): ?>
        <div class="bubble" dir="auto"><?= nl2br(e($text)) ?></div>
      <?php endif; ?>
      <?php if ($hasImage): ?>
        <?php /* The src is the authorising route, not a file path. Anyone who is not a
                 participant gets 404 from it, so an image cannot be lifted out of a
                 conversation by copying its address. */ ?>
        <a class="chat-image" target="_blank" rel="noopener"
           href="<?= e(url('attachment', ['id' => (int)$msg['Attachment_ID']])) ?>"
           title="<?= e(t('chat.open_image')) ?>">
          <img src="<?= e(url('attachment', ['id' => (int)$msg['Attachment_ID']])) ?>"
               alt="<?= e(t('chat.image_only')) ?>" loading="lazy"
               class="clf-chat-img">
        </a>
      <?php endif; ?>
      <div class="chat-time">
        <?= meu_icon('clock-3') ?>
        <span dir="ltr"><?= e(local_time($msg['Sent_At'])) ?></span>
        <?php /* Reporting a message goes to the administrator's queue, not to the
                 other participant — being told you have been reported is itself a way
                 of pressuring somebody. */ ?>
        <?php if (!$mine): ?>
          <details class="meu-abuse">
            <summary class="clf-link-sm"><?= e(t('respond.act.abuse')) ?></summary>
            <form method="post" action="<?= e(url('abuse/report')) ?>" class="meu-abuse-form">
              <?= Csrf::field() ?>
              <input type="hidden" name="message_id" value="<?= (int)$msg['Message_ID'] ?>">
              <?php /* The id, not just the route. safe_internal_url() keeps a query string, and
                       without match_id the redirect after submitting landed on ?r=chat with
                       no match — chat_guard() then answered 403 "This page is not yours to
                       open", for a report that HAD been filed successfully. */ ?>
              <input type="hidden" name="back" value="chat?match_id=<?= (int)$matchId ?>">
              <textarea class="meu-input" name="reason" rows="2"
                        maxlength="1000" dir="auto" required
                        placeholder="<?= e(t('abuse.reason_ph')) ?>"></textarea>
              <button class="meu-button meu-button--danger" type="submit"><?= e(t('abuse.submit')) ?></button>
            </form>
          </details>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  <?php if (!$messages): ?>
    <p class="chat-empty"><?= e(t('chat.empty')) ?></p>
  <?php endif; ?>
</div>

<form method="post" action="<?= e(url('chat/send', ['match_id' => $matchId])) ?>"
      enctype="multipart/form-data" class="meu-panel meu-chat-form clf-once">
  <?= Csrf::field() ?>
  <div class="meu-toolbar">
    <div class="meu-field">
      <?= meu_icon('message-circle') ?>
      <label class="visually-hidden" for="message"><?= e(t('chat.message_label', ['name' => $other_name])) ?></label>
      <input id="message" name="message" maxlength="2000"
             placeholder="<?= e(t('chat.placeholder')) ?>" autocomplete="off" dir="auto">
      <?php /* A label styled as a button, so the file input itself can stay visually
               hidden while remaining a real, focusable control. */ ?>
      <label class="meu-icon-button meu-icon-button--quiet" for="chat-image">
        <?= meu_icon('paperclip') ?>
        <span class="visually-hidden"><?= e(t('chat.attach')) ?></span>
      </label>
    </div>
    <input class="visually-hidden clf-image-input" type="file" id="chat-image" name="image"
           accept="image/jpeg,image/png,image/webp" capture="environment">
    <button class="meu-button" type="submit" data-busy="<?= e(t('respond.submitting')) ?>">
      <span><?= e(t('chat.send')) ?></span><?= meu_icon('send', 'meu-directional') ?>
    </button>
  </div>
  <p class="meu-help"><?= e(t('chat.attach_help', ['max' => $max_upload])) ?></p>
  <div class="clf-image-preview meu-chat-preview d-none">
    <img alt="<?= e(t('respond.image_preview')) ?>" class="clf-preview-img">
    <button type="button" class="meu-button meu-button--soft clf-image-clear"><?= e(t('respond.image_remove')) ?></button>
  </div>
</form>
