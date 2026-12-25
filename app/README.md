# Campus Lost & Found Management System

A privacy-aware web application for Middle East University (MEU): report lost/found items, search,
verify ownership through **blind matching**, chat privately with the verified counterpart, hand the
item over **through MEU Campus Security**, and close each case with the two participants'
confirmations within a one-hour window. Each user also has a **My account** page for the two things
about the account they may change themselves — section 14. The interface is available in **English
and Arabic**, with full right-to-left support — see section 9. The supervised handover is section 12.

> **Campus Security is an essential participant, not an optional supporting stakeholder.** The
> original report treated it as a party who *might* be involved if something went wrong; since
> 2026-12-23 **every physical return passes through it**, which makes this a business-requirement
> change rather than a refinement. The two confirmations are preserved, but they can only begin after
> an officer has recorded the physical release — they now *record* a supervised handover instead of
> authorising a private one. Full write-up:
> `../phase3-verification/docs/campus-security-guide.md`.

**Stack:** HTML5 · CSS3 · vanilla JavaScript · Bootstrap 5.3.3, served by the application itself
(frontend) · PHP 8 (PDO, sessions) · MySQL 8 / InnoDB (production) — SQLite supported for a
zero-setup local demo.

---

## 1. Requirements — install PHP first
**Nothing below runs until PHP is installed.** The application needs **PHP 8 on the command line
(the "CLI")**. It was developed and tested with **PHP 8.3** (8.3.38, installed with Homebrew on
macOS); PHP 8.1 is the minimum. No web server and no database server are needed for the demo.

### macOS
```bash
# 1) Install Homebrew if you do not have it (https://brew.sh), then:
brew install php@8.3
# 2) Put it on your PATH (php@8.3 is not linked automatically):
brew link --force --overwrite php@8.3
# 3) Check:
php -v      # should print "PHP 8.3.x (cli)"
```
Homebrew's PHP already includes every extension the application uses.

### Linux
```bash
# Ubuntu / Debian
sudo apt update
sudo apt install php-cli php-sqlite3 php-mbstring php-intl php-gd php-mysql

# Fedora / RHEL / AlmaLinux
sudo dnf install php-cli php-pdo php-mbstring php-intl php-gd php-mysqlnd

php -v      # should print "PHP 8.x.x (cli)", 8.1 or newer
```
`php-mysql` / `php-mysqlnd` is needed only for the MySQL production install (section 3).

### Check the extensions
```bash
php -m | grep -iE "pdo_sqlite|mbstring|intl|gd|fileinfo|openssl"
```
All six should be listed (`pdo_mysql` too if you use MySQL).

- **PHP 8.1+** with extensions: `pdo`, `pdo_sqlite` (demo) or `pdo_mysql` (production), `mbstring`,
  `openssl`, `gd`, `fileinfo`, `session`, `filter`, and **`intl`** (recommended: without it the
  ownership check does not fold Arabic presentation forms and ligatures).
- **Database:** SQLite 3 (local demo, built into PHP, no server needed) **or** MySQL 8.0+ (production).
- **Web server:** PHP's built-in server (development) **or** Apache with `mod_rewrite` (production).

---

## 2. Quick start — zero-setup demo (SQLite)
With PHP installed (section 1), from the `app/` directory:
```bash
cp .env.example .env              # DB_DSN already points at sqlite:./data/app.sqlite
php tools/init_sqlite_db.php      # builds data/app.sqlite from sql/ + seed, then migrates it
php -S 127.0.0.1:8000 -t public   # open http://127.0.0.1:8000/index.php?r=login
```
Log in with a demo account (below). That is the whole install for a demo. `init_sqlite_db.php` runs
`Migrator` after seeding, so a fresh database is indistinguishable from a migrated one.

**Already have a database with real data in it?** Do not re-seed — migrate in place:
```bash
cp data/app.sqlite data/app.sqlite.backup   # for SQLite; take a dump for MySQL
php tools/migrate.php --dry-run             # print the plan, write nothing
php tools/migrate.php                       # apply it
```
See section 13.

---

## 3. Production install (Apache + MySQL)
```bash
# 1) Create the database, then load schema + seed INTO it.
#    schema.mysql.sql deliberately contains no CREATE DATABASE / USE, so the database must be
#    selected on the command line. That makes it work unchanged on shared or university hosting,
#    where the database is pre-created for you and CREATE DATABASE is denied.

#    1a) Only if you have administrator rights (local XAMPP/MAMP, your own server).
#        Edit the database name, user and password inside the file first.
mysql -u root -p < sql/create_database.sql

#    1b) Load the schema and the seed into whichever database you are using.
mysql -u clf_user -p campus_lost_found < sql/schema.mysql.sql   # 21 tables, InnoDB, utf8mb4
mysql -u clf_user -p campus_lost_found < sql/seed.sql           # reference data + demo accounts

# 2) Configure the app
cp .env.example .env
#   edit .env:
#     DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=campus_lost_found;charset=utf8mb4
#     DB_USER=clf_user
#     DB_PASS=your-password
#     MEU_EMAIL_DOMAINS=meu.edu.jo
#     DEMO_MODE=0
#   (MEU_EMAIL_DOMAINS: your real MEU domain(s). DEMO_MODE: 0 = real email verification,
#    1 = auto-verify locally. Do NOT put a "# comment" after a value on the same line in
#    .env — the comment would become part of the value.)
#     APP_ENV=production
#     UPLOAD_DIR=/absolute/path/outside/webroot/uploads

# 3) Point Apache DocumentRoot at app/public (NOT app/). Example vhost:
#     <VirtualHost *:80>
#       DocumentRoot /var/www/clf/app/public
#       <Directory /var/www/clf/app/public>
#         AllowOverride All
#         Require all granted
#       </Directory>
#     </VirtualHost>

# 4) Permissions: the web user must write uploads/ and (if SQLite) data/
chmod -R 770 uploads data
```
Only `app/public/` is web-served. `app/src`, `app/sql`, `app/uploads`, `app/data` stay outside the
document root (or are denied by the shipped `.htaccess`).

---

## 4. Demo accounts (seeded)
All demo accounts use the password **`Passw0rd!`**:

| Role | Name | Email |
|------|------|-------|
| Administrator | System Administrator | `admin@meu.edu.jo` |
| **Campus Security Officer** | Khaled Mansour | `khaled.m@meu.edu.jo` |
| **Campus Security Officer** | Rania Haddad | `rania.h@meu.edu.jo` |
| Student (claimant in the demo) | Lina Ahmad | `lina.a@meu.edu.jo` |
| Student (finder/owner in the demo) | Omar Bassam | `omar.b@meu.edu.jo` |
| Staff | Dalia Faris | `dalia.f@meu.edu.jo` |

