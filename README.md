# Campus Lost & Found — Middle East University

A privacy-aware lost-and-found web application for MEU, built as a Software Engineering graduation
project. People report lost and found items, search in **English or Arabic**, prove an item is theirs
through **blind ownership matching**, chat privately with the verified counterpart, and hand the item
over **through MEU Campus Security**.

## What is in this repository
```
deliverables/
  app/              the working application (PHP 8, MySQL or SQLite, Bootstrap 5)
    README.md       full developer guide: install, configuration, tests, structure, security
    public/         front controller (index.php), CSS, JavaScript, Bootstrap
    src/            controllers, services, views, language files (en.php, ar.php), search
    sql/            database schema (MySQL and SQLite) and demo seed data
    tests/          14 automated test suites
    tools/          database setup and migration scripts
  presentation/     MEU-Campus-Lost-and-Found.pptx — the 19-slide project presentation
  Start_MEU.sh      one-file launcher for the local demo
  PROJECT_STATE.md  progress log of the project, round by round
```
The design documents, verification material and report chapters that `PROJECT_STATE.md` and
`app/README.md` mention (`phase1-design/`, `phase3-verification/`, `report-chapters/`) are kept by
the team and are not part of this repository.

## Main features
- **Reports and search** — Lost and Found reports with categories and 16 approved campus locations;
  bilingual search that tolerates typing slips.
- **Blind ownership matching** — the finder records a private detail that is never shown. The owner
  describes the item naturally, in Arabic, English or both; the system checks the description
  against the private detail without revealing it. Wrong details, guess lists and text copied from
  the public listing are refused. Five attempts per claimant.
- **Private chat** — only between the finder and a verified owner.
- **Supervised handover** — Campus Security receives the item, checks the claimant's ID and records
  the release; both sides confirm within one hour.
- **Four roles** — student, staff, Campus Security, administrator.
- **Two languages** — 724 interface strings in English and Arabic, with full right-to-left layout.

## Languages and tools
PHP 8.3 (no framework) · SQL through PDO (MySQL 8 in production, SQLite for the demo) · HTML5 · CSS3 ·
vanilla JavaScript · Bootstrap 5.3.3, served by the application itself.

## Install PHP first
The application needs **PHP 8 on the command line (CLI)**; it was developed with **PHP 8.3**.
Nothing else has to be installed for the demo, because the SQLite database is built into PHP.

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

Details and the extension check are in `app/README.md`, section 1.

## Run the demo
```bash
git clone https://github.com/lojin26/deliverables.git
cd deliverables/app
cp .env.example .env
php tools/init_sqlite_db.php      # builds data/app.sqlite from the schema and the seed data
php tests/run_all.php             # 1918 / 1918 assertions, 14 suites
php -S 127.0.0.1:8000 -t public   # starts the server and blocks — run it last
```
Then open <http://127.0.0.1:8000/index.php?r=login>.

Or use the launcher from the repository's top folder: `bash Start_MEU.sh` (macOS, Linux) or
`php Start_MEU.sh` (Windows). `bash Start_MEU.sh --check` checks PHP and the paths without changing
anything.

### Demo accounts
All seeded accounts use the demo password `Passw0rd!`. These are sample accounts for the local demo
only.

| Role | Email |
|---|---|
| Administrator | `admin@meu.edu.jo` |
| Student (claimant in the demo) | `lina.a@meu.edu.jo` |
| Student (finder in the demo) | `omar.b@meu.edu.jo` |

The full list is in `app/README.md`, section 4.

### Try blind matching
1. Sign in as `omar.b@meu.edu.jo` and create a **Found** report titled "Phone" with the private
   detail `apple iphone 15 pro max 256G RED`.
2. Sign in as `lina.a@meu.edu.jo`, open that report, choose **This Might Be Mine**.
3. Answer `iphon 15 max red` or `ايفون ١٥ برو ماكس احمر` — ownership is verified.
   Answers such as `iphone`, `iPhone 14 Pro Max 256GB red` or `iPhone 15 Pro Max 256GB blue` are
   refused, and the page never says which part was wrong.

## Tests
`php tests/run_all.php` (from `app/`) prints **1918 passed, 0 failed across 14 suites** on SQLite with
PHP 8.3. The run fails if a suite's assertion count changes without the expected count being
updated. This build has been run on SQLite only.

## Not in the repository
`app/.env` (local settings), `app/data/app.sqlite` (the generated database) and uploaded images are
excluded by `.gitignore`. They are created on your machine by the steps above.
