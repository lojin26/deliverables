#!/bin/sh
#<?php /*
# Copy this one file into deliverables/ next to app/. No installation or chmod needed.
#   macOS / Linux / WSL:  bash Start_MEU.sh
#   Windows / any OS:     php Start_MEU.sh
# The shell hands this same file to PHP. The rest is one shared CLI program.
if ! command -v php >/dev/null 2>&1; then
    echo "PHP CLI is missing. Install PHP 8 with pdo_sqlite and put php on your PATH." >&2
    exit 1
fi
exec php -f "$0" -- "$@"
exit 1
: <<'END_OF_MEU_LAUNCHER'
*/
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo " MEU Campus Lost & Found | Local demo\n";
if (PHP_VERSION_ID < 80000) {
    fwrite(STDERR, "Use PHP CLI 8 or newer. PHP 8.3 is recommended for this project.\n");
    exit(1);
}

const MEU_APP = __DIR__ . '/app';
const MEU_WEB = 'public/index.php';
const MEU_SQL = ['sql/schema.sqlite.sql', 'sql/seed.sql'];

function launchHelp(): void {
    echo <<<'HELP'
Run from deliverables/
  bash Start_MEU.sh             macOS, Linux, WSL or Git Bash
  php .\Start_MEU.sh            Windows PowerShell or CMD
  php Start_MEU.sh              Any system with PHP CLI

Add one option to any command
  --check              Check paths and PHP modules, without changing anything
  --port=8090          Serve on a specific local port
  --test               Run the project's SQLite test runner without starting a server
  --files              List the files selected for export, without creating a ZIP
  --export             Package the application, launcher and project documents
  --help               Show this page

The demo runs in a private copy in the system temporary folder with its own SQLite database.
The default server uses 127.0.0.1 and starts at port 8088. Press Ctrl+C to stop.
HELP;
    echo PHP_EOL;
}

function projectFile(string $path): void {
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException("Missing or unreadable app/$path. Check the project extraction.");
    }
}

// The app and its test runner only run in the private demo copy.
function runLocalPhp(array $args): int {
    if (!function_exists('proc_open')) throw new RuntimeException('Enable proc_open for PHP CLI.');
    if (!defined('RUN_APP') || getcwd() !== RUN_APP) throw new RuntimeException('The demo is not isolated. Refusing to launch.');
    $child = proc_open(array_merge([PHP_BINARY], $args), [STDIN, STDOUT, STDERR], $pipes, getcwd(), null, ['bypass_shell' => true]);
    if (!is_resource($child)) throw new RuntimeException('Could not start the PHP process.');
    return proc_close($child);
}

function readFileOrFail(string $file): string {
    $data = file_get_contents($file);
    if ($data === false) throw new RuntimeException("Cannot read $file");
    return $data;
}

function verifyRuntime(bool $report = false): void {
    $mandatory = ['pdo', 'pdo_sqlite'];
    $missing = [];
    foreach (array_unique(array_merge($mandatory, ['mbstring','fileinfo','gd','intl','tokenizer','zip','Phar'])) as $module) {
        $present = extension_loaded($module);
        $required = in_array($module, $mandatory, true);
        if ($required && !$present) $missing[] = $module;
        if ($report) {
            printf("  %-15s %s\n", $module, $present ? 'available' : ($required ? 'MISSING' : 'not loaded'));
        }
    }
    if (!$report && !extension_loaded('mbstring')) echo "Warning: enable mbstring for the bilingual text features.\n";
    if ($missing) {
        throw new RuntimeException("Missing PHP module(s): " . implode(', ', $missing) . ". Check php --ini and php -m.");
    }
    if (!function_exists('proc_open') || !function_exists('putenv')) throw new RuntimeException('Enable proc_open and putenv in PHP CLI.');
}

// Both files must be present before SQLite can create even an empty database.
function checkSqlInputs(string $root, string $where): void {
    foreach (MEU_SQL as $relative) {
        $sqlPath = $root . '/' . $relative;
        if (!is_file($sqlPath) || is_link($sqlPath) || !is_readable($sqlPath) || !filesize($sqlPath)) {
            throw new RuntimeException("Missing, empty or unreadable SQL input in $where: app/$relative. Check the original project ZIP.");
        }
    }
}