There are **four roles** — Student, Staff, **Security** and Admin. Sign in as **Khaled** or **Rania**
to reach the Campus Security dashboard (`?r=security`), which is where a deposit, the in-person ID
check and the release are recorded. Two officers are seeded because the real roster is not known; any
account can be made an officer by an administrator at **Admin → Users**, and nobody can sign
themselves up as one. An administrator can also work the security desk, so a case cannot get stuck
when no officer is available — but **an officer may not process a case in which they are the finder
or the claimant**.

Demo matched item: report **502** (found keychain by Omar); secret clue is *"blue leather keychain with a dolphin"*.

---

## 5. Configuration (`.env`)
| Key | Meaning | Default |
|-----|---------|---------|
| `DB_DSN` / `DB_USER` / `DB_PASS` | PDO connection | SQLite demo file |
| `MEU_EMAIL_DOMAINS` | Comma-separated allowed registration domains | `meu.edu.jo` |
| `DEMO_MODE` | `1` auto-verifies new accounts locally (no mail transport needed). `0` requires a real verification link — see section 6 | `1` |
| `HANDOVER_WINDOW_SECONDS` | The two participants' confirmation window, measured from the first confirmation — which can only happen **after** Campus Security records the release (section 12) | `3600` |
| `MAX_CLAIM_ATTEMPTS` | Blind-match lockout threshold | `5` |
| `UPLOAD_DIR` | Protected image store (outside the web root). A relative path is resolved against the **application root**, not the working directory, so it is correct under `php -S … -t public` and under Apache with any DocumentRoot | `./uploads` |
| `MAX_UPLOAD_BYTES` | Upper bound on image size. The limit actually applied — and shown on the form — is the **smaller** of this and PHP's own `upload_max_filesize` / `post_max_size`, which default to 2 MB | `5242880` (5 MB) |

A relative `sqlite:` path in `DB_DSN` is resolved the same way. That matters: `php -S … -t public`
sets the process working directory to the **document root**, so an unanchored `./data/app.sqlite`
would resolve to `public/data/app.sqlite` and every database-backed page would fail.

---

## 6. Email verification (`DEMO_MODE`)
- **`DEMO_MODE=1` (default, for the demonstration).** A new account is activated immediately and the
  login page shows the seeded demo credentials. Fictional accounts only.
- **`DEMO_MODE=0` (live use).** Registration creates a **Pending** account and issues a single-use
  verification token, valid 24 hours. Only the SHA-256 hash of the token is stored. The account cannot
  log in until the link `index.php?r=verify-email&token=…` is opened.
  - **To send the link by email**, configure a mail transport in `php.ini` (`sendmail_path`, or `SMTP`
    and `smtp_port` on Windows). The message is then sent to the university address.
  - **Where no transport is configured**, the link is appended to `data/verification-links.log`
    (outside the web root) so the flow can still be demonstrated end to end with fictional accounts.
    Do not rely on this in production; configure mail.
  - Set `MEU_EMAIL_DOMAINS` to the university's real domain(s) before live use, and change the seeded
    passwords.

---

## 7. Running the tests
```bash
php tests/run_all.php         # all 14 suites; exits non-zero on any failure or coverage shrink
php tests/test_blind_matching.php
php tests/test_handover.php
php tests/test_auth_permissions.php
php tests/test_search_performance.php
php tests/test_regressions.php          # one case per defect found in the final verification pass
php tests/test_security_controls.php    # CSRF, upload validation, protected images, concurrency
php tests/test_i18n.php                 # translation parity, language resolution, RTL, no CDN
php tests/test_search.php               # the bilingual keyword search
php tests/test_locations.php            # the 16 campus locations, their search, and the migration
php tests/test_custody.php              # the supervised handover through Campus Security
php tests/test_responses.php            # interactive responses, attachments and abuse reporting
php tests/test_email_policy.php         # the university-address rule, asserted end to end
php tests/test_signup_role.php          # the one signup form and the role it can never choose
php tests/test_account.php              # My account: the two changes it allows, the three it
                                        #   refuses, the password rules, the activity list
```
`run_all.php` prints **1918 passed, 0 failed across 14 suites**. It also checks an expected assertion
count per suite, so deleting or skipping assertions fails the run instead of silently shrinking the
total.

Per suite: blind matching 570 · handover 22 · auth and permissions 13 · search performance 4 ·
regressions 161 · security controls 36 · i18n 68 · search 114 · locations 88 · custody 143 ·
responses 148 · email policy 119 · signup role 164 · **account 268**.
Per-group tables are in `../phase3-verification/test-results.md`.

By default each test builds a fresh in-memory SQLite database from `sql/`, so no server is needed.
To run the identical assertions against **MySQL**:

```bash
TEST_DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=clf_test;charset=utf8mb4' \
TEST_DB_USER=clf_user TEST_DB_PASS=secret \
php tests/run_all.php
```

> **Warning:** the database named in `TEST_DB_DSN` is **dropped and rebuilt on every run**. Point it
> at a scratch database, never at the live one.

To exercise the live application over HTTP, start the demo server (section 2) and browse it.

---

## 8. Security notes
- Passwords are hashed with **bcrypt**; never stored or logged in plaintext.
- **A password has one rule, in one place.** `Auth::passwordProblems()` is that rule, called by
  registration and by the account page's change form. `Auth::MIN_PASSWORD_LENGTH` (**8**) replaced
  the literal `8` that used to sit inside `register()` — fine while registration was the only place
  a password was set, and a rule written twice the moment it was not, since anybody could register
  and immediately change to a weaker password. The message carries the number as a `:n` placeholder
  so the text and the check cannot say different things. The minimum is counted in **characters**
  (`mb_strlen`), because that is what the message and the browser's own `minlength` promise; it used
  to be bytes, which let a **four-character Arabic password** through a rule that said eight.
- **`Auth::MAX_PASSWORD_LENGTH` is 72 bytes, and it exists because bcrypt does.** bcrypt hashes at
  most 72 bytes and silently ignores the rest. With nothing capping the length, somebody whose
  password was 80 characters could "change" it to a different 80 characters sharing the same first
  72, be told *"Your password has been changed"*, and find the **old** password still signing them
  in — the page reported a change that had not happened, which is the one thing a password form must
  never do. Two defences, because either alone leaves a hole: the cap, so nothing is truncated on the
  way in, and a same-password check that asks `password_verify()` against the **stored hash** rather
  than comparing the two typed strings. The maximum is in **bytes** on purpose — 72 is bcrypt's
  limit and bcrypt counts bytes, so stating it in characters would be a different, wrong number for
  any Arabic password. Signing in does not consult the cap, so an account created before it keeps
  working; only *setting* a password is bounded.
