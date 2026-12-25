# PROJECT STATE — Campus Lost & Found (MEU graduation project)

Durable progress tracker. Read this first on resume.

**Where it stands (2026-12-25).** All three phases are done, plus seven later rounds: the bilingual
interface, the bilingual keyword search, the real MEU locations and the supervised
handover through Campus Security, **interactive reports**, and a **desktop redesign with one
shared Student / Staff signup** — responding to somebody else's
report, with the owner seeing nothing of it until ownership is proved — the
**My account page** (FR-38): the display name, the project password, and the last ten sign-ins and
account changes, the refused ones included — and, newest, the **rewrite of blind ownership
verification** (FR-11 / FR-12, 25 December): an answer is now judged on what it shows the claimant
knows about the item, in Arabic or English, instead of on repeating the finder's wording.
**1918 / 1918 assertions across 14 suites, 0 failures, on SQLite** (PHP 8.3.38 CLI). The 25 December
build was **not** run on MySQL: the MySQL 8.4.13 run belongs to the 24 December build, which stood at
1276 / 1276. 21 tables · 47 routes · 84 PHP files under `app/` (85 in the deliverable) · 724
translation keys per language, English and Arabic in exact parity · 16 campus locations · 4 user
roles · 115 screenshots (none new on 25 December).
**The Campus Security round was a business-requirement change, not a refinement:** the original report treated
Campus Security as an *optional supporting stakeholder*, and it is now a primary actor with its own
role, dashboard, queues and manual section. Chapter 8 §8.1 and §8.4.4 label it as such for the
supervisor; the full write-up is `phase3-verification/docs/campus-security-guide.md`.

**Root:** `/home/orwaubuntu/lojin/deliverables/`
**Source inputs (do not modify):** `/home/orwaubuntu/lojin/Campus_Lost_and_Found final edit_7349.pdf`,
`/home/orwaubuntu/lojin/Claude_Prompt_MEU_Lost_and_Found_EN.txt`
**Stack:** HTML5/CSS3/JS/Bootstrap 5.3.3 (vendored, LTR + RTL builds) · PHP 8 (PDO, sessions) ·
MySQL 8/InnoDB · Apache. **Interface: English + Arabic (RTL).**
**Toolchain:** `tools/plantuml.jar` (v1.2024.7, rendered with `-Sdpi=110`), `tools/php/php` (static PHP 8.3.14).

**Environment (measured, not assumed):**
- PHP 8.3.14 is available and was used to lint and **run** everything up to the 24 December build.
  **The 25 December build was run with PHP 8.3.38 CLI (Homebrew, macOS), on SQLite only.**
- **MySQL 8.4.13 is available (container) and WAS used** — schema and seed loaded, the whole test suite
  executed against it, and the application driven over HTTP on it. **That is true of every build up
  to 24 December (1276 assertions) and of none after it:** the 25 December build has not been run on
  MySQL.
- **Apache is NOT installed** and there is no `sudo`, so the Apache deployment path remains "Not run"
  with exact steps in `phase3-verification/docs/deployment-guide.md`. No internet-accessible host was
  ever created (and the 25 December build was not run under Apache either); **115 screens were captured** (`phase3-verification/screenshots/`) — every screen in
  both interface languages; no supervisor UAT was performed. The real-browser check drove **Chromium
  only**, and its four-width sweep covers the 14 pages that existed when it was run, not the pages
  added since. The **Arabic translation has not been reviewed by a native speaker on the team.**

---

## Phase 1 — Correct the design — ✅ DONE & VERIFIED
- Adversarial 3-reviewer pass (schema/3NF, business logic, requirements) passed. Fixes applied: the
  class diagram gained EmailVerification; expiry made time-based (DA-3, fig 5.12, fig 5.10); the 3NF
  wording qualified; the DISPUTES CHECK and generated-column DDL noted; correction-table rows B2/C/D
  clarified.
- Deliverables: the correction table, revised Table 5.2 (14 tables and 3NF then; **18 tables** today,
  after the 2026-12-23 round below) and Table 5.3, the design
  decisions and assumptions, replacement pages for Word, and the end-to-end design trace.
- 15 diagrams authored (PlantUML, plus Mermaid for the ERD and state diagram), rendered to PNG + SVG
  and visually inspected. In `phase1-design/`.
- **Corrected again on 2026-12-21** in the final verification pass: Figure 5.4 was rendering clipped,
  the Gantt chart's task bars were invisible, Figure 5.13's headers rendered struck through, Figures
  5.10/5.11 named a Match status the schema forbids, and the figure page references in two documents
  were wrong. See `phase1-design/01-correction-table.md`.

## Phase 2 — Build the application — ✅ DONE
- **68 PHP files under `app/`** — 8 controllers, 6 services, 23 views, 2 language files, 4 search
  files, 9 core files (bootstrap, config, Database, helpers, Csrf, Auth, i18n, routes, Migrator),
  1 front controller, 12 test files (10 suites + the runner + the harness), 3 tools. **35 routes**,
  in `src/routes.php` rather than in the front controller. MySQL + SQLite
  schemas, a portable seed (24 reports), and `sql/create_database.sql`.
  (Was 45 files / 24 routes / 8 test files before the 2026-12-22 bilingual round; 50 / 25 / 9 after
  it; 55 / 25 / 10 after the search round. Each dated round below records its own deltas.)
- Runs on MySQL (production) or SQLite (zero-setup demo). Verified on both up to the 24 December
  build; the 25 December build was run on SQLite only.
- Layout under `app/`:
  - `public/` (web root): the `index.php?r=route` front controller plus assets, including
    `assets/vendor/bootstrap/` (Bootstrap 5.3.3, both direction builds, served by the app).
  - `src/`: config, Database (PDO), Auth, Csrf, helpers, bootstrap, i18n, routes, `lang/`,
    `services/`, `controllers/`, `views/`.
  - `sql/`: `schema.mysql.sql`, `schema.sqlite.sql`, `seed.sql`, `create_database.sql`.
  - `uploads/`: protected store, outside the web root.
  - `.env.example`, `README.md`.

## Phase 3 — Verify, document, package — ✅ DONE
- Acceptance tests **executed and green: 152/152 across 6 suites, on BOTH SQLite and MySQL 8.4.13**
  (blind matching 23 · handover 22 · auth and permissions 13 · search 4 · regressions 66 ·
  security controls 36). `run_all.php` enforces an expected assertion count per suite.
  **Superseded on 2026-12-23 → 553 / 553 across 10 suites** (the i18n, search, locations and custody
  suites were added); see the dated entries below. **Today (2026-12-25): 1918 / 1918 across 14
  suites, on SQLite** — blind matching is 570 assertions, not 23, and regressions 161, not 66.
- Search over 1,024 reports (24 seeded + 1,000 generated): avg 0.22 ms, p95 0.31 ms, max 0.33 ms,
  re-measured 2026-12-23 against a 3,000 ms requirement.