function initDemo(): void {
    $db = 'data/app.sqlite';
    if (is_link($db)) throw new RuntimeException('Refusing to initialize a symlinked SQLite file.');
    if (file_exists($db)) {
        if (!is_file($db) || filesize($db) === false || filesize($db) === 0) {
            throw new RuntimeException("The local demo database is empty or unreadable. Check the local demo folder printed above. No database was overwritten.");
        }
        echo "Keeping the separate local demo database.\n";
        return;
    }
    projectFile('tools/init_sqlite_db.php');
    foreach (['-wal','-shm','-journal'] as $suffix) {
        if (file_exists($db . $suffix)) throw new RuntimeException('SQLite side files exist. Check app/data before setup.');
    }
    echo "Initializing the local SQLite demo for the first time...\n";
    $status = runLocalPhp(['tools/init_sqlite_db.php']);
    clearstatcache();
    if ($status !== 0 || !is_file($db) || !filesize($db)) {
        throw new RuntimeException('SQLite setup failed. This incomplete copy will be skipped on the next run.');
    }
    // A non-empty file alone does not prove that the schema was applied.
    $verify = new PDO('sqlite:' . RUN_APP . '/data/app.sqlite');
    $verify->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $verify->query('SELECT 1 FROM categories LIMIT 1');
    unset($verify);
    writeNew(dirname(RUN_APP) . '/.meu-ready', "initialized\n");
}

function choosePort(?int $chosen): int {
    $ports = $chosen === null ? range(8088, 8098) : [$chosen];
    foreach ($ports as $port) {
        $socket = @stream_socket_server("tcp://127.0.0.1:$port", $err, $msg);
        if (is_resource($socket)) {
            fclose($socket);
            return $port;
        }
    }
    throw new RuntimeException('The local port is busy or unavailable. Try --port=8181.');
}

// The launcher never patches the project, even on PHP installations with intl.
function checkLegacyClass(): void {
    $file = MEU_APP . '/src/search/Normalizer.php';
    if (!is_file($file) || !extension_loaded('intl') || !class_exists('Normalizer', false)
        || !class_exists('PhpToken')) return;
    $previous = null;
    foreach (PhpToken::tokenize(readFileOrFail($file)) as $token) {
        if ($token->isIgnorable()) continue;
        if ($token->id === T_NAMESPACE) return;
        if ($previous === T_CLASS && $token->id === T_STRING && strcasecmp($token->text, 'Normalizer') === 0) {
            throw new RuntimeException('Legacy global Normalizer conflicts with PHP intl. Use your corrected MEU project copy. No files were edited.');
        }
        $previous = $token->id;
    }
}

function localDir(string $path): void {
    if (is_link($path)) throw new RuntimeException("A local folder is a symlink: $path");
    if (!is_dir($path) && !mkdir($path, 0700)) throw new RuntimeException("Cannot create $path");
}

function writeNew(string $file, string $data): void {
    $out = fopen($file, 'xb');
    if (!$out) throw new RuntimeException("Cannot create $file");
    try {
        if (fwrite($out, $data) !== strlen($data)) throw new RuntimeException("Cannot finish writing $file");
    } finally { fclose($out); }
}

