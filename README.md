# Campus Lost & Found — Graduation Project Deliverables

Everything produced for the MEU Campus Lost & Found project, in three phases. Start here.

## Layout
```
campus-lost-found-project/
  PROJECT_STATE.md          progress tracker (phases, flags)
  phase1-design/            CORRECTED design (done before any code)
    00-README.md            index of Phase 1
    01-correction-table.md  every correction (PDF page, fix, reason)
    02-table-5.2-database-schema.md   revised schema (21 tables, 3NF)
    03-table-5.3-interface-mapping.md revised FR/NFR mapping
    04-design-decisions-and-assumptions.md
    05-corrected-captions-and-paragraphs.md   replacement pages for Word
    06-design-trace.md      end-to-end validation trace
    diagrams/               15 corrected diagrams: src/ (PlantUML+Mermaid) + rendered/ (PNG+SVG)
  app/                      WORKING application (Phase 2)
    README.md               install + run + test + structure + the bilingual interface
    public/ src/ sql/ tests/ tools/ uploads/ data/  .env.example
    src/lang/               en.php + ar.php — 724 interface strings each, kept in parity by a test
    src/i18n.php            language resolution, t(), ref_name(); src/routes.php — the 47 routes
    src/search/locations.php  the 16 approved MEU campus locations — single source of truth
    src/services/CustodyService.php   MEU Campus Security custody: the supervised handover
    src/controllers/account_ctl.php + src/views/account.php   My account (FR-38)
    src/Migrator.php + tools/migrate.php   idempotent in-place migration for an existing install
    public/assets/vendor/   Bootstrap 5.3.3 served by the app (LTR build, RTL build, JS bundle)
  phase3-verification/      VERIFICATION, docs, slides (Phase 3)
    traceability-matrix.md  FR/NFR/C/S/4.5.x -> design -> code -> test -> result
    test-results.md         real executed results + raw-test-output.txt
    FACTSHEET.md            single source of truth for the documentation
    screenshots/            115 real captures — every screen in English AND Arabic
    docs/                   user-manual, admin-manual, deployment-guide, uat-checklist,
                            campus-security-guide (the supervised handover), search-guide
    slides/week5-presentation.md
    demo-script.md  ai-assistance-log.md
  report-chapters/          chapter6-implementation, chapter7-testing, chapter8-conclusion
```

## The three phases
1. **Design (corrected first).** The Chapter-5 figures and tables were reviewed and corrected before any
   code — notably the ERD (was an unrelated event-system diagram) and the state diagram (expiry wrongly
   completed a case). See `phase1-design/`.
2. **Build.** A PHP 8 / MySQL / Bootstrap app implementing FR-01…FR-38 with the corrected design and
   full security. Runs on MySQL (production) or SQLite (zero-setup demo). The interface is offered in
   **English and Arabic**, with a switch on every page and full right-to-left support; Bootstrap is
   served by the application itself, so the demo is fully styled with no internet connection. See
   `app/README.md`.
3. **Verify, document, package.** Acceptance tests executed — **1918 / 1918 pass across 14 suites on SQLite**
   (the 24 December build, 1276 assertions, also passed on MySQL 8.4.13) — plus the traceability matrix, manuals, deployment guide, UAT
   checklist, report Chapters 6–8, slides and demo script. See `phase3-verification/`.

### The change made on 2026-12-23 — and why it is a scope change

Two things changed, and the supervisor needs to see the second one labelled for what it is.

- The ten sample campus locations were replaced by the **sixteen real MEU locations**, bilingual, each
  with a stable code and an active flag, integrated with the existing bilingual search, together with
  an **idempotent in-place migration that preserves existing data**.
- **Every physical item return now passes through MEU Campus Security.** The original report treated
  Campus Security as an **optional supporting stakeholder** — a party who *might* be involved if
  something went wrong. It is now an **essential participant**, which makes this a
  **business-requirement change rather than a refinement**: it adds a fourth role (Security), a fourth
  state machine (custody: `Awaiting_Deposit → Received → Released`), reference numbers of the form
  `MEU-LF-2026-000001`, in-app notifications and an append-only custody audit trail, and it alters the
  stakeholder analysis, the handover requirement, six diagrams and the acceptance criteria for
  completing a return. The existing two-participant confirmation inside its one-hour window is
  **preserved**, but it can only begin **after** an officer has recorded the physical release — the
  two confirmations now *record* a supervised handover instead of authorising a private one.

  Read **`phase3-verification/docs/campus-security-guide.md`** for the whole change: how the rule is
  enforced (§4), who may do what (§5), the migration (§7), **the assumptions the university still has
  to confirm (§8)** and the honest limitations (§9).

