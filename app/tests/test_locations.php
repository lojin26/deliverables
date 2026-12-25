<?php
/**
 * The 16 approved MEU campus locations, their search behaviour, and the migration that
 * installs them without destroying an existing database.
 *
 * The migration cases are the ones that matter most here: the application is already
 * deployed and holds real reports, so a migration that loses one is worse than no
 * migration at all. Each builds a database in the OLD shape, migrates it, and checks what
 * survived — rather than asserting against a freshly seeded database, which could never
 * detect the failure.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== Locations ==\n";

$CANON = require dirname(__DIR__) . '/src/search/locations.php';

// ===========================================================================
// 1. The approved list itself
// ===========================================================================
T::eq('1.1 exactly sixteen approved locations', 16, count($CANON));

$expected = [
    'LIB_CENTRAL' => ['Central Library',         'المكتبة المركزية'],
    'BLD_A'       => ['Building A',              'مبنى A'],
    'BLD_B'       => ['Building B',              'مبنى B'],
    'BLD_C'       => ['Building C',              'مبنى C'],
    'BLD_D'       => ['Building D',              'مبنى D'],
    'BLD_E'       => ['Building E',              'مبنى E'],
    'BLD_F'       => ['Building F',              'مبنى F'],
    'BLD_G'       => ['Building G',              'مبنى G'],
    'BLD_H'       => ['Building H',              'مبنى H'],
    'BLD_M1'      => ['Building M1',             'مبنى M1'],
    'BLD_M2'      => ['Building M2',             'مبنى M2'],
    'BLD_N'       => ['Building N',              'مبنى N'],
    'CAF_CENTRAL' => ['Central Cafeteria',       'الكافتيريا المركزية'],
    'BUS_OPS'     => ['Bus Operations Building', 'مبنى حركة الباصات'],
    'GATE_1'      => ['Gate 1',                  'البوابة 1'],
    'GATE_2'      => ['Gate 2',                  'البوابة 2'],
];
$wrong = [];
foreach ($expected as $code => [$en, $ar]) {
    if (!isset($CANON[$code])) {
        $wrong[] = "$code missing";
        continue;
    }
    if ($CANON[$code]['en'] !== $en) { $wrong[] = "$code en: {$CANON[$code]['en']}"; }
    if ($CANON[$code]['ar'] !== $ar) { $wrong[] = "$code ar: {$CANON[$code]['ar']}"; }
}
T::eq('1.2 every location has the exact name the project owner supplied, in both languages', [], $wrong);

$db = fresh_db();
$rows = $db->query('SELECT * FROM locations ORDER BY Location_ID')->fetchAll();
T::eq('1.3 all sixteen are seeded', 16, count($rows));
T::eq('1.4 all sixteen are active', 16,
    (int)$db->query('SELECT COUNT(*) FROM locations WHERE Is_Active = 1')->fetchColumn());

// The seed and the data file are two copies of the same list, so they are compared.
$seeded = [];
foreach ($rows as $r) {
    $seeded[(string)$r['Code']] = [(string)$r['Name'], (string)$r['Name_Ar']];
}
$drift = [];
foreach ($CANON as $code => $loc) {
    if (!isset($seeded[$code])) { $drift[] = "$code not seeded"; continue; }
    if ($seeded[$code][0] !== $loc['en']) { $drift[] = "$code en"; }
    if ($seeded[$code][1] !== $loc['ar']) { $drift[] = "$code ar"; }
}
T::eq('1.5 sql/seed.sql and src/search/locations.php agree exactly', [], $drift);
T::check('1.6 every location has a stable Code', (function (array $rows): bool {
    foreach ($rows as $r) {
        if (!preg_match('/^[A-Z][A-Z0-9_]+$/', (string)$r['Code'])) { return false; }
    }
    return true;
})($rows));

// ===========================================================================
// 2. Searching for a place, in either language
// ===========================================================================
// One report at EVERY approved location, so each group below has something to find.
// The seeded demo data does not use all sixteen, and a search that returns nothing
// because the fixture is empty would look exactly like a search that is broken.
$fx = $db->prepare(
    'INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status, Search_Text)
     VALUES (101, 1, :l, \'Lost\', :t, :d, \'Active\', :sx)'
);
foreach ($db->query('SELECT Location_ID, Code, Name FROM locations WHERE Is_Active = 1')->fetchAll() as $L) {
    $t = 'Probe item for ' . $L['Code'];
    $d = 'A fixture report used by the location search tests.';
    $fx->execute([':l' => (int)$L['Location_ID'], ':t' => $t, ':d' => $d,
                  ':sx' => SearchEngine::indexValue($t, $d)]);
}

/** Rank the reports against a query and return the distinct location names found. */
$placesFound = static function (PDO $db, string $q): array {
    $rows = $db->query(
        "SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                l.Name AS Location, l.Name_Ar AS Location_Ar
           FROM reports r JOIN categories c ON c.Category_ID = r.Category_ID
           JOIN locations l ON l.Location_ID = r.Location_ID
          WHERE r.Status IN ('Active','Matched')"
    )->fetchAll();
    $out = [];
    foreach (SearchEngine::rank($rows, $q)['rows'] as $x) {
        $out[(string)$x['Location']] = true;
    }
    ksort($out);
    return array_keys($out);
};

