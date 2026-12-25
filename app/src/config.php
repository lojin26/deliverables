<?php
/**
 * Central configuration. Values come from (in order): real environment vars,
 * a .env file in the app root, then the defaults below. Never commit real secrets.
 */
declare(strict_types=1);

function env_load(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'")) {
            $v = substr($v, 1, -1);
        }
        if (getenv($k) === false) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
        }
    }
}

env_load(dirname(__DIR__) . '/.env');

/** Absolute path of the application root (the directory holding public/, src/, sql/, data/). */
function app_root(): string
{
    return dirname(__DIR__);
}

/**
 * Resolve a possibly-relative filesystem path against the application root.
 *
 * Why this exists: the PHP built-in server (`php -S … -t public`) and most Apache
 * configurations set the process working directory to the DOCUMENT ROOT, not to the
 * application root. A relative path such as `./data/app.sqlite` would then resolve to
 * `public/data/app.sqlite` — the database would appear to be missing and uploads would
 * be written INSIDE the web root. Anchoring every relative path to the application root
 * makes the configuration behave identically from any working directory.
 */
function resolve_app_path(string $path): string
{
    $path = trim($path);
    if ($path === '') {
        return $path;
    }
    // Already absolute (POSIX /…, Windows C:\… or \\server\share).
    if ($path[0] === '/' || $path[0] === '\\' || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
        return $path;
    }
    if (str_starts_with($path, './')) {
        $path = substr($path, 2);
    }
    return app_root() . '/' . $path;
}

/**
 * Normalise a PDO DSN so a relative SQLite file path is anchored to the application root.
 * MySQL (and every other) DSN is returned unchanged.
 */
function resolve_dsn(string $dsn): string
{
    if (!str_starts_with($dsn, 'sqlite:')) {
        return $dsn;
    }
    $target = substr($dsn, strlen('sqlite:'));
    // ':memory:' and an empty target are not file paths.
    if ($target === '' || $target[0] === ':') {
        return $dsn;
    }
    return 'sqlite:' . resolve_app_path($target);
}

/**
 * Typed config accessor with defaults.
 */
function cfg(string $key, $default = null)
{
    static $defaults = null;
    if ($defaults === null) {
        $defaults = [
            'APP_ENV'               => 'production',
            'APP_DEBUG'             => '0',
            // Database: a full PDO DSN. Default is the demo SQLite file; set a MySQL DSN for live use.
            'DB_DSN'                => 'sqlite:' . dirname(__DIR__) . '/data/app.sqlite',
            'DB_USER'               => '',
            'DB_PASS'               => '',
            // Registration restriction: comma-separated allowed email domains.
            'MEU_EMAIL_DOMAINS'     => 'meu.edu.jo',
            // Demo mode: when '1', email verification is auto-completed locally (no SMTP needed).
            'DEMO_MODE'             => '1',
            // Handover rule.
            'HANDOVER_WINDOW_SECONDS' => '3600',
            // Blind-matching lockout.
            'MAX_CLAIM_ATTEMPTS'    => '5',
            // Uploads (protected directory OUTSIDE the web root).
            'UPLOAD_DIR'            => dirname(__DIR__) . '/uploads',
            'MAX_UPLOAD_BYTES'      => (string)(5 * 1024 * 1024),
            // How many reports one keyword search may read before ranking them. A bound
            // so a single query can never scan an unbounded table; the interface says so
            // when it is reached rather than quietly showing a partial answer.
            'SEARCH_SCAN_LIMIT'     => '5000',
            // How many responses one person may send in a window. The cost of a response
            // is a notification to a stranger, so the limit exists to stop somebody
            // papering every open report, not to stop a machine.
            'RESPONSE_RATE_LIMIT'   => '10',
            'RESPONSE_RATE_WINDOW_SECONDS' => '3600',
            // Defaults only. The real office name and collection instructions are set by
            // an administrator (Admin -> Settings) and stored in the settings table; no
            // building, room number, gate or opening hours is invented anywhere.
            'SECURITY_OFFICE_NAME'  => 'MEU Campus Security Office',
            'SECURITY_OFFICE_INSTRUCTIONS' => 'Please bring your university ID card.',
            'SESSION_NAME'          => 'CLF_SESSION',
        ];
    }
    $envVal = getenv($key);
    $value = ($envVal !== false && $envVal !== '') ? $envVal : ($defaults[$key] ?? $default);

    // Anchor path-valued settings to the application root so they work from any
    // working directory (see resolve_app_path()).
    if ($key === 'DB_DSN' && is_string($value)) {
        return resolve_dsn($value);
    }
    if ($key === 'UPLOAD_DIR' && is_string($value)) {
        return resolve_app_path($value);
    }
    return $value;
}

function cfg_int(string $key, int $default = 0): int
{
    $v = cfg($key, (string)$default);
    return is_numeric($v) ? (int)$v : $default;
}

function cfg_bool(string $key, bool $default = false): bool
{
    $v = cfg($key, $default ? '1' : '0');
    return in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on'], true);
}

/**
 * The configured university root domain(s), lower-cased.
 *
 * Returns a LIST because the configuration format has always been comma-separated and existing
 * deployments may rely on that. The policy that matters, though, is applied by
 * {@see MeuEmail}: the first entry is the root, and registration accepts that exact domain
 * plus every valid subdomain beneath it. Nobody should be adding `students.meu.edu.jo` here —
 * subdomains work by the rule, not by enumeration.
 */
function allowed_email_domains(): array
{
    return array_values(array_filter(array_map(
        static fn($d) => strtolower(trim($d)),
        explode(',', (string)cfg('MEU_EMAIL_DOMAINS'))
    )));
}