- **Every plaintext password parameter carries `#[\SensitiveParameter]`** — on `register()`,
  `login()`, `changePassword()` and `passwordProblems()`. Without it, any exception thrown inside
  those methods renders a stack trace whose frame for the call lists its arguments, so a throw
  printed the user's working password in clear text: to the browser with `APP_DEBUG=1`, and to the
  PHP error log without it (`bootstrap.php` sets `log_errors=1` either way). PHP redacts a parameter
  carrying the attribute as `Object(SensitiveParameterValue)` in every trace.
- **Control characters are refused by one shared helper**, `has_control_chars()` in
  `src/helpers.php`, used by the university-address check (`MeuEmail::reason()`), the display-name
  check (`Auth::updateDisplayName()`) and the password check. **It is called before trimming**, and
  that ordering is the point: trimming first swallows a trailing `\r\n` — the sequence that turns a
  stored value into a header-injection payload the next time something writes it into a mail header
  or a log line — after which the value passes every later check. It runs two expressions, not one:
  the `/u` form covers the C1 range (U+0080–U+009F) but returns false on a byte sequence that is not
  valid UTF-8, and the plain form covers C0 and DEL whatever the encoding. A NUL byte in a password
  used to make `password_hash()` throw an uncaught `ValueError` — HTTP 500 with an empty body, where
  every other bad password came back with its own message — and the identical crash was reachable
  **without signing in**, through registration.
- All DB access uses **PDO prepared statements**.
- **CSRF** tokens protect every state-changing POST; **sessions** use HttpOnly + SameSite cookies and
  are regenerated on login.
- Output is **HTML-escaped** (`e()`), and baseline security headers (`X-Content-Type-Options`,
  `X-Frame-Options`, a CSP) are sent. Since Bootstrap is now served by the application itself
  (section 9.7) the policy permits **no external origin at all**:
  `default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`
  (`src/bootstrap.php`).
- The language switcher takes a `back` parameter so the visitor returns to the page they were
  reading. That value is **not** a URL: `current_path()` emits only a route name and its query, and
  `safe_internal_url()` refuses anything whose route is not in `src/routes.php`, falling back to the
  dashboard or the home page. The switcher therefore cannot be turned into an open redirect
  (`tests/test_i18n.php`, group 7).
- Uploaded images are stored **outside the web root** and streamed by an authorizing endpoint;
  protected found-item images reach only a verified claimant.
- **Logout is POST-only** and CSRF-checked, so a third-party page cannot end a user's session.
- **Suspending an account takes effect immediately**: the account status is re-read on every request.
- A user can never grant themselves the Admin role **or the Security role**: `Auth::register()` forces
  every public registration to Student or Staff, so nobody can sign themselves up as a Campus Security
  officer. Administrators can only be created directly in the database; the Security role is granted
  by an administrator at **Admin → Users**.
- **An officer is not an administrator.** `is_admin()` stays false for the Security role: it reaches
  the seven `security/*` routes and the three custody transitions and nothing else — no user
  administration, no dispute decisions, no private conversations, no secret ownership clues. And an
  officer may not act on a case in which they are the finder or the claimant (section 12).
- **A handover reference number is an index, not a credential.** Knowing `MEU-LF-2026-000001` lets
  nobody act on the case: every custody action still checks the acting user's role, and a collection
  still checks the claimant's university ID in person.
- The private ownership clue must contain at least two significant words, must say something the
  listing (and any Lost post it answers) does not already show, and the public hint may not repeat
  half or more of it. The same checks run on the report form and on the "I found it" form.
- **Ownership verification (blind matching) — rule rewritten on 2026-12-25.** The claimant no longer
  has to repeat the finder's words. `src/services/ClueMatcher.php` (vocabulary in `clue_lexicon.php`)
  reads the answer and the clue the same way — Arabic or English, any word order, small typing slips,
  `256G` = `256 GB` = `٢٥٦ جيجا` — and verifies when the answer covers enough of the *private* part of
  the clue, contradicts nothing, and is not a list of guesses. Numbers, codes and engraved initials
  must be exact. Text the listing shows in public never counts. Example: for the clue
  `apple iphone 15 pro max 256G RED` on a listing titled "Phone", `iphon 15 max red` and
  `ايفون ١٥ برو ماكس احمر` verify; `iphone`, `ايفون ١٥`, `… 256GB blue` and `iPhone 14 …` do not.
  The page never says which part was wrong, and nothing about the comparison is logged. The
  comparison is local and deterministic — no AI or translation service is called.
- Keep real credentials in `.env` (git-ignored), never in source.

---

## 9. Interface languages (English / Arabic)

The interface is offered in **English** and **Arabic**, with full right-to-left support. No external
library and no build step are involved: the translations are plain PHP arrays and the helpers live in
`src/i18n.php`.

### 9.1 The switch
Every page carries a language control in the navigation bar, rendered from `languages()` in
`src/i18n.php`, which offers exactly two choices labelled **English** and **العربية**. Choosing one
returns the visitor to the page they were reading (`?r=lang&set=ar&back=<route>`; see the open-redirect
note in section 8) and shows a confirmation flash.

Arabic serves `<html lang="ar" dir="rtl">`, English `<html lang="en" dir="ltr">`.

### 9.2 How the language for a request is decided
`lang()` takes the first supported value it finds, in this order:

| # | Source | Notes |
|---|--------|-------|
| 1 | `$_SESSION['lang']` | an explicit choice made this session |
| 2 | the `clf_lang` cookie | written by `set_lang()`, kept for a year (31,536,000 s), `SameSite=Lax`, `Secure` only over HTTPS, and deliberately **not** `HttpOnly` — it is not a secret |
| 3 | the browser's `Accept-Language` header | the first supported tag; `ar-JO` is reduced to `ar` |
| 4 | **English** | the final fallback |

The cookie is what makes the choice survive logging out, which is where a visitor usually switches it.
`lang()` memoises its answer for the request; `lang_reset()` clears that cache and is called by
`set_lang()` and by the tests.

### 9.3 Where the text lives
```
src/lang/en.php      the REFERENCE language — every key must exist here
src/lang/ar.php      Arabic (Modern Standard Arabic)
```
Each file returns one flat array keyed by a dotted string grouped by screen or concern
(`nav.search`, `status.Active`, `claim.incorrect`). **Both catalogues currently hold 724 keys, in
exact parity.** Count them yourself:

