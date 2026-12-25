<?php
/** Authentication & registration (FR-01, FR-02, FR-03; NFR-02, NFR-03). */
declare(strict_types=1);

final class Auth
{
    public function __construct(private PDO $db, private ?ActivityLog $log = null) {}

    /**
     * Validate that an email belongs to the university (FR-35).
     *
     * Kept as a method because callers and tests already use this name, but the rule itself
     * now lives in ONE place — {@see MeuEmail} — so registration, any future "change my
     * university address" path and the client-side message can never drift apart. The old
     * implementation here compared the domain against a fixed list with `in_array()`, which
     * accepted `meu.edu.jo` and nothing else: a student at `students.meu.edu.jo` could not
     * register at all, and adding each new department meant editing configuration.
     */
    public static function emailDomainAllowed(string $email): bool
    {
        return MeuEmail::isValid($email);
    }

    /**
     * The role a PUBLIC registration produces. Never read from the request.
     *
     * `Student` is the schema's own default and its least-privileged value. We keep it as an
     * internal compatibility value rather than migrating, because the audit in §5 found that
     * `Student` and `Staff` confer IDENTICAL permissions — nothing in the application ever
     * branches on either; authorization only ever asks `is_admin()` or `is_security()`. A
     * migration would therefore change a label and no behaviour, while touching every existing
     * row. What changes instead is the DISPLAY: {@see role_label()} calls both of them
     * "Member", because once the signup form stops asking, the stored value is no longer a
     * verified fact about anybody and must not be presented as one.
     */
    public const PUBLIC_SIGNUP_ROLE = 'Student';

    /**
     * The shortest password this application accepts, for registration AND for a later
     * change — one constant, because two copies of a rule drift.
     *
     * It used to be the literal `8` inside register(), which was the only place a password
     * was ever set. The moment a second place existed (My account -> change password) that
     * literal became a rule written twice, and the two would have been free to disagree:
     * tightening registration while leaving the change form at eight characters is a silent
     * downgrade path, since anybody could register and immediately change to a weaker
     * password. The message carries the number as a placeholder for the same reason — so the
     * text and the check cannot say different things.
     *
     * This is a PROJECT password and nothing else. The application has its own accounts and
     * never asks for a university portal password — see `home.project_note`.
     */
    public const MIN_PASSWORD_LENGTH = 8;

    /**
     * The longest password this application will SET. Measured in BYTES, deliberately.
     *
     * bcrypt hashes at most 72 bytes and silently ignores the rest. Without this cap the
     * application accepted a password of any length and then stored a credential covering only
     * its first 72 bytes — which is not a theoretical untidiness. Somebody whose password was
     * 80 characters could "change" it to a different 80 characters with the same first 72,
     * be told *"Your password has been changed"*, and find the OLD password still signing them
     * in. The page would have reported a change that did not happen, which is the one thing a
     * password form must never do.
     *
     * Two defences, because either alone leaves a hole: this cap, so nothing is ever truncated
     * on the way in, and the same-password check below asks `password_verify()` against the
     * STORED HASH rather than comparing the two typed strings — so even a truncation this cap
     * somehow let through is caught as "that is the password you already have".
     *
     * Existing accounts are unaffected: signing in does not consult this, so an account created
     * before the cap keeps working. Only SETTING a password is bounded.
     */
    public const MAX_PASSWORD_LENGTH = 72;

    /**
     * Reject a password this application cannot store faithfully, or whose length does not
     * match what the interface promises. Returns the messages to show, newest rule last.
     *
     * Shared by registration and by the account page's change form — the third rule that moved
     * here rather than being written twice, after MIN_PASSWORD_LENGTH and has_control_chars().
     *
     * The two lengths are measured in different units ON PURPOSE:
     *
     *   minimum, in CHARACTERS (mb_strlen) — because that is what the message says ("at least
     *     8 characters" / "٨ أحرف"), and what the browser's own `minlength` counts. This used
     *     to be strlen(), which let a FOUR-character Arabic password through: four Arabic
     *     letters are eight bytes. The server was the looser of the two rules while the comment
     *     beside it claimed the opposite — mb_strlen($s) is never greater than strlen($s), so
     *     counting characters is the STRICTER rule, not the softer one.
     *
     *   maximum, in BYTES (strlen) — because the 72 is bcrypt's limit and bcrypt counts bytes.
     *     Stating it in characters would be a different, wrong number for any Arabic password.
     *
     * @return array<string> empty when the password is acceptable
     */
    public static function passwordProblems(#[\SensitiveParameter] string $password): array
    {
        $errors = [];
        // A NUL byte made password_hash() throw a ValueError that nothing caught: the request
        // died with HTTP 500 and an empty body, while every other bad password on the same form
        // came back with its own message. Rejecting the whole control-character class — the
        // same rule, from the same helper, that the email and display-name checks use — turns a
        // crash into an ordinary refusal, and does it for registration too, where the identical
        // crash was reachable without signing in at all.
        if (has_control_chars($password)) {
            $errors[] = t('val.password_chars');
        }
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $errors[] = t('val.password_short', ['n' => num(self::MIN_PASSWORD_LENGTH)]);
        }
        if (strlen($password) > self::MAX_PASSWORD_LENGTH) {
            $errors[] = t('val.password_long', ['n' => num(self::MAX_PASSWORD_LENGTH)]);
        }
        return $errors;
    }