// Build a new snapshot only when the application bundle changes.
// No prior demo, source file, live database or upload is replaced.
function prepareCopy(array $files, bool $test): void {
    $systemTemp = realpath(sys_get_temp_dir());
    if ($systemTemp === false) throw new RuntimeException('Cannot locate the system temporary directory.');
    $systemTemp = rtrim($systemTemp, '/\\');
    $normalizedRoot = strtolower(str_replace('\\', '/', __DIR__) . '/');
    $normalizedTemp = strtolower(str_replace('\\', '/', $systemTemp) . '/');
    if (str_starts_with($normalizedTemp, $normalizedRoot)) {
        throw new RuntimeException('The system temporary folder is inside the project. Select a different temporary folder.');
    }
    $user = function_exists('posix_geteuid') ? (string)posix_geteuid() : (string)getenv('USERNAME');
    $base = $systemTemp . '/MEU-' . substr(hash('sha256', $user . "\0" . __DIR__), 0, 20);
    localDir($base);
    if (function_exists('posix_geteuid') && (fileowner($base) !== posix_geteuid() || (fileperms($base) & 0077) !== 0)) {
        throw new RuntimeException("The demo cache is not private. Check $base");
    }
    $ctx = hash_init('sha256');
    hash_update($ctx, "meu-demo-2-sql\n");
    $appFiles = [];
    foreach ($files as $rel => $path) {
        if (!str_starts_with($rel, 'app/')) continue;
        $digest = hash_file('sha256', $path);
        if ($digest === false) throw new RuntimeException("Cannot read $rel");
        hash_update($ctx, $rel . "\0" . $digest . "\n");
        $appFiles[$rel] = [$path, $digest];
    }
    $id = ($test ? 'tests-' : 'demo-') . substr(hash_final($ctx), 0, 20);
    $target = $base . '/' . $id;
    // Leave interrupted or failed initializations untouched. Reuse successful retries.
    if (!$test) {
        $attempt = 0;
        while (!is_link($target) && is_dir($target) &&
            (!is_file($target . '/.meu-ready') || !is_file($target . '/app/data/app.sqlite') ||
             !filesize($target . '/app/data/app.sqlite'))) {
            $target = $base . '/' . $id . '-retry-' . (++$attempt);
        }
    }
    if (is_link($target)) throw new RuntimeException('The local demo path is a link. Refusing to run.');
    if (!file_exists($target)) {
        $temp = $base . '/building-' . bin2hex(random_bytes(8));
        if (!mkdir($temp, 0700)) throw new RuntimeException('Cannot create the local workspace.');
        foreach ($appFiles as $rel => [$path, $digest]) {
            $to = $temp . '/' . $rel;
            if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0700, true)) throw new RuntimeException("Cannot prepare $rel");
            if (!copy($path, $to) || hash_file('sha256', $to) !== $digest) throw new RuntimeException("Copy failed for $rel");
        }
        localDir($temp . '/app/data');
        localDir($temp . '/app/uploads');
        $example = $temp . '/app/.env.example';
        $lines = is_file($example) ? explode("\n", readFileOrFail($example)) : [];
        $safe = [];
        foreach ($lines as $line) {
            if (!preg_match('/^\s*(?:export\s+)?(?:DB_DSN|UPLOAD_DIR|TEST_DB_DSN|TEST_DB_USER|TEST_DB_PASS|DEMO_MODE)\s*=/i', $line)) {
                $safe[] = rtrim($line, "\r");
            }
        }
        $safe[] = 'DB_DSN=sqlite:./data/app.sqlite';
        $safe[] = 'UPLOAD_DIR=./uploads';
        $safe[] = 'DEMO_MODE=1';
        writeNew($temp . '/app/.env', implode("\n", $safe) . "\n");
        writeNew($temp . '/.meu-snapshot', $id);
        if (!rename($temp, $target)) throw new RuntimeException('Could not finalize demo copy. Retry the command.');
    }
    if (!is_file($target . '/.meu-snapshot') || readFileOrFail($target . '/.meu-snapshot') !== $id) {
        throw new RuntimeException("Unexpected demo folder $target. Nothing was replaced.");
    }
    foreach (['app','app/.env','app/data','app/uploads','app/data/app.sqlite','app/public','app/tools','app/tests'] as $sub) {
        if (is_link($target . '/' . $sub)) throw new RuntimeException("Unexpected link in demo copy: $sub");
    }
    if (!chdir($target . '/app')) throw new RuntimeException('Could not open the demo copy.');
    $cwd = getcwd();
    if (!$cwd || realpath(MEU_APP) === realpath($cwd)) throw new RuntimeException('The demo copy is not isolated.');
    define('RUN_APP', $cwd);
    $vars = [
        'DB_DSN' => 'sqlite:' . RUN_APP . '/data/app.sqlite',
        'UPLOAD_DIR' => RUN_APP . '/uploads',
        'DEMO_MODE' => '1',
        'TEST_DB_DSN' => '', 'TEST_DB_USER' => '', 'TEST_DB_PASS' => ''
    ];
    foreach ($vars as $name => $value) {
        if (!putenv($name . '=' . $value)) throw new RuntimeException("Cannot set local $name");
    }
    echo 'Local copy: ' . RUN_APP . PHP_EOL;
}

