<?php
/**
 * The error page — 403, 404 and anything else a controller hands it (FR-37).
 *
 * This is the one view that must look deliberate in BOTH shells: a signed-out visitor who
 * mistypes a route sees it inside `.meu-auth-wrap`, and a signed-in member who opens a case
 * that is not theirs sees it inside `main.meu-shell`. Neither shell gives it a width, so the
 * card centres itself (see `.meu-error-page` at the end of assets/css/styles.css) instead of
 * stretching across a 1920px workspace.
 *
 * The status code is NOT decoration here: `$code` is also the HTTP status the controller
 * already set with http_response_code(), so the page and the response agree.
 *
 * The way back depends on who is reading. Offering "Back to the dashboard" to somebody who is
 * not signed in sends them to a route that would only bounce them to the sign-in page, so a
 * signed-out visitor is sent to the landing page instead.
 *
 * @var int    $code    403, 404, or any other status a caller passes.
 * @var string $message The reason, already translated by the caller. Never user input.
 */
$title  = t('error.title');
$status = (int)$code;
$signed = is_logged_in();

/**
 * An icon and a short, friendly heading per code.
 *
 * `shield-alert` for a refusal, `file-question` for something that is not there, and a neutral
 * `circle-alert` for anything else — so the page still reads as designed for a status this
 * project does not currently raise. All three ids are in MEU_Desktop/INTEGRATION.md.
 */
[$icon, $headingKey] = match ($status) {
    403     => ['shield-alert',  'error.heading_403'],
    404     => ['file-question', 'error.heading_404'],
    default => ['circle-alert',  'error.heading_other'],
};
?>
<div class="meu-error-page">
  <div class="meu-panel meu-stack meu-error-card">
    <span class="meu-tile"><?= meu_icon($icon) ?></span>

    <?php /* The code in words as well as digits: "Error 404" is announced, where a bare
             number read on its own is not. */ ?>
    <span class="meu-badge"><?= e(t('error.code', ['code' => num($status)])) ?></span>

    <h1 class="meu-title"><?= e(t($headingKey)) ?></h1>
    <p class="meu-muted"><?= e($message) ?></p>

    <div class="meu-tools">
      <a class="meu-button" href="<?= e(url($signed ? 'dashboard' : 'home')) ?>">
        <?= meu_icon($signed ? 'layout-dashboard' : 'house') ?>
        <span><?= e(t($signed ? 'error.back_home' : 'error.back_start')) ?></span>
      </a>
    </div>
  </div>
</div>
