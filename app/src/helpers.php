<?php
/** Small view/request helpers. */
declare(strict_types=1);

/**
 * Does this raw value contain a control character?
 *
 * ONE implementation, because two places need the same rule for the same reason and a rule
 * written twice is a rule free to disagree with itself: the university email check
 * ({@see MeuEmail::reason()}) and the display-name check ({@see Auth::updateDisplayName()}).
 *
 * **Call this BEFORE trimming.** That ordering is the whole point. Trimming first silently
 * swallows a trailing "\r\n" — the sequence that turns a stored value into a header-injection
 * payload the next time something writes it into a mail header or a log line — and the value
 * then passes every later check. Reject first, trim second.
 *
 * Two expressions, not one: the `/u` form covers the C1 range (U+0080–U+009F) but returns
 * false on a byte sequence that is not valid UTF-8, and the plain form covers C0 and DEL
 * whatever the encoding. Either matching is a refusal, so invalid UTF-8 carrying a control
 * byte cannot slip between them.
 */
function has_control_chars(string $raw): bool
{
    return preg_match('/[\x00-\x1F\x7F-\x9F]/u', $raw) === 1
        || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1;
}

/**
 * A stored timestamp, shown in the timezone the reader is actually in.
 *
 * Everything is STORED in UTC and that is deliberate: `gmdate()` on the PHP side, and
 * `SET time_zone = '+00:00'` pinned on every MySQL connection (see Database.php) so that
 * CURRENT_TIMESTAMP agrees with it rather than following the server's locale. Storage was
 * never the problem.
 *
 * DISPLAY was. Every page printed the raw UTC string with no conversion and no label, so on a
 * machine in Amman (UTC+3) somebody who had just filed a report saw it timestamped three hours
 * in the past — and the custody trail, the chat and the activity log all disagreed with the
 * clock on the wall. Nothing was wrong with the data; the page simply never said which zone it
 * was quoting, and showed the one the reader was least likely to be in.
 *
 * APP_TIMEZONE sets the display zone, defaulting to the university's own. An unparseable value
 * falls back to UTC rather than throwing: a misconfigured timezone must not be able to take a
 * page down.
 *
 * @param ?string $utc 'Y-m-d H:i:s' as stored, or null/'' for "has not happened".
 */