    /**
     * Register a new account.
     *
     * The role is ALWAYS {@see self::PUBLIC_SIGNUP_ROLE} — it is not a parameter, and nothing
     * from the request influences it. (This sentence used to read "forced to Student/Staff,
     * never Admin", which described the previous design: a role argument, narrowed by an
     * allow-list. The allow-list is gone because the argument is gone, and a docblock still
     * describing the old shape is how somebody reintroduces it.)
     *
     * @return array{ok:bool, errors:array<string>, user_id:?int, needs_verification:bool, verify_token:?string}
     */
    public function register(
        string $fullName,
        string $email,
        #[\SensitiveParameter] string $password
    ): array
    {
        // The role is NOT a parameter any more. It used to be, defaulting to 'Student', and the
        // controller passed `post('role')` straight into it — which was safe only because of the
        // allow-list ten lines below. Removing the parameter removes the question: there is no
        // longer a request-shaped way to influence what this produces.
        $role = self::PUBLIC_SIGNUP_ROLE;
        $errors = [];
        $fullName = trim($fullName);
        $email = MeuEmail::normalize($email);

        if ($fullName === '') {
            $errors[] = t('val.name_required');
        } elseif (mb_strlen($fullName) > 100) {
            $errors[] = t('val.too_long', ['field' => t('auth.full_name'), 'n' => num(100)]);
        }
        if (!self::emailDomainAllowed($email)) {
            // ONE message whatever the cause. MeuEmail::reason() can say which of the four
            // checks rejected it, and that detail stays out of the response: it would be a free
            // oracle for anybody probing the rule, and it helps an honest user not at all.
            $errors[] = t('val.email_meu');
        }
        // One call, so registration and the account page's change form apply the same rules.
        // (This used to be a `strlen(...) < 8` here with a comment arguing for bytes over
        // characters. The argument was backwards and the code crashed on a NUL byte; both are
        // explained at passwordProblems().)
        foreach (self::passwordProblems($password) as $e) {
            $errors[] = $e;
        }
        // $role is the constant above — not input — so there is nothing left to sanitise.
        if ($errors) {
            return ['ok' => false, 'errors' => $errors, 'user_id' => null, 'needs_verification' => false, 'verify_token' => null];
        }

        // unique email
        $chk = $this->db->prepare('SELECT 1 FROM users WHERE Email = :e');
        $chk->execute([':e' => $email]);
        if ($chk->fetchColumn()) {
            return ['ok' => false, 'errors' => [t('val.email_taken')], 'user_id' => null, 'needs_verification' => false, 'verify_token' => null];
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        $demo = cfg_bool('DEMO_MODE', true);
        $status = $demo ? 'Active' : 'Pending';
        $verifiedAt = $demo ? gmdate('Y-m-d H:i:s') : null;

        $stmt = $this->db->prepare(
            'INSERT INTO users (Full_Name, Email, Password_Hash, Role, Account_Status, Email_Verified_At)
             VALUES (:n, :e, :h, :r, :s, :v)'
        );
        $stmt->execute([':n' => $fullName, ':e' => $email, ':h' => $hash, ':r' => $role, ':s' => $status, ':v' => $verifiedAt]);
        $userId = (int)$this->db->lastInsertId();

        $token = null;
        if (!$demo) {
            // create a one-time hashed verification token (email ownership check)
            $token = bin2hex(random_bytes(32));
            $this->db->prepare(
                'INSERT INTO email_verifications (User_ID, Token_Hash, Expires_At)
                 VALUES (:u, :t, :x)'
            )->execute([
                ':u' => $userId,
                ':t' => hash('sha256', $token),
                ':x' => gmdate('Y-m-d H:i:s', time() + 86400),
            ]);
            // The caller delivers $token (see deliver_verification_link() in auth_ctl.php).
            // Only the SHA-256 hash is stored, and the token is never written to the log.
        }

        $this->log?->write($userId, 'REGISTER', 'User', $userId);
        return ['ok' => true, 'errors' => [], 'user_id' => $userId, 'needs_verification' => !$demo, 'verify_token' => $token];
    }

    /**
     * Consume a one-time email-verification token (FR-01, NFR-03).
     *
     * The token is stored only as a SHA-256 hash, so it is looked up by hash. A token is
     * valid once: on success the row records Verified_At and the account becomes Active
     * with Email_Verified_At set. Expired and already-used tokens are refused.
     *
     * @return array{ok:bool, error:?string, email:?string}
     */
    public function verifyEmailToken(string $token): array
    {
        $token = trim($token);
        if ($token === '' || !ctype_xdigit($token)) {
            return ['ok' => false, 'error' => t('msg.verify_invalid'), 'email' => null];
        }
        $hash = hash('sha256', $token);
        $s = $this->db->prepare(
            'SELECT v.Verification_ID, v.User_ID, v.Expires_At, v.Verified_At, u.Email, u.Account_Status
               FROM email_verifications v JOIN users u ON u.User_ID = v.User_ID
              WHERE v.Token_Hash = :h'
        );
        $s->execute([':h' => $hash]);
        $row = $s->fetch();
        if (!$row) {
            return ['ok' => false, 'error' => 'That verification link is not valid.', 'email' => null];
        }
        if ($row['Verified_At'] !== null) {
            return ['ok' => false, 'error' => t('msg.verify_used'), 'email' => $row['Email']];
        }
        if (strtotime((string)$row['Expires_At'] . ' UTC') < time()) {
            return ['ok' => false, 'error' => t('msg.verify_expired'), 'email' => $row['Email']];
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE email_verifications SET Verified_At = :t WHERE Verification_ID = :id')
                     ->execute([':t' => $now, ':id' => (int)$row['Verification_ID']]);
            $this->db->prepare(
                'UPDATE users SET Account_Status = \'Active\', Email_Verified_At = :t
                  WHERE User_ID = :id AND Account_Status = \'Pending\''
            )->execute([':t' => $now, ':id' => (int)$row['User_ID']]);
            $this->db->commit();
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $this->log?->write((int)$row['User_ID'], 'EMAIL_VERIFIED', 'User', (int)$row['User_ID']);
        return ['ok' => true, 'error' => null, 'email' => $row['Email']];
    }

    /**
     * Attempt a login.
     * @return array{ok:bool, error:?string, user:?array}
     */
    public function login(string $email, #[\SensitiveParameter] string $password): array
    {
        $email = strtolower(trim($email));
        $stmt = $this->db->prepare('SELECT * FROM users WHERE Email = :e');
        $stmt->execute([':e' => $email]);
        $user = $stmt->fetch();

        // constant-ish time: always run password_verify against a hash
        $hash = $user['Password_Hash'] ?? '$2y$10$usesomesillystringforsaltingthis0000000000000000000000000';
        $ok = password_verify($password, $hash);

        if (!$user || !$ok) {
            $this->log?->write($user['User_ID'] ?? null, 'LOGIN_FAILED', 'User', $user['User_ID'] ?? null);
            return ['ok' => false, 'error' => t('msg.bad_credentials'), 'user' => null];
        }
        if ($user['Account_Status'] === 'Pending') {
            return ['ok' => false, 'error' => t('msg.account_unverified'), 'user' => null];
        }
        if ($user['Account_Status'] === 'Suspended') {
            return ['ok' => false, 'error' => t('msg.account_suspended'), 'user' => null];
        }

        $this->log?->write((int)$user['User_ID'], 'LOGIN', 'User', (int)$user['User_ID']);
        $safe = [
            'User_ID'   => (int)$user['User_ID'],
            'Full_Name' => $user['Full_Name'],
            'Email'     => $user['Email'],
            'Role'      => $user['Role'],
        ];
        return ['ok' => true, 'error' => null, 'user' => $safe];
    }

    /**
     * Change the signed-in user's own password (FR-38).
     *
     * The CURRENT password is required, and that is the whole point of the method rather
     * than a formality. Without it, anybody who reached an unlocked browser — or any page
     * that could forge the request — could lock the real owner out of their own account in
     * one step. Asking for it means possession of the session is not by itself enough.
     *
     * Four refusals, each for its own reason:
     *   - the current password is wrong          -> not the owner
     *   - the new password is too short          -> the same rule registration applies
     *   - the two new fields differ              -> a typo, caught before it is stored
     *   - the new password equals the current    -> the form did nothing; say so rather
     *                                               than reporting a change that did not
     *                                               happen
     *
     * What this deliberately does NOT do: touch Role, Email or Account_Status. The UPDATE
     * names one column. A "change my password" path that can also write a role is how a
     * privilege escalation gets built by accident, so the statement is kept narrow enough
     * that it could not carry one.
     *
     * Nothing about the password reaches the activity log — not the old one, not the new
     * one, not its length. The log records only THAT it changed, and when.
     *
     * `#[\SensitiveParameter]` on the three password parameters, because that promise was not
     * actually kept by the log alone. Any exception thrown anywhere inside this method renders
     * a stack trace whose frame for THIS call lists its arguments — so a throw here printed the
     * user's working current password and their intended new one in clear text, to the browser
     * when APP_DEBUG is on and to the PHP error log when it is off (bootstrap.php sets
     * log_errors=1 either way). PHP redacts a parameter carrying this attribute as
     * `Object(SensitiveParameterValue)` in every trace. `password_hash()` has carried it
     * internally since 8.2; the calling frame had to opt in itself.
     *
     * @return array{ok:bool, errors:array<string>}
     */
    public function changePassword(
        int $userId,
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] string $new,
        #[\SensitiveParameter] string $confirm
    ): array
    {
        $row = null;
        $s = $this->db->prepare('SELECT Password_Hash, Account_Status FROM users WHERE User_ID = :id');
        $s->execute([':id' => $userId]);
        $row = $s->fetch() ?: null;

        // Always run password_verify, even when the row is missing, so the time this takes
        // does not answer "does user 9999 exist?". The dummy hash is a real bcrypt hash, so
        // the work done is the same.
        $hash = $row['Password_Hash'] ?? '$2y$10$usesomesillystringforsaltingthis0000000000000000000000000';
        $currentOk = password_verify($current, $hash);

        if ($row === null || ($row['Account_Status'] ?? '') !== 'Active') {
            // require_login() already refuses a suspended or deleted account, so reaching
            // here means the state changed mid-request. Refuse rather than write.
            return ['ok' => false, 'errors' => [t('msg.not_allowed')]];
        }

        $errors = [];
        if (!$currentOk) {
            $errors[] = t('val.password_wrong');
        }
        foreach (self::passwordProblems($new) as $e) {
            $errors[] = $e;
        }
        if (!hash_equals($new, $confirm)) {
            // hash_equals rather than !==: the two strings are the same secret, and a
            // length-revealing early exit on a secret is a habit worth keeping even where
            // the comparison is between two values the same person just typed.
            $errors[] = t('val.password_mismatch');
        }
        // "You already have that password", asked of the STORED HASH rather than of the string
        // in the current-password box.
        //
        // The difference is not cosmetic. Comparing the two typed strings answers "did they
        // type the same thing twice?", which is the wrong question: bcrypt reads at most 72
        // bytes, so two DIFFERENT strings sharing their first 72 bytes are the same credential.
        // That is exactly how this method once reported a successful change after which the old
        // password still worked. password_verify() asks the question that matters — "is this
        // already the password?" — and gets it right for every input, truncating or not.
        //
        // Only reached once the current password is known to be right: otherwise the message
        // would confirm a guess to somebody who does not know it.
        if ($currentOk && $errors === [] && password_verify($new, $hash)) {
            $errors[] = t('val.password_same');
        }
        if ($errors) {
            $this->log?->write($userId, 'PASSWORD_CHANGE_REFUSED', 'User', $userId);
            return ['ok' => false, 'errors' => $errors];
        }

        $this->db->prepare('UPDATE users SET Password_Hash = :h WHERE User_ID = :id')
                 ->execute([':h' => password_hash($new, PASSWORD_BCRYPT), ':id' => $userId]);
        // No Details. A length, a prefix or a "changed from" would all be material about a
        // live credential sitting in a table several roles can read.
        $this->log?->write($userId, 'PASSWORD_CHANGED', 'User', $userId);
        return ['ok' => true, 'errors' => []];
    }

    /**
     * Change the signed-in user's own display name (FR-38).
     *
     * The same rule registration applies, plus one registration did not need: control
     * characters are rejected BEFORE the outer spaces are trimmed. A name is echoed into
     * notification text and into the activity log, and a trailing newline in a log line is
     * how one record becomes two. Trimming first would swallow exactly that character and
     * let the name through — the same ordering mistake, and the same reason for it, as in
     * {@see MeuEmail::reason()}.
     *
     * The email address is NOT changeable here and there is no method for it: the address
     * is what registration verified ownership of, so changing it is a re-verification, not
     * an edit. The account page says so in words rather than offering a field that quietly
     * does less than it appears to.
     *
     * The previous name goes into the log. It is not secret, and a dispute about who
     * collected an item is exactly when somebody needs to know the account was called
     * something else last week.
     *
     * @return array{ok:bool, errors:array<string>, changed:bool}
     */
    public function updateDisplayName(int $userId, string $raw): array
    {
        // has_control_chars() rather than a pattern written here: the email rule needs the
        // same check, and Auth.php deliberately runs no pattern match of its own —
        // test_email_policy 4.14 asserts exactly that, as the guarantee that the address rule
        // has one home. (That assertion is what caught the first version of this method,
        // which had the two expressions inline.)
        if (has_control_chars($raw)) {
            return ['ok' => false, 'errors' => [t('val.name_required')], 'changed' => false];
        }
        // Valid UTF-8, checked before anything looks at the characters.
        //
        // This is the one place the two database engines disagreed. An invalid byte such as a
        // bare 0x85 passes has_control_chars() — preg_match with /u returns FALSE, not 0, on
        // invalid UTF-8, so that expression cannot fire, and 0x85 is outside the second
        // expression's ASCII class — and then SQLite stores it happily while MySQL 8.4 in
        // strict mode refuses the UPDATE with error 1366 as an uncaught PDOException. Same
        // request, HTTP 302 on one engine and HTTP 500 on the other.
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return ['ok' => false, 'errors' => [t('val.name_required')], 'changed' => false];
        }

        $name = trim($raw);
        if ($name === '') {
            return ['ok' => false, 'errors' => [t('val.name_required')], 'changed' => false];
        }
        // Its own message. Both cases used to emit val.name_required, so somebody who had
        // clearly entered a name — a long one — was told to enter a name.
        if (mb_strlen($name) > 100) {
            return ['ok' => false,
                    'errors' => [t('val.too_long', ['field' => t('auth.full_name'), 'n' => num(100)])],
                    'changed' => false];
        }
        // Something a human can actually see.
        //
        // trim() removes ASCII whitespace only, so a name of one non-breaking space, one
        // zero-width space, one byte-order mark or one ideographic space got past `$name === ''`
        // and was saved — the page then reported success and rendered an account with no
        // visible name anywhere, including in the conversation the other party reads. \p{Z} is
        // every Unicode separator and \p{Cf} every format character, which together cover all
        // four of those and the rest of their family.
        if (preg_replace('/[\s\p{Z}\p{Cf}]+/u', '', $name) === '') {
            return ['ok' => false, 'errors' => [t('val.name_required')], 'changed' => false];
        }

        $s = $this->db->prepare('SELECT Full_Name, Account_Status FROM users WHERE User_ID = :id');
        $s->execute([':id' => $userId]);
        $row = $s->fetch() ?: null;
        if ($row === null || ($row['Account_Status'] ?? '') !== 'Active') {
            return ['ok' => false, 'errors' => [t('msg.not_allowed')], 'changed' => false];
        }
        $was = (string)$row['Full_Name'];
        if ($was === $name) {
            // Nothing to do. Reported as a success that changed nothing, so the page can say
            // "that is already your name" instead of claiming it saved something.
            return ['ok' => true, 'errors' => [], 'changed' => false];
        }

        $this->db->prepare('UPDATE users SET Full_Name = :n WHERE User_ID = :id')
                 ->execute([':n' => $name, ':id' => $userId]);
        $this->log?->write($userId, 'NAME_CHANGED', 'User', $userId, 'was: ' . $was);
        return ['ok' => true, 'errors' => [], 'changed' => true];
    }
}
