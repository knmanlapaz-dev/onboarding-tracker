# Onboarding Tracker

HR onboarding web app: PHP backend, JavaScript front end, Google Sheets as the database.

- **Dashboard**: in progress, starting this week, missing requirements, deployed this month, pipeline chart, needs attention, recent activity.
- **Applicants**: searchable, sortable list with stage, department, assigned-to and requirements filters.
- **Pipeline**: drag a card to move a person to another stage.
- **Profile**: details, 19-item requirements checklist, approvals and contract, full change history.
- **Sheet sync**: APPLICANTS is the master (one row per person, stable Applicant ID). Each save moves/updates the
  person's rows in RECRUITMENT, ONBOARDING, COMPLETE REQUIREMENTS, DIRECT EMPLOYEES 2026 and WITHDRAW, one row per tab, no duplicates.

Run locally (demo data): `php -S localhost:8080 -t public` then open http://localhost:8080
Tests: `php tests/run.php`
Deploy: see [DEPLOY.md](DEPLOY.md).

| Path | |
|---|---|
| `public/index.html`, `public/assets/` | The web page (JavaScript, CSS) |
| `public/api.php` | JSON API the page calls |
| `public/setup.php` | Owner setup: connection check, import, tab tidy-up |
| `src/GoogleSheets.php` | Google Sheets API client (service account, no libraries) |
| `src/Store.php` | APPLICANTS + HISTORY, save, import |
| `src/Sync.php` | Keeps the sheet tabs in line with APPLICANTS |
| `src/Config.php` | Stages, dropdowns, requirements, tab rules |
