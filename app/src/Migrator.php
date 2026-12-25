<?php
/**
 * In-place database migration.
 *
 * This exists because the application is already installed and holds real data. Every
 * step is written so that running the migration a second time changes nothing, which is
 * the property that makes it safe to run when you are not sure whether you ran it before.
 *
 * What it must never do: drop a report, a user, a conversation or a handover record.
 * A location that is no longer offered is deactivated, not deleted, so the reports filed
 * against it keep a valid foreign key and still show where the item actually was.
 *
 * Each step reports what it did, so the output is a record of the change rather than a
 * reassuring silence. `php tools/migrate.php --dry-run` prints the same report without
 * writing anything.
 */
declare(strict_types=1);

final class Migrator
{
    /** @var string[] */
    private array $notes = [];
    private bool $dry;

    /**
     * In a dry run, what the earlier steps WOULD have created.
     *
     * A dry run executes nothing, so a later step that queries a column an earlier step
     * would have added finds it missing and fails. Recording the intent lets each such
     * step report what it would do instead of crashing — which matters, because the
     * whole value of --dry-run is being able to read the plan before trusting it.
     */
    private array $wouldCreate = [];

    public function __construct(private PDO $db, bool $dryRun = false)
    {
        $this->dry = $dryRun;
    }

    /** @return string[] what happened, in order */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * Record one line of the migration report.
     *
     * A dry run writes NOTHING, so its report must not be in the past tense. Thirteen steps
     * described themselves as already done — "locations: added Code", "created table(s):
     * custody, …" — and `php tools/migrate.php --dry-run` therefore read as a transcript of a
     * migration that had just happened. Somebody checking the plan before trusting it, which
     * is the only reason --dry-run exists, was told the opposite of the truth.
     *
     * Prefixed here rather than reworded in thirteen places: one rule, and a step added later
     * inherits it without its author having to remember.
     */
    private function note(string $s): void
    {
        $this->notes[] = ($this->dry ? 'would: ' : '') . $s;
    }

    private function mysql(): bool
    {
        return Database::isMysql($this->db);
    }

    private function exec(string $sql): void
    {
        if (!$this->dry) {
            $this->db->exec($sql);
        }
    }