- Delivered: traceability matrix, test results, FACTSHEET, raw output for both engine runs, the
  user / administrator / deployment / UAT documents, report Chapters 6–8, the demo script, the
  AI-assistance log and the Week-5 slides. Two topic guides were added later:
  `docs/search-guide.md` and `docs/campus-security-guide.md`.
- Packaged as `campus-lost-found-project.zip`; the clean install from the ZIP was re-tested.

## Final verification pass — 2026-12-21 — ✅ DONE
A full independent re-check of the whole deliverable found **4 blocking and 40 major defects**; all
were fixed and each now has a regression assertion. The three blocking application defects were:
1. The application returned **HTTP 500 on every database-backed page** when run exactly as the README
   documents, because `.env.example` used relative paths and `php -S … -t public` makes the working
   directory the document root. Uploads would also have landed inside the web root.
2. The application was **unusable on MySQL**: two queries repeated a named placeholder, which MySQL
   rejects with `SQLSTATE[HY093]`, so the post-login dashboard and keyword search were HTTP 500 on the
   production engine while the SQLite suite stayed green.
3. **Blind ownership verification could be defeated on the first attempt** — one generic ~100-word
   answer verified ownership of 10 of the 14 seeded found items. It now verifies 0 of 14.
Plus: the demo script's own server command could not start a server from the directory it named; the
dispute workflow had no user interface although two documents described one; email verification was a
stub; a completed handover re-opened on an extra click; and a number of documentation claims were
untrue. The full list with evidence is in `phase3-verification/test-results.md`.

## Bilingual interface and new theme — 2026-12-22 — ✅ DONE
Two features were added to the finished application and the documentation was brought back into
agreement with the code.

**1. English / Arabic interface with right-to-left support.**
- A switch in the navigation bar on every page offers **English** and **العربية** and returns the
  visitor to the page they were reading. The target is validated against the route table, so it can
  never become an off-site redirect.
- Language is resolved: session → `clf_lang` cookie (kept a year) → `Accept-Language` → English.
- Arabic serves `<html lang="ar" dir="rtl">` and Bootstrap's official **right-to-left** build;
  English gets `lang="en" dir="ltr"` and the ordinary build.
- Interface text lives in `src/lang/en.php` and `src/lang/ar.php` — **323 keys each, in exact
  parity**, with matching placeholders. English is the fallback, so a missing Arabic key shows the
  English text rather than a blank or a raw key. Helpers (`t()`, `lang()`, `is_rtl()`, `text_dir()`,
  `ref_name()`) are in the new `src/i18n.php`.
- **Database values were not touched.** Statuses, roles and report types stay English in storage
  exactly as Table 5.2 defines them and are translated only for display.
