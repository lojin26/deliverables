<?php
/**
 * PDO factory. Works with both MySQL (production/demo) and SQLite (tests).
 * The same application queries run on both because they use portable SQL.
 */
declare(strict_types=1);

final class Database
{
    private static ?PDO $pdo = null;

    /** Shared connection for a web request, built from config. */
    public static function instance(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = self::connect(
                (string)cfg('DB_DSN'),
                (string)cfg('DB_USER'),
                (string)cfg('DB_PASS')
            );
        }
        return self::$pdo;
    }

    /** Build a configured PDO from an explicit DSN (used by tests too). */
    public static function connect(string $dsn, string $user = '', string $pass = ''): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        $pdo = new PDO($dsn, $user, $pass, $options);
        if (str_starts_with($dsn, 'sqlite:')) {
            $pdo->exec('PRAGMA foreign_keys = ON;');
            // Wait for a writer instead of failing instantly: two participants confirming a
            // handover at the same moment would otherwise get SQLITE_BUSY ("database is
            // locked") and the case would not close. WAL lets readers continue meanwhile.
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            if (!str_contains($dsn, ':memory:')) {
                $pdo->exec('PRAGMA journal_mode = WAL;');
            }
        } elseif (str_starts_with($dsn, 'mysql:')) {
            // Store every timestamp in UTC. SQLite's CURRENT_TIMESTAMP is UTC and the
            // application writes UTC with gmdate(); without this, MySQL's NOW() and
            // DEFAULT CURRENT_TIMESTAMP would use the server's local zone and the same
            // database would hold two different clocks.
            $pdo->exec("SET time_zone = '+00:00'");
        }
        return $pdo;
    }

    /** For tests: inject a connection. */
    public static function set(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    /** True when the connection is MySQL (used for a couple of dialect-specific DDL cases). */
    public static function isMysql(PDO $pdo): bool
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /**
     * Begin a transaction that will write.
     *
     * On SQLite this issues BEGIN IMMEDIATE so the write lock is taken at the start
     * instead of when the first UPDATE runs. PDO's default deferred transaction upgrades
     * to a write lock mid-way, and if another connection got there first the upgrade
     * fails outright with SQLITE_BUSY no matter how long busy_timeout is — which is how
     * two simultaneous handover confirmations lost one of the two writes.
     * On MySQL the ordinary transaction plus the row lock in HandoverService is enough.
     */
    public static function beginWrite(PDO $pdo): void
    {
        if (self::isMysql($pdo)) {
            $pdo->beginTransaction();
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
    }

    /** Commit a transaction started with beginWrite(). */
    public static function commitWrite(PDO $pdo): void
    {
        if (self::isMysql($pdo)) {
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
            return;
        }
        $pdo->exec('COMMIT');
    }

    /** Roll back a transaction started with beginWrite(); safe to call when none is open. */
    public static function rollBackWrite(PDO $pdo): void
    {
        if (self::isMysql($pdo)) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return;
        }
        try {
            $pdo->exec('ROLLBACK');
        } catch (PDOException $e) {
            // no transaction was open — nothing to undo
        }
    }

    /** True when a PDOException is a transient lock/deadlock that is worth retrying. */
    public static function isBusy(PDOException $e): bool
    {
        $msg = $e->getMessage();
        return str_contains($msg, 'database is locked')       // SQLITE_BUSY
            || str_contains($msg, 'database table is locked')
            || str_contains($msg, 'Deadlock found')           // MySQL 1213
            || str_contains($msg, 'Lock wait timeout');       // MySQL 1205
    }
}
