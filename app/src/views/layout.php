<?php
/**
 * The desktop shell (FR-37).
 *
 * Two shapes, chosen by whether somebody is signed in:
 *
 *   signed out -> meu-auth-header + meu-auth-wrap, for the two-panel identity/form layout
 *   signed in  -> meu-desktop: a persistent meu-sidebar, then meu-workspace
 *                 (meu-topbar + meu-shell)
 *
 * The sidebar is written FIRST in the markup and the grid places it on the correct side by
 * itself: CSS grid follows the document direction, so `dir="rtl"` moves it to the right with no
 * second stylesheet, no duplicated template and no `:dir()` override. That is also why there is
 * exactly one layout file rather than one per direction.
 *
 * This is a desktop web page, not a phone shell: no fixed bottom navigation, no device frame, no
 * separate narrow build. The narrow rules in meu.css exist so a RESIZED or ZOOMED desktop window
 * stays usable, which is a different requirement from a mobile layout and is why they collapse
 * the grid instead of switching to another design.
 *
 * @var string $content
 */
$u     = current_user();
$langs = languages();
$cur   = lang();
$dir   = text_dir();
$route = is_string($_GET['r'] ?? null) ? (string)$_GET['r'] : 'home';

/** Active when the route matches exactly, or when it is a child of a section. */
$isActive = static fn(string $r): bool => $route === $r || str_starts_with($route, $r . '/');

// Bootstrap ships a separate right-to-left build; the two are not interchangeable.
$bootstrapCss = is_rtl() ? 'assets/vendor/bootstrap/bootstrap.rtl.min.css'
                         : 'assets/vendor/bootstrap/bootstrap.min.css';

/**
 * The sidebar links, as data.
 *
 * Built here so the template below stays a loop rather than fifteen near-identical blocks, and
 * so the officer's and administrator's extra entries are added by one visible condition each.
 * Every entry is a REAL route from src/routes.php — a link that renders but leads nowhere would
 * be exactly the "purely visual control" the brief forbids.
 */
$navMain = [];
if ($u) {
    $navMain[] = ['dashboard',      'layout-dashboard', t('nav.dashboard')];
    $navMain[] = ['search',         'search',           t('nav.search')];
    $navMain[] = ['reports/new',    'file-plus-2',      t('nav.report_item')];
    $navMain[] = ['reports/mine',   'clipboard-list',   t('nav.my_reports')];
    $navMain[] = ['matches/mine',   'package-check',    t('nav.my_matches')];
    $navMain[] = ['responses/mine', 'message-square-text', t('respond.my_responses')];
    // The security desk is offered to officers and to administrators. An officer sees this and
    // NOT the admin link: the role carries the custody powers and nothing else.
    if (is_security()) {
        $navMain[] = ['security', 'shield-check', t('nav.security')];
    }
    if (is_admin()) {
        $navMain[] = ['admin', 'settings', t('nav.admin')];
    }
}

/**
 * Unread notifications, read once per page.
 *
 * A failure here must never take the whole page down — a database built before the feature has
 * no notifications table — so it degrades to zero rather than throwing.
 */
$unread = 0;
if ($u) {
    try {
        $unread = app()->notify->unreadCount((int)$u['User_ID']);
    } catch (Throwable) {
        $unread = 0;
    }
}
?>
<!doctype html>
<html lang="<?= e($langs[$cur]['html_lang']) ?>" dir="<?= e($dir) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light">
  <title><?= isset($title) ? e($title) . ' · ' : '' ?><?= e(t('app.name')) ?></title>
  <link href="<?= e(asset($bootstrapCss)) ?>" rel="stylesheet">
  <link href="<?= e(asset('assets/css/styles.css')) ?>" rel="stylesheet">
  <?php /* The MEU theme loads LAST so its variables win over both Bootstrap and the project's
           own base stylesheet, which is the order INTEGRATION.md specifies. */ ?>
  <link href="<?= e(asset('assets/meu/meu.css')) ?>" rel="stylesheet">
  <link rel="icon" href="<?= e(asset('assets/img/favicon.svg')) ?>" type="image/svg+xml">
