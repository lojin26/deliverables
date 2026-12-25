<?php
/**
 * Registration — ONE form, for students and staff alike (FR-35, FR-36).
 *
 * What is deliberately absent, and why each absence matters:
 *
 *   - no role <select>, radio group, tab strip or pair of buttons;
 *   - no second "are you a student or staff?" step after this one;
 *   - no hidden role input, and nothing role-shaped carried through error redisplay;
 *   - no second email field, and no separate student/staff address boxes.
 *
 * The visible words "(Student / Staff)" in the label describe WHO MAY REGISTER. They are not
 * a choice and they are not stored. Whichever allowed address somebody uses, the account that
 * results is the ordinary least-privileged one — `Auth::PUBLIC_SIGNUP_ROLE`, never anything
 * read from the request. The server does not look at a role here even if one is posted.
 *
 * @var array $old  The name and address from a rejected submission. No role: the form has none.
 */
$title = t('auth.create_account');

// One id per control, reused by the label and by aria-describedby. Keeping them in variables
// stops the three references drifting apart when the markup is edited later.
$idName = 'full_name';
$idMail = 'email';
$idPass = 'password';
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

  <?php /* ---------------- the form panel ---------------- */ ?>
  <div class="meu-auth-form">
    <h2 class="meu-title"><?= e(t('auth.create_account')) ?></h2>

    <?php /* novalidate: the browser's own bubble cannot be translated or styled, and the
             server validates regardless. The page works with JavaScript disabled — app.js
             only mirrors the same message sooner. */ ?>
    <form method="post" action="<?= e(url('register')) ?>" novalidate class="clf-once">
      <?= Csrf::field() ?>

      <div>
        <label class="meu-label" for="<?= e($idName) ?>"><?= e(t('auth.full_name')) ?></label>
        <div class="meu-field">
          <?= meu_icon('user-round') ?>
          <input id="<?= e($idName) ?>" name="full_name" type="text" required
                 autocomplete="name" maxlength="100" dir="auto"
                 placeholder="<?= e(t('auth.name_placeholder')) ?>"
                 value="<?= e($old['full_name'] ?? '') ?>">
        </div>
      </div>

      <div>
        <?php /* THE one email field. type/name/autocomplete/dir/required are all required by
                 the brief, and `dir="ltr"` keeps the "@" and the dots in place while the page
                 around them runs right to left. */ ?>
        <label class="meu-label" for="<?= e($idMail) ?>"><?= e(t('auth.university_email')) ?></label>
        <div class="meu-field">
          <?= meu_icon('mail') ?>
          <input id="<?= e($idMail) ?>" name="email" type="email" required
                 autocomplete="email" dir="ltr" spellcheck="false"
                 aria-describedby="<?= e($idMail) ?>-help"
                 data-meu-email="1"
                 data-meu-email-error="<?= e(t('val.email_meu')) ?>"
                 placeholder="name@meu.edu.jo"
                 value="<?= e($old['email'] ?? '') ?>">
        </div>
        <?php /* The help text and any error BOTH live under this id, so a screen reader
                 announces whichever is present without the markup changing shape. */ ?>
        <p class="meu-help" id="<?= e($idMail) ?>-help"><?= e(t('auth.meu_hint')) ?></p>
      </div>

      <div>
        <label class="meu-label" for="<?= e($idPass) ?>"><?= e(t('auth.project_password')) ?></label>
        <div class="meu-field">
          <?= meu_icon('lock-keyhole') ?>
          <input id="<?= e($idPass) ?>" name="password" type="password" required minlength="<?= (int)Auth::MIN_PASSWORD_LENGTH ?>"
                 autocomplete="new-password" aria-describedby="<?= e($idPass) ?>-help"
                 placeholder="<?= e(t('auth.pw_placeholder')) ?>">
          <?php /* A real button, not a decorated span: it is reachable by Tab, operable by
                   Enter and Space, and carries its own state. Added with JavaScript would hide
                   it from anybody without JavaScript, so it is in the markup and app.js only
                   binds it — and if the script never runs, the field simply stays a password
                   field, which is the safe direction to fail in. */ ?>
          <button type="button" class="meu-icon-button meu-icon-button--quiet meu-reveal"
                  data-reveal="<?= e($idPass) ?>"
                  data-label-show="<?= e(t('auth.show_password')) ?>"
                  data-label-hide="<?= e(t('auth.hide_password')) ?>"
                  aria-controls="<?= e($idPass) ?>" aria-pressed="false"
                  aria-label="<?= e(t('auth.show_password')) ?>">
            <?= meu_icon('eye') ?>
          </button>
        </div>
        <p class="meu-help" id="<?= e($idPass) ?>-help"><?= e(t('auth.password_hint', ['n' => num(Auth::MIN_PASSWORD_LENGTH)])) ?></p>
      </div>

      <button class="meu-button" type="submit" data-busy="<?= e(t('auth.registering')) ?>">
        <span><?= e(t('auth.create_account')) ?></span>
        <?= meu_icon('arrow-right', 'meu-directional') ?>
      </button>

      <?php /* The next step, stated for the mode this build is actually running in — rather
               than promising an email that a demonstration build never sends. */ ?>
      <p class="meu-help meu-next-step">
        <?= meu_icon('mail') ?>
        <span><?= e(cfg_bool('DEMO_MODE', true) ? t('auth.demo_no_inbox') : t('auth.check_inbox')) ?></span>
      </p>
    </form>
  </div>
</div>