```bash
php -r '$e=require "src/lang/en.php"; echo count($e);'   # 724
php -r '$a=require "src/lang/ar.php"; echo count($a);'   # 724
```

Look text up with `t()`; placeholders are written `:name`:

```php
t('nav.search')                        // "Search"  /  "البحث"
t('claim.incorrect', ['count' => 3])   // "That does not match. Attempts left: 3."
                                       // 'claim.incorrect' is stored as
                                       // 'That does not match. Attempts left: :count.'
```
Note that the placeholder is written `:count` in the text and passed as `'count'` — without the colon.

`t()` inserts values as-is — **the caller escapes the result**, exactly as it does for any other
string (`e(t('nav.search'))`). English is the fallback: a key missing from Arabic renders the English
text rather than a blank or a raw key, so a partial translation can never blank out part of a page.
The other helpers are `lang()`, `is_rtl()`, `text_dir()`, `has_translation()`, `ref_name()` and
`num()`.

### 9.4 Adding a key
1. Add it to **`src/lang/en.php`**.
2. Add the **same key** to `src/lang/ar.php`, with the same `:placeholders`.
3. Use it as `e(t('your.key'))`.
4. Run `php tests/test_i18n.php`.

Step 2 is not optional. The suite compares the two catalogues key by key and **fails if they drift**
in either direction — a key in one file and not the other, or placeholders that do not match. It also
scans every `t('literal')` call under `src/` and fails if a key the code uses is missing from either
file, so a typo in a key name is caught at test time rather than rendering the raw key on a page.

Values the database stores get special treatment. **Statuses, roles and report types stay English in
storage**, exactly as Table 5.2 defines them (`Active`, `Verified`, `Student`, `Lost`), and are
translated only for display through the dynamic families `t('status.' . $v)`, `t('role.' . $v)` and
`t('type.' . $v)`. The suite derives the list of statuses **from the schema itself** — the SQLite
DDL's `CHECK (… IN (…))` constraints and the MySQL DDL's `ENUM`s — so a status added to the schema
later without a translation fails the suite instead of reaching a user as a raw key. (An earlier
hand-written version of that list omitted `Resolved`, and a resolved dispute rendered the literal
text `status.Resolved`.)

### 9.5 Adding another language
1. Copy `src/lang/en.php` to `src/lang/<code>.php` and translate the values, keeping every key.
2. Add the code to `languages()` in `src/i18n.php`:
   ```php
   'fr' => ['label' => 'Français', 'dir' => 'ltr', 'html_lang' => 'fr'],
   ```
   The `label` is shown in the switch in the language's own name; `dir` is `ltr` or `rtl`;
   `html_lang` is what goes into `<html lang="…">`. Nothing else needs editing — the switch, the
   cookie, the `Accept-Language` matching and `is_supported_lang()` all read that one array.
3. A new `rtl` language needs no new CSS (section 9.7), but check the font stack in
   `public/assets/css/styles.css` covers its script.
4. Extend `tests/test_i18n.php`'s parity check to the new catalogue and run the suite.

### 9.6 Reference data — the `_Ar` columns
Categories and campus locations are **not** interface text; they are content an administrator
maintains. Putting them in a language file would mean a new campus location could not be added
without editing PHP. They therefore carry Arabic columns in the database:

| Table | English column | Arabic column |
|---|---|---|
| `categories` | `Name` | `Name_Ar` |
| `locations` | `Name` | `Name_Ar` |
| `locations` | `Campus_Area` | `Campus_Area_Ar` |

`locations` also carries **`Code`** (a stable identifier such as `BLD_M1`, which means the same
building on every installation while `Location_ID` 11 does not) and **`Is_Active`** (a retired
location disappears from the report form while the reports filed at it keep their real history). See
section 12.

All three are **nullable**. `ref_name($row, 'Name')` returns the Arabic value when the interface is
Arabic and the column is non-empty, and the English value otherwise — so a row an administrator has
not yet translated still displays, in English, instead of appearing blank. Both are non-key
attributes of their own table's primary key, so the schema is still in 3NF.

A query that feeds a page must therefore select the Arabic columns as well as the English ones. The
four that do are in `src/controllers/reports_ctl.php` (three) and `src/controllers/admin_ctl.php`
(one), aliased as `Category_Ar` / `Location_Ar` / `Campus_Area_Ar`. **If you add a query that joins
`categories` or `locations`, alias its `_Ar` columns too**, or the Arabic name will never reach the
page.

`sql/seed.sql` fills all three columns — 8 categories and the 16 approved campus locations — and
opens with
`/*!40101 SET NAMES utf8mb4 */;`. That is a MySQL version-conditional comment: MySQL 4.1+ runs it,
while SQLite sees an ordinary `/* */` comment and skips it, so one seed file stays portable (a plain
`SET NAMES utf8mb4;` would make SQLite fail with `near SET: syntax error`). **Do not remove it.**
Without it the `mysql` client's latin1 default double-encodes every Arabic character as it loads, and
the damage is invisible from that same client — it reads its own mistake back correctly — surfacing
only as mojibake (`Ø¥Ù„ÙƒØª…`) once PDO reads it. `tests/test_i18n.php` asserts the round trip byte
for byte.

### 9.7 Bootstrap is served by the application
`public/assets/vendor/bootstrap/` holds Bootstrap **5.3.3** (MIT), vendored rather than loaded from a
CDN:

| File | Used for |
|---|---|
| `bootstrap.min.css` | the left-to-right build — English |
| `bootstrap.rtl.min.css` | the official **right-to-left** build — Arabic |
| `bootstrap.bundle.min.js` | the JavaScript bundle (includes Popper) |
| `README.txt` | the exact version, the licence, and how to update |

`src/views/layout.php` picks the stylesheet with `is_rtl()`. The two builds are **not**
interchangeable — the RTL build is what mirrors Bootstrap's own grid, spacing and component
internals, which is why the application does not simply set `dir="rtl"` and hope.

Two reasons for vendoring. Arabic needs that official RTL build; and an offline demonstration used
to render completely unstyled, because Bootstrap came from `cdn.jsdelivr.net`. A test asserts that
no stylesheet is fetched from a CDN.

**What it means for the CSP.** With no external origin left to allow, the Content-Security-Policy in
`src/bootstrap.php` was tightened to `default-src 'self'` with no CDN host anywhere in it (quoted in
full in section 8). A page therefore loads no script or stylesheet from any origin but this
application. To update Bootstrap, replace the three files in place and leave the policy alone — if
you ever reintroduce a CDN you must widen `style-src` and `script-src` again, and the offline demo
breaks.