// Each group from the brief: every spelling must reach the same single place.
$groups = [
    'Building A'              => ['Building A', 'A', 'مبنى A', 'مبني A', 'مبنى اي'],
    'Gate 1'                  => ['Gate 1', 'Gate One', 'البوابة 1', 'البوابه 1', 'بوابة ١'],
    'Central Library'         => ['Central Library', 'المكتبة المركزية', 'المكتبه المركزيه'],
    'Bus Operations Building' => ['Bus Operations Building', 'Bus Building',
                                  'مبنى حركة الباصات', 'مبنى حركه الباصات', 'حركة الباصات'],
    'Central Cafeteria'       => ['Central Cafeteria', 'الكافتيريا المركزية'],
    'Building M1'             => ['Building M1', 'M1', 'مبنى M1'],
    'Building M2'             => ['Building M2', 'M2', 'مبنى M2'],
    'Gate 2'                  => ['Gate 2', 'Gate Two', 'البوابة 2', 'بوابة ٢'],
];
$n = 0;
foreach ($groups as $place => $spellings) {
    foreach ($spellings as $q) {
        $n++;
        $found = $placesFound($db, $q);
        T::eq("2.$n  \"$q\" finds only $place", [$place], $found);
    }
}

// The generic word reaches the place through the report text, which is what makes
// "Library" work without putting the bare word in the location vocabulary.
T::check('2.30 the generic word "Library" still reaches the Central Library',
    in_array('Central Library', $placesFound($db, 'Library'), true),
    implode(' | ', $placesFound($db, 'Library')));
T::check('2.31 "المكتبة" likewise',
    in_array('Central Library', $placesFound($db, 'المكتبة'), true),
    implode(' | ', $placesFound($db, 'المكتبة')));

// ===========================================================================
// 3. Building identifiers must not bleed into one another
// ===========================================================================
T::check('3.1 searching Building M1 never returns Building M2',
    !in_array('Building M2', $placesFound($db, 'Building M1'), true),
    implode(' | ', $placesFound($db, 'Building M1')));
T::check('3.2 searching Building M2 never returns Building M1',
    !in_array('Building M1', $placesFound($db, 'Building M2'), true),
    implode(' | ', $placesFound($db, 'Building M2')));
T::check('3.3 Gate 1 never returns Gate 2',
    !in_array('Gate 2', $placesFound($db, 'Gate 1'), true));
T::eq('3.4 "m1" is too short to be typo-corrected into "m2"', 0, MeuSearchNormalizer::fuzzyBudget('m1'));
T::check('3.5 and isTypoOf refuses the pair outright', !MeuSearchNormalizer::isTypoOf('m1', 'm2'));

// The whole point of the context rule: a bare letter is a building only on its own.
$articleQuery = $placesFound($db, 'a black bag');
T::check('3.6 the English article "a" does not turn every report into Building A',
    !in_array('Building A', $articleQuery, true) || count($articleQuery) <= 2,
    'places matched: ' . implode(' | ', $articleQuery));
T::eq('3.7 "A" alone IS Building A', ['Building A'], $placesFound($db, 'A'));
T::check('3.8 but "A" inside a longer query is ignored, not treated as a building',
    $placesFound($db, 'a wallet') !== ['Building A'],
    implode(' | ', $placesFound($db, 'a wallet')));
// The precise property: an ordinary word is never PARSED as a building, whatever
// reports happen to sit at that building. (Asserting on the result set instead would
// be wrong — a bag genuinely lost in Building A should be found by a search for "bag".)
$hasLocationUnit = static function (string $q): bool {
    foreach (SearchEngine::parse($q) as $u) {
        if (SearchEngine::isLocationConcept($u['concept'] ?? null)) {
            return true;
        }
    }
    return false;
};
T::check('3.9 "bag" is not parsed as a building, despite containing the letter a',
    !$hasLocationUnit('bag'));
