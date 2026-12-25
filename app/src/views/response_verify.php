<?php
/**
 * The owner of a LOST report answers the finder's private detail (FR-30).
 *
 * The direction of verification is reversed here compared with a found-item claim,
 * because the secret belongs to whoever is holding the item. The finder recorded a
 * detail; the person who lost it must describe it. Neither sees what the other wrote —
 * the comparison happens in MatchingService and nothing of it reaches this page.
 *
 * The desktop layout puts the answer field in its own panel and the two things the owner
 * needs while typing — what is about to happen, and the hint the finder chose to show —
 * beside it, so neither has to be remembered from further up the page. The form, its
 * route, its CSRF field and its single-submission guard (clf-once) are unchanged.
 *
 * @var array $report @var array $response @var ?string $prompt
 */
$title = t('respond.verify_title');
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('respond.verify_title')) ?></h1>
    <?php /* dir="auto" so a Latin title reads correctly inside an Arabic page. */ ?>
    <p class="meu-muted" dir="auto"><?= e((string)$report['Title']) ?></p>
  </div>
</div>

<div class="meu-grid">
  <section class="meu-panel meu-stack">
    <form method="post" action="<?= e(url('responses/verify', ['id' => (int)$response['Response_ID']])) ?>"
          class="clf-once meu-stack">
      <?= Csrf::field() ?>
      <div>
        <label class="meu-label" for="answer"><?= e(t('respond.answer')) ?></label>
        <div class="meu-field">
          <?= meu_icon('fingerprint') ?>
          <input id="answer" name="answer" required maxlength="255" dir="auto" autocomplete="off"
                 placeholder="<?= e(t('respond.answer_ph')) ?>" aria-describedby="a-help">
        </div>
        <p class="meu-help" id="a-help"><?= e(t('respond.answer_help')) ?></p>
      </div>
      <div class="meu-tools">
        <button class="meu-button" type="submit" data-busy="<?= e(t('respond.submitting')) ?>">
          <span><?= e(t('view.verify_button')) ?></span>
        </button>
        <a class="meu-button meu-button--soft" href="<?= e(url('reports/responses', ['id' => (int)$report['Report_ID']])) ?>">
          <?= e(t('respond.cancel')) ?>
        </a>
      </div>
    </form>
  </section>

  <aside class="meu-stack">
    <div class="meu-note">
      <?= meu_icon('shield-check') ?>
      <p class="mb-0"><?= e(t('respond.verify_intro')) ?></p>
    </div>

    <?php if (!empty($prompt)): ?>
      <?php /* The hint the finder chose to show. It is the only thing from their side
               that reaches this page before the answer is checked. */ ?>
      <div class="meu-note">
        <?= meu_icon('key-round') ?>
        <div>
          <strong><?= e(t('respond.prompt_label')) ?></strong>
          <p class="mb-0" dir="auto"><em><?= e((string)$prompt) ?></em></p>
        </div>
      </div>
    <?php endif; ?>
  </aside>
</div>
