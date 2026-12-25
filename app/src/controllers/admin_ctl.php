<?php
/** Admin controllers (FR-18..FR-22). Every action re-checks admin permission. */
declare(strict_types=1);

function ctl_admin(): void
{
    require_admin();
    $stats = [
        'users'         => (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'reports'       => (int)db()->query('SELECT COUNT(*) FROM reports')->fetchColumn(),
        'verified'      => (int)db()->query("SELECT COUNT(*) FROM matches_ WHERE Status='Verified'")->fetchColumn(),
        'open_disputes' => (int)db()->query("SELECT COUNT(*) FROM disputes WHERE Status IN ('Open','Under_Review')")->fetchColumn(),
    ];
    render('admin_dashboard', ['stats' => $stats]);
}

function ctl_admin_users(): void
{
    $admin = require_admin();
    if (is_post()) {
        Csrf::check();
        $uid = (int)post('user_id');
        $action = (string)post('action');
        $target = pdo_row('SELECT * FROM users WHERE User_ID=:u', [':u' => $uid]);
        // never act on another administrator; never promote to admin here
        if ($target && $target['Role'] !== 'Admin' && in_array($action, ['suspend', 'activate'], true)) {
            $new = $action === 'suspend' ? 'Suspended' : 'Active';
            db()->prepare('UPDATE users SET Account_Status=:s WHERE User_ID=:u')->execute([':s' => $new, ':u' => $uid]);
            app()->log->write((int)$admin['User_ID'], 'USER_' . strtoupper($action), 'User', $uid);
            flash('success', t('msg.user_updated'));
        } elseif ($target && $target['Role'] !== 'Admin' && in_array($action, ['grant_security', 'revoke_security'], true)) {
            // Granting and revoking Campus Security. This is the ONLY way the role is ever
            // given: Auth::register() forces a public registration to Student or Staff, so
            // nobody can sign themselves up as an officer (FR-23, tested in
            // test_custody.php group 2). Promotion to Admin is deliberately not offered
            // here at all — an administrator is created in the database, not through a
            // screen that a compromised administrator session could use.
            $new = $action === 'grant_security' ? 'Security' : 'Student';
            db()->prepare('UPDATE users SET Role=:r WHERE User_ID=:u AND Role <> \'Admin\'')
                ->execute([':r' => $new, ':u' => $uid]);
            app()->log->write((int)$admin['User_ID'], 'USER_ROLE_' . strtoupper($new), 'User', $uid);
            flash('success', t($action === 'grant_security' ? 'admin.security_granted' : 'admin.security_revoked',
                ['name' => (string)$target['Full_Name']]));
        } else {
            flash('danger', t('msg.not_allowed'));
        }
        redirect(url('admin/users'));
    }
    // An explicit order, because `ORDER BY Role DESC` means two different things. On MySQL
    // Role is an ENUM and DESC sorts by the ENUM's own ordinal — Admin, Security, Staff,
    // Student, which is what this list wants. On SQLite it is TEXT and DESC sorts
    // alphabetically backwards — Student, Staff, Security, Admin — so the demo database put
    // the administrator last and the students first, the exact reverse. A CASE expression
    // says what is meant and both engines agree.
    $users = pdo_all(
        "SELECT * FROM users
          ORDER BY CASE Role WHEN 'Admin' THEN 0 WHEN 'Security' THEN 1 ELSE 2 END ASC,
                   User_ID ASC"
    );
    render('admin_users', ['users' => $users]);
}

function ctl_admin_reports(): void
{
    require_admin();
    $reports = pdo_all(
        'SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                l.Name AS Location, l.Name_Ar AS Location_Ar, usr.Full_Name AS Owner
         FROM reports r JOIN categories c ON c.Category_ID=r.Category_ID JOIN locations l ON l.Location_ID=r.Location_ID
         JOIN users usr ON usr.User_ID=r.User_ID ORDER BY r.Created_At DESC'
    );
    render('admin_reports', ['reports' => $reports]);
}

function ctl_admin_disputes(): void
{
    $admin = require_admin();
    if (is_post()) {
        Csrf::check();
        $did = (int)post('dispute_id');
        $status = in_array(post('action'), ['Resolved', 'Dismissed'], true) ? (string)post('action') : null;
        $note = trim((string)post('note'));
        if ($status !== null && $note !== '') {
            // Only a dispute that is still open can be decided, and only once. Without the
            // status guard a stale page could re-decide a closed case, and without checking
            // how many rows changed the administrator saw a success message for a dispute
            // id that does not exist.
            $stmt = db()->prepare(
                'UPDATE disputes SET Status=:s, Resolution_Note=:n, Assigned_Admin_ID=:a, Resolved_At='
                . (Database::isMysql(db()) ? 'NOW()' : "datetime('now')")
                . ' WHERE Dispute_ID=:d AND Status IN (\'Open\', \'Under_Review\')'
            );
            $stmt->execute([':s' => $status, ':n' => $note, ':a' => (int)$admin['User_ID'], ':d' => $did]);
            if ($stmt->rowCount() > 0) {
                app()->log->write((int)$admin['User_ID'], 'DISPUTE_' . strtoupper($status), 'Dispute', $did);
                flash('success', t('msg.dispute_resolved', ['id' => $did, 'status' => t('status.' . $status)]));
            } else {
                flash('warning', t('msg.dispute_already_decided'));
            }
        } else {
            flash('danger', t('msg.dispute_needs_outcome'));
        }
        redirect(url('admin/disputes'));
    }
    $disputes = pdo_all(
        'SELECT d.*, usr.Full_Name AS Raiser FROM disputes d JOIN users usr ON usr.User_ID=d.Raised_By_User_ID
         ORDER BY CASE d.Status WHEN \'Open\' THEN 0 WHEN \'Under_Review\' THEN 1 ELSE 2 END, d.Created_At DESC'
    );
    render('admin_disputes', ['disputes' => $disputes]);
}

function ctl_admin_activity(): void
{
    require_admin();
    $logs = pdo_all(
        'SELECT a.*, usr.Full_Name AS User FROM activity_log a LEFT JOIN users usr ON usr.User_ID=a.User_ID
         ORDER BY a.Log_ID DESC LIMIT 200'
    );
    render('admin_activity', ['logs' => $logs]);
}

/**
 * Administrator settings — at present the Campus Security office name and the collection
 * instructions, in both languages.
 *
 * These are here rather than in a configuration file because they are facts about the
 * university that the university must be able to correct without a developer. The
 * shipped values are placeholders: no building, room, gate or opening hours is invented
 * anywhere in this system, and the administrator supplies the real ones.
 */
function ctl_admin_settings(): void
{
    $admin = require_admin();
    $keys = [
        'security_office_name'            => 255,
        'security_office_name_ar'         => 255,
        'security_office_instructions'    => 500,
        'security_office_instructions_ar' => 500,
    ];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Csrf::check();
        $saved = 0;
        $tooLong = [];
        foreach ($keys as $k => $max) {
            $v = trim((string)post($k));
            if (mb_strlen($v) > $max) {
                // Named, not skipped in silence. An over-long value used to `continue` with no
                // message at all: the administrator saw "Saved 3 setting(s)" and had to work
                // out for themselves which of the four had not been written, and why.
                $tooLong[] = t('admin.setting.' . $k) . ' (' . num($max) . ')';
                continue;
            }
            if ($v === '') {
                continue;            // an empty value falls back to the shipped default
            }
            $exists = pdo_one('SELECT COUNT(*) FROM settings WHERE Setting_Key = :k', [':k' => $k]);
            if ((int)$exists > 0) {
                db()->prepare('UPDATE settings SET Setting_Val = :v, Updated_By = :u WHERE Setting_Key = :k')
                    ->execute([':v' => $v, ':u' => (int)$admin['User_ID'], ':k' => $k]);
            } else {
                db()->prepare('INSERT INTO settings (Setting_Key, Setting_Val, Updated_By) VALUES (:k, :v, :u)')
                    ->execute([':k' => $k, ':v' => $v, ':u' => (int)$admin['User_ID']]);
            }
            $saved++;
        }
        setting_reset();
        app()->log->write((int)$admin['User_ID'], 'SETTINGS_UPDATED', 'Settings', null, $saved . ' key(s)');
        foreach ($tooLong as $field) {
            flash('danger', t('admin.setting_too_long', ['field' => $field]));
        }
        // A green "Saved 0 setting(s)." is a success message for something that did not
        // happen. Saving nothing is reported as what it is.
        if ($saved > 0) {
            flash('success', t('admin.settings_saved', ['n' => num($saved)]));
        } elseif ($tooLong === []) {
            flash('secondary', t('admin.settings_unchanged'));
        }
        redirect(url('admin/settings'));
    }

    $current = [];
    foreach (array_keys($keys) as $k) {
        $current[$k] = setting($k, '');
    }
    render('admin_settings', ['values' => $current]);
}