</head>
<body class="meu-app">
<a class="skip-link" href="#main"><?= e(t('nav.skip_to_content')) ?></a>

<?php if ($u): ?>
  <?php /* ------------------------- signed in: the desktop workspace ------------------------- */ ?>
  <div class="meu-desktop">

    <aside class="meu-sidebar">
      <a href="<?= e(url('dashboard')) ?>" class="meu-sidebar-brand">
        <img class="meu-logo" width="1200" height="247"
             src="<?= e(asset('assets/meu/meu-logo.jpg')) ?>"
             alt="<?= e(t('desk.university')) ?>">
        <span class="meu-sidebar-title"><?= e(t('app.name')) ?></span>
      </a>

      <nav class="meu-nav" aria-label="<?= e(t('nav.primary')) ?>">
        <?php foreach ($navMain as [$r, $icon, $label]): ?>
          <a href="<?= e(url($r)) ?>"<?= $isActive($r) ? ' aria-current="page"' : '' ?>>
            <?= meu_icon($icon) ?><span><?= e($label) ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <div class="meu-sidebar-footer meu-nav">
        <?php /* My account sits here rather than in the main list above: it is about the
                 account, not about items, and the list above is the work somebody came to
                 do. It is a real route, reachable by Tab, and carries aria-current so the
                 sidebar agrees with the page you are on. */ ?>
        <a href="<?= e(url('account')) ?>"<?= $isActive('account') ? ' aria-current="page"' : '' ?>>
          <?= meu_icon('circle-user-round') ?><span><?= e(t('nav.my_account')) ?></span>
        </a>
        <?php /* The official campus map, opened in a new tab. No form data is ever sent to it:
                 it is a plain link to a public page, carrying no query of ours. */ ?>
        <a href="https://www.meu.edu.jo/<?= is_rtl() ? 'ar/' : '' ?>about/meu-map"
           target="_blank" rel="noopener noreferrer">
          <?= meu_icon('map') ?><span><?= e(t('nav.campus_map')) ?></span>
        </a>
        <?php /* Logout stays the existing CSRF-protected POST. A link would make it a GET that
                 any page could trigger. */ ?>
        <form method="post" action="<?= e(url('logout')) ?>" class="meu-logout-form">
          <?= Csrf::field() ?>
          <button type="submit"><?= meu_icon('log-out') ?><span><?= e(t('nav.logout')) ?></span></button>
        </form>
      </div>
    </aside>

    <div class="meu-workspace">
      <header class="meu-topbar">
        <div class="meu-tools">
          <?php /* EN and AR in the same order in both languages, as INTEGRATION.md requires, so
                   the control does not appear to move when the page direction flips. */ ?>
          <div class="meu-switch" role="group" aria-label="<?= e(t('lang.switch')) ?>">
            <?php foreach ($langs as $code => $meta): ?>
              <a href="<?= e(url('lang', ['set' => $code, 'back' => current_path()])) ?>"
                 lang="<?= e($meta['html_lang']) ?>"
                 <?= $code === $cur ? 'aria-current="true"' : '' ?>
                 title="<?= e(t($code === 'ar' ? 'lang.switch_to_ar' : 'lang.switch_to_en')) ?>"><?= e($meta['label']) ?></a>
            <?php endforeach; ?>
          </div>

          <a class="meu-icon-button meu-bell" href="<?= e(url('notifications')) ?>"
             <?= $isActive('notifications') ? 'aria-current="page"' : '' ?>>
            <?= meu_icon($unread > 0 ? 'bell-ring' : 'bell') ?>
            <span class="visually-hidden"><?= e(t('nav.notifications')) ?></span>
            <?php if ($unread > 0): ?>
              <span class="meu-bell-dot"><?= e(num($unread)) ?>
                <span class="visually-hidden"><?= e(t('notify.unread_suffix')) ?></span>
              </span>
            <?php endif; ?>
          </a>
        </div>

        <div class="meu-tools meu-identity">
          <span class="meu-muted meu-grad"><?= meu_icon('graduation-cap') ?><?= e(t('desk.grad_project')) ?></span>
          <span class="meu-topbar-sep" aria-hidden="true"></span>
          <?php /* dir="auto" so a Latin-script name inside an Arabic bar takes its own direction;
                   without it the ellipsis clips the wrong end of the name. */ ?>
          <?php /* The chip leads to My account (FR-38). It used to point at My reports,
                   which was the nearest real route while no account page existed — a
                   stand-in that was reported as a gap rather than disguised. */ ?>
          <a class="meu-row meu-user-chip" href="<?= e(url('account')) ?>"
             <?= $isActive('account') ? 'aria-current="page"' : '' ?>>
            <?= meu_icon('circle-user-round') ?>
            <span class="meu-row-body">
              <strong dir="auto"><?= e($u['Full_Name']) ?></strong>
              <span class="meu-muted meu-role"><?= e(role_label($u['Role'] ?? null)) ?></span>
            </span>
            <?php /* Where the link GOES, for anybody who cannot see that it is an avatar chip.
                     Without it a screen reader announces only "Lina Ahmad Member, link" and a
                     voice-control user has no phrase to speak. Its neighbour in this same row,
                     the bell, carries exactly this for exactly this reason, and the campus-map
                     link even appends "(opens in a new tab)". */ ?>
            <span class="visually-hidden"><?= e(t('nav.my_account')) ?></span>
          </a>
        </div>
      </header>

      <main class="meu-shell" id="main">
        <?php foreach (flash() as $f): ?>
          <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
            <?= e($f['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= e(t('common.close')) ?>"></button>
          </div>
        <?php endforeach; ?>
        <?= $content ?>
      </main>
    </div>
  </div>

<?php else: ?>
  <?php /* ------------------------- signed out: the two-panel shell ------------------------- */ ?>
  <header class="meu-auth-header">
    <a href="<?= e(url('home')) ?>">
      <img class="meu-logo" width="1200" height="247"
           src="<?= e(asset('assets/meu/meu-logo.jpg')) ?>"
           alt="<?= e(t('desk.university')) ?>">
    </a>
    <div class="meu-tools">
      <?php /* Whichever page you are NOT on. One form for everybody means one link each way. */ ?>
      <?php if ($route === 'register'): ?>
        <span class="meu-muted"><?= e(t('auth.already')) ?></span>
        <a class="meu-auth-swap" href="<?= e(url('login')) ?>"><?= e(t('auth.sign_in_link')) ?></a>
      <?php else: ?>
        <span class="meu-muted"><?= e(t('auth.no_account')) ?></span>
        <a class="meu-auth-swap" href="<?= e(url('register')) ?>"><?= e(t('auth.create_link')) ?></a>
      <?php endif; ?>
      <div class="meu-switch" role="group" aria-label="<?= e(t('lang.switch')) ?>">
        <?php foreach ($langs as $code => $meta): ?>
          <a href="<?= e(url('lang', ['set' => $code, 'back' => current_path()])) ?>"
             lang="<?= e($meta['html_lang']) ?>"
             <?= $code === $cur ? 'aria-current="true"' : '' ?>
             title="<?= e(t($code === 'ar' ? 'lang.switch_to_ar' : 'lang.switch_to_en')) ?>"><?= e($meta['label']) ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </header>

  <div class="meu-auth-wrap" id="main">
    <?php foreach (flash() as $f): ?>
      <div class="meu-auth-flash alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
        <?= e($f['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= e(t('common.close')) ?>"></button>
      </div>
    <?php endforeach; ?>
    <?= $content ?>
  </div>

  <footer class="meu-auth-footer">
    <?= meu_icon('graduation-cap') ?><span><?= e(t('desk.footer')) ?></span>
  </footer>
<?php endif; ?>

<script src="<?= e(asset('assets/vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('assets/js/app.js')) ?>"></script>
</body>
</html>