**The theme itself** (`public/assets/css/styles.css`) is layered on top, mostly by overriding
Bootstrap's own CSS custom properties, and is written **entirely in CSS logical properties**
(`margin-inline-start`, `border-inline-start`, `text-align: end`), so the one file serves both
directions. A test asserts that no physical `left` / `right` property appears in it. **Never
introduce one** — it will be correct in one language and wrong in the other.

---

## 10. Project structure
```
app/
  public/            # web root (DocumentRoot): index.php front controller + assets
    assets/
      css/styles.css           # the interface theme — logical properties only
      js/app.js
      img/favicon.svg
      vendor/bootstrap/        # Bootstrap 5.3.3: LTR build, RTL build, JS bundle, README.txt
  src/
    config.php Database.php Csrf.php Auth.php MeuEmail.php bootstrap.php
    helpers.php      # e(), redirect(), url(), base_path(), role_label(), require_login(),
                     #   has_control_chars() — one home for the control-character rule the
                     #   email, display-name and password checks all apply (section 8)
    i18n.php         # language resolution, t(), ref_name(), text_dir(), num()
    routes.php       # the 47-route table (also used to validate redirect targets)
    Migrator.php     # the idempotent in-place migration (section 13)
    lang/            # en.php, ar.php — 724 keys each, kept in parity by the test suite
    search/          # Normalizer, SearchEngine, dictionary.php (117 concepts),
                     #   locations.php (the 16 approved campus locations, 162 search terms)
    services/        # MatchingService, ClueMatcher + clue_lexicon.php (the ownership
                     #   comparison and its vocabulary), HandoverService, UploadService, ActivityLog,
                     #   CustodyService, NotificationService, ResponseService,
                     #   AttachmentService
    controllers/     # auth, account, reports, claims, chat, handover, image, responses,
                     #   admin, security
    views/           # Bootstrap views + layout, incl. account / security_dashboard /
                     #   security_case / security_history / notifications / admin_settings
  sql/               # schema.mysql.sql, schema.sqlite.sql, seed.sql, create_database.sql
  tests/             # 14 acceptance suites + harness + run_all.php
  tools/             # init_sqlite_db.php, migrate.php, rebuild_search_index.php
  uploads/ data/     # protected (git-ignored)
  .env.example
```
84 PHP files in total: `src/` 64 (10 controllers, 10 service files, 28 views, 2 language files, 4 search
files, 10 core — bootstrap, config, Database, helpers, Csrf, Auth, MeuEmail, i18n, routes,
Migrator), `public/index.php` 1, `tests/` 16 (14 suites + harness + run_all.php), `tools/` 3.
Re-derive with `find . -name '*.php' -not -path './data/*' | wc -l`.

### 10.1 What this round added
The supervised handover and the sixteen campus locations added these files. Nothing else was
renamed or removed.

| File | What it is |
|---|---|
| `src/services/CustodyService.php` | The custody state machine (`Awaiting_Deposit → Received → Released`), the three officer transitions, the derived stage, reference-number lookup, the dashboard queues and the handover history |
| `src/services/NotificationService.php` | In-app notifications, stored as a **translation key plus parameters** rather than finished text |
| `src/controllers/security_ctl.php` | The officer's pages and actions; every route behind `require_security()` |
| `src/views/security_dashboard.php` | The four queues, the counts and the reference-number lookup box |
| `src/views/security_case.php` | One case: the item, the two names, the custody record, the audit trail, and the three action buttons |
| `src/views/security_history.php` | Past cases, filtered by custody status and date range |
| `src/views/notifications.php` | The reader's own notifications, with *mark all read* |
| `src/views/admin_settings.php` | The administrator's security-office name and collection instructions, in both languages (FR-28) |
| `src/Migrator.php` | The migration itself — every step checks what is already there, so running it twice changes nothing |
| `tools/migrate.php` | The CLI wrapper: `php tools/migrate.php [--dry-run]` (section 13) |
| `src/search/locations.php` | The 16 approved campus locations — **the single source of truth** for the database rows, the report form, the filters and the search vocabulary |
| `tests/test_custody.php` | 136 assertions on the supervised handover |
| `tests/test_locations.php` | 83 assertions on the locations, their search behaviour and the full migration round trip |

Four tables were added to both schemas: **`custody`**, **`custody_events`** (append-only),
**`notifications`** and **`settings`** — 18 at that point. `locations` gained `Code` and `Is_Active`.
The interactive-response round later added `attachments`, `report_responses` and `abuse_reports`, so
the schema holds **21** tables today; the My account page added none.

---