// Only known project directories and root files are included. The release is built outside them.
function keepReleaseEntry(string $name, bool $dir): bool {
    $key = strtolower($name);
    if (in_array($key, ['.htaccess','.gitkeep'], true)) return !$dir;
    if ($key === '' || $key[0] === '.' || str_starts_with($key, '~') ||
        str_ends_with($key, '~') || preg_match('/[\x00-\x1F\\\\]/', $name)) return false;
    if (preg_match('/(^|[._ -])(backups?|credentials|secrets?)([._ -]|$)/', $key)) return false;
    if ($dir) return !in_array($key, ['uploads','storage','node_modules','__macosx','tmp','temp',
        'runtime','exports','sessions','cache','log','logs','private-files'], true);
    if (in_array($key, ['auth.json','php.ini','phpinfo.php','thumbs.db','desktop.ini','config.local.php','start_meu_mac.sh'], true)) return false;
    return !preg_match('/\.(?:sqlite[0-9]*|db)(?:[.-].*)?$|\.(?:bak|old|orig|tmp|swp|log|pem|p12|key|pfx|env|zip|rar|7z|tgz|tar|gz|exe|dmg|shm|wal)$/', $key);
}

function collectRelease(string $directory, string $relative, array &$list): void {
    $entries = scandir($directory);
    if ($entries === false) throw new RuntimeException("Cannot list $relative.");
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $directory . '/' . $name;
        $local = $relative . '/' . $name;
        if (is_link($path)) continue;
        // Allow only the project's exact SQL inputs before the broad database exclusion.
        // In particular, schema.sqlite.sql is SQL source, not a .sqlite database backup.
        if (is_file($path) && ($local === 'app/.env.example' ||
            ($relative === 'app/sql' && in_array('sql/' . $name, MEU_SQL, true)))) {
            $list[$local] = $path;
            continue;
        }
        if (in_array($local, ['app/data', 'app/uploads'], true) && is_dir($path)) {
            foreach (['.htaccess', '.gitkeep'] as $marker) {
                $file = $path . '/' . $marker;
                if (!is_link($file) && is_file($file)) $list[$local . '/' . $marker] = $file;
            }
            continue;
        }
        $dir = is_dir($path);
        if (!keepReleaseEntry($name, $dir)) continue;
        if ($dir) collectRelease($path, $local, $list);
        elseif (is_file($path)) $list[$local] = $path;
    }
}

function releaseFiles(bool $withDocs = true): array {
    $files = [];
    $folders = ['app', 'phase1-design', 'phase3-verification', 'report-chapters', 'docs', 'slides', 'diagrams', 'presentation'];
    foreach ($withDocs ? $folders : ['app'] as $dir) {
        $from = __DIR__ . '/' . $dir;
        if (!is_link($from) && is_dir($from)) collectRelease($from, $dir, $files);
    }
    checkSqlInputs(MEU_APP, 'the original project');
    foreach (MEU_SQL as $sql) {
        if (!isset($files['app/' . $sql])) {
            throw new RuntimeException("Required SQL input excluded from the file list: app/$sql");
        }
    }
    if (!$withDocs) return $files;
    foreach (['Start_MEU.sh', 'PROJECT_STATE.md',
              'README.md', 'README.txt', 'LICENSE', 'LICENSE.md'] as $file) {
        $path = __DIR__ . '/' . $file;
        if (!is_link($path) && is_file($path)) $files[$file] = $path;
    }
    foreach (['Start_MEU.sh', 'app/public/index.php', 'app/tools/init_sqlite_db.php'] as $required) {
        if (!isset($files[$required])) throw new RuntimeException("Missing required file for export: $required");
    }
    ksort($files, SORT_STRING);
    return $files;
}

