<?php
/** Acceptance: registration restriction, role safety, login (FR-01..03, NFR-02/03). */
declare(strict_types=1);
require __DIR__ . '/harness.php';
echo "== Auth & permissions ==\n";

// 1. email-domain validation
T::check('1 MEU email allowed',        Auth::emailDomainAllowed('someone@meu.edu.jo'));
T::check('2 external email rejected', !Auth::emailDomainAllowed('someone@gmail.com'));
T::check('3 malformed email rejected',!Auth::emailDomainAllowed('not-an-email'));

// 4. registration rejects a non-MEU domain
$db = fresh_db(); $a = new Auth($db);
T::check('4 register external domain rejected', !$a->register('X', 'x@gmail.com', 'Passw0rd!')['ok']);

// 5. registration rejects a weak password
$db = fresh_db(); $a = new Auth($db);
T::check('5 weak password rejected', !$a->register('X', 'x@meu.edu.jo', 'short')['ok']);

// 6. a user cannot grant themselves Admin (role forced to Student/Staff)
$db = fresh_db(); $a = new Auth($db);
$res = $a->register('Hacker', 'hacker@meu.edu.jo', 'Passw0rd!', 'Admin');
$role = $db->query("SELECT Role FROM users WHERE Email='hacker@meu.edu.jo'")->fetchColumn();
T::check('6 self-registration cannot become Admin', $res['ok'] && $role !== 'Admin', "role=$role");

// 7. duplicate email rejected
$db = fresh_db(); $a = new Auth($db);
$a->register('A', 'dup@meu.edu.jo', 'Passw0rd!');
T::check('7 duplicate email rejected', !$a->register('B', 'dup@meu.edu.jo', 'Passw0rd!')['ok']);

// 8. password is stored hashed, never plaintext
$db = fresh_db(); $a = new Auth($db);
$a->register('P', 'p@meu.edu.jo', 'Secret123');
$hash = (string)$db->query("SELECT Password_Hash FROM users WHERE Email='p@meu.edu.jo'")->fetchColumn();
T::check('8 password stored hashed', $hash !== 'Secret123' && password_verify('Secret123', $hash));

// 9. login with correct credentials (seeded admin), session payload excludes the hash
$db = fresh_db(); $a = new Auth($db);
$login = $a->login('admin@meu.edu.jo', 'Passw0rd!');
T::check('9 correct login ok', $login['ok'] && ($login['user']['Role'] ?? '') === 'Admin');
T::check('9b session payload has no password', !isset($login['user']['Password_Hash']));

// 10. login with wrong password fails
$db = fresh_db(); $a = new Auth($db);
T::check('10 wrong password rejected', !$a->login('admin@meu.edu.jo', 'nope')['ok']);

// 11. suspended account cannot log in
$db = fresh_db(); $a = new Auth($db);
$db->exec("UPDATE users SET Account_Status='Suspended' WHERE Email='lina.a@meu.edu.jo'");
$r = $a->login('lina.a@meu.edu.jo', 'Passw0rd!');
T::check('11 suspended login blocked', !$r['ok'], (string)($r['error'] ?? ''));

// 12. pending (unverified) account cannot log in
$db = fresh_db(); $a = new Auth($db);
$db->exec("UPDATE users SET Account_Status='Pending' WHERE Email='lina.a@meu.edu.jo'");
T::check('12 pending login blocked', !$a->login('lina.a@meu.edu.jo', 'Passw0rd!')['ok']);

T::summary('auth-permissions');
exit(T::$fail === 0 ? 0 : 1);