## 11. Troubleshooting
| Symptom | Fix |
|---|---|
| "could not find driver" | Enable `pdo_mysql` (or `pdo_sqlite`) in `php.ini`. |
| HTTP 500 on every page | Set `APP_DEBUG=1` temporarily and read the web-server error log. |
| `SQLSTATE[HY000] [14] unable to open database file` | The SQLite file does not exist or is not writable. Run `php tools/init_sqlite_db.php` from `app/`, and make sure the web user can write `data/`. |
| `SQLSTATE[HY093] Invalid parameter number` on MySQL | A SQL statement repeats a named placeholder. MySQL rejects that with native prepares even though SQLite accepts it. Give each placeholder its own name; `php tests/test_regressions.php` (case R8) scans for it. |
| `Table '…' doesn't exist` after loading the schema | The database was not selected on the command line. `schema.mysql.sql` contains no `USE`; run `mysql -u user -p <database> < sql/schema.mysql.sql`. |
| Images 404 | Ensure `UPLOAD_DIR` exists and the web user can write it. Images are served through `?r=image&id=…` with a permission check, never by direct URL — that is by design. |
| A valid photo is refused as too large | PHP's own `upload_max_filesize` / `post_max_size` default to 2 MB, below this application's 5 MB setting. The form shows the real limit; raise both in `php.ini` and restart the web server. |
| Login fails for a new account with `DEMO_MODE=0` | The email must be verified first. Open the link that was mailed, or — when no mail transport is configured — the one appended to `data/verification-links.log`. For a local demo set `DEMO_MODE=1`. |
| The "Close this report?" prompt never appears | The confirmation is bound in `public/assets/js/app.js`. Check the browser console: if the script was blocked, the Content-Security-Policy in `src/bootstrap.php` needs the script's origin. |
| Styles or links break under Apache clean URLs | Confirm `mod_rewrite` is enabled and `AllowOverride All` is set for `app/public`. Links and assets are anchored to the application's base path, so a route containing a slash (`reports/new`) resolves correctly. |
| Styles missing entirely | Bootstrap is served from `public/assets/vendor/bootstrap/`, so this should not happen even with no internet. Check the three files are present and readable, and that the rewrite's `RewriteCond %{REQUEST_FILENAME} !-f` is intact so real files are served directly. |
| Arabic text renders as boxes | The machine has no Arabic font. Install one (`Noto Sans Arabic` is free); the stylesheet lists it first for Arabic, then falls back to Segoe UI, Dubai, Tahoma and Geeza Pro. |
| Arabic category/location names show as `Ø¥Ù„ÙƒØª…` | The seed was loaded through a latin1 `mysql` session and the UTF-8 was double-encoded. Note that the same client reads its own mistake back correctly, so this only appears in the application. Reload the seed with `/*!40101 SET NAMES utf8mb4 */;` intact (it is at the top of `sql/seed.sql`), or pass `--default-character-set=utf8mb4`. `php tests/test_i18n.php` catches it. |
| Arabic category/location names are blank, English ones are fine | A query is selecting only the English column. Alias the `_Ar` columns too — see section 9.6. |
| The interface is in the wrong language | The language comes from your session, then the `clf_lang` cookie, then the browser's `Accept-Language`. Use the **English / العربية** switch in the navigation bar; it remembers the choice for a year. |
| HTTP **403** *"That page is for MEU Campus Security officers."* on `?r=security` | `require_security()` admits only the `Security` and `Admin` roles. Log in as a seeded officer (section 4), or have an administrator grant the role at **Admin → Users**. Nobody can self-grant it. |
| The **Confirm** button is missing on the handover page, or confirming says *"Campus Security has not released this item yet"* | That is the rule working, not a fault (section 12.2). The two confirmations only open once an officer has recorded the **release**, which itself needs both the deposit and the in-person ID check. Check `custody.Status` for the case: `Awaiting_Deposit` means the item has not been handed in yet. |
| A case appears on the dashboard but every action button is withheld | The officer is the finder or the claimant on that case (`refuseReason()` → `own_case`). The case stays **visible** — so a stuck case is explainable — but another officer, or an administrator, has to process it. |
| `php tools/migrate.php` exits non-zero | Its final check found a lost user, report, claim or message, or a report with no location. **Restore the backup** and read the printed plan; `php tools/migrate.php --dry-run` writes nothing. See section 13. |
| A new password is refused as too long | `Auth::MAX_PASSWORD_LENGTH` is **72 bytes**, which is all bcrypt hashes; anything longer would be silently truncated and the form would report a change that had not happened (section 8). In Arabic a character is two bytes, so the cap is reached at 36 characters. |
| A display name is refused as empty although something was typed | `trim()` removes ASCII whitespace only, so a name made of non-breaking spaces, zero-width spaces, byte-order marks or ideographic spaces would save and then render nameless. `Auth::updateDisplayName()` requires at least one character outside `\s`, `\p{Z}` and `\p{Cf}` (section 14.3). The same refusal covers invalid UTF-8, which MySQL 8.4 would reject as an uncaught exception. |
| An old campus location still shows on existing reports | By design. The migration moves only the locations that were genuinely renamed and **retires** (`Is_Active = 0`) the rest rather than guessing — reports filed at them keep their real history. Section 13. |

---

## 12. The supervised handover through MEU Campus Security

Full write-up, including the assumptions the university still has to confirm and the honest
limitations: **`../phase3-verification/docs/campus-security-guide.md`**. This section is the
developer's summary of what the code does.

**This is a business-requirement change, not a refinement.** The original report treated Campus
Security as an **optional supporting stakeholder**. It is now an **essential participant**: every
physical item return passes through it.

### 12.1 The workflow
| Step | Who | Route | What is recorded |
|---|---|---|---|
| 1 | Claimant | `claim/verify` | Ownership proved by the blind match (section 8) — not changed by the custody workflow |
| 2 | *system* | — | A custody case opens automatically in `Awaiting_Deposit`, with a reference number |
| 3 | Officer | `security/receive` | Receipt of the item: date, time, officer, optional note |
| 4 | Officer | `security/verify` | The claimant's university ID, checked **in person** |
| 5 | Officer | `security/release` | The physical release — **refused unless 3 and 4 both happened** |
| 6 | Both | `handover/confirm` | The finder confirms delivery, the claimant confirms collection |
| 7 | *system* | — | Completed, once both confirmed within `HANDOVER_WINDOW_SECONDS` of the first |

### 12.2 The rule, exactly
`HandoverService::confirm()` returns **`awaiting_security`** until `custody.Status = 'Released'`. The
two confirmations **record** a handover Campus Security has already supervised; they no longer
authorise one. The 3,600-second rule itself is **unchanged** — 3,599 s completes, 3,600 s completes
(inclusive), 3,601 s expires and opens a fresh *confirmation* attempt, never a second physical
handover.

Four independent mechanisms enforce it, because the hidden button is an explanation and not the
enforcement:

1. `HandoverService::confirm()` checks `custody.Status` on the server, whatever the two participants
   may have agreed in chat.
2. **The dependency cannot be omitted.** `HandoverService` builds a `CustodyService` on the same
   connection when none is passed. An earlier draft made it an optional argument that defaulted to
   "gate satisfied", so every caller that forgot it — including the whole test suite — silently ran
   the old rule while reporting success. *A security rule that can be switched off by not passing an
   argument is not a rule.*
3. **The database refuses the invalid combination.** `custody` carries
   `CHECK (Status <> 'Released' OR (Received_At IS NOT NULL AND Identity_Verified_At IS NOT NULL AND
   Released_At IS NOT NULL))`.
4. **Each transition re-checks inside its own transaction**, with the row locked and the `UPDATE`
   carrying its own `AND Status = <expected>` with the row count checked — so two officers pressing
   *Receive* at the same moment produce one deposit and one `already_received`.

### 12.3 Four state machines, nine derived stages
Four facts live in four columns because any two of them can legitimately disagree — an item can be at
the security desk while the listing is still `Matched` and nobody has confirmed:

| Column | The question it answers | Values |
|---|---|---|
| `reports.Status` | what the listing is | Active · Matched · Completed · Closed |
| `matches_.Status` | who proved ownership | Pending · Verified · Rejected · Cancelled |
| `custody.Status` | **where the item physically is** | Awaiting_Deposit · Received · Released |
| `handover_attempts.Status` | who has confirmed | Awaiting_First · Awaiting_Second · Completed · Expired |

The stages a user sees are **derived** by `CustodyService::stage()` and stored nowhere, so there is no
second copy of the workflow position to fall out of step. Two consequences are deliberate and are
**not** omissions:

- **"Received by Security" and "Ready for Collection" are one custody state.** An item Campus Security
  is holding is by definition collectable; a second stored state could only ever contradict the one it
  duplicates.