### The My account page — added 2026-12-24 (FR-38)

The desktop round listed a "my account" screen among the pages to restyle, and the project had never
had one: the identity chip in the top bar pointed at **My reports**. That was recorded as a gap
rather than quietly dropped, and this round builds the page. No existing requirement changed and
nothing was renumbered. `app/tests/test_account.php` contributes 268 of the suite's 1918 assertions.

What the owner can change there: the **display name** and the **project password**. Three things are
deliberately not offered, and the page says so in words instead of showing a control that does less
than it appears to:

- **The university email** is the address registration verified ownership of, so changing it is a
  re-verification, not an edit.
- **The access level** is granted by an administrator; only an administrator makes an account
  Security or Admin. The page shows the neutral access label — Student and Staff both read as
  *Member*, per FR-36 — never the raw `Role` column.
- **Deleting the account** is not offered, because reports, matches, Campus Security custody records
  and the append-only activity log all reference the row, and the record of a supervised handover is
  not rewritten.

The current password is required to set a new one: without it, anybody who reached an unlocked
browser could lock the real owner out in one step. **Recent account activity** shows the last ten
sign-ins and account changes **including refused sign-ins**, which is the one place the owner can see
somebody trying; it is an allow-list of seven action types, and the page's own sentence says so rather
than claiming to list every recorded event. In demo mode the page says **"Account activated"**, not
"Email confirmed", and says that this build sends no email — demo mode writes `Email_Verified_At` at
registration and confirms nothing, so calling it confirmed would present as verified something nobody
checked.

The developer detail — the three routes, `Auth::changePassword()`, `Auth::updateDisplayName()`,
`Auth::passwordProblems()` and the two password-length constants — is in `app/README.md` sections 8
and 14.

## Before you run it — install PHP
The application needs **PHP 8 on the command line (CLI)**; we used **PHP 8.3**. Nothing else has to
be installed for the demo (the SQLite database is built into PHP).