function local_time(?string $utc, string $format = 'Y-m-d H:i'): string
{
    $utc = trim((string)$utc);
    if ($utc === '') {
        return '—';
    }
    static $zone = null;
    if ($zone === null) {
        try {
            $zone = new DateTimeZone((string)cfg('APP_TIMEZONE', 'Asia/Amman'));
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($zone)->format($format);
    } catch (Throwable) {
        // Not a timestamp this function understands. Show what is stored rather than a dash:
        // losing the value would be worse than showing it in a shape the reader can report.
        return $utc;
    }
}

/** HTML-escape for output (XSS protection). */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Redirect to an internal route and stop. */
function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

/**
 * The directory the application is served from, with a trailing slash ("/" or "/clf/").
 *
 * Needed because routes contain slashes ("reports/new"). Under the documented Apache
 * clean-URL deployment the browser is then at /reports/new, so a relative "index.php?r=…"
 * or "assets/css/styles.css" would resolve against /reports/ and 404. Anchoring both to
 * this base makes the same markup work with and without mod_rewrite.
 */
function base_path(): string
{
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    return $dir . '/';
}

/** Build an internal URL for a route. */
function url(string $route, array $params = []): string
{
    $q = array_merge(['r' => $route], $params);
    return base_path() . 'index.php?' . http_build_query($q);
}

/** Build a URL for a static asset under public/. */
function asset(string $path): string
{
    return base_path() . ltrim($path, '/');
}

/**
 * The current route and its query string, as an opaque token the language switcher can
 * hand back so a visitor returns to the page they were reading.
 *
 * Only the route name and the query are kept, never a full URL, so the value can never
 * be turned into an off-site redirect.
 */
function current_path(): string
{
    // is_string: an array-shaped ?r[] would otherwise warn and stringify to "Array".
    $route = is_string($_GET['r'] ?? null) ? (string)$_GET['r'] : 'home';
    $params = $_GET;
    unset($params['r']);
    $q = http_build_query($params);
    return $route . ($q !== '' ? '?' . $q : '');
}

/**
 * Turn a value produced by current_path() back into an internal URL.
 *
 * The route must exist in the application's own route table, so a crafted `back`
 * parameter cannot send the visitor anywhere but a real page of this application.
 */
function safe_internal_url(string $token, string $fallbackRoute = 'home'): string
{
    $token = trim($token);
    [$route, $query] = array_pad(explode('?', $token, 2), 2, '');
    if ($route === '' || !in_array($route, known_routes(), true)) {
        return url($fallbackRoute);
    }
    $params = [];
    if ($query !== '') {
        parse_str($query, $params);
        unset($params['r']);
    }
    return url($route, $params);
}

/**
 * Flash messages (one-shot, stored in session).
 *   flash()                 -> returns and clears all pending messages (for the layout)
 *   flash('danger', 'text') -> queues a message
 */
function flash(?string $type = null, ?string $msg = null)
{
    if ($type === null) {
        $all = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $all;
    }
    $_SESSION['_flash'][] = ['type' => $type, 'msg' => (string)$msg];
}

/** The authenticated user array, or null. */
function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * How a role is NAMED to a human (FR-36).
 *
 * `Student` and `Staff` both read as **Member**, and that is the point rather than a shortcut.
 * The signup form no longer asks which one somebody is, so for any account created after this
 * change the stored value is the server's default and not a fact about the person. Printing
 * "Student" beside such an account would state as verified something nobody ever claimed and
 * the system never checked.
 *
 * The two values also confer identical permissions — nothing in the application branches on
 * either — so there is no behaviour for the distinction to describe either.
 *
 * `Security` and `Admin` keep their own names: those ARE verified facts. An administrator
 * granted them deliberately, and each carries real, different powers.
 *
 * The stored value is untouched by this function. Where the raw value genuinely matters —
 * support, debugging, the audit trail — admin/users shows it in its own column, labelled as
 * the internal value it is.
 */
function role_label(?string $role): string
{
    return match ($role) {
        'Admin'    => t('role.Admin'),
        'Security' => t('role.Security'),
        default    => t('role.Member'),
    };
}

/**
 * One icon from the local Lucide sprite, as an inline <svg><use>.
 *
 * An external sprite reference keeps 94 symbols in one cached file instead of pasting path
 * data into every view. `aria-hidden` and `focusable="false"` because every icon in this
 * project sits beside its own visible text — an icon is never the only thing conveying a
 * meaning, which is also why statuses carry words and not just colour.
 *
 * @param string $name One of the 94 ids listed in MEU_Desktop/INTEGRATION.md.
 * @param string $extra Extra classes, e.g. 'meu-directional' for an arrow that must mirror in
 *                      Arabic.
 */
function meu_icon(string $name, string $extra = ''): string
{
    $cls = trim('meu-icon ' . $extra);
    return '<svg class="' . e($cls) . '" aria-hidden="true" focusable="false">'
         . '<use href="' . e(asset('assets/meu/meu-icons.svg')) . '#' . e($name) . '"></use>'
         . '</svg>';
}

function is_admin(): bool
{
    $u = current_user();
    return $u !== null && ($u['Role'] ?? '') === 'Admin';
}

/**
 * A MEU Campus Security officer.
 *
 * An administrator counts as one for access to the security pages, because an
 * administrator is who grants the role and has to be able to unstick a case. The reverse
 * is deliberately NOT true: is_admin() stays false for an officer, so the role carries
 * the custody powers and nothing else — no user administration, no dispute decisions, no
 * private conversation. CustodyService::refuseReason() adds the second rule, that an
 * officer may not act on a case in which they are the finder or the claimant.
 */
function is_security(): bool
{
    $u = current_user();
    return $u !== null && in_array($u['Role'] ?? '', ['Security', 'Admin'], true);
}

function require_security(): array
{
    $u = require_login();
    if (!in_array($u['Role'] ?? '', ['Security', 'Admin'], true)) {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('error.security_only')]);
        exit;
    }
    return $u;
}

/**
 * An administrator-editable setting, with the config default as a fallback.
 *
 * Read through a per-request cache: the security office name appears on several pages
 * and in every notification, and re-querying for each would be a query per sentence.
 */
function setting(string $key, string $default = ''): string
{
    // A plain global rather than a function-static, precisely so setting_reset() can
    // clear it: the administrator's save screen and the test suite both need the next
    // read to see the new value.
    if (!isset($GLOBALS['__clf_settings'])) {
        $cache = [];
        try {
            // Database::instance() rather than db(): db() is defined in bootstrap.php,
            // which the test harness does not load, and a settings lookup must not be the
            // reason a service cannot be exercised in isolation.
            foreach (Database::instance()->query('SELECT Setting_Key, Setting_Val FROM settings')->fetchAll() as $r) {
                $cache[(string)$r['Setting_Key']] = (string)$r['Setting_Val'];
            }
        } catch (Throwable) {
            // A database built before this feature has no settings table. Falling back to
            // the defaults keeps every page working rather than failing on a missing table.
            $cache = [];
        }
        $GLOBALS['__clf_settings'] = $cache;
    }
    return $GLOBALS['__clf_settings'][$key] ?? $default;
}