function exportRelease(): void {
    $files = releaseFiles();
    $zipFile = dirname(__DIR__) . '/MEU_Deliverables_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.zip';
    if (file_exists($zipFile)) throw new RuntimeException('The destination already exists. Please retry.');
    $folders = ['deliverables/app/data','deliverables/app/uploads'];
    try {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Cannot create the ZIP. Check write access to the parent of deliverables.');
            }
            foreach ($folders as $dir) {
                if (!$zip->addEmptyDir($dir)) throw new RuntimeException("Cannot create $dir in archive.");
            }
            foreach ($files as $rel => $path) {
                $entry = 'deliverables/' . $rel;
                if (!$zip->addFile($path, $entry)) throw new RuntimeException("Cannot compress $rel.");
                if ($rel === 'Start_MEU.sh' && method_exists($zip, 'setExternalAttributesName')) {
                    $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100755 << 16);
                }
            }
            if (!$zip->close()) throw new RuntimeException('Failed to finalize ZIP file.');
            $check = new ZipArchive();
            if ($check->open($zipFile, ZipArchive::CHECKCONS) !== true) throw new RuntimeException('Archive verification failed.');
            foreach ($files as $rel => $_) {
                if ($check->locateName('deliverables/' . $rel) === false) throw new RuntimeException("Archive missing $rel.");
            }
            $check->close();
        } elseif (class_exists('PharData') && in_array('phar', stream_get_wrappers(), true)) {
            $zip = new PharData($zipFile, 0, null, Phar::ZIP);
            $zip->startBuffering();
            foreach ($folders as $dir) $zip->addEmptyDir($dir);
            foreach ($files as $rel => $path) $zip->addFile($path, 'deliverables/' . $rel);
            $zip->stopBuffering();
            unset($zip);
            $check = new PharData($zipFile);
            foreach ($files as $rel => $_) {
                if (!isset($check['deliverables/' . $rel])) throw new RuntimeException("Archive missing $rel.");
            }
            unset($check);
        } else {
            throw new RuntimeException('Export needs the zip or Phar PHP extension. Use php --ini to find the CLI configuration.');
        }
    } catch (Throwable $e) {
        unset($check, $zip);
        if (is_file($zipFile)) @unlink($zipFile);
        throw $e;
    }
    echo "ZIP created (" . count($files) . " files):\n$zipFile\n";
    echo "Review .env.example, SQL seed files, documents and screenshots before sharing.\n";
}


function launchMeU(array $args): int {
    $option = $args[1] ?? '';
    if (count($args) > 2) { launchHelp(); return 2; }
    if (in_array($option, ['--help','-h'], true)) { launchHelp(); return 0; }

    $requested = null;
    if (preg_match('/^--port=([0-9]{1,5})$/D', $option, $m)) {
        $requested = (int)$m[1];
        if ($requested < 1024 || $requested > 65535) throw new RuntimeException('Choose a port from 1024 to 65535.');
    } elseif (!in_array($option, ['', '--check', '--test', '--export', '--files'], true)) {
        launchHelp();
        return 2;
    }

    if (!is_dir(MEU_APP) || is_link(MEU_APP) || !chdir(MEU_APP)) {
        throw new RuntimeException("Copy Start_MEU.sh directly into deliverables/, beside the app/ folder.\nExpected: " . MEU_APP);
    }
    projectFile(MEU_WEB);
    if (!is_dir('src')) throw new RuntimeException('Missing app/src. Extract the full application.');
    if ($option === '--files') {
        foreach (releaseFiles() as $relative => $_) echo "deliverables/$relative\n";
        return 0;
    }
    if ($option === '--export') {
        exportRelease();
        return 0;
    }

    echo 'PHP ' . PHP_VERSION . ' | ' . PHP_OS_FAMILY . PHP_EOL;
    if ($option === '--check') echo "PHP configuration: " . (php_ini_loaded_file() ?: '(default)') . PHP_EOL;
    verifyRuntime($option === '--check');
    checkLegacyClass();
    $test = $option === '--test';
    projectFile($test ? 'tests/run_all.php' : 'tools/init_sqlite_db.php');
    $inputs = releaseFiles(false);
    if ($option === '--check') {
        echo "SQLite schema and seed are present in the file list.\n";
        echo "Project layout and runtime checks completed. No files changed.\n";
        return 0;
    }
    $port = $test ? null : choosePort($requested);
    prepareCopy($inputs, $test);
    checkSqlInputs(RUN_APP, 'the isolated copy');
    if ($test) {
        projectFile('tests/run_all.php');
        echo "Running the test suite in a separate SQLite demo copy.\n";
        return runLocalPhp(['tests/run_all.php']);
    }
    projectFile(MEU_WEB);
    initDemo();
    echo "\nOpen http://127.0.0.1:$port/index.php?r=login\n";
    echo "Keep this terminal open. Press Ctrl+C to stop the demo.\n\n";
    return runLocalPhp(['-S', '127.0.0.1:' . $port, '-t', 'public']);
}

try {
    exit(launchMeU($argv));
} catch (Throwable $ex) {
    fwrite(STDERR, 'MEU launcher: ' . $ex->getMessage() . PHP_EOL);
    exit(1);
}
__halt_compiler();
END_OF_MEU_LAUNCHER