    /** The columns a table currently has, lower-cased. */
    private function columns(string $table): array
    {
        if ($this->mysql()) {
            $rows = $this->db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $rows = array_column($this->db->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        }
        return array_map('strtolower', $rows);
    }

    private function tableExists(string $table): bool
    {
        if ($this->mysql()) {
            $s = $this->db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t');
            $s->execute([':t' => $table]);
            return (int)$s->fetchColumn() > 0;
        }
        $s = $this->db->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name = :t");
        $s->execute([':t' => $table]);
        return (int)$s->fetchColumn() > 0;
    }

    // =======================================================================
    //  The migration
    // =======================================================================

    /** Run every step, in order. Safe to call repeatedly. */
    public function run(): array
    {
        $this->addLocationColumns();
        $this->allowSecurityRole();
        $this->createCustodyTables();
        $this->upsertLocations();
        $this->remapHistoricalReports();
        $this->deactivateRetiredLocations();
        $this->seedSettings();
        $this->backfillCustody();
        $this->backfillSearchIndex();
        $this->createInteractionTables();
        return $this->notes;
    }

    // ---- 1. locations.Code and locations.Is_Active -------------------------

    private function addLocationColumns(): void
    {
        $cols = $this->columns('locations');
        if (!in_array('code', $cols, true)) {
            // No UNIQUE in the ADD COLUMN itself: SQLite refuses to add a UNIQUE column to a
            // populated table. The unique index below does the same job and is portable.
            $this->exec($this->mysql()
                ? 'ALTER TABLE locations ADD COLUMN Code VARCHAR(32) NULL'
                : 'ALTER TABLE locations ADD COLUMN Code TEXT NULL');
            $this->exec('CREATE UNIQUE INDEX uq_loc_code ON locations (Code)');
            $this->wouldCreate['locations.Code'] = true;
            $this->note('locations: added Code (stable per-campus identifier) + unique index');
        }
        $cols = $this->columns('locations');
        if (!in_array('is_active', $cols, true)) {
            $this->exec($this->mysql()
                ? 'ALTER TABLE locations ADD COLUMN Is_Active TINYINT(1) NOT NULL DEFAULT 1'
                : 'ALTER TABLE locations ADD COLUMN Is_Active INTEGER NOT NULL DEFAULT 1');
            $this->exec('CREATE INDEX idx_loc_active ON locations (Is_Active)');
            $this->wouldCreate['locations.Is_Active'] = true;
            $this->note('locations: added Is_Active (a retired place is hidden, never deleted)');
        }
    }

    // ---- 2. users.Role must accept 'Security' ------------------------------

    /**
     * MySQL can widen an ENUM in place. SQLite cannot alter a CHECK constraint at all, so
     * the table has to be rebuilt — the procedure documented in the SQLite manual:
     * build the replacement, copy every row, drop the original, rename, then verify the
     * foreign keys still resolve before committing.
     *
     * `legacy_alter_table` is on for the rename. Without it SQLite helpfully rewrites
     * references to the renamed table in OTHER tables' schemas, which here would point
     * every foreign key at the temporary name.
     */
    private function allowSecurityRole(): void
    {
        if ($this->mysql()) {
            // MySQL's SHOW COLUMNS returns the column TYPE alone — "enum('Student',…)" —
            // with no comment attached, so matching on it is already precise.
            $s = $this->db->query("SHOW COLUMNS FROM users LIKE 'Role'")->fetch();
            if ($s && str_contains((string)$s['Type'], "'Security'")) {
                return;                                   // already migrated
            }
            $this->exec("ALTER TABLE users MODIFY Role ENUM('Student','Staff','Security','Admin') NOT NULL DEFAULT 'Student'");
            $this->note("users.Role: widened to include 'Security'");
            return;
        }

        $sql = (string)$this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn();
        // Read the CHECK clause itself, not the whole statement. sqlite_master keeps the
        // comments too, and this table's DDL carries one that explains what the Security
        // role is — so a naive search for the word finds that sentence and concludes the
        // migration has already run, on a database where it has not.
        $allowed = [];
        if (preg_match('/Role\s+IN\s*\(([^)]*)\)/i', $sql, $m)
            && preg_match_all("/'([A-Za-z_]+)'/", $m[1], $vals)) {
            $allowed = $vals[1];
        }
        if (in_array('Security', $allowed, true)) {
            return;                                       // already migrated
        }
        if ($this->dry) {
            $this->note("users.Role: would rebuild the table to allow 'Security' (SQLite cannot alter a CHECK)");
            return;
        }
        $before = (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->db->exec('PRAGMA legacy_alter_table = ON');
        $this->db->beginTransaction();
        try {
            $this->db->exec(
                "CREATE TABLE users_migrating (
                   User_ID           INTEGER PRIMARY KEY AUTOINCREMENT,
                   Full_Name         TEXT NOT NULL,
                   Email             TEXT NOT NULL UNIQUE,
                   Password_Hash     TEXT NOT NULL,
                   Role              TEXT NOT NULL DEFAULT 'Student'
                                      CHECK (Role IN ('Student','Staff','Security','Admin')),
                   Account_Status    TEXT NOT NULL DEFAULT 'Pending'
                                      CHECK (Account_Status IN ('Pending','Active','Suspended')),
                   Email_Verified_At TEXT NULL,
                   Created_At        TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                 )"
            );
            $this->db->exec(
                'INSERT INTO users_migrating (User_ID, Full_Name, Email, Password_Hash, Role, Account_Status, Email_Verified_At, Created_At)
                 SELECT User_ID, Full_Name, Email, Password_Hash, Role, Account_Status, Email_Verified_At, Created_At FROM users'
            );
            $this->db->exec('DROP TABLE users');
            $this->db->exec('ALTER TABLE users_migrating RENAME TO users');
            $after = (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($after !== $before) {
                throw new RuntimeException("user count changed during rebuild: $before -> $after");
            }
            $bad = $this->db->query('PRAGMA foreign_key_check')->fetchAll();
            if ($bad !== []) {
                throw new RuntimeException('foreign keys broke during the users rebuild');
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->db->exec('PRAGMA legacy_alter_table = OFF');
            $this->db->exec('PRAGMA foreign_keys = ON');
            throw $e;
        }
        $this->db->exec('PRAGMA legacy_alter_table = OFF');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->note("users.Role: table rebuilt to allow 'Security' ($before users preserved, foreign keys verified)");
    }

    // ---- 3. the supervised-handover tables ---------------------------------

    private function createCustodyTables(): void
    {
        $my = $this->mysql();
        $made = [];

        if (!$this->tableExists('custody')) {
            $this->exec($my
                ? "CREATE TABLE custody (
                     Custody_ID INT AUTO_INCREMENT PRIMARY KEY,
                     Match_ID INT NOT NULL UNIQUE,
                     Reference VARCHAR(32) NOT NULL UNIQUE,
                     Status ENUM('Awaiting_Deposit','Received','Released') NOT NULL DEFAULT 'Awaiting_Deposit',
                     Received_By INT NULL, Received_At DATETIME NULL, Receive_Note VARCHAR(255) NULL,
                     Identity_Verified_By INT NULL, Identity_Verified_At DATETIME NULL,
                     Released_By INT NULL, Released_At DATETIME NULL, Release_Note VARCHAR(255) NULL,
                     Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CONSTRAINT fk_cus_match FOREIGN KEY (Match_ID) REFERENCES matches_(Match_ID) ON DELETE CASCADE,
                     CONSTRAINT fk_cus_recv FOREIGN KEY (Received_By) REFERENCES users(User_ID),
                     CONSTRAINT fk_cus_idv  FOREIGN KEY (Identity_Verified_By) REFERENCES users(User_ID),
                     CONSTRAINT fk_cus_rel  FOREIGN KEY (Released_By) REFERENCES users(User_ID),
                     CONSTRAINT chk_cus_release CHECK (Status <> 'Released' OR (Received_At IS NOT NULL AND Identity_Verified_At IS NOT NULL AND Released_At IS NOT NULL)),
                     CONSTRAINT chk_cus_receive CHECK (Status = 'Awaiting_Deposit' OR Received_At IS NOT NULL),
                     INDEX idx_cus_status (Status), INDEX idx_cus_ref (Reference)
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE custody (
                     Custody_ID INTEGER PRIMARY KEY AUTOINCREMENT,
                     Match_ID INTEGER NOT NULL UNIQUE REFERENCES matches_(Match_ID) ON DELETE CASCADE,
                     Reference TEXT NOT NULL UNIQUE,
                     Status TEXT NOT NULL DEFAULT 'Awaiting_Deposit' CHECK (Status IN ('Awaiting_Deposit','Received','Released')),
                     Received_By INTEGER NULL REFERENCES users(User_ID), Received_At TEXT NULL, Receive_Note TEXT NULL,
                     Identity_Verified_By INTEGER NULL REFERENCES users(User_ID), Identity_Verified_At TEXT NULL,
                     Released_By INTEGER NULL REFERENCES users(User_ID), Released_At TEXT NULL, Release_Note TEXT NULL,
                     Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CHECK (Status <> 'Released' OR (Received_At IS NOT NULL AND Identity_Verified_At IS NOT NULL AND Released_At IS NOT NULL)),
                     CHECK (Status = 'Awaiting_Deposit' OR Received_At IS NOT NULL)
                   )");
            if (!$my) {
                $this->exec('CREATE INDEX idx_cus_status ON custody (Status)');
                $this->exec('CREATE INDEX idx_cus_ref ON custody (Reference)');
            }
            $made[] = 'custody';
        }

        if (!$this->tableExists('custody_events')) {
            $this->exec($my
                ? "CREATE TABLE custody_events (
                     Event_ID BIGINT AUTO_INCREMENT PRIMARY KEY, Custody_ID INT NOT NULL,
                     From_Status VARCHAR(32) NULL, To_Status VARCHAR(32) NOT NULL,
                     Action VARCHAR(50) NOT NULL, Actor_ID INT NULL, Note VARCHAR(255) NULL,
                     Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CONSTRAINT fk_cev_custody FOREIGN KEY (Custody_ID) REFERENCES custody(Custody_ID) ON DELETE CASCADE,
                     CONSTRAINT fk_cev_actor FOREIGN KEY (Actor_ID) REFERENCES users(User_ID) ON DELETE SET NULL,
                     INDEX idx_cev_custody (Custody_ID, Created_At)
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE custody_events (
                     Event_ID INTEGER PRIMARY KEY AUTOINCREMENT,
                     Custody_ID INTEGER NOT NULL REFERENCES custody(Custody_ID) ON DELETE CASCADE,
                     From_Status TEXT NULL, To_Status TEXT NOT NULL, Action TEXT NOT NULL,
                     Actor_ID INTEGER NULL REFERENCES users(User_ID) ON DELETE SET NULL,
                     Note TEXT NULL, Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                   )");
            if (!$my) {
                $this->exec('CREATE INDEX idx_cev_custody ON custody_events (Custody_ID, Created_At)');
            }
            $made[] = 'custody_events';
        }

        if (!$this->tableExists('notifications')) {
            $this->exec($my
                ? "CREATE TABLE notifications (
                     Notification_ID BIGINT AUTO_INCREMENT PRIMARY KEY, User_ID INT NOT NULL,
                     Kind VARCHAR(50) NOT NULL, Body_Key VARCHAR(100) NOT NULL, Params VARCHAR(500) NULL,
                     Link_Route VARCHAR(50) NULL, Link_Params VARCHAR(255) NULL,
                     Is_Read TINYINT(1) NOT NULL DEFAULT 0,
                     Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CONSTRAINT fk_ntf_user FOREIGN KEY (User_ID) REFERENCES users(User_ID) ON DELETE CASCADE,
                     INDEX idx_ntf_user (User_ID, Is_Read, Created_At)
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE notifications (
                     Notification_ID INTEGER PRIMARY KEY AUTOINCREMENT,
                     User_ID INTEGER NOT NULL REFERENCES users(User_ID) ON DELETE CASCADE,
                     Kind TEXT NOT NULL, Body_Key TEXT NOT NULL, Params TEXT NULL,
                     Link_Route TEXT NULL, Link_Params TEXT NULL,
                     Is_Read INTEGER NOT NULL DEFAULT 0,
                     Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                   )");
            if (!$my) {
                $this->exec('CREATE INDEX idx_ntf_user ON notifications (User_ID, Is_Read, Created_At)');
            }
            $made[] = 'notifications';
        }

        if (!$this->tableExists('settings')) {
            $this->exec($my
                ? "CREATE TABLE settings (
                     Setting_Key VARCHAR(64) NOT NULL PRIMARY KEY, Setting_Val VARCHAR(500) NOT NULL,
                     Updated_By INT NULL, Updated_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CONSTRAINT fk_set_user FOREIGN KEY (Updated_By) REFERENCES users(User_ID) ON DELETE SET NULL
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE settings (
                     Setting_Key TEXT PRIMARY KEY, Setting_Val TEXT NOT NULL,
                     Updated_By INTEGER NULL REFERENCES users(User_ID) ON DELETE SET NULL,
                     Updated_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                   )");
            $made[] = 'settings';
        }

        if ($made !== []) {
            foreach ($made as $t) {
                $this->wouldCreate[$t] = true;
            }
            $this->note('created table(s): ' . implode(', ', $made));
        }
    }

    // ---- 4. the 16 approved locations --------------------------------------

    /**
     * Bring the table into line with src/search/locations.php.
     *
     * Matching is by Code first. A row with no Code whose English name already equals a
     * canonical name is ADOPTED (given the code) rather than duplicated — that is what
     * makes the migration safe to run against a database that was created from the new
     * seed as well as one created from the old.
     */
    private function upsertLocations(): void
    {
        $canon = require dirname(__DIR__) . '/src/search/locations.php';
        if ($this->dry && isset($this->wouldCreate['locations.Code'])) {
            $this->note('locations: would install the ' . count($canon)
                . ' approved locations (nothing to compare against yet — the Code column does not exist in this database)');
            return;
        }
        $inserted = $updated = $adopted = 0;

        foreach ($canon as $code => $loc) {
            $s = $this->db->prepare('SELECT Location_ID, Name, Name_Ar, Is_Active FROM locations WHERE Code = :c');
            $s->execute([':c' => $code]);
            $row = $s->fetch();

            if (!$row) {
                $s = $this->db->prepare('SELECT Location_ID FROM locations WHERE Name = :n AND (Code IS NULL OR Code = \'\')');
                $s->execute([':n' => $loc['en']]);
                $existingId = $s->fetchColumn();
                if ($existingId !== false) {
                    if (!$this->dry) {
                        $this->db->prepare('UPDATE locations SET Code = :c WHERE Location_ID = :i')
                                 ->execute([':c' => $code, ':i' => (int)$existingId]);
                    }
                    $adopted++;
                    $row = ['Location_ID' => (int)$existingId];
                }
            }

            if (!$row) {
                if (!$this->dry) {
                    $this->db->prepare(
                        'INSERT INTO locations (Name, Campus_Area, Name_Ar, Campus_Area_Ar, Code, Is_Active)
                         VALUES (:n, :a, :na, :aa, :c, 1)'
                    )->execute([
                        ':n' => $loc['en'], ':a' => 'MEU Campus',
                        ':na' => $loc['ar'], ':aa' => 'الحرم الجامعي', ':c' => $code,
                    ]);
                }
                $inserted++;
                continue;
            }

            if (!$this->dry) {
                $this->db->prepare(
                    'UPDATE locations SET Name = :n, Name_Ar = :na, Is_Active = 1 WHERE Code = :c'
                )->execute([':n' => $loc['en'], ':na' => $loc['ar'], ':c' => $code]);
            }
            $updated++;
        }
        $this->note(sprintf(
            'locations: %d inserted, %d adopted by name, %d already present and refreshed (%d approved in total)',
            $inserted, $adopted, $updated - $adopted, count($canon)
        ));
    }

    // ---- 5. point historical reports at the right new place ----------------

    /**
     * Only the mappings that are actually true. "Library — Floor 1" and "Library — Floor 2"
     * are both floors of the one Central Library, and "Main Cafeteria" is the Central
     * Cafeteria — those are the same physical place under a new name, so the reports move.
     *
     * Everything else is left where it is. "Main Gate" might be Gate 1 or Gate 2 and
     * nobody has said which; "Lecture Hall A" is a room, not Building A; the gymnasium,
     * the science labs, parking lot B, the student centre and the administration building
     * have no counterpart in the approved list at all. Guessing would silently rewrite
     * history, so those reports keep their original location and that location survives
     * as an inactive record.
     */
    private function remapHistoricalReports(): void
    {
        $accurate = [
            'Library — Floor 1' => 'LIB_CENTRAL',
            'Library — Floor 2' => 'LIB_CENTRAL',
            'Main Cafeteria'    => 'CAF_CENTRAL',
        ];
        if ($this->dry && isset($this->wouldCreate['locations.Code'])) {
            $this->note('reports: would move reports from "' . implode('", "', array_keys($accurate))
                . '" to their renamed counterparts, and leave every other report where it is');
            return;
        }
        $moved = 0;
        $details = [];
        $absent = [];
        foreach ($accurate as $oldName => $newCode) {
            $old = $this->db->prepare('SELECT Location_ID FROM locations WHERE Name = :n AND (Code IS NULL OR Code <> :c)');
            $old->execute([':n' => $oldName, ':c' => $newCode]);
            $oldId = $old->fetchColumn();
            if ($oldId === false) {
                // Either this installation never had that location, or its stored name is
                // not byte-identical to the one above. The second case is real: a database
                // loaded through a latin1 client stores "Library â€” Floor 1" for
                // "Library — Floor 1", and the mapping then silently does nothing. Silent
                // is the safe outcome — no report is moved to a place it was not at — but
                // it must not be invisible, so every name we looked for and did not find
                // is reported.
                $absent[] = $oldName;
                continue;
            }
            $new = $this->db->prepare('SELECT Location_ID FROM locations WHERE Code = :c');
            $new->execute([':c' => $newCode]);
            $newId = $new->fetchColumn();
            if ($newId === false) {
                continue;
            }
            $cnt = $this->db->prepare('SELECT COUNT(*) FROM reports WHERE Location_ID = :o');
            $cnt->execute([':o' => (int)$oldId]);
            $n = (int)$cnt->fetchColumn();
            if ($n === 0) {
                continue;
            }
            if (!$this->dry) {
                $this->db->prepare('UPDATE reports SET Location_ID = :n WHERE Location_ID = :o')
                         ->execute([':n' => (int)$newId, ':o' => (int)$oldId]);
            }
            $moved += $n;
            $details[] = "$n from \"$oldName\"";
        }
        $msg = $moved === 0
            ? 'reports: no historical location needed remapping'
            : "reports: moved $moved report(s) to their new location — " . implode(', ', $details);
        if ($absent !== []) {
            $msg .= '. Not found in this database, so nothing was moved for them: "'
                  . implode('", "', $absent) . '"'
                  . ' — expected if this installation never used those names; if it DID, check that the'
                  . ' stored text is not mis-encoded before assuming the reports are where you think.';
        }
        $this->note($msg);
    }

    // ---- 6. retire what is not on the approved list ------------------------

    private function deactivateRetiredLocations(): void
    {
        $canon = require dirname(__DIR__) . '/src/search/locations.php';
        if ($this->dry && isset($this->wouldCreate['locations.Is_Active'])) {
            $this->note('locations: would retire every location that is not on the approved list, keeping each as an inactive record');
            return;
        }
        $codes = array_keys($canon);
        $in = implode(',', array_fill(0, count($codes), '?'));

        $s = $this->db->prepare(
            "SELECT l.Location_ID, l.Name, (SELECT COUNT(*) FROM reports r WHERE r.Location_ID = l.Location_ID) AS Uses
               FROM locations l
              WHERE (l.Code IS NULL OR l.Code NOT IN ($in)) AND l.Is_Active = 1"
        );
        $s->execute($codes);
        $retire = $s->fetchAll();
        if ($retire === []) {
            $this->note('locations: nothing to retire — every active row is on the approved list');
            return;
        }
        if (!$this->dry) {
            $u = $this->db->prepare('UPDATE locations SET Is_Active = 0 WHERE Location_ID = :i');
            foreach ($retire as $r) {
                $u->execute([':i' => (int)$r['Location_ID']]);
            }
        }
        $kept = array_filter($retire, static fn($r) => (int)$r['Uses'] > 0);
        $this->note(sprintf(
            'locations: retired %d old location(s) — %s. %d of them still carry reports and are KEPT as inactive records so that history stays readable: %s',
            count($retire),
            implode(', ', array_map(static fn($r) => '"' . $r['Name'] . '"', $retire)),
            count($kept),
            $kept === [] ? '(none)' : implode(', ', array_map(static fn($r) => $r['Name'] . ' (' . $r['Uses'] . ')', $kept))
        ));
    }

    // ---- 7. default settings ----------------------------------------------

    private function seedSettings(): void
    {
        if ($this->dry && isset($this->wouldCreate['settings'])) {
            $this->note('settings: would install 4 defaults (the settings table does not exist in this database yet)');
            return;
        }
        $defaults = [
            'security_office_name'            => 'MEU Campus Security Office',
            'security_office_name_ar'         => 'مكتب أمن الحرم الجامعي',
            'security_office_instructions'    => 'Please bring your university ID card.',
            'security_office_instructions_ar' => 'يرجى إحضار بطاقتك الجامعية.',
        ];
        $added = 0;
        foreach ($defaults as $k => $v) {
            $s = $this->db->prepare('SELECT COUNT(*) FROM settings WHERE Setting_Key = :k');
            $s->execute([':k' => $k]);
            if ((int)$s->fetchColumn() > 0) {
                continue;                       // never overwrite what an administrator set
            }
            if (!$this->dry) {
                $this->db->prepare('INSERT INTO settings (Setting_Key, Setting_Val) VALUES (:k, :v)')
                         ->execute([':k' => $k, ':v' => $v]);
            }
            $added++;
        }
        $this->note($added === 0
            ? 'settings: already present, left untouched'
            : "settings: added $added default(s) (an administrator's own values are never overwritten)");
    }

    // ---- 8. open a custody case for claims verified before this change -----

    /**
     * A claim that was already verified when the change landed has no custody record, so
     * it would be invisible to Campus Security and stuck forever. Each one gets a case in
     * Awaiting_Deposit — the state it is genuinely in, since the item has not been
     * deposited. A match whose handover already completed under the old two-person rule
     * is recorded as Released and left alone: that return really happened, and reopening
     * it would be rewriting history.
     */
    private function backfillCustody(): void
    {
        if ($this->dry && isset($this->wouldCreate['custody'])) {
            $n = (int)$this->db->query("SELECT COUNT(*) FROM matches_ WHERE Status = 'Verified'")->fetchColumn();
            $this->note("custody: would open a case for each of the $n claim(s) already verified");
            return;
        }
        $rows = $this->db->query(
            "SELECT m.Match_ID, m.Created_At,
                    (SELECT COUNT(*) FROM handover_attempts h WHERE h.Match_ID = m.Match_ID AND h.Status = 'Completed') AS Done
               FROM matches_ m
              WHERE m.Status = 'Verified'
                AND NOT EXISTS (SELECT 1 FROM custody c WHERE c.Match_ID = m.Match_ID)"
        )->fetchAll();
        if ($rows === []) {
            $this->note('custody: no verified claim needed a case opening');
            return;
        }
        $opened = $closed = 0;
        foreach ($rows as $r) {
            $matchId = (int)$r['Match_ID'];
            $ref = CustodyService::reference($matchId, (string)$r['Created_At']);
            $wasCompleted = (int)$r['Done'] > 0;
            if (!$this->dry) {
                if ($wasCompleted) {
                    $now = gmdate('Y-m-d H:i:s');
                    $this->db->prepare(
                        'INSERT INTO custody (Match_ID, Reference, Status, Received_At, Identity_Verified_At, Released_At, Release_Note)
                         VALUES (:m, :r, \'Released\', :t, :t2, :t3, :n)'
                    )->execute([
                        ':m' => $matchId, ':r' => $ref, ':t' => $now, ':t2' => $now, ':t3' => $now,
                        ':n' => 'Completed before the Campus Security requirement; recorded as released.',
                    ]);
                } else {
                    $this->db->prepare('INSERT INTO custody (Match_ID, Reference, Status) VALUES (:m, :r, \'Awaiting_Deposit\')')
                             ->execute([':m' => $matchId, ':r' => $ref]);
                }
                $id = (int)$this->db->lastInsertId();
                $this->db->prepare(
                    'INSERT INTO custody_events (Custody_ID, From_Status, To_Status, Action, Note)
                     VALUES (:c, NULL, :s, \'MIGRATED\', :n)'
                )->execute([
                    ':c' => $id,
                    ':s' => $wasCompleted ? 'Released' : 'Awaiting_Deposit',
                    ':n' => $wasCompleted
                        ? 'Handover had already completed under the previous two-person rule.'
                        : 'Case opened by migration; the item has not yet been deposited.',
                ]);
            }
            $wasCompleted ? $closed++ : $opened++;
        }
        $this->note("custody: opened $opened case(s) awaiting deposit; recorded $closed already-completed handover(s) as released and left them closed");
    }

    // ---- 10. the interactive-response tables -------------------------------

    /**
     * Add the tables behind interactive reports: attachments, report_responses and
     * abuse_reports, plus the optional attachment column on messages.
     *
     * Nothing existing is altered beyond that one nullable column, so an installation
     * part-way through a handover is unaffected: every current row stays valid and every
     * current query keeps working.
     */
    private function createInteractionTables(): void
    {
        $my = $this->mysql();
        $made = [];

        if (!$this->tableExists('attachments')) {
            $this->exec($my
                ? "CREATE TABLE attachments (
                     Attachment_ID BIGINT AUTO_INCREMENT PRIMARY KEY,
                     Uploader_ID INT NOT NULL,
                     File_Path VARCHAR(255) NOT NULL, Mime_Type VARCHAR(50) NOT NULL,
                     Byte_Size INT NOT NULL, Width INT NOT NULL, Height INT NOT NULL,
                     Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CONSTRAINT fk_att_user FOREIGN KEY (Uploader_ID) REFERENCES users(User_ID),
                     INDEX idx_att_uploader (Uploader_ID)
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE attachments (
                     Attachment_ID INTEGER PRIMARY KEY AUTOINCREMENT,
                     Uploader_ID INTEGER NOT NULL REFERENCES users(User_ID),
                     File_Path TEXT NOT NULL, Mime_Type TEXT NOT NULL,
                     Byte_Size INTEGER NOT NULL, Width INTEGER NOT NULL, Height INTEGER NOT NULL,
                     Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                   )");
            if (!$my) {
                $this->exec('CREATE INDEX idx_att_uploader ON attachments (Uploader_ID)');
            }
            $made[] = 'attachments';
        }

        if (!$this->tableExists('report_responses')) {
            $this->exec($my
                ? "CREATE TABLE report_responses (
                     Response_ID BIGINT AUTO_INCREMENT PRIMARY KEY,
                     Report_ID INT NOT NULL, Responder_ID INT NOT NULL,
                     Kind ENUM('Found_It','Mine') NOT NULL,
                     Status ENUM('New','Awaiting_Verification','Verification_In_Progress',
                                 'Verified','Rejected','Dismissed','Cancelled') NOT NULL DEFAULT 'New',
                     Message TEXT NULL, Attachment_ID BIGINT NULL,
                     Found_Location_ID INT NULL, Found_On DATE NULL,
                     Linked_Report_ID INT NULL, Match_ID INT NULL,
                     Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, Updated_At DATETIME NULL,
                     CONSTRAINT fk_resp_report FOREIGN KEY (Report_ID) REFERENCES reports(Report_ID) ON DELETE CASCADE,
                     CONSTRAINT fk_resp_user FOREIGN KEY (Responder_ID) REFERENCES users(User_ID),
                     CONSTRAINT fk_resp_att FOREIGN KEY (Attachment_ID) REFERENCES attachments(Attachment_ID),
                     CONSTRAINT fk_resp_loc FOREIGN KEY (Found_Location_ID) REFERENCES locations(Location_ID),
                     CONSTRAINT fk_resp_linked FOREIGN KEY (Linked_Report_ID) REFERENCES reports(Report_ID),
                     CONSTRAINT fk_resp_match FOREIGN KEY (Match_ID) REFERENCES matches_(Match_ID),
                     UNIQUE KEY uq_resp_one (Report_ID, Responder_ID),
                     INDEX idx_resp_report (Report_ID, Status), INDEX idx_resp_user (Responder_ID)
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE report_responses (
                     Response_ID INTEGER PRIMARY KEY AUTOINCREMENT,
                     Report_ID INTEGER NOT NULL REFERENCES reports(Report_ID) ON DELETE CASCADE,
                     Responder_ID INTEGER NOT NULL REFERENCES users(User_ID),
                     Kind TEXT NOT NULL CHECK (Kind IN ('Found_It','Mine')),
                     Status TEXT NOT NULL DEFAULT 'New' CHECK (Status IN
                       ('New','Awaiting_Verification','Verification_In_Progress','Verified','Rejected','Dismissed','Cancelled')),
                     Message TEXT NULL,
                     Attachment_ID INTEGER NULL REFERENCES attachments(Attachment_ID),
                     Found_Location_ID INTEGER NULL REFERENCES locations(Location_ID),
                     Found_On TEXT NULL,
                     Linked_Report_ID INTEGER NULL REFERENCES reports(Report_ID),
                     Match_ID INTEGER NULL REFERENCES matches_(Match_ID),
                     Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, Updated_At TEXT NULL,
                     UNIQUE (Report_ID, Responder_ID)
                   )");
            if (!$my) {
                $this->exec('CREATE INDEX idx_resp_report ON report_responses (Report_ID, Status)');
                $this->exec('CREATE INDEX idx_resp_user ON report_responses (Responder_ID)');
            }
            $made[] = 'report_responses';
        }

        if (!$this->tableExists('abuse_reports')) {
            $this->exec($my
                ? "CREATE TABLE abuse_reports (
                     Abuse_ID BIGINT AUTO_INCREMENT PRIMARY KEY, Reporter_ID INT NOT NULL,
                     Response_ID BIGINT NULL, Message_ID INT NULL,
                     Reason VARCHAR(1000) NOT NULL,
                     Status ENUM('Open','Reviewed','Dismissed','Actioned') NOT NULL DEFAULT 'Open',
                     Reviewed_By INT NULL, Reviewed_At DATETIME NULL, Review_Note VARCHAR(500) NULL,
                     Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CONSTRAINT fk_abuse_user FOREIGN KEY (Reporter_ID) REFERENCES users(User_ID),
                     CONSTRAINT fk_abuse_resp FOREIGN KEY (Response_ID) REFERENCES report_responses(Response_ID) ON DELETE CASCADE,
                     CONSTRAINT fk_abuse_msg FOREIGN KEY (Message_ID) REFERENCES messages(Message_ID) ON DELETE CASCADE,
                     CONSTRAINT fk_abuse_review FOREIGN KEY (Reviewed_By) REFERENCES users(User_ID),
                     CONSTRAINT chk_abuse_subject CHECK (Response_ID IS NOT NULL OR Message_ID IS NOT NULL),
                     INDEX idx_abuse_status (Status, Created_At)
                   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                : "CREATE TABLE abuse_reports (
                     Abuse_ID INTEGER PRIMARY KEY AUTOINCREMENT,
                     Reporter_ID INTEGER NOT NULL REFERENCES users(User_ID),
                     Response_ID INTEGER NULL REFERENCES report_responses(Response_ID) ON DELETE CASCADE,
                     Message_ID INTEGER NULL REFERENCES messages(Message_ID) ON DELETE CASCADE,
                     Reason TEXT NOT NULL,
                     Status TEXT NOT NULL DEFAULT 'Open' CHECK (Status IN ('Open','Reviewed','Dismissed','Actioned')),
                     Reviewed_By INTEGER NULL REFERENCES users(User_ID),
                     Reviewed_At TEXT NULL, Review_Note TEXT NULL,
                     Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                     CHECK (Response_ID IS NOT NULL OR Message_ID IS NOT NULL)
                   )");
            if (!$my) {
                $this->exec('CREATE INDEX idx_abuse_status ON abuse_reports (Status, Created_At)');
            }
            $made[] = 'abuse_reports';
        }

        // The one change to an existing table: messages may now carry an image. Nullable,
        // so every message already in the database stays exactly as valid as it was.
        if (!in_array('attachment_id', $this->columns('messages'), true)) {
            $this->exec($my
                ? 'ALTER TABLE messages ADD COLUMN Attachment_ID BIGINT NULL'
                : 'ALTER TABLE messages ADD COLUMN Attachment_ID INTEGER NULL REFERENCES attachments(Attachment_ID)');
            if ($my && !$this->dry) {
                // A named constraint, so a re-run can see it is already there.
                try {
                    $this->db->exec('ALTER TABLE messages ADD CONSTRAINT fk_msg_att
                                     FOREIGN KEY (Attachment_ID) REFERENCES attachments(Attachment_ID)');
                } catch (PDOException) {
                    // Already present; harmless.
                }
            }
            $this->note('messages: added the optional Attachment_ID column');
        }

        $this->note($made === []
            ? 'interaction tables: already present'
            : 'created table(s): ' . implode(', ', $made));
    }

    // ---- 9. the search index for any row that lacks one --------------------

    private function backfillSearchIndex(): void
    {
        if (!in_array('search_text', $this->columns('reports'), true)) {
            $this->exec($this->mysql()
                ? 'ALTER TABLE reports ADD COLUMN Search_Text TEXT NULL'
                : 'ALTER TABLE reports ADD COLUMN Search_Text TEXT NULL');
            $this->wouldCreate['reports.Search_Text'] = true;
            $this->note('reports: added Search_Text (the keyword-search index column)');
        }
        if ($this->dry && isset($this->wouldCreate['reports.Search_Text'])) {
            $n = (int)$this->db->query('SELECT COUNT(*) FROM reports')->fetchColumn();
            $this->note("search index: would build it for all $n report(s)");
            return;
        }
        $rows = $this->db->query(
            "SELECT Report_ID, Title, Description FROM reports WHERE Search_Text IS NULL OR Search_Text = ''"
        )->fetchAll();
        if ($rows === []) {
            $this->note('search index: already complete');
            return;
        }
        if (!$this->dry) {
            $u = $this->db->prepare('UPDATE reports SET Search_Text = :s WHERE Report_ID = :i');
            foreach ($rows as $r) {
                $u->execute([
                    ':s' => SearchEngine::indexValue((string)$r['Title'], (string)$r['Description']),
                    ':i' => (int)$r['Report_ID'],
                ]);
            }
        }
        $this->note('search index: built for ' . count($rows) . ' report(s)');
    }
}