/** Forget the cached settings, so the next read goes to the database. */
function setting_reset(): void
{
    unset($GLOBALS['__clf_settings']);
}

/**
 * The name of the Campus Security office, in the language being read.
 *
 * "MEU Campus Security Office" is a DEFAULT, not a fact about the campus: no building,
 * room number, gate or opening hours is invented anywhere in this application. An
 * administrator sets the real values in Admin -> Settings.
 */
function security_office_name(): string
{
    $key = is_rtl() ? 'security_office_name_ar' : 'security_office_name';
    $val = setting($key, '');
    if ($val === '') {
        $val = setting('security_office_name', (string)cfg('SECURITY_OFFICE_NAME', 'MEU Campus Security Office'));
    }
    return $val;
}

function security_office_instructions(): string
{
    $key = is_rtl() ? 'security_office_instructions_ar' : 'security_office_instructions';
    $val = setting($key, '');
    if ($val === '') {
        $val = setting('security_office_instructions', (string)cfg('SECURITY_OFFICE_INSTRUCTIONS', ''));
    }
    return $val;
}

/**
 * Require a logged-in user or redirect to login.
 *
 * The account status is re-read from the database on every request, so an
 * administrator suspending an account takes effect immediately instead of only at
 * the suspended user's next login (FR-19 / NFR-02). The refreshed row also keeps the
 * session copy of the role in step with the database.
 */
function require_login(): array
{
    $u = current_user();
    if ($u === null) {
        flash('warning', t('msg.login_required'));
        redirect(url('login'));
    }
    $fresh = pdo_row(
        'SELECT User_ID, Full_Name, Email, Role, Account_Status FROM users WHERE User_ID = :id',
        [':id' => (int)$u['User_ID']]
    );
    if ($fresh === null || $fresh['Account_Status'] !== 'Active') {
        $_SESSION = [];
        session_regenerate_id(true);
        flash('danger', $fresh === null
            ? t('msg.account_gone')
            : t('msg.account_status', ['status' => t('status.' . $fresh['Account_Status'])]));
        redirect(url('login'));
    }
    $_SESSION['user'] = $fresh;
    return $fresh;
}

/** Require an admin or send a 403. */
function require_admin(): array
{
    $u = require_login();
    if (($u['Role'] ?? '') !== 'Admin') {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('error.403')]);
        exit;
    }
    return $u;
}

/** Render a view inside the layout. */
function render(string $view, array $__clfView = []): void
{
    // The local names here are deliberately ugly. extract() with EXTR_SKIP refuses to
    // overwrite a variable that already exists, so any key whose name matches a local of
    // this function is SILENTLY DROPPED and the view sees this function's variable
    // instead — with no warning and no error until something downstream reads null.
    // That cost an afternoon once: a view passed a key called `data`, which collided
    // with this function's own parameter, and the page died with "must be of type array,
    // null given" a hundred lines away. Prefixing every local with __clf makes a
    // collision practically impossible, and the names are never visible to a view.
    extract($__clfView, EXTR_SKIP);
    $__clfFile = dirname(__DIR__) . '/src/views/' . $view . '.php';
    ob_start();
    include $__clfFile;
    $content = ob_get_clean();
    include dirname(__DIR__) . '/src/views/layout.php';
}

/**
 * POST field accessor. Array-typed values (e.g. `?name[]=x`) are collapsed to the
 * default, because every caller treats the result as a scalar; returning the array
 * produced "Array to string conversion" warnings in the response body.
 */
function post(string $key, $default = ''): mixed
{
    $v = $_POST[$key] ?? $default;
    return is_array($v) ? $default : $v;
}
function get(string $key, $default = ''): mixed
{
    $v = $_GET[$key] ?? $default;
    return is_array($v) ? $default : $v;
}
function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Query helpers (prepared statements). */
function pdo_all(string $sql, array $args = []): array
{
    $s = db()->prepare($sql);
    $s->execute($args);
    return $s->fetchAll();
}
function pdo_row(string $sql, array $args = []): ?array
{
    $s = db()->prepare($sql);
    $s->execute($args);
    $r = $s->fetch();
    return $r ?: null;
}
function pdo_one(string $sql, array $args = [])
{
    $s = db()->prepare($sql);
    $s->execute($args);
    $v = $s->fetchColumn();
    return $v === false ? null : $v;
}