- **Reference data gained Arabic columns** — `categories.Name_Ar`, `locations.Name_Ar`,
  `locations.Campus_Area_Ar`, all nullable with an English fallback — because categories and campus
  locations are content an administrator maintains, not interface text. Still 14 tables, still 3NF
  (both are non-key attributes of their own table's primary key). Table 5.2 records the reasoning
  and the ERD (Figure 5.2) was re-rendered.

**2. A new visual theme, and Bootstrap is now served by the application.**
- Palette: primary `#0F4C81`, accent `#117B7B`, Lost `#B4540A`, Found `#137A4B`. Every text pair was
  measured against its background — **lowest text pair 4.98:1, interactive border 3.10:1, so all meet
  WCAG 2.1 AA**. "Lost" is burnt orange, not red: it is a state, not an error, and it is easier to
  tell from "Found" green for a colour-blind reader. Neither badge relies on colour alone.
- `public/assets/css/styles.css` is written **entirely in CSS logical properties**, so one file
  serves both directions; a test asserts no physical `left`/`right` appears in it.
- New components: stat tiles, a hero panel, status pills, empty states, restyled cards, buttons,
  forms, tables, alerts and chat bubbles. One focus ring everywhere, a skip-to-content link,
  `prefers-reduced-motion` and print rules.
- The navigation brand is an **inline SVG**, not an emoji — an emoji rendered as an empty box in the
  previous build's own screenshots.
- The navigation bar now collapses below **1200 px** (was 992 px): at 1024 px the expanded bar
  overflowed the page by 163 px in English. 1024 px is now part of the standing browser check.
- `public/assets/vendor/bootstrap/` holds Bootstrap **5.3.3** (MIT) — `bootstrap.min.css`,
  `bootstrap.rtl.min.css`, `bootstrap.bundle.min.js` and a `README.txt` recording the version and how
  to update. Arabic needs the official RTL build, and an offline demonstration used to render
  completely unstyled because Bootstrap came from `cdn.jsdelivr.net`.
- **The Content-Security-Policy was therefore tightened to allow no external origin at all:**
  `default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`.

**Defects found and fixed while building this.**
1. Every controller selected only the English reference columns, so Arabic category and location
   names would never have reached a page. All four queries now alias the `_Ar` columns.
2. `status.Resolved` was missing from both catalogues, so a resolved dispute rendered the literal
   text `status.Resolved`. The test that should have caught it listed the statuses by hand and had
   omitted that one; it now **derives the list from the schema's CHECK and ENUM definitions**.
3. The administrator's dispute decision flashed success even when no row changed, and could
   re-decide a closed case. It is now guarded with `AND Status IN ('Open','Under_Review')` and checks
   `rowCount()`, with a distinct message for each outcome.
4. Two flash messages were still hard-coded English (the login greeting, the dispute outcome).
5. The JavaScript character counter appended the English word "characters" to an otherwise Arabic
   page; the unit now comes from the page through `data-counter-unit`.

**What changed in the counts.** 45 → **50** PHP files · 24 → **25** routes · 6 → **7** test suites ·
152 → **216** assertions · 8 → **20** screenshots. Tables unchanged at 14, plus three nullable Arabic
columns.

**Verification.** `php tests/run_all.php` → **216 passed, 0 failed across 7 suites**, on SQLite and on
MySQL 8.4.13 (the figure this round reached; later rounds raised it, see below — an earlier edit had
wrongly carried the search round's total back into this paragraph). The new suite is
`tests/test_i18n.php` (**67 assertions at the time, 68 today**: catalogue parity, placeholder
parity, language resolution, `t()` fallback, `ref_name()` fallback, the Arabic reference data
surviving the database round trip byte for byte, every key the code uses present in both files, every
database value translatable, a direction-neutral stylesheet, both Bootstrap builds present, no CDN
stylesheet, and the switcher's redirect guard). `sql/seed.sql` also gained
`/*!40101 SET NAMES utf8mb4 */;` — a MySQL version-conditional comment SQLite skips — because the
`mysql` client's latin1 default double-encodes the Arabic on load, invisibly from that same client.
Real-browser check with headless
Chrome 159: **14 pages × 4 widths (360/768/1024/1440) × 2 languages = 112 combinations**, all clean —
0 px horizontal overflow, one `<h1>` per page, 0 unlabelled controls, 0 images without `alt`,
0 untranslated keys reaching a page, correct `lang`/`dir` everywhere, 0 console errors. 20 screenshots
captured, every screen in both languages.

**Not run — do not claim otherwise.** Apache was still never run and there is still no
internet-accessible deployment. No supervisor UAT. The browser check was **Chromium only** (Firefox
and Safari were not driven). One screenshot placeholder remains in Chapter 6 (the project directory
tree). **The Arabic translation is the work of this build and has not been reviewed by a
native-speaking member of the team** — worth doing before submission.
**`campus-lost-found-project.zip` has not been rebuilt** (it is from 2026-12-21 and contains no
`lang/`, no `i18n.php` and no vendored Bootstrap); rebuild it and re-test the clean install.

---

## Bilingual keyword search — 2026-12-23 — ✅ DONE

**Why.** The search matched a literal substring, so it could only find a report spelled exactly as
typed, in the same language and word order. On a campus where some students write in Arabic and
some in English, the report was in the database and its owner could not reach it.

**Measured before and after, on the same data.** Eighteen natural phrasings of one search
(the Apple Watch example): old implementation **0 / 18**, new implementation **18 / 18**. The
baseline was run before any code changed.

**What was built.**
- `src/search/Normalizer.php` — Arabic folding (hamza, teh marbuta, alef maqsura, diacritics,
  tatweel, Arabic-Indic digits), Latin folding, and a character-safe Damerau edit distance.
- `src/search/dictionary.php` — **data only**: 117 concepts, 715 spellings, 427 of them Arabic.
- `src/search/SearchEngine.php` — concept parsing, matching, scoring, seven-tier ranking.
- `reports.Search_Text` (nullable) + `tools/rebuild_search_index.php`.
- `src/views/search.php` rebuilt: highlighting, paging, result counts, typo notice, clear button,
  `dir="auto"`, empty-state guidance.

**Three rules are deliberately narrow**, each because the broad version produced measurably wrong
results: partial matching is a prefix of the user's own word only; a typo correction must keep the
first letter (`ساعة` and `قاعة` are one edit apart); words of three letters or fewer are never
corrected. Against those, one widening: a transposition costs one edit, which is what lets `Wacth`
read as `watch`.

**Privacy.** The search reads `Title` and `Description` only. `indexValue()` takes no other
argument, so no private field can reach the index; 14 assertions check it, including one that reads
the search's own source and fails if a protected table is named, and one that runs against the real
seeded clues. The blind matching algorithm was not modified **by this round**, and the suite asserts
the two never call each other in either direction. (It was rewritten on 2026-12-25, below. The new
comparison reuses the search folder's text normaliser and edit distance and nothing else from it —
not the search engine, not its dictionary, not its index — and assertions 10.6 and 10.7 of
`test_search` still pass.)

**What changed in the counts.** 50 → **55** PHP files · routes unchanged at 25 · 7 → **8** test
suites · 216 → **333** assertions · 20 → **28** screenshots · 323 translation keys (two dead ones
removed, twelve added). One new column, `reports.Search_Text`; tables unchanged at 14.

**Verification.** `php tests/run_all.php` → **333 passed, 0 failed across 8 suites**, on SQLite and
on MySQL 8.4.13. `tests/test_search.php` contributes **114 assertions in 14 groups**, including
performance measured on a dataset it builds itself: **1,063 reports, slowest query 31 ms on SQLite
and 33 ms on MySQL**, against a 3,000 ms requirement. Eight new screenshots in both languages.

**Four defects were found and fixed in the new code before it shipped** (Chapter 7, §7.5.4) — a
synonym matching inside an unrelated word, the Arabic one-edit collision, two words listed under two
concepts, and relevance ignoring title coverage. **A fifth was found in existing code:** `t()`
substituted placeholders in the order given, so `:page` consumed `:pages` and the pager printed
"Page 1 of 1s"; `t()` now substitutes longest-first and `test_i18n.php` gained three assertions.
**A sixth was a fault in the new test itself** — calling `fresh_db()` mid-suite re-seeds the shared
MySQL schema and wiped the fixtures, so the suite passed on SQLite and failed on MySQL. The group
that does it now runs last. All three of those were caught only by running on both engines and by
mutation-testing the guards.

**Honest limitations** are written up in `phase3-verification/docs/search-guide.md` §5, and in
simple Arabic in `phase3-verification/docs/شرح-البحث-بالعربية.md`, which also carries nine
ready-to-run demonstration examples for the presentation.

---

## Real MEU locations and supervised handover — 2026-12-23 — ✅ DONE

**This is a business-requirement change, not a refinement.** The original report treated Campus
Security as an **optional supporting stakeholder** — a party who might help if something went wrong.
It is now a **primary actor**: a fourth user role, its own dashboard and queues, its own section of
the administrator manual, and the final say over whether a return may complete. Chapter 8 §8.1 and
§8.4.4 say so explicitly for the supervisor, and §8.4.4 keeps the withdrawn exclusion ("Campus
Security has no login role — it is a supporting actor … and does not approve returns") visible on the
page rather than deleting it, so the change reads as a change. Full write-up:
`phase3-verification/docs/campus-security-guide.md`.

**Why.** Two problems, one round.
1. The ten campus locations were samples invented for the build (*Library — Floor 1*, *Main
   Cafeteria*, *Main Gate*, *Gymnasium*, *Lecture Hall A*, …). None of them is a place at MEU.
2. The handover was a private arrangement between two students, completed when both pressed Confirm
   within one hour. To collect a lost phone a student had to arrange to meet a stranger, somewhere on
   campus, at a privately agreed time, to receive something valuable — and the chat screen helped,
   with *"Say hello and arrange the handover."*

**What was built.**
- **The 16 approved MEU locations**, bilingual, each with a stable `Code` (`LIB_CENTRAL`, `BLD_A` …
  `BLD_H`, `BLD_M1`, `BLD_M2`, `BLD_N`, `CAF_CENTRAL`, `BUS_OPS`, `GATE_1`, `GATE_2`) and an
  `Is_Active` flag. `src/search/locations.php` is the single source of truth — **162 search terms**
  across the sixteen — and it feeds the database rows, the form, the filters and the search
  vocabulary; a test fails if `sql/seed.sql` ever disagrees with it. A location concept is matched
  against the report's **location field alone**, never its description, which is what keeps Building
  M1 out of a search for Building M2 and stops the bare letter `A` matching every word containing an
  "a". `Campus_Area` is the neutral `MEU Campus` for all sixteen: grouping them into areas would mean
  inventing a campus layout nobody supplied.
- **`src/services/CustodyService.php`** — the custody state machine
  `Awaiting_Deposit → Received → Released`, the three officer transitions, the derived stage and the
  dashboard queues. Stage is **computed, never stored**, from four separate facts (`reports.Status`,
  `matches_.Status`, `custody.Status`, `handover_attempts.Status`), because any two of them can
  legitimately disagree. *"Received by Security"* and *"Ready for Collection"* are deliberately **one**
  state — an item security is holding is by definition collectable.
- **`src/services/NotificationService.php`** — in-app notifications only; no e-mail, no SMS, so the
  workflow runs with no internet. A row stores a **translation key plus parameters**, never finished
  text, so it renders in whichever language the reader is using at the time.
- **`src/controllers/security_ctl.php`** and the views `security_dashboard.php`, `security_case.php`,
  `security_history.php`, plus `notifications.php` and `admin_settings.php`.
- **Reference numbers** `MEU-LF-2026-000001`, derived from the match id and the year the claim was
  verified — stable, unique without a counter table, reproducible by the migration for an old case,
  and tolerant of missing dashes and spaces on lookup. **It is an index, never a credential.**
- **An append-only custody audit trail** (`custody_events`): the application contains no UPDATE or
  DELETE against it, which is asserted rather than assumed.
- **`src/Migrator.php` + `tools/migrate.php`** — an idempotent in-place migration (`--dry-run` prints
  the plan and writes nothing). It uses whatever `DB_DSN` points at, so one command serves both
  engines, and a fresh install runs the same migration after seeding.

**The rule that changed.** `HandoverService::confirm()` now returns `awaiting_security` unless
`custody.Status = 'Released'`. The two confirmations **record** a handover Campus Security has already
supervised; they no longer authorise one. The 3600-second dual-confirmation rule is otherwise
**unchanged** — 3599 s completes, 3600 s completes (inclusive), 3601 s expires and opens a fresh
confirmation attempt, never a second physical handover. The order is enforced step by step *and* by a
database constraint: `CHECK (Status <> 'Released' OR (Received_At IS NOT NULL AND
Identity_Verified_At IS NOT NULL AND Released_At IS NOT NULL))`. Because the two confirmations are
independent, the finder can deposit on Monday and the claimant collect on Wednesday.

**Roles.** Four: Student, Staff, **Campus Security Officer**, Administrator. The `Security` role is
granted **only** by an administrator (Admin → Users → *Make officer*, logged as
`USER_ROLE_SECURITY`); `Auth::register()` forces any public registration to Student or Staff, the
same protection Admin already had. An officer is **not** an administrator — `is_admin()` stays false,
and the role reaches the security pages and the three custody transitions and nothing else. An
administrator **can** work the desk, so a case cannot stick when no officer is available. **An officer
may not process a case in which they are the finder or the claimant** (`refuseReason()` → `own_case`).

**Privacy — unchanged guarantees.** Blind matching is **not modified** by this round (it was
rewritten on 2026-12-25, below; custody was not touched then). An officer's case page and
dashboard carry the item, the two names, the custody record and the audit trail: no clue, no message,
no password hash. The identity check records **that** it happened, by whom and when — **no photograph
or ID number is uploaded or stored anywhere**.

**The security office is not invented.** Default name *"MEU Campus Security Office"*, editable by an
administrator at Admin → Settings in both languages, together with the collection instructions. No
building, room number, gate or opening hours is invented anywhere; the shipped values are placeholders
and are labelled as such. The collection point is deliberately separate from the 16 reporting
locations — a report says where the item was **found**, and the handover page shows that next to the
collection point, each labelled.

**What changed in the counts.** 55 → **68** PHP files · 25 → **35** routes · 8 → **10** test suites ·
333 → **553** assertions · 28 → **48** screenshots · 323 → **430** translation keys per language ·
14 → **18** tables (new: `custody`, `custody_events`, `notifications`, `settings`) · 10 → **16**
campus locations · 3 → **4** user roles.

**Verification.** `php tests/run_all.php` → **553 passed, 0 failed across 10 suites**, on SQLite and
on MySQL 8.4.13. Two new suites: `tests/test_locations.php` (**83 assertions in 7 groups** — the
approved list itself, searching for a place in either language, building identifiers that must not
bleed into one another, migrating an existing installation, running the migration again, migrating an
already-current database, and a dry run that writes nothing) and `tests/test_custody.php`
(**136 assertions in 13 groups** — the case opening itself on verification, who may act, deposit,
identity-then-release, the gate, the one-hour window re-measured after release, two officers in the
same instant, the derived stage, notifications, the audit trail, lookup by reference, what an officer
must **not** see, and the dashboard queues). The migration was measured against a **reconstructed
pre-change database** (10 old locations, 7 reports, 3 users, 2 verified claims, 2 messages, 1
completed handover): 3 reports moved where the location was genuinely renamed, 7 old locations
**retired (`Is_Active = 0`), not deleted**, the `users` table rebuilt so `Security` is permitted with
all 3 users preserved and `PRAGMA foreign_key_check` clean, and nothing lost. Twenty new screenshots
— nine screens in both languages, plus the two cross-language location searches. `run_all.php` still
enforces an expected assertion count per suite, so a suite that silently stops asserting fails the
run instead of passing it quietly; both new suites are in that list.

**Defects found and fixed.** Five, listed with evidence in Chapter 7, §7.5.5. The one worth repeating
here is recorded in `campus-security-guide.md` §4: the custody gate began as an **optional constructor
argument** that defaulted to "gate satisfied" when it was absent, so every caller that forgot it —
**including the entire test suite** — quietly ran the old rule while reporting success. It now builds
a custody service on the same connection when none is passed. A security rule that can be switched
off by not passing an argument is not a rule, and a green suite would never have said so.

**Honest limitations.** Written up in `campus-security-guide.md` §9, with the eight assumptions that
need the university's confirmation in §8 — the office's real name, location and opening hours;
whether the sixteen locations should be grouped into areas; whether the old *Main Gate* is Gate 1 or
Gate 2 (**not guessed**: those reports keep a retired location); who the officers are; whether an
administrator should be able to act as one; whether an hour is still the right window now that it is
measured after the release; whether security issues need a channel of their own; and whether e-mail
notification is wanted later. The two that matter most in this file: **the system records custody, it
cannot enforce it** — nothing stops two students agreeing in chat to meet anyway — and the audit trail
is append-only **by the absence of code**, not by a database trigger, so a database administrator with
direct access could still alter it. The four-width browser sweep was **not** re-run over the new
pages; they were captured in both languages at 1440 px only.

---

## Interactive reports — 2026-12-24 — ✅ DONE

**A second business-requirement change.** The original design models a report as a **notice-board
entry**: somebody posts it, somebody else reads it, and the only route from reading to contact is
the blind-match claim on a *found* item. A **lost** report could not be answered at all — the
student who picks up a wallet could only post a separate found report and hope the matching found
it. Half the notice board was unbuilt. Full write-up:
`phase3-verification/docs/interaction-guide.md`.

**What was built.**

- **Two directions, deliberately not symmetrical.** *I May Have Found It* on a lost report;
  *This Might Be Mine* on a found one. The secret belongs to whoever is holding the item, so on a
  found report the claimant answers the finder's clue **immediately** and on a lost report the
  finder supplies one that the owner answers **afterwards**. The reasoning is in §2 of the guide;
  it is the largest design decision of the round and it needs the supervisor's confirmation.
- **A confidentiality boundary that did not exist before.** Until a response is verified the report
  owner sees only a system-written summary — a place and a date. The message, the photograph and
  **the responder's name** are withheld. `safeSummary()` is an allow-list, not a filter.
- **Image attachments**, the project's first user-uploaded files travelling between two students:
  content-sniffed and decoded with the two cross-checked, capped by size and by two dimension
  limits, **metadata removed from every accepted image**, random filenames outside the web root, and
  authorisation decided per request with a 404 — not a 403 — on refusal.
- **Seven response statuses**, a counter on the report, *My responses* in the navigation bar, a
  **Report suspicious** action on every response and chat message, and an administrator queue at
  **Admin → Reported interactions**.
- Three tables (`attachments`, `report_responses`, `abuse_reports`) and **one nullable column on an
  existing table**, `messages.Attachment_ID` — the only change ever made to a table holding data.

**What was deliberately NOT relaxed.** Blind matching is routed *through*, not around: a claim goes
to `MatchingService::verifyOwnership()` unchanged (an earlier edit of this line named a
`verifyClaim()` that never existed), and `test_responses` group 13 parses the source and
fails if the response layer grows its own comparison. The supervised handover is untouched: a
verified response produces a *match*, and Campus Security must still receive, identify and release
the item (group 12 runs that whole sequence through the new path).

**The defect this round found, and why it matters more than the feature.** The first duplicate rule
counted any existing response as a duplicate. On a found report the response *is* the verification
attempt, so a claimant who answered wrongly was refused on their second try — five attempts had
silently become one, **with every existing suite still green**, because `test_blind_matching` never
goes through a response and no test crossed the boundary between the two rules. Caught by
`test_responses` 2.4. Four smaller defects followed (Chapter 7, §7.5.6), of which two — eight dead
confirmation dialogues blocked by the content security policy, and two interface panels that
rendered for nobody — were invisible to the suite because **no assertion parses rendered HTML**.
That gap is recorded as Chapter 7 §7.7.4 with the exact next step, not rounded up.

**Verification.** 0 failures **on SQLite and on MySQL 8.4.13**. The assertion count first written
here, *979 / 980 across 13 suites*, was never a real result — it contradicts the "0 failures" in its
own sentence — so it is corrected rather than preserved: the suite stood at **1276 / 1276 across 14
suites** at the end of 24 December, on both engines, and stands at **1918 / 1918 on SQLite** today
(25 December; not run on MySQL). The interactive walkthrough driven over HTTP with four separate accounts: **40 checks, 0
failures**. Responsive sweep widened to **250 combinations** across four signed-in roles: 0 overflow.
Nineteen new screenshots. The ZIP was rebuilt **and verified from a clean extract** — unzipped into
an empty directory, installed, and both the suite and the walkthrough re-run from there.

**Documentation.** Every figure in every document was re-derived, and
`phase3-verification/check-doc-figures.php` — which was itself extended this round with this round's
superseded values and a per-line exemption so a document may still *declare* an old value out of
date — now reports **"none — every figure in every document agrees with the build"**.

---

## Desktop redesign and unified signup — 2026-12-24 — ✅ DONE

**Two changes, delivered together because they touch the same files.** Full write-up:
`phase3-verification/docs/desktop-redesign-guide.md`.

**A desktop website.** The interface was responsive-to-anything: one navbar and a centred
container that worked at every width and was designed for none. It is now a desktop workspace —
persistent sidebar, top bar, wide content area, three or four report cards a row — on the kit
supplied in `MEU_Desktop_Web_Kit/`. All **27 views** restyled. Signed-out pages use a two-panel
identity/form layout. **No phone or tablet build, no native app, no installable PWA, no fixed
bottom navigation**; the narrow rules serve a *resized or zoomed desktop window*, which is a
different requirement and is verified as one.

**The sidebar changes sides by itself.** The aside is written first and CSS grid follows the
document direction, so `dir="rtl"` moves it to the right with no second stylesheet and no
duplicated template. There is one layout, which is why the Arabic version cannot fall behind
the English one.

**One signup.** The Student / Staff dropdown is gone, and so is everything that fed it: the
controller reads no role, `Auth::register()` has **no role parameter**, and the error redisplay
carries none — the place a removed field usually survives. The account is always the ordinary
least-privileged one. A `role=Admin` added to the POST by hand is never read; verified live.

**The email rule.** `src/MeuEmail.php` is the single authority: `meu.edu.jo` **and every
syntactically valid subdomain**, to any depth, with no department list anywhere. The previous
rule accepted the base domain and nothing else, so a student at `students.meu.edu.jo` could not
register at all.

**The role decision — no migration.** `Student` and `Staff` were audited and confer identical
permissions; the only comparisons against either outside the catalogues are two schema
declarations. So the stored value is unchanged and `role_label()` renders both as **Member**,
because once the form stops asking, the stored value is the server's default and not a fact
about the person. `Security` and `Admin` keep their names. Admin → Users shows the raw value in
its own column, labelled as internal.

**Verification.** **980 / 980 assertions across 13 suites, 0 failures, on SQLite and MySQL
8.4.13.** Two new suites: `test_email_policy.php` (**119**, including all 34 supplied fixtures
loaded at runtime) and `test_signup_role.php` (**164**). Real-browser sweep: **27 routes × 4
roles × 2 languages × 3 desktop sizes + a 200% zoom pass = 216 combinations, 0 problems**.
42 new desktop screenshots. The ZIP was rebuilt **and verified from a clean extract**.

**Five defects found and fixed** (Chapter 7, §7.5.7 / `test-results.md` 26–30). The two worth
remembering:

- **A valid address could be too long to store.** The rule allowed RFC lengths while
  `users.Email` is `VARCHAR(150)`; a 160-character address passed every check and then crashed
  at the `INSERT` — differently on each engine. All 34 supplied fixtures passed before *and*
  after, which is the point: a fixture file cannot find a defect that is about the rule agreeing
  with the schema it feeds.
- **The clean-extract check earned its keep again.** The archive ran 118 assertions short
  because the fixture file lives in the kit *beside* the project and was not packaged. The
  fixtures are now vendored at `app/tests/fixtures/`, the kit copy is still preferred, and
  assertion 0.5 fails if the two ever differ.

---

## My account — 2026-12-24 — ✅ DONE

**The gap the previous round reported, built.** The desktop round listed a "my account" screen among
the pages to restyle and the project had never had one. That was recorded as a gap rather than
disguised, and the identity chip in the top bar went on pointing at *My reports*, the nearest real
route. The page is requirement **FR-38**, continuing from FR-37: no existing requirement changed and
nothing was renumbered. The full write-up is row FR-38 of
`phase3-verification/traceability-matrix.md`.

**What the page can change — and what it states in words instead of offering.** The display name and
the project password. Three things it deliberately offers no control for, each stated on the page:
the **university email**, because that is the address registration verified ownership of, so changing
it is a re-verification and not an edit; the **access level**, because only an administrator grants
Security or Admin; and **deleting the account**, because reports, matches, Campus Security custody
records and the append-only activity log all reference the row, and the record of a supervised
handover is not rewritten. A control that does less than it appears to is worse than a sentence
explaining why there is none.

**Three routes, not one handler.** `account` is a GET that only reads; `account/name` and
`account/password` are POSTs with a CSRF check each. One handler branching on a hidden `action`
field would let a mis-typed branch run the wrong change, and it puts the CSRF check in the one place
it is easy to forget.

**The current password is required to set a new one.** Without it, anybody who reached an unlocked
browser could lock the real owner out in a single step.

**The access level is the neutral label.** `role_label()`, so Student and Staff both read as
**Member** (FR-36) — never the raw `Role` column.

**Recent account activity.** The last ten sign-ins and account changes, **including refused
sign-ins**, which is the one place the owner can see somebody trying. It is an allow-list of seven
action types (`REGISTER`, `EMAIL_VERIFIED`, `LOGIN`, `LOGIN_FAILED`, `PASSWORD_CHANGED`,
`PASSWORD_CHANGE_REFUSED`, `NAME_CHANGED`), and the page's own sentence says so: it does not claim to
list every recorded event.

**In DEMO_MODE the page says "Account activated", not "Email confirmed".** Demo mode writes
`Email_Verified_At` at registration and confirms nothing, and the build sends no email at all — which
the page also says. Calling that "confirmed" would present as verified something nobody checked.

**One rule, one home — three consolidations.** `Auth::MIN_PASSWORD_LENGTH` replaced the literal `8`
inside `register()`: one literal was fine while registration was the only place a password was set,
and became a rule written twice the moment it was not. `val.password_short` and `auth.password_hint`
now carry the number as a `:n` placeholder, so the text and the check cannot disagree.
`has_control_chars()` moved to `helpers.php` and replaced two inline expressions — **not optional**:
`test_email_policy` assertion 4.14 (*"Auth.php runs no address-syntax check of its own"*) is the
guarantee that the address rule has one home, and it **caught the first version of this round's
code**. The assertion was kept exactly as written and the code moved to satisfy it.
`passwordProblems()` is now the single password rule, called by registration and by the change form.

**What changed in the counts.** 13 → **14** test suites · 980 → **1276** assertions · 44 → **47**
routes · 27 → **28** views · 655 → **721** translation keys per language · 109 → **115** screenshots.
Tables unchanged at 21, campus locations at 16, user roles at 4. PHP files: **82 under `app/`, 83 in
the deliverable** — the arrow is 79 → 82, not 76 → 82, because the header block's previous *76* had
never been updated for the desktop round's own three files (`src/MeuEmail.php` and its two suites);
79 is what `find app -name '*.php'` returns with this round's three removed.

**Verification.** `php tests/run_all.php` → **1276 passed, 0 failed across 14 suites**, on SQLite and
on MySQL 8.4.13. `tests/test_account.php` contributes **268 assertions in eleven groups**: the routes
resolve to real functions and separate GET from POST; nothing on the page can write a privilege
column; both new `Auth` methods against a real database, each `UPDATE` naming exactly one column;
the length boundary read from the constant rather than typed again; nothing about a password
reaching the activity log; every read scoped to the signed-in account's own id, with no id in the
query string to tamper with; the view itself — a real form, no privilege control, no password input
carrying a `value`; the shared password rule and the keys the page needs; and `has_control_chars()`,
which earns a group of its own because three rules now share it. **Mutation testing: 35 deliberate
defects introduced one at a time, all 35 caught.** Six new screenshots — the page in both languages
for a member, an administrator and an officer. The desktop browser sweep was re-run with the new
page included: **240 combinations**.

**Thirteen defects found and fixed.** All were found by an adversarial review of the new code that
ran *after* the first 149 assertions had all passed, which is the part worth recording: a suite
written alongside the code agrees with the code. Two of the thirteen were not in the new code at
all — the crash of defect 1 was reachable through registration, and the clear-text password of
defect 6 was in `register()` and `login()` — and were found only because the new page exercised the
same methods.

1. A **NUL byte in a password** made `password_hash()` throw an uncaught `ValueError` — HTTP 500
   with an empty body, where every other bad password returned its own message. The identical crash
   was reachable **without signing in**, through registration. Fixed by rejecting control characters
   in a password, through the shared helper.
2. **bcrypt reads at most 72 bytes**, nothing capped the length, and the "same as current" check
   compared the two **typed strings** — so changing from 80 `a` to 72 `a` + 8 `z` was reported as
   successful while the stored credential did not move and the old password still signed in. The
   page reported a change that had not happened. Fixed with `MAX_PASSWORD_LENGTH = 72` and by asking
   `password_verify()` against the stored hash instead of comparing typed strings.
3. The minimum was counted in **bytes** while both catalogues and the browser's own `minlength`
   promise **characters**: a four-character Arabic password passed a rule that said eight. Fixed to
   `mb_strlen`. The code comment defending bytes had the comparison backwards — `mb_strlen` is never
   greater than `strlen`, so counting characters is the **stricter** rule.
4. A display name of **invalid UTF-8** (a bare `0x85`) passed every check, and then MySQL 8.4 strict
   refused the `UPDATE` as an uncaught `PDOException` while SQLite stored it — the one place the new
   code behaved differently by engine. Fixed with `mb_check_encoding` before anything reads the
   characters.
5. A name of **one invisible character** (U+00A0, U+200B, U+FEFF, U+3000) was saved and the account
   rendered nameless, because `trim()` removes ASCII whitespace only. Fixed by requiring at least one
   character outside `\s`, `\p{Z}` and `\p{Cf}`.
6. The password parameters were not marked `#[\SensitiveParameter]`, so any throw inside those
   methods printed the user's working password in clear text — to the browser with `APP_DEBUG` on,
   and to the PHP error log with it off. Fixed on every plaintext password parameter of `register()`,
   `login()`, `changePassword()` and `passwordProblems()`.
7. The page's language-switch button put `lang=` for the **target** language on text written in the
   **current** one, so a screen reader read Arabic with an English voice: the one control that lets
   an Arabic reader leave Arabic was the one they could not hear (WCAG 3.1.2). Fixed by removing the
   attribute. The top-bar switch keeps its own correctly — its text really is the other language's
   name.
8. Neither account form carried `novalidate`, which the registration form carries so that a rejected
   field is explained in the **project's** language rather than the browser's. Fixed.
9. Three password-reveal buttons shared the accessible name "Show password". Fixed by including each
   field's own label.
10. `data-busy` on the save button repeated the button's own label, so the busy state dropped the
    icon and changed no word. Fixed with its own "Saving…" string.
11. The page claimed "Email confirmed" in a build that confirms none — the reason for the DEMO_MODE
    wording above.
12. The Arabic strings called the administrator «المسؤول» where every other page, including the
    role label four lines above it, says «المشرف». Fixed.
13. The identity chip — the control this round re-pointed — had **no accessible destination text**,
    so a screen reader announced only the user's name (WCAG 2.4.4). Fixed, matching the bell's
    existing convention.

**Three faults were also found in the new test code itself**, and they matter as much as the
thirteen: an assertion that could never fail because it ended in `|| true`; one that searched an
empty string when its extraction had failed; and a `//` comment containing a literal PHP short-echo
close delimiter, which ends a one-line comment and dropped the rest of the file out of PHP mode.

---

## Blind ownership verification rewritten — 2026-12-25 — ✅ DONE (SQLite only)

**Why.** The rule every earlier entry in this file calls "not modified" was the one thing a real
owner could not get past. It accepted an answer only if it repeated **every significant word of the
finder's clue, in the same language and spelling**, and added no more than a proportionate number of
words of its own. For the clue *"apple iphone 15 pro max 256G RED"* on a listing titled *"Phone"*,
the owner who typed *"iphon 15 max red"* — or anything at all in Arabic — was refused. That tests
memory of the finder's wording, which the owner has never seen, not knowledge of the item. FR-11 and
FR-12 keep their numbers and their intent; how an answer is judged changed completely.

**What was built.**
- **`src/services/ClueMatcher.php`** — the comparison, and nothing but the comparison. It is reached
  only through `MatchingService::clueMatches()` / `verifyOwnership()`, which ask it one yes/no
  question and never learn why.
- **`src/services/clue_lexicon.php`** — **data only**: the bilingual vocabulary (aliases, multi-word
  phrases, units, colours, materials, makers, models) the comparison reads both texts with.

**The rule, in the order it is applied.**
1. **Clue, answer and the listing's public text are read the same way**: case, punctuation, Arabic
   diacritics, tatweel and alef forms, Arabic-Indic and Persian digits, units (`256G` = `256 GB` =
   `٢٥٦ جيجا`), and bilingual aliases and multi-word phrases mapped to concepts (iPhone / آيفون /
   ايفون, red / أحمر / حمراء). A bounded typing slip is forgiven on ordinary words only — **never on
   numbers, codes, initials or sizes**.
2. **What the listing shows in public proves nothing**: title, description, hint, category, location,
   and any Lost post the Found report answers. Only the rest of the clue — its private part — can be
   evidence.
3. **Weighted one-to-one matching.** Each concept counts once. *Coverage* = matched private weight ÷
   private weight of the clue; *support* = matched ÷ (matched + unsupported weight in the answer).
4. **Thresholds** (constants in `ClueMatcher`): `COVERAGE` 0.70 / 0.65 / 0.60 for clues with 3 / 4 /
   5-or-more distinctive private details, and with one or two distinctive details all of them must
   match; `EVIDENCE_FLOOR` 3.0; `MIN_SUPPORT` 0.5; `STRONG_EVIDENCE` 8.0 with `CLEAN_SUPPORT` 0.8 for
   a long clue; and a word-list guard (`NOISE_FLOOR` 4) so a list of guesses still fails.
5. **A contradiction overrides any score** — another generation, capacity, colour, size, initials.
   Numbers, codes and engraved names or initials must be exact and, when recorded as identifiers,
   must be given; an ordinary detail may be left out.

**The worked example** (clue *"apple iphone 15 pro max 256G RED"*, public text *"Phone"*; private
weight **9.0** — iphone 1, generation 15 = 2, pro 1, max 1, 256 GB 2, red 2; *apple* is implied and
weighs 0; six distinctive details, so 60% is needed). Each line was run against the delivered class:

| Answer | Result |
|---|---|
| `iphon 15 max red` | 6.0 = 67%, support 100% → **verified** |
| `ايفون ١٥ برو ماكس احمر` | 7.0 = 78% → **verified** |
| `ايفون ١٥` | 3.0 = 33% → refused |
| `iPhone 15 Pro Max 256GB blue` | colour contradiction → refused |
| `iPhone 14 Pro Max 256GB red` | generation contradiction → refused |

And the seeded demo clue *"blue leather keychain with a dolphin"* (report 502) is now verified by
`ميدالية مفاتيح جلد أزرق عليها دلفين`, which the old rule could never accept.

**Privacy — unchanged guarantees, re-asserted.** The page never says which part was wrong. No clue,
answer, score or matched word is logged, stored outside `found_item_security`, or sent anywhere.
The comparison is local and deterministic: **no AI model, no translation service, no network.** The
five-attempt limit, the 255-character cap, the self-claim rule and one verified claim per item are
unchanged. What the old rule did protect is kept: the generic word-salad answer of the 2026-12-21
pass still verifies **0 of 14** seeded clues (`test_regressions` R1), and wrong initials or a wrong
size still refuse.

**Claim-flow changes made the same day** (`MatchingService`, `ResponseService`, the controllers).
- **One clue check for every form that records a clue** — `MatchingService::clueProblems()`, used by
  the report form and by *I May Have Found It*: at least two significant words; the clue must add
  something the listing and the answered Lost post do not already show; the hint may not repeat half
  of it. Before this, the second form checked only that the clue adds something to the public text
  (the rule `clueProblems()` applies last), so a one-word clue the first form refuses was accepted by
  the second.
- The legacy route **`claim/verify` goes through the same path as `reports/respond`**.
- **A blank answer costs no attempt** — including Unicode blanks (non-breaking, zero-width,
  ideographic), which PHP's `trim()` does not recognise.
- A claim on an item **somebody else has already proved** is settled as `Cancelled` before any
  comparison, whatever was typed.
- **Descriptions are limited to 2,000 characters**, in the form and on the server. Public text is
  **never cut** for comparison — a part left out would count as private knowledge — so a listing that
  shows more than 20,000 characters is closed to online claims instead.
- The unused photograph of a refused response is removed; `responses/verify` answers **404** for
  somebody else's response; the answer and clue inputs carry `autocomplete="off"`.

**Not touched.** Custody and the Campus Security handover, chat, search, accounts.

**What changed in the counts.** 1276 → **1918** assertions · suites unchanged at 14 · 82 → **84** PHP
files under `app/` (85 in the deliverable) · 721 → **724** translation keys per language. Routes
unchanged at 47, tables at 21, screenshots at 115. Per suite: blind matching 23 → **570**,
regressions 66 → **161**; the other twelve as before — auth-permissions 13, handover 22,
search-performance 4, security-controls 36, i18n 68, search 114, locations 88, custody 143,
responses 148, email-policy 119, signup-role 164 and account 268.

**Verification.** `php tests/run_all.php` → **"TOTAL: 1918 passed, 0 failed across 14 suites (1918
assertions expected)."** on SQLite, PHP 8.3.38 CLI (Homebrew, macOS).

**Not run — do not claim otherwise.** The 25 December build was **not run on MySQL** (the MySQL
8.4.13 result belongs to the 24 December build of 1276 assertions), **not run under Apache**, and not
on a PHP built without `intl`. **No new screenshots** were taken (still 115, all of the earlier
build), the UAT checklist was not re-executed, and no browser was driven beyond the built-in checks. The ZIP has
not been rebuilt (see the open flags). Report Chapters 6–8 and the other dated documents written on
or before 24 December still describe that day's figures and the earlier word-for-word rule; they are
records of that build.

**Honest limitations of the new rule.**
- A word the lexicon does not know is compared **literally**. There is no translation service, by
  design, so an unlisted word matches only in the language it was written in.
- A name or initials are compared **in the script they were recorded in**.
- A clue that repeats one detail (*"red red"*) still passes the two-word check.
- A comparison that faults is logged (the kind of fault and where, never the texts) and answered as
  an ordinary wrong answer — which **still costs an attempt**.

---

## Open flags for the team (do not guess)
- **Degree title** — the cover page and the supervisor-approval page differ
  ("Bachelor of software engineering in Information Technology" vs "Bachelor of Science in
  Information Technology"). Confirm with the department.
- **Member name spellings** — the cover and the signature table differ (e.g. "Lojen Alqaruoity" vs
  "Lojen Monther Alqaruoti"). Student IDs are consistent.
- **The real MEU email domain** — the demo seed assumes `@meu.edu.jo`.
- **The Arabic translation needs a native speaker's read.** The 724 Arabic strings in
  `app/src/lang/ar.php` are the work of the 2026-12-22 build and the six rounds that followed — the
  newest three were added on 25 December with the ownership-verification rewrite — the largest recent
  group being the account vocabulary — the two change forms, the seven activity labels and their
  fallback, the three sentences saying what the page cannot change, and the demonstration-mode
  caveat. The test suite proves the catalogue is
  complete, in parity with English and in Arabic script; it cannot judge whether the wording is
  natural or matches campus usage — defect 12 of the My account round, the administrator called
  «المسؤول» where every other page says «المشرف», is exactly the kind of thing it cannot see.
  Next step: a native-speaking member reads the 57 Arabic
  screenshots and `ar.php`, and edits the values in place (never the keys — the suite fails if the
  two catalogues drift).
- **The eight assumptions behind the supervised handover need the university's answers.** They are
  listed with the question to ask in `phase3-verification/docs/campus-security-guide.md` §8. Nothing
  about the Campus Security office is invented in the code — no building, room, gate or opening hours
  — so the shipped values are labelled placeholders until somebody confirms the real ones at
  Admin → Settings. The same section records that *Main Gate* was **not** mapped to Gate 1 or Gate 2
  because nobody has said which.
- **~~Rebuild `campus-lost-found-project.zip`.~~ Done 2026-12-24** — rebuilt (272 files, 14.7 MB,
  checksum in the sidecar `campus-lost-found-project.zip.md5`, because one quoted inside a file the
  archive contains can never match) **and verified from a clean extract**: unzipped into an
  empty directory, installed, suite re-run from there, and the interactive walkthrough driven over
  HTTP against that copy (40 checks, 0 failures). `app/.env` is now correctly excluded.
  **If anything changes, rebuild AND re-run the clean-extract check** — its whole value is catching
  a file the packaging script forgot, which testing the working copy never can.
  **Rebuilt and re-checked on 24 December 2026 for the My account round**: 343 files, and the extract
  printed **1276 / 1276, 0 failed, across 14 suites**. The account controller, view, suite and the six
  `desk_*_account*.png` captures are all in the archive.
  **NOT rebuilt for the 25 December build.** The archive described above is the 24 December build,
  made before `ClueMatcher.php` and `clue_lexicon.php` existed, so it carries the earlier
  word-for-word matching rule; no archive was found beside this folder when this entry was written
  on 25 December. Build it from the current tree and re-run the clean-extract check (expect
  1918 / 1918 on SQLite) before anything is submitted.
- **The direction of verification on a lost report needs the supervisor's confirmation.** We assume
  the finder supplies the clue and the owner answers it, because the alternative asks the owner to
  publish a secret about property they no longer control. It is the largest design decision of the
  final round and it is recorded as assumption 1 in
  `phase3-verification/docs/interaction-guide.md` §8, along with five more (the hourly response
  limit, administrators being able to view attachments, the 2 MB image cap, dismissed responses
  being kept rather than deleted, and the reported party not being notified).
- **No assertion renders a view.** Assertions do read view *source* — `test_account` group 7 proves
  the account page has a real form, no privilege control and no password input carrying a `value` —
  but nothing in the suite renders a page and then asserts on the result. Two defects of the
  interactive round (eight confirmation dialogues silently blocked by the content security policy,
  and two interface panels that rendered for nobody) and three of the My account round (the
  language-switch button carrying the wrong `lang`, a busy state that changed no word, and a CSS
  selector that skipped one help line) passed every suite and were found by looking at the page.
  The gap, and the exact next step for closing it, is Chapter 7 §7.7.4. It is a real hole in the
  test strategy, not a nice-to-have.
- ~~**There is no dedicated "my account" page.**~~ **Closed — see the My account round above
  (FR-38).** The gap was reported rather than disguised for one round: the identity chip in the
  top bar pointed at *My reports*, which was the nearest real route. The page now exists, and it
  is close to what that entry predicted it would be — the display name, the university address
  read-only (changing it needs the same ownership verification as registration), the interface
  language — plus the two things the prediction missed: a **password change**, which the project
  had no way to do at all, and the **recent account activity** list.
- **The password visibility control is new, not reused.** The brief says to reuse the project's
  accessible password control; the project had none, so one was built. It is a real `<button>`
  in the markup rather than one added by script, so without JavaScript the field simply stays a
  password field. It is now used on four fields across two pages — registration and the three on
  My account — all from the same `app.js` binding.
- **The client-side email check mirrors the server rule and nothing enforces that they agree.**
  The server is authoritative and is the one under test. A drift would show as a field the
  browser flags and the server accepts, or the reverse — annoying, not unsafe.
- **`fresh_db()` has no mutual exclusion on MySQL.** Two test runs pointed at the same
  `TEST_DB_DSN` drop and rebuild the same schema concurrently, and the loser dies with *"table
  `users` already exists"*. It bit a real run during the desktop round. Not a product defect — the
  schema is idempotent and was verified to reload cleanly three times in a row — but anybody
  running the suite twice at once needs a database each.
- **One browser engine, and no visual-regression baseline.** Every real-browser check this project
  has run drove **Chromium**. Firefox and Safari have never been driven, and the right-to-left
  layout — one stylesheet in logical properties, one grid that follows the document direction — is
  exactly the kind of thing engines disagree about. The sweep also checks *properties* (horizontal
  overflow, one `<h1>` per page, labelled controls, `lang`/`dir`, console errors), never appearance:
  no baseline image is stored, so a layout that silently moves is caught only by somebody looking at
  the screenshots, which is how three of the My account round's defects were found.
- After inserting the replacement pages and Chapters 6–8 into Word, **regenerate the Table of
  Contents, List of Figures and List of Tables** (select all, then F9). The original report's lists do
  not use one consistent page-numbering basis.