T::check('3.10 "a black bag" is not parsed as a building either',
    !$hasLocationUnit('a black bag'));
T::check('3.11 "apple watch" is not parsed as a building', !$hasLocationUnit('apple watch'));
T::check('3.12 but "A" on its own IS parsed as one', $hasLocationUnit('A'));
T::check('3.13 and "Building A" is', $hasLocationUnit('Building A'));

// ===========================================================================
// 4. Migrating an EXISTING installation
// ===========================================================================
/**
 * Build a database in the shape the application had before this change: the old five
 * column locations table, the ten old places, and reports pointing at them.
 */
$buildOld = static function (): PDO {
    $db = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec("CREATE TABLE users (
        User_ID INTEGER PRIMARY KEY AUTOINCREMENT, Full_Name TEXT NOT NULL,
        Email TEXT NOT NULL UNIQUE, Password_Hash TEXT NOT NULL,
        Role TEXT NOT NULL DEFAULT 'Student' CHECK (Role IN ('Student','Staff','Admin')),
        Account_Status TEXT NOT NULL DEFAULT 'Pending' CHECK (Account_Status IN ('Pending','Active','Suspended')),
        Email_Verified_At TEXT NULL, Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec('CREATE TABLE categories (Category_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Name TEXT NOT NULL UNIQUE, Name_Ar TEXT NULL)');
    $db->exec('CREATE TABLE locations (Location_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Name TEXT NOT NULL UNIQUE, Campus_Area TEXT NOT NULL, Name_Ar TEXT NULL, Campus_Area_Ar TEXT NULL)');
    $db->exec("CREATE TABLE reports (Report_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        User_ID INTEGER NOT NULL REFERENCES users(User_ID),
        Category_ID INTEGER NOT NULL REFERENCES categories(Category_ID),
        Location_ID INTEGER NOT NULL REFERENCES locations(Location_ID),
        Report_Type TEXT NOT NULL CHECK (Report_Type IN ('Lost','Found')),
        Title TEXT NOT NULL, Description TEXT NOT NULL,
        Status TEXT NOT NULL DEFAULT 'Active' CHECK (Status IN ('Active','Matched','Completed','Closed')),
        Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE matches_ (Match_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Found_Report_ID INTEGER NOT NULL REFERENCES reports(Report_ID),
        Claimant_ID INTEGER NOT NULL REFERENCES users(User_ID),
        Lost_Report_ID INTEGER NULL REFERENCES reports(Report_ID),
        Status TEXT NOT NULL DEFAULT 'Pending' CHECK (Status IN ('Pending','Verified','Rejected','Cancelled')),
        Attempt_Count INTEGER NOT NULL DEFAULT 0,
        Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, Verified_At TEXT NULL,
        UNIQUE (Found_Report_ID, Claimant_ID))");
    $db->exec("CREATE TABLE handover_attempts (Attempt_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Match_ID INTEGER NOT NULL REFERENCES matches_(Match_ID) ON DELETE CASCADE,
        Attempt_No INTEGER NOT NULL DEFAULT 1,
        Status TEXT NOT NULL DEFAULT 'Awaiting_First'
          CHECK (Status IN ('Awaiting_First','Awaiting_Second','Completed','Expired')),
        First_Confirmed_At TEXT NULL, Completed_At TEXT NULL,
        Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (Match_ID, Attempt_No))");
    $db->exec("CREATE TABLE conversations (Conversation_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Match_ID INTEGER NOT NULL UNIQUE REFERENCES matches_(Match_ID) ON DELETE CASCADE,
        Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE messages (Message_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Conversation_ID INTEGER NOT NULL REFERENCES conversations(Conversation_ID) ON DELETE CASCADE,
        Sender_ID INTEGER NOT NULL REFERENCES users(User_ID), Message_Text TEXT NOT NULL,
        Sent_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, Is_Read INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE disputes (Dispute_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Match_ID INTEGER NULL REFERENCES matches_(Match_ID), Report_ID INTEGER NULL REFERENCES reports(Report_ID),
        Raised_By_User_ID INTEGER NOT NULL REFERENCES users(User_ID),
        Assigned_Admin_ID INTEGER NULL REFERENCES users(User_ID), Description TEXT NOT NULL,
        Status TEXT NOT NULL DEFAULT 'Open' CHECK (Status IN ('Open','Under_Review','Resolved','Dismissed')),
        Resolution_Note TEXT NULL, Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, Resolved_At TEXT NULL)");
    $db->exec('CREATE TABLE activity_log (Log_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        User_ID INTEGER NULL REFERENCES users(User_ID) ON DELETE SET NULL, Action TEXT NOT NULL,
        Entity_Type TEXT NULL, Entity_ID INTEGER NULL, Details TEXT NULL,
        Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $db->exec("CREATE TABLE found_item_security (Report_ID INTEGER PRIMARY KEY
        REFERENCES reports(Report_ID) ON DELETE CASCADE, Secret_Clue TEXT NOT NULL, Clue_Prompt TEXT NULL)");
    $db->exec("CREATE TABLE report_images (Image_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Report_ID INTEGER NOT NULL REFERENCES reports(Report_ID) ON DELETE CASCADE,
        File_Path TEXT NOT NULL, Is_Protected INTEGER NOT NULL DEFAULT 0,
        Uploaded_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE email_verifications (Verification_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        User_ID INTEGER NOT NULL REFERENCES users(User_ID) ON DELETE CASCADE, Token_Hash TEXT NOT NULL,
        Expires_At TEXT NOT NULL, Verified_At TEXT NULL, Created_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE confirmations (Confirmation_ID INTEGER PRIMARY KEY AUTOINCREMENT,
        Attempt_ID INTEGER NOT NULL REFERENCES handover_attempts(Attempt_ID) ON DELETE CASCADE,
        User_ID INTEGER NOT NULL REFERENCES users(User_ID),
        Confirmed_At TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (Attempt_ID, User_ID))");

    $h = '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO';
    $db->exec("INSERT INTO users (User_ID, Full_Name, Email, Password_Hash, Role, Account_Status)
               VALUES (1,'Admin','a@meu.edu.jo','$h','Admin','Active'),
                      (101,'Lina','lina@meu.edu.jo','$h','Student','Active'),
                      (102,'Omar','omar@meu.edu.jo','$h','Student','Active')");
    $db->exec("INSERT INTO categories (Category_ID, Name, Name_Ar) VALUES (1,'Electronics','إلكترونيات'),(3,'Keys','مفاتيح')");
    $db->exec("INSERT INTO locations (Location_ID, Name, Campus_Area, Name_Ar, Campus_Area_Ar) VALUES
       (1,'Library — Floor 1','Main Campus','المكتبة — الطابق الأول','الحرم الرئيسي'),
       (2,'Library — Floor 2','Main Campus','المكتبة — الطابق الثاني','الحرم الرئيسي'),
       (3,'Main Cafeteria','Main Campus','الكافتيريا الرئيسية','الحرم الرئيسي'),
       (4,'Main Gate','Entrance','البوابة الرئيسية','المدخل'),
       (5,'Gymnasium','Sports Complex','الصالة الرياضية','المجمّع الرياضي'),
       (6,'Lecture Hall A','Academic Block','قاعة المحاضرات أ','المبنى الأكاديمي'),
       (7,'Science Lab Building','Academic Block','مبنى المختبرات العلمية','المبنى الأكاديمي'),
       (8,'Parking Lot B','Parking','موقف السيارات ب','المواقف'),
       (9,'Student Center','Main Campus','مركز الطلبة','الحرم الرئيسي'),
       (10,'Administration Building','Admin Block','مبنى الإدارة','المبنى الإداري')");
    // Reports spread over places that WILL map, and places that will not.
    $db->exec("INSERT INTO reports (Report_ID, User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status) VALUES
       (501,101,3,1,'Lost','Lost keys','Lost on Library Floor 1.','Active'),
       (502,102,3,2,'Found','Found keys','Found on Library Floor 2.','Active'),
       (503,101,1,3,'Lost','Lost charger','Lost in the cafeteria.','Active'),
       (504,102,1,5,'Found','Found hoodie','Found in the gymnasium.','Active'),
       (505,101,1,8,'Lost','Lost bottle','Lost in parking lot B.','Active')");
    $db->exec("INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt)
               VALUES (502,'silver ring keychain','Describe the charm.')");
    // A verified claim from before the change: it must come out of the migration with a
    // custody case, otherwise Campus Security can never see it.
    $db->exec("INSERT INTO matches_ (Match_ID, Found_Report_ID, Claimant_ID, Status, Verified_At)
               VALUES (1, 502, 101, 'Verified', '2026-05-01 10:00:00')");
    $db->exec('INSERT INTO conversations (Match_ID) VALUES (1)');
    $db->exec("INSERT INTO messages (Conversation_ID, Sender_ID, Message_Text) VALUES (1, 101, 'hello')");
    return $db;
};

$old = $buildOld();
Database::set($old);
setting_reset();
$beforeReports = (int)$old->query('SELECT COUNT(*) FROM reports')->fetchColumn();
$beforeUsers   = (int)$old->query('SELECT COUNT(*) FROM users')->fetchColumn();
$beforeMsgs    = (int)$old->query('SELECT COUNT(*) FROM messages')->fetchColumn();

$mig = new Migrator($old);
$notes = $mig->run();

T::check('4.1 the migration reported what it did', count($notes) >= 6, count($notes) . ' note(s)');
T::eq('4.2 every report survived',       $beforeReports, (int)$old->query('SELECT COUNT(*) FROM reports')->fetchColumn());
T::eq('4.3 every user survived',         $beforeUsers,   (int)$old->query('SELECT COUNT(*) FROM users')->fetchColumn());
T::eq('4.4 every private message survived', $beforeMsgs, (int)$old->query('SELECT COUNT(*) FROM messages')->fetchColumn());
T::eq('4.5 the verified claim survived', 1, (int)$old->query("SELECT COUNT(*) FROM matches_ WHERE Status='Verified'")->fetchColumn());

T::eq('4.6 all sixteen approved locations are present and active', 16,
    (int)$old->query('SELECT COUNT(*) FROM locations WHERE Is_Active = 1')->fetchColumn());

// The three honest mappings, and only those.
$locOf = static fn(PDO $db, int $rid): string => (string)$db->query(
    "SELECT l.Name FROM reports r JOIN locations l ON l.Location_ID = r.Location_ID WHERE r.Report_ID = $rid"
)->fetchColumn();
T::eq('4.7 a Library Floor 1 report moved to the Central Library', 'Central Library', $locOf($old, 501));
T::eq('4.8 a Library Floor 2 report moved to the Central Library', 'Central Library', $locOf($old, 502));
T::eq('4.9 a Main Cafeteria report moved to the Central Cafeteria', 'Central Cafeteria', $locOf($old, 503));

// And the ones with no honest counterpart kept their real history.
T::eq('4.10 a gymnasium report was NOT guessed at and keeps its real location', 'Gymnasium', $locOf($old, 504));
T::eq('4.11 a parking report likewise', 'Parking Lot B', $locOf($old, 505));
T::eq('4.12 those retired locations are kept as inactive records, not deleted', 2,
    (int)$old->query("SELECT COUNT(*) FROM locations WHERE Is_Active = 0 AND Name IN ('Gymnasium','Parking Lot B')")->fetchColumn());
T::eq('4.13 "Main Gate" was NOT guessed into Gate 1 or Gate 2', 1,
    (int)$old->query("SELECT COUNT(*) FROM locations WHERE Name = 'Main Gate' AND Is_Active = 0")->fetchColumn());
T::eq('4.14 no report lost its location', 0,
    (int)$old->query('SELECT COUNT(*) FROM reports r LEFT JOIN locations l ON l.Location_ID = r.Location_ID WHERE l.Location_ID IS NULL')->fetchColumn());

// The new machinery.
T::check('4.15 the Security role became available',
    str_contains((string)$old->query("SELECT sql FROM sqlite_master WHERE name='users'")->fetchColumn(), "'Security'"));
foreach (['custody', 'custody_events', 'notifications', 'settings',
          'attachments', 'report_responses', 'abuse_reports'] as $tbl) {
    T::eq("4.16 table `$tbl` was created", 1,
        (int)$old->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='$tbl'")->fetchColumn());
}
// The one change to a table that already held data.
T::check('4.16b messages gained the optional Attachment_ID column', (function (PDO $db): bool {
    foreach ($db->query('PRAGMA table_info(messages)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (strtolower((string)$c['name']) === 'attachment_id') {
            return (int)$c['notnull'] === 0;      // nullable, so existing rows stay valid
        }
    }
    return false;
})($old));
T::eq('4.16c and every message that was already there survived it', 1,
    (int)$old->query('SELECT COUNT(*) FROM messages')->fetchColumn());
T::eq('4.17 the pre-existing verified claim got a custody case', 1,
    (int)$old->query('SELECT COUNT(*) FROM custody WHERE Match_ID = 1')->fetchColumn());
T::eq('4.18 and it is awaiting deposit, which is where it genuinely is', 'Awaiting_Deposit',
    (string)$old->query('SELECT Status FROM custody WHERE Match_ID = 1')->fetchColumn());
T::check('4.19 it was given a reference number',
    (bool)preg_match('/^MEU-LF-\d{4}-\d{6}$/', (string)$old->query('SELECT Reference FROM custody WHERE Match_ID = 1')->fetchColumn()),
    (string)$old->query('SELECT Reference FROM custody WHERE Match_ID = 1')->fetchColumn());
T::eq('4.20 the search index was built for every report', 0,
    (int)$old->query("SELECT COUNT(*) FROM reports WHERE Search_Text IS NULL OR Search_Text = ''")->fetchColumn());
T::eq('4.21 the default settings were installed', 4,
    (int)$old->query('SELECT COUNT(*) FROM settings')->fetchColumn());

// ===========================================================================
// 5. Running the migration AGAIN must change nothing
// ===========================================================================
$snapshot = static function (PDO $db): array {
    return [
        'locations'  => $db->query('SELECT COUNT(*) FROM locations')->fetchColumn(),
        'active'     => $db->query('SELECT COUNT(*) FROM locations WHERE Is_Active=1')->fetchColumn(),
        'reports'    => $db->query('SELECT COUNT(*) FROM reports')->fetchColumn(),
        'users'      => $db->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'custody'    => $db->query('SELECT COUNT(*) FROM custody')->fetchColumn(),
        'settings'   => $db->query('SELECT COUNT(*) FROM settings')->fetchColumn(),
        'messages'   => $db->query('SELECT COUNT(*) FROM messages')->fetchColumn(),
        // Built in PHP rather than with GROUP_CONCAT: the two engines disagree about
        // the function's name, its ordering and whether a derived table needs an alias,
        // and a portability quirk in a TEST is a false failure that teaches nothing.
        'placements' => implode(',', array_map(
            static fn(array $r): string => $r['Report_ID'] . ':' . $r['Location_ID'],
            $db->query('SELECT Report_ID, Location_ID FROM reports ORDER BY Report_ID')->fetchAll()
        )),
    ];
};
$before2 = $snapshot($old);
(new Migrator($old))->run();
$after2 = $snapshot($old);
T::eq('5.1 a second run changes nothing at all', $before2, $after2);
(new Migrator($old))->run();
T::eq('5.2 nor does a third', $before2, $snapshot($old));

// An administrator's own setting must survive a re-run.
$old->exec("UPDATE settings SET Setting_Val = 'Building Z, Room 4' WHERE Setting_Key = 'security_office_name'");
(new Migrator($old))->run();
T::eq('5.3 the migration never overwrites a value the administrator changed', 'Building Z, Room 4',
    (string)$old->query("SELECT Setting_Val FROM settings WHERE Setting_Key='security_office_name'")->fetchColumn());

// ===========================================================================
// 6. Migrating an ALREADY-CURRENT database
// ===========================================================================
$fresh = fresh_db();
$b = $snapshot($fresh);
$notes2 = (new Migrator($fresh))->run();
T::eq('6.1 migrating a freshly seeded database changes nothing', $b, $snapshot($fresh));
T::check('6.2 and it says so rather than claiming to have done work',
    count(array_filter($notes2, static fn($n) => str_contains($n, 'nothing to retire')
        || str_contains($n, 'already') || str_contains($n, 'no historical'))) >= 2,
    implode(' | ', $notes2));

// ===========================================================================
// 7. A dry run writes nothing
// ===========================================================================
$old2 = $buildOld();
Database::set($old2);
setting_reset();
$b3 = [
    'locations' => $old2->query('SELECT COUNT(*) FROM locations')->fetchColumn(),
    'cols'      => count($old2->query('PRAGMA table_info(locations)')->fetchAll()),
];
$dryNotes = (new Migrator($old2, true))->run();
T::eq('7.1 a dry run leaves the location count untouched', $b3['locations'],
    $old2->query('SELECT COUNT(*) FROM locations')->fetchColumn());
T::eq('7.2 and adds no column', $b3['cols'], count($old2->query('PRAGMA table_info(locations)')->fetchAll()));
T::check('7.3 but still reports what it would do', count($dryNotes) >= 6, count($dryNotes) . ' note(s)');

Database::set($db);
setting_reset();
T::summary('locations');
exit(T::$fail === 0 ? 0 : 1);
