<?php
/**
 * My account (FR-38) — the one page about the account rather than about items.
 *
 * Three columns of content in two columns of layout: what the account IS on the left
 * (read-only facts, then the two things the owner may change), and what has HAPPENED to it
 * on the right. The split is `meu-account-grid`, which collapses to one column when the
 * window is narrow — the same resized-desktop rule the rest of the theme uses, not a
 * separate narrow design.
 *
 * Nothing on this page is a control that only looks like one. Each form posts to a real
 * route, carries a CSRF token, and works with JavaScript switched off; the reveal buttons
 * are the project's existing `.meu-reveal`, which app.js binds and which leave the field a
 * password field if the script never runs.
 *
 * @var array $account  User_ID, Full_Name, Email, Role, Account_Status, Email_Verified_At,
 *                      Created_At. Password_Hash is NOT selected, so no edit to this file
 *                      can render it.
 * @var array $counts   reports / matches / responses, all for this account.
 * @var array $events   Up to ten recent account events, newest first.
 * @var array $old      A display name that was rejected, so it is not silently lost.
 */
$title = t('nav.my_account');

/**
 * A stored timestamp, converted to the display timezone.
 *
 * This used to print the raw UTC string, so a member in Amman read every time on this
 * page — when the account was created, when each sign-in happened — as three hours
 * earlier than their own clock. local_time() also returns the dash for a timestamp that
 * has not happened, which is what this closure did by hand.
 */
$fmt = static fn(?string $ts): string => local_time($ts);

/**
 * What each recorded action is CALLED, as a match over literal keys rather than
 * t('account.ev_' . $action).
 *
 * Built as literals on purpose: tests/test_i18n.php scans the source for `t('literal')`
 * and proves every key exists in both catalogues. A key assembled from a column value is
 * invisible to that scan, so a missing one would reach the page as a raw key — which is
 * precisely the failure that suite exists to prevent.
 */
$eventLabel = static fn(string $a): string => match ($a) {
    'LOGIN'                   => t('account.ev_login'),
    'LOGIN_FAILED'            => t('account.ev_login_failed'),
    'REGISTER'                => t('account.ev_register'),
    'EMAIL_VERIFIED'          => t('account.ev_email_verified'),
    'PASSWORD_CHANGED'        => t('account.ev_password_changed'),
    'PASSWORD_CHANGE_REFUSED' => t('account.ev_password_refused'),
    'NAME_CHANGED'            => t('account.ev_name_changed'),
    default                   => t('account.ev_other'),
};

/** An icon per event, so the list is scannable before it is read. */
$eventIcon = static fn(string $a): string => match ($a) {
    'LOGIN'                   => 'lock-keyhole-open',
    'LOGIN_FAILED'            => 'shield-alert',
    'REGISTER'                => 'user-round-check',
    'EMAIL_VERIFIED'          => 'badge-check',
    'PASSWORD_CHANGED'        => 'lock-keyhole',
    'PASSWORD_CHANGE_REFUSED' => 'shield-alert',
    'NAME_CHANGED'            => 'pencil',
    default                   => 'clock-3',
};

/** The access level, as a word plus the icon that already stands for it in Admin → Users. */
$roleIcon = match ($account['Role'] ?? null) {
    'Admin'    => 'shield',
    'Security' => 'shield-check',
    default    => 'circle-user-round',
};

$counters = [
    ['account.counter_reports',   (int)($counts['reports'] ?? 0),   'clipboard-list',      'reports/mine'],
    ['account.counter_matches',   (int)($counts['matches'] ?? 0),   'package-check',       'matches/mine'],
    ['account.counter_responses', (int)($counts['responses'] ?? 0), 'message-square-text', 'responses/mine'],
];

// The other language, for the one-line switch below. Built from languages() rather than
// written as "ar" so adding a third language does not leave this panel claiming there are
// only two.
$otherLang = lang() === 'ar' ? 'en' : 'ar';
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('nav.my_account')) ?></h1>
    <p class="meu-muted"><?= e(t('account.lead')) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('reports/mine')) ?>">
      <?= meu_icon('clipboard-list') ?><span><?= e(t('nav.my_reports')) ?></span>
    </a>
  </div>
</div>

