<?php
/**
 * The signed-out landing page (FR-37).
 *
 * It renders inside the AUTH shell (`.meu-auth-wrap`), not the desktop workspace: nobody is
 * signed in here, so there is no sidebar to sit beside. That is why this view reuses exactly
 * the same two-panel `meu-auth` structure as register.php and login.php — identity on one
 * side, content on the other — rather than inventing a third shape for one page.
 *
 * The identity panel is deliberately byte-for-byte the same as the one on register.php and
 * login.php: somebody arriving here, then going to sign up, then to sign in, should see one
 * project rather than three pages that happen to share a colour.
 *
 * Nothing here asks for a credential. The two calls to action are links to this project's OWN
 * registration and sign-in routes — this is not the university portal and never asks for a
 * university portal password, which is what `home.project_note` says in so many words.
 *
 * The three steps are the real flow the application implements, in order: report, search, and
 * collect through MEU Campus Security. The supervised handover is mandatory in this project, so
 * the landing page states it rather than implying that two people arrange a meeting themselves.
 */
// No $title. The layout already appends ' · ' . t('app.name') to whatever a page sets, so
// setting the application's own name here produced the tab title
// "Campus Lost & Found · Campus Lost & Found" on the one page every visitor sees first.

/**
 * The three steps, as data: icon, heading key, body key.
 *
 * A loop rather than three near-identical blocks, so a change to the row markup happens once.
 * Every icon id is one of the 94 in MEU_Desktop/INTEGRATION.md — an id that is not in the
 * sprite renders as nothing at all, silently.
 */
$steps = [
    ['file-plus-2',  'home.step_report',  'home.step_report_text'],
    ['search',       'home.step_search',  'home.step_search_text'],
    ['shield-check', 'home.step_collect', 'home.step_collect_text'],
];
?>
<div class="meu-auth meu-glass">

  <?php /* ---------------- the identity panel ---------------- */ ?>
  <div class="meu-auth-brand">
    <p class="meu-auth-kicker">
      <span class="meu-tile meu-tile--sm"><?= meu_icon('package-search') ?></span>
      <span><?= e(t('auth.brand_kicker')) ?></span>
    </p>
    <h1><?= e(t('app.name')) ?></h1>
    <p class="meu-muted meu-auth-lead"><?= e(t('auth.brand_lead')) ?></p>
    <?php /* Decorative: the sentence above already says what the project is, so an alt text
             here would be read out as a duplicate. INTEGRATION.md asks for an empty alt. */ ?>
    <img class="meu-auth-art" src="<?= e(asset('assets/meu/meu-items.svg')) ?>" alt=""
         width="640" height="420">
  </div>

  <?php /* ---------------- what the project does, and the way in ---------------- */ ?>
  <div class="meu-auth-form">
    <?php /* meu-stack supplies the vertical rhythm that `.meu-auth-form form` gives the two
             form pages. This panel has no form, so it needs the stack instead. */ ?>
    <div class="meu-stack">
      <h2 class="meu-title"><?= e(t('home.heading')) ?></h2>
      <p class="meu-muted meu-auth-lead"><?= e(t('app.tagline')) ?></p>

      <div class="meu-stack">
        <?php foreach ($steps as [$icon, $headKey, $textKey]): ?>
          <div class="meu-row">
            <span class="meu-tile"><?= meu_icon($icon) ?></span>
            <div class="meu-row-body">
              <strong><?= e(t($headKey)) ?></strong>
              <p class="meu-muted mb-0"><?= e(t($textKey)) ?></p>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <?php /* Two real routes, in the order the page recommends: a visitor who has no account
               needs the first one. Both are plain links — nothing here is a protected action
               dressed up as a control. */ ?>
      <div class="meu-tools">
        <a class="meu-button" href="<?= e(url('register')) ?>">
          <span><?= e(t('home.register')) ?></span>
          <?= meu_icon('arrow-right', 'meu-directional') ?>
        </a>
        <a class="meu-button meu-button--soft" href="<?= e(url('login')) ?>">
          <?= meu_icon('lock-keyhole') ?><span><?= e(t('home.login')) ?></span>
        </a>
      </div>

      <p class="meu-help meu-next-step">
        <?= meu_icon('graduation-cap') ?>
        <span><?= e(t('home.project_note')) ?></span>
      </p>
    </div>
  </div>
</div>
