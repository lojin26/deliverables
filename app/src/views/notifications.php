<?php
/**
 * In-app notifications (FR-25).
 *
 * Each row was stored as a translation key plus parameters, so this page renders in
 * whichever language the reader is using right now — not the one that happened to be
 * active when the event occurred.
 *
 * Re-dressed for the desktop shell (FR-37): the heading carries the mark-all-read action
 * and every notification is a panel row. Marking everything read CHANGES DATA, so it
 * stays the CSRF-protected POST it always was — it is never turned into a link, which any
 * page could trigger by embedding an image.
 *
 * @var array $items
 */
$title = t('notify.title');

/**
 * An icon per notification kind, so a row is scannable before it is read.
 *
 * Keyed on the stored `Kind` column — English, written by the services — because the
 * rendered text is a display value and keying on it would break the moment the reader
 * switched language. A kind this page has not met falls back to a neutral bell rather
 * than to nothing, so a row written by a newer feature still renders.
 */
$kindIcon = static function (?string $kind): string {
    return match ($kind) {
        'chat'     => 'message-circle',
        'custody'  => 'shield-check',
        'handover' => 'package-check',
        'response' => 'inbox',
        default    => 'bell',
    };
};
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('notify.title')) ?></h1>
    <p class="meu-muted"><?= e(t('notify.lead')) ?></p>
  </div>
  <?php
  /* Only when something IS unread. The button used to appear whenever any notification
     existed, so a reader with nothing unread clicked it and got no flash and no visible
     change — a control that looked broken because it had nothing to do. */
  $unreadHere = 0;
  foreach ($items as $n) {
      if (!$n['is_read']) {
          $unreadHere++;
      }
  }
  ?>
  <?php if ($unreadHere > 0): ?>
    <div class="meu-tools">
      <form method="post" action="<?= e(url('notifications/read')) ?>">
        <?= Csrf::field() ?>
        <button class="meu-button meu-button--soft" type="submit">
          <?= meu_icon('check') ?><span><?= e(t('notify.mark_read')) ?></span>
        </button>
      </form>
    </div>
  <?php endif; ?>
</div>

<?php if (!$items): ?>
  <?php /* An empty inbox is a real state, not an oversight: a new account has nothing
           here, and the page says so rather than showing a blank column. */ ?>
  <div class="meu-note meu-note--plain">
    <?= meu_icon('inbox') ?>
    <div>
      <strong><?= e(t('notify.none_title')) ?></strong>
      <p class="meu-muted mb-0"><?= e(t('notify.none')) ?></p>
    </div>
  </div>
<?php else: ?>
  <div class="meu-stack">
    <?php foreach ($items as $n): ?>
      <?php /* A row is a link only when the notification really has a destination; the
               service returns null for `href` unless the stored route is one this
               application serves. Without one it stays a <div>, so there is never a link
               that leads nowhere. */ ?>
      <?php $tag = $n['href'] ? 'a' : 'div'; ?>
      <<?= $tag ?> class="meu-panel meu-row meu-notice<?= $n['is_read'] ? '' : ' meu-notice--new' ?>"
        <?= $n['href'] ? 'href="' . e($n['href']) . '"' : '' ?>>
        <span class="meu-tile"><?= meu_icon($kindIcon($n['kind'] ?? null)) ?></span>
        <span class="meu-row-body">
          <?php /* dir="auto" because the text embeds a person's name or an item title,
                   which may be in the other script to the interface around it. */ ?>
          <span class="meu-notice-text" dir="auto"><?= e($n['text']) ?></span>
          <span class="meu-card-meta">
            <?= meu_icon('clock-3') ?>
            <span dir="ltr"><?= e($n['created_at']) ?></span>
          </span>
        </span>
        <?php if (!$n['is_read']): ?>
          <?php /* The unread state carries its own word. The previous blank pill said
                   nothing to a screen reader and nothing at all without colour. */ ?>
          <span class="meu-badge meu-wait"><?= e(t('notify.unread_suffix')) ?></span>
        <?php endif; ?>
      </<?= $tag ?>>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