- **A dispute is an overlay, not a stage.** `stage()` reports the real physical stage *and* the
  dispute flag. Hiding where an item is because somebody raised a dispute would help nobody.

### 12.4 Privacy — unchanged, and asserted
Blind matching is **not touched by the custody workflow**. An officer's case page and dashboard carry the item, its category,
where it was found, the two participants' names, the custody record and the audit trail — **no clue,
no clue prompt, no message, no password hash**. `tests/test_custody.php` group 12 parses the custody
code with PHP's own tokenizer, strips the comments, and fails if the remaining code so much as
*names* `found_item_security`, `Secret_Clue`, `Clue_Prompt`, `Password_Hash` or `messages`.

The identity check records **that** it happened, by whom and when. **No photograph or ID number is
uploaded or stored** — keeping an image of a student's identity card would create a larger privacy
problem than it solves. `custody_events` is append-only: the application contains no `UPDATE` or
`DELETE` against it, and three assertions fail if one is ever added.

Notifications are **in-app only** — a table read by the navigation bar, no e-mail, no SMS, no external
service, so the workflow runs with no internet. Each row stores a translation key plus parameters,
never finished text, so it renders in whichever language the reader is using at the time.

### 12.5 The security office has no invented address
The office name defaults to **"MEU Campus Security Office"** and the collection instruction to
*"Please bring your university ID card."* **No building, room number, gate or opening hours is
invented anywhere**; the shipped values are placeholders and are labelled as such. An administrator
sets the real ones at **Admin → Settings**, in both languages (FR-28), and the migration never
overwrites a value an administrator has already changed.

The collection point is deliberately separate from the 16 reporting locations: a report says where an
item was **found**, and the handover page shows that next to the collection point, each labelled.

### 12.6 What the system cannot do
Recorded here rather than left as a silent gap. **The system records custody; it cannot enforce it.**
Nothing stops two students agreeing in chat to meet anyway. What the code can do it does: it never
suggests meeting, it carries a persistent safety notice on every chat page (FR-27), and it refuses to
complete a case until an officer has recorded the release. The rest is university policy, not
software. Likewise, **the identity check is only as good as the officer** — the system records that an
officer checked a university ID in person; it cannot verify that they really did, and the audit trail
is what makes the record attributable, timestamped and permanent. The full list is §9 of the guide.

---

## 12.5 Interactive reports

Either kind of report can be answered directly from its page.

| The report | Button | Who it is for |
|---|---|---|
| **Lost** | *I May Have Found It* | somebody who thinks they picked it up |
| **Found** | *This Might Be Mine* | somebody who thinks it is theirs |

**The confidentiality boundary.** Until a response is verified, the report owner sees a
system-written summary — a place and a date — and **nothing else**: not the message, not the
photograph, not the responder's name. `ResponseService::safeSummary()` is an allow-list; it reads
two fields and never touches the others.

After verification the message and its photograph become the conversation's first message,
referencing **the same `attachments` row**. Nothing is copied, so there is one file on disk and one
place where access is decided.

**The clue never lives on the response.** A `Found_It` response always links to a Found report
(existing or created in the same transaction) and the clue goes to `found_item_security`, where
blind matching already looks — so the ownership check that follows is the existing one. There is no
`Secret_Clue` column on `report_responses`, and two assertions hold that in place.

### Images

`AttachmentService` accepts JPEG, PNG and WebP only, verified by `finfo` **and** `getimagesize()`
with the two cross-checked. Capped by the smaller of `MAX_UPLOAD_BYTES` and PHP's own limits, and by
dimension — 6000 px an edge and 40 MP in total. **Metadata is removed from every accepted image**:
re-encoded through GD where the build supports the format, otherwise the container is rewritten
without its metadata segments.

> **This PHP build's GD supports PNG only** (`php -r 'print_r(gd_info());'` → JPEG Support = false,
> WebP Support = false), so JPEG and WebP take the strip path here. A normal distribution PHP has
> all three and the re-encode path activates with no configuration. Both paths are tested.

Files are stored under `uploads/attachments/` with random 32-hex names, **outside the web root**,
and served only through `?r=attachment&id=N`, which calls `canView()` on **every** request:

```
signed out          -> no
the uploader        -> yes
an administrator    -> yes   (needed to review a reported interaction)
a chat participant  -> yes, for a message in a verified conversation
the report owner    -> yes, but only once that response is Verified
anybody else        -> no
```

A refusal returns **404, not 403** — a 403 would confirm the attachment exists.

> **Deployment note.** That controller is the protection. A deployment serving `uploads/` directly
> from the web server defeats it. `uploads/.htaccess` denies it for Apache; an nginx deployment must
> be configured not to serve that directory.

### Anti-abuse

No self-responses; one **live** response per person per report (UNIQUE index plus service check); no
answering a completed, withdrawn or already-matched report; `RESPONSE_RATE_LIMIT` (10) per
`RESPONSE_RATE_WINDOW_SECONDS` (3600); a single-submit guard; and **Report suspicious** on every
response and chat message, routed to **Admin → Reported interactions**. The reported party is not
notified.

Full write-up: `../phase3-verification/docs/interaction-guide.md`.

---

## 13. Migrating an installation that already holds data

```bash
cp data/app.sqlite data/app.sqlite.backup     # for SQLite; take a dump for MySQL
php tools/migrate.php --dry-run               # read the plan, write nothing
php tools/migrate.php                         # apply it
```

It uses whatever `DB_DSN` points at, so **the same command serves SQLite and MySQL**. **Running it
twice changes nothing** — every step checks what is already there, and the second and third runs are
asserted to produce an identical snapshot. A **fresh** installation needs nothing extra:
`tools/init_sqlite_db.php` runs the same migration after seeding.

What it does, measured against a reconstructed pre-change database (10 old locations, 7 reports,
3 users, 2 verified claims, 2 private messages, 1 already-completed handover):

- Adds `locations.Code` and `locations.Is_Active`; installs the 16 approved locations.
- Rebuilds the `users` table so the `Security` role is permitted. SQLite cannot alter a `CHECK`
  constraint, so this follows the procedure in the SQLite manual — build, copy, drop, rename,
  `PRAGMA foreign_key_check`, commit. All users preserved, foreign keys verified.
- Creates `custody`, `custody_events`, `notifications` and `settings`.
- **Moves only the reports whose location was genuinely renamed** — *Library — Floor 1* and
  *Library — Floor 2* → Central Library, *Main Cafeteria* → Central Cafeteria.