<div class="meu-account-grid">

  <?php /* ---------------------------- what the account is ---------------------------- */ ?>
  <div class="meu-stack">

    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon($roleIcon) ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.details')) ?></h2>
      </div>

      <dl class="meu-facts">
        <dt><?= meu_icon('user-round') ?><span><?= e(t('auth.full_name')) ?></span></dt>
        <?php /* dir="auto" so a Latin-script name reads correctly on an Arabic page and
                 an Arabic name on an English one. */ ?>
        <dd dir="auto"><?= e((string)$account['Full_Name']) ?></dd>

        <dt><?= meu_icon('mail') ?><span><?= e(t('auth.email')) ?></span></dt>
        <?php /* dir="ltr" keeps the "@" and the dots in place inside a right-to-left page. */ ?>
        <dd><span dir="ltr"><?= e((string)$account['Email']) ?></span></dd>

        <dt><?= meu_icon($roleIcon) ?><span><?= e(t('account.access_level')) ?></span></dt>
        <?php /* role_label(): Student and Staff both read as "Member", because once the
                 signup form stopped asking, the stored value is the server's default and
                 not a fact about this person. The raw value is shown to an administrator
                 in Admin → Users, labelled as the internal value it is — not here. */ ?>
        <dd><?= e(role_label($account['Role'] ?? null)) ?></dd>

        <dt><?= meu_icon('circle-check') ?><span><?= e(t('common.status')) ?></span></dt>
        <dd><span class="meu-badge meu-good"><?= e(t('status.' . (string)$account['Account_Status'])) ?></span></dd>

        <?php
        /*
         * "Email confirmed" is only true when an email was actually confirmed.
         *
         * In this demonstration build it never is: DEMO_MODE activates an account at
         * registration, writes Email_Verified_At there and then, and sends no message — the
         * email_verifications table stays empty and the activity log holds no EMAIL_VERIFIED
         * row. Printing "Email confirmed" beside that timestamp would state as verified
         * something nobody checked, which is the one thing this project does not do with a
         * role, an affiliation or an address.
         *
         * So the row says what the timestamp MEANS in the build you are running: "Account
         * activated" with the reason, or "Email confirmed" where a real confirmation happened.
         */
        $demo = cfg_bool('DEMO_MODE', true);
        $confirmedAt = (string)($account['Email_Verified_At'] ?? '');
        ?>
        <dt><?= meu_icon('badge-check') ?>
          <span><?= e($demo ? t('account.activated_at') : t('account.email_verified_at')) ?></span>
        </dt>
        <dd>
          <?php if ($confirmedAt !== ''): ?>
            <span dir="ltr"><?= e($fmt($confirmedAt)) ?></span>
            <?php if ($demo): ?>
              <span class="meu-muted"><?= e(t('account.demo_not_confirmed')) ?></span>
            <?php endif; ?>
          <?php else: ?>
            <span class="meu-muted"><?= e(t('account.not_verified')) ?></span>
          <?php endif; ?>
        </dd>

        <dt><?= meu_icon('calendar-days') ?><span><?= e(t('account.member_since')) ?></span></dt>
        <dd><span dir="ltr"><?= e($fmt($account['Created_At'])) ?></span></dd>
      </dl>

      <p class="meu-help meu-help--icon"><?= meu_icon('info') ?><span><?= e(t('account.email_fixed')) ?></span></p>
      <p class="meu-help meu-help--icon"><?= meu_icon('shield') ?><span><?= e(t('account.role_fixed')) ?></span></p>
    </section>

    <?php /* ---------------------------- change the display name ---------------------- */ ?>
    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('pencil') ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.change_name')) ?></h2>
      </div>

      <?php /* novalidate, as the registration form carries it and for the same reason: the
               browser's own validation bubble cannot be translated or styled, so without this
               a rejected field is explained in the BROWSER's language and the project's
               Arabic message is never reached. The server validates regardless. */ ?>
      <form method="post" action="<?= e(url('account/name')) ?>" novalidate class="meu-stack clf-once">
        <?= Csrf::field() ?>
        <div>
          <label class="meu-label" for="account-name"><?= e(t('auth.full_name')) ?></label>
          <div class="meu-field">
            <?= meu_icon('user-round') ?>
            <?php /* The stored name is the starting value, so the field shows what it is
                     about to change rather than an empty box. A rejected submission comes
                     back in $old instead, so the correction is made to what was typed. */ ?>
            <input id="account-name" name="full_name" type="text" required
                   autocomplete="name" maxlength="100" dir="auto"
                   aria-describedby="account-name-help"
                   value="<?= e($old['full_name'] ?? (string)$account['Full_Name']) ?>">
          </div>
          <p class="meu-help" id="account-name-help"><?= e(t('account.name_help')) ?></p>
        </div>
        <div class="meu-tools">
          <?php /* data-busy must say something NEW. app.js replaces the button's children with
                   a bare text node, so setting it to the button's own label removed the icon
                   and changed no word — the disabled state read as a rendering glitch rather
                   than as progress. */ ?>
          <button class="meu-button" type="submit" data-busy="<?= e(t('account.saving')) ?>">
            <?= meu_icon('save') ?><span><?= e(t('account.save_name')) ?></span>
          </button>
        </div>
      </form>
    </section>

    <?php /* ---------------------------- change the password ------------------------- */ ?>
    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('lock-keyhole') ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.change_password')) ?></h2>
      </div>

      <?php /* Said before the fields, not after them: this application has its own accounts
               and never asks for a university portal password. The same sentence the public
               home page makes, in the one place somebody is about to type a password. */ ?>
      <p class="meu-help meu-help--icon"><?= meu_icon('info') ?><span><?= e(t('account.password_help')) ?></span></p>

      <?php /* No clf-once here. If the server refuses the change the person is sent back to
               this page to try again, and a button disabled by the previous attempt would
               make the second one impossible without a reload. */ ?>
      <form method="post" action="<?= e(url('account/password')) ?>" novalidate class="meu-stack">
        <?= Csrf::field() ?>

        <?php
        /**
         * The three password fields, as data, so the markup below is one loop.
         *
         * Writing them out three times is how the second one ends up with the first one's
         * `id` — and a label that points at the wrong field is invisible to anybody who
         * can see the form and completely breaks it for anybody who cannot.
         *
         * Nothing is ever redisplayed in these: a rejected form comes back empty, because
         * repopulating a password field writes a live credential into the HTML of a page
         * that caches and browser history are free to keep.
         */
        $pwFields = [
            ['current_password', t('account.current_password'), 'current-password', null],
            ['new_password',     t('account.new_password'),     'new-password',
                t('auth.password_hint', ['n' => num(Auth::MIN_PASSWORD_LENGTH)])],
            ['confirm_password', t('account.confirm_password'), 'new-password', null],
        ];
        ?>
        <?php foreach ($pwFields as [$name, $label, $autocomplete, $help]): ?>
          <div>
            <label class="meu-label" for="<?= e($name) ?>"><?= e($label) ?></label>
            <div class="meu-field">
              <?= meu_icon('lock-keyhole') ?>
              <input id="<?= e($name) ?>" name="<?= e($name) ?>" type="password" required
                     autocomplete="<?= e($autocomplete) ?>"
                     <?= $name === 'current_password' ? '' : 'minlength="' . (int)Auth::MIN_PASSWORD_LENGTH . '"' ?>
                     <?= $help !== null ? 'aria-describedby="' . e($name) . '-help"' : '' ?>>
              <?php /* A real <button> in the markup, reachable by Tab and operable by
                       Enter and Space. app.js only binds it; without JavaScript the field
                       simply stays a password field, which is the safe way to fail. */ ?>
              <button type="button" class="meu-icon-button meu-icon-button--quiet meu-reveal"
                      data-reveal="<?= e($name) ?>"
                      <?php /* The FIELD'S OWN label is part of the accessible name. Three
                               buttons all called "Show password" appear in a screen reader's
                               buttons list as three identical rows, and a voice-control user
                               saying "click Show password" gets an ambiguity prompt instead of
                               an action — aria-controls pairs them, but no mainstream screen
                               reader announces it. The registration form can safely use the
                               bare label because it has exactly one password field. */ ?>
                      data-label-show="<?= e($label . ' — ' . t('auth.show_password')) ?>"
                      data-label-hide="<?= e($label . ' — ' . t('auth.hide_password')) ?>"
                      aria-controls="<?= e($name) ?>" aria-pressed="false"
                      aria-label="<?= e($label . ' — ' . t('auth.show_password')) ?>">
                <?= meu_icon('eye') ?>
              </button>
            </div>
            <?php if ($help !== null): ?>
              <p class="meu-help" id="<?= e($name) ?>-help"><?= e($help) ?></p>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>

        <div class="meu-tools">
          <button class="meu-button" type="submit">
            <?= meu_icon('lock-keyhole') ?><span><?= e(t('account.save_password')) ?></span>
          </button>
        </div>
        <p class="meu-help meu-help--icon"><?= meu_icon('info') ?><span><?= e(t('account.password_note')) ?></span></p>
      </form>
    </section>
  </div>

  <?php /* ---------------------------- what has happened to it ---------------------- */ ?>
  <div class="meu-stack">

    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('layout-dashboard') ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.activity')) ?></h2>
      </div>
      <div class="meu-stack">
        <?php foreach ($counters as [$key, $n, $icon, $route]): ?>
          <a class="meu-row meu-account-counter" href="<?= e(url($route)) ?>">
            <span class="meu-tile meu-tile--sm"><?= meu_icon($icon) ?></span>
            <span class="meu-row-body">
              <strong class="meu-counter-value"><?= e(num($n)) ?></strong>
              <span class="meu-muted"><?= e(t($key)) ?></span>
            </span>
            <?= meu_icon('chevron-right', 'meu-directional') ?>
          </a>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('languages') ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.language')) ?></h2>
      </div>
      <p class="meu-muted"><?= e(t('account.language_current')) ?></p>
      <?php /* The SAME route the switch in the top bar uses — one mechanism, not a second
               copy of it — and `back` returns the reader to this page. safe_internal_url()
               accepts only a route from this application's own table, so the parameter
               cannot be turned into an off-site redirect. */ ?>
      <?php /* NO lang attribute. The button's TEXT is in the page's own language — "Switch to
               Arabic" is English — so declaring the TARGET language here told a screen reader
               to read English words with an Arabic voice and Arabic words with an English one.
               The one control that lets an Arabic reader leave Arabic was the one control they
               could not hear (WCAG 3.1.2). The switch in the top bar is different and keeps its
               attribute correctly: its text really is the other language's own name. */ ?>
      <a class="meu-button meu-button--soft"
         href="<?= e(url('lang', ['set' => $otherLang, 'back' => current_path()])) ?>">
        <?= meu_icon('languages') ?><span><?= e(t('account.language_switch')) ?></span>
      </a>
    </section>

    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('clock-3') ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.recent')) ?></h2>
      </div>
      <p class="meu-muted"><?= e(t('account.recent_lead')) ?></p>

      <?php if (!$events): ?>
        <?php /* A real state: a database restored without its log, or an account whose
                 events predate the log, shows this rather than an empty box. */ ?>
        <div class="meu-note meu-note--plain">
          <?= meu_icon('inbox') ?>
          <div><p class="meu-muted mb-0"><?= e(t('account.no_activity')) ?></p></div>
        </div>
      <?php else: ?>
        <ol class="meu-trail">
          <?php foreach ($events as $ev): ?>
            <?php $action = (string)$ev['Action']; ?>
            <li>
              <span class="meu-tile meu-tile--sm"><?= meu_icon($eventIcon($action)) ?></span>
              <span class="meu-row-body">
                <strong><?= e($eventLabel($action)) ?></strong>
                <span class="meu-card-meta">
                  <?= meu_icon('clock-3') ?>
                  <span dir="ltr"><?= e($fmt($ev['Created_At'])) ?></span>
                </span>
                <?php if ($action === 'NAME_CHANGED' && ($ev['Details'] ?? '') !== ''): ?>
                  <?php /* The previous name, which is the whole value of recording the
                           change. Not secret, and exactly what a dispute about who
                           collected an item needs. */ ?>
                  <span class="meu-muted" dir="auto"><?= e((string)$ev['Details']) ?></span>
                <?php endif; ?>
              </span>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </section>

    <section class="meu-panel">
      <div class="meu-panel-head">
        <span class="meu-tile meu-tile--sm"><?= meu_icon('circle-alert') ?></span>
        <h2 class="meu-panel-title"><?= e(t('account.cannot_change')) ?></h2>
      </div>
      <?php /* Stated rather than offered. A delete button that did not delete, or an email
               field that did not re-verify, would each be a control that lies about what
               it does — which is worse than the honest absence of one. */ ?>
      <p class="meu-muted mb-0"><?= e(t('account.no_delete')) ?></p>
    </section>
  </div>
</div>