**macOS** (with [Homebrew](https://brew.sh)):
```bash
brew install php@8.3
brew link --force --overwrite php@8.3
php -v                      # "PHP 8.3.x (cli)"
```
**Linux** (Ubuntu / Debian):
```bash
sudo apt update
sudo apt install php-cli php-sqlite3 php-mbstring php-intl php-gd php-mysql
php -v                      # 8.1 or newer
```
**Linux** (Fedora / RHEL): `sudo dnf install php-cli php-pdo php-mbstring php-intl php-gd php-mysqlnd`

Details and the extension check are in `app/README.md` section 1.

## Run it in two minutes (demo)
```bash
cd app
cp .env.example .env
php tools/init_sqlite_db.php      # builds data/app.sqlite from sql/ + seed, then migrates it
php tests/run_all.php             # 1918 / 1918 assertions, 14 suites
php -S 127.0.0.1:8000 -t public   # starts the server and blocks — run it last
# then open http://127.0.0.1:8000/index.php?r=login   (admin@meu.edu.jo / Passw0rd!)
```
Run the tests **before** the server command: `php -S` does not return until you stop it.
Use the **English / العربية** switch in the navigation bar to see the Arabic, right-to-left interface;
the choice is remembered in a `clf_lang` cookie for a year.

**Upgrading an installation that already holds data** — back it up first, then:
```bash
cd app
cp data/app.sqlite data/app.sqlite.backup   # for SQLite; take a dump for MySQL
php tools/migrate.php --dry-run             # read the plan, write nothing
php tools/migrate.php                       # apply it
```
It uses whatever `DB_DSN` points at, so the same command serves SQLite and MySQL, and **running it
twice changes nothing**. A fresh install needs no extra step: `init_sqlite_db.php` runs the same
migration after seeding. What it does and does not touch is in
`phase3-verification/docs/campus-security-guide.md` §7.

### Demo accounts (all seeded with the password `Passw0rd!`)
| Role | Name | Email |
|---|---|---|
| Administrator | System Administrator | `admin@meu.edu.jo` |
| **Campus Security Officer** | Khaled Mansour | `khaled.m@meu.edu.jo` |
| **Campus Security Officer** | Rania Haddad | `rania.h@meu.edu.jo` |
| Student (claimant in the demo) | Lina Ahmad | `lina.a@meu.edu.jo` |
| Student (finder in the demo) | Omar Bassam | `omar.b@meu.edu.jo` |
| Staff | Dalia Faris | `dalia.f@meu.edu.jo` |

Four roles: Student, Staff, **Campus Security Officer** and Administrator. The officer accounts are
the ones to log in as for the supervised handover — sign in as Khaled or Rania to reach the Campus
Security dashboard, which is where a deposit, the in-person ID check and the release are recorded.
The two officers are seeded for the demonstration only; the real roster is not known, and any account
can be made an officer by an administrator at **Admin → Users**. All of these accounts are fictional
and local to the demonstration database.

## For the team — two things to confirm (not guessed)
- The official **degree title** (cover page vs supervisor-approval page differ).
- The **spelling of each member's name** (cover vs signature page differ). Student IDs are consistent.

## Honest environment note
PHP 8.3.14 was available and used to lint and **run** everything here. **MySQL 8.4.13 was also available
and was used**: the schema and seed were loaded into it, the whole suite was executed against it, and
the application itself was driven over HTTP on it.

**115 screenshots** were captured from the running application with headless Chrome 159 — every screen
twice, once in English and once in Arabic (`phase3-verification/screenshots/`), the Campus Security
dashboard, case page and handover history among them, the response forms, the owner's view of a
response before and after verification, the administrator's reported-interactions queue added in the
interactive-response round, and the My account page — as a member, as an officer and as an
administrator — added in this one. The standing desktop and responsive sweep now covers My account as
well: every page at each width, in both languages, across four signed-in roles, checked for overflow,
headings, labels, `alt` text, untranslated keys and console errors — **240 combinations**. That
count is being re-measured for this round; the previous round's run, over its smaller page set,
reported 0 with problems.

What was **not** done, stated plainly — each is marked "Not run" with its next step in
`phase3-verification/traceability-matrix.md`:
- **Apache was not installable in this environment (no `sudo`)**, so the Apache deployment path is
  still "Not run" with its exact steps; the PHP built-in server was used instead.
- **No internet-accessible host** was ever created.
- **No supervisor UAT** was performed.
- The browser check drove **Chromium only** — Firefox and Safari were not driven.
- The **Arabic translation has not been reviewed by a native-speaking member of the team.** It is the
  work of this build — all 724 strings, including the sixteen campus-location names, every string on
  the Campus Security screens and the 49 added this round for My account. That review is worth doing
  before submission.
- One screenshot placeholder remains in report Chapter 6 (the project directory tree).
- **Nothing about the Campus Security office was invented** — no building, room number, gate or
  opening hours. The office name and the collection instructions ship as labelled placeholders that an
  administrator edits at **Admin → Settings** in both languages. Eight things the university still
  has to confirm are listed in `phase3-verification/docs/campus-security-guide.md` §8, including
  whether *Main Gate* is Gate 1 or Gate 2 — the migration deliberately did **not** guess.

No result has been invented.

## Note for the Git repository
- `app/.env` (local settings) and `app/data/app.sqlite` (the generated database) are **not**
  committed — `.gitignore` excludes them. After cloning: `cp .env.example .env` and
  `php tools/init_sqlite_db.php` inside `app/`.
- Uploaded images under `app/uploads/` are not committed either.
- **Ownership verification (blind matching) was rewritten on 25 December 2026** — see
  `app/README.md` section 8 and `phase3-verification/docs/user-manual.md`. The two READMEs and the
  user manual describe the current build (1918 assertions, 724 interface strings). The report
  chapters, the slides, the fact sheet, the test-results file and the other guides were written
  on or before 24 December and still quote that day's figures (1276 assertions, 721 strings) and
  the earlier word-for-word matching rule; they are dated records of that build.
- The 25 December build was run on **SQLite** only; the MySQL run described below was made on the
  24 December build and has not been repeated.