- **Guesses at nothing else.** *Main Gate* could be Gate 1 or Gate 2 and nobody has said which;
  *Lecture Hall A* is a room, not Building A; the gymnasium, the science labs, parking lot B, the
  student centre and the administration building have no counterpart on the approved list. Those
  locations are **retired (`Is_Active = 0`), not deleted** — they vanish from the report form while
  the reports filed at them keep their real history.
- Opens a custody case for any claim that was already verified, in `Awaiting_Deposit`, which is
  genuinely where the item is; records an already-completed handover as `Released` and **leaves it
  closed**, because that return really happened.
- Rebuilds the search index for every report and installs the 4 default settings, **without
  overwriting a value an administrator has changed**.

Afterwards it verifies, and reports, that no user, report, claim or message was lost and that every
report still has a valid location. **If either check fails it exits non-zero and tells you to restore
the backup.** `php tests/test_locations.php` runs the whole round trip on a throwaway database;
`--dry-run` prints the same plan and writes nothing.

---

## 14. My account (FR-38)

The one page about the account itself rather than about items: who the account says you are, what you
can change about it, and what has happened to it recently. The desktop round listed a "my account"
screen among the pages to restyle and the project had never had one — the identity chip in the top
bar pointed at **My reports**. This round builds it. `tests/test_account.php` holds **268** of the
suite's 1918 assertions.

### 14.1 The three routes

| Route | Method | Handler | What it does |
|---|---|---|---|
| `account` | GET | `ctl_account` | The page: identity, what can and cannot change, recent account activity |
| `account/name` | POST | `ctl_account_name` | Sets the display name |
| `account/password` | POST | `ctl_account_password` | Sets the password |

**Three routes, not one handler branching on a hidden `action` field.** Two of them change data and
one does not. A single handler would mean one mis-typed branch could run the wrong change, and the
CSRF check would have to be written where it is easy to forget. Separate POST routes make each change
its own small, readable handler with its own check — the shape `notifications/read`, `reports/close`
and `responses/dismiss` already use.

Nothing on the page takes an id from the query string: every value shown is read with the signed-in
user's own id, so there is no object here to reference insecurely. `require_login()` has already
re-read the row from the database and refused a suspended or deleted account, so the session copy
cannot be stale, and the page's query deliberately does not select `Password_Hash` — a hash that is
never selected cannot be rendered by a later edit to the view.

### 14.2 What the page will not offer, and why

Each of these is stated on the page in words rather than shown as a control that does less than it
appears to.

- **The university email cannot be changed.** It is the address registration verified ownership of,
  so changing it is a re-verification, not an edit. There is no method for it. A field that silently
  kept the old address, or one that changed it without re-verifying, would both be worse than saying
  no.
- **The access level cannot be changed.** Only an administrator grants Security or Admin. Nothing on
  this page writes `users.Role`, and `test_account` asserts that in the source rather than trusting
  the comment that says so. The page shows the neutral label from `role_label()` — Student and Staff
  both read as *Member*, per FR-36 — never the raw `Role` column.
- **The account cannot be deleted.** Reports, matches, Campus Security custody records and the
  append-only activity log all reference the row. Deleting it would either break those or quietly
  rewrite the history of a supervised handover.

**Recent account activity** lists the last ten sign-ins and account changes **including refused
sign-ins**, which is the one place the owner can see somebody trying. It is an allow-list of seven
action types — `account_event_actions()` in `src/controllers/account_ctl.php` — and the page's own
sentence says so, rather than claiming to list every recorded event.

In `DEMO_MODE` the confirmation row says **"Account activated"**, not "Email confirmed", and says in
so many words that this build sends no email. Demo mode writes `Email_Verified_At` at registration
and confirms nothing; calling that "confirmed" would present as verified something nobody checked.

### 14.3 The methods

| Method | Returns | Notes |
|---|---|---|
| `Auth::passwordProblems($password)` | `array<string>` of messages, empty when the password is acceptable | **The** password rule, called by registration and by the change form. Static, because it reads no state |
| `Auth::changePassword($userId, $current, $new, $confirm)` | `array{ok, errors}` | Requires the current password; the `UPDATE` names one column |
| `Auth::updateDisplayName($userId, $raw)` | `array{ok, errors, changed}` | `changed` is false when the name is already that, so the page can say so instead of reporting a save that did nothing |

The two length constants, and the reason the maximum exists at all, are in section 8.

**The current password is required to set a new one.** Without it, anybody who reached an unlocked
browser could lock the real owner out in one step. `changePassword()` runs `password_verify()` even
when the user row is missing, against a real bcrypt hash, so the time the request takes does not
answer *"does user 9999 exist?"*. It refuses four things for four reasons: the current password is
wrong (not the owner); the new one breaks `passwordProblems()`; the two new fields differ (a typo,
caught before it is stored); the new password is the one already stored (the form did nothing, so
say so rather than report a change that did not happen).

The `UPDATE` names one column and touches neither `Role`, `Email` nor `Account_Status` — a
"change my password" path that can also write a role is how a privilege escalation gets built by
accident, so the statement is kept narrow enough that it could not carry one. Nothing about the
password reaches the activity log: not the old one, not the new one, not its length. The log records
only **that** it changed, and when.

`updateDisplayName()` applies the registration rule plus one registration did not need, and the
order of the checks matters: `has_control_chars()` runs **before** `trim()`, then
`mb_check_encoding()`, then the length check, then a check that something visible is left. The last
three were each added after a real failure in testing, and the reasons are worth keeping:

- **Invalid UTF-8 was the one place the two database engines disagreed.** A bare `0x85` passes
  `has_control_chars()` — `preg_match` with `/u` returns `false`, not `0`, on invalid UTF-8, so that
  expression cannot fire, and `0x85` is outside the second expression's ASCII class. SQLite then
  stored it happily, while MySQL 8.4 in strict mode refused the `UPDATE` with error 1366 as an
  uncaught `PDOException`: the same request, HTTP 302 on one engine and HTTP 500 on the other.
  `mb_check_encoding()` now runs before anything reads the characters.
- **`trim()` removes ASCII whitespace only.** A name of one non-breaking space, one zero-width space,
  one byte-order mark or one ideographic space got past `$name === ''` and was saved; the page
  reported success and the account rendered nameless everywhere, including in the conversation the
  other party reads. The check is now
  `preg_replace('/[\s\p{Z}\p{Cf}]+/u', '', $name) === ''` — `\p{Z}` is every Unicode separator and
  `\p{Cf}` every format character, which together cover all four of those and the rest of their
  family.
- **The previous name goes into the log.** It is not secret, and a dispute about who collected an
  item is exactly when somebody needs to know the account was called something else last week.
