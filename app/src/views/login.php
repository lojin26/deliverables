<?php
/**
 * Sign in — the same two-panel desktop shell as registration (FR-37).
 *
 * The email field here is the ordinary one: somebody signing in types the address they already
 * registered with, including its full subdomain. It is deliberately NOT run through the MEU
 * rule on the client — an existing account whose address predates the policy must still be able
 * to sign in, and refusing it in the browser would lock out a user the server would accept.
 *
 * @var array $old
 */
$title = t('auth.login_title');
$idMail = 'email';
$idPass = 'password';
?>
<div class="meu-auth meu-glass">

  <div class="meu-auth-brand">
    <p class="meu-auth-kicker">
      <span class="meu-tile meu-tile--sm"><?= meu_icon('package-search') ?></span>
      <span><?= e(t('auth.brand_kicker')) ?></span>
    </p>
    <h1><?= e(t('app.name')) ?></h1>
    <p class="meu-muted meu-auth-lead"><?= e(t('auth.brand_lead')) ?></p>
    <img class="meu-auth-art" src="<?= e(asset('assets/meu/meu-items.svg')) ?>" alt=""
         width="640" height="420">
  </div>

  <div class="meu-auth-form">
    <h2 class="meu-title"><?= e(t('auth.login_title')) ?></h2>

    <form method="post" action="<?= e(url('login')) ?>" novalidate class="clf-once">
      <?= Csrf::field() ?>

      <div>
        <label class="meu-label" for="<?= e($idMail) ?>"><?= e(t('auth.university_email')) ?></label>
        <div class="meu-field">
          <?= meu_icon('mail') ?>
          <input id="<?= e($idMail) ?>" name="email" type="email" required
                 autocomplete="email" dir="ltr" spellcheck="false"
                 placeholder="name@meu.edu.jo"
                 value="<?= e($old['email'] ?? '') ?>">
        </div>
      </div>

      <div>
        <label class="meu-label" for="<?= e($idPass) ?>"><?= e(t('auth.password')) ?></label>
        <div class="meu-field">
          <?= meu_icon('lock-keyhole') ?>
          <input id="<?= e($idPass) ?>" name="password" type="password" required
                 autocomplete="current-password">
          <button type="button" class="meu-icon-button meu-icon-button--quiet meu-reveal"
                  data-reveal="<?= e($idPass) ?>"
                  data-label-show="<?= e(t('auth.show_password')) ?>"
                  data-label-hide="<?= e(t('auth.hide_password')) ?>"
                  aria-controls="<?= e($idPass) ?>" aria-pressed="false"
                  aria-label="<?= e(t('auth.show_password')) ?>">
            <?= meu_icon('eye') ?>
          </button>
        </div>
      </div>

      <button class="meu-button" type="submit" data-busy="<?= e(t('auth.signing_in')) ?>">
        <span><?= e(t('auth.login_title')) ?></span>
        <?= meu_icon('arrow-right', 'meu-directional') ?>
      </button>

      <p class="meu-help meu-next-step">
        <?= meu_icon('circle-plus') ?>
        <span>
          <?= e(t('auth.no_account')) ?>
          <a href="<?= e(url('register')) ?>"><?= e(t('auth.create_link')) ?></a>
        </span>
      </p>
    </form>
  </div>
</div>
