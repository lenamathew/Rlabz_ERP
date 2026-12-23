# RLabZ ERP – Railway + Vercel deployment

Branch: `deploy/railway-vercel` on the personal fork `lenamathew/Rlabz_ERP`
(never pushed to `ann-jo-mathew/Rlabz_ERP`).

| Part | Where | Notes |
|---|---|---|
| Frontend (Vite) | Vercel, Root Directory `frontend` | `frontend/vercel.json` already present |
| Backend (Laravel 9) | Railway service, Root Directory `backend` | `backend/railway.json`; auto-deploys on push to this branch |
| Database | Railway MySQL (9.7.4) | Filled from `db_backups/rlabz_erp_2026-12-22.sql` (51 tables, 495 rows) |

Nothing in this folder contains passwords, keys or tokens.

## What is in this folder

| File | Purpose |
|---|---|
| `scripts/production_import.sh` | The whole database procedure as separate, guarded steps (see below). |
| `scripts/verify_database.php` | Read-only checks: `--stage=empty`, `--stage=imported`, `--stage=migrated`. Exit code 0 = pass. |
| `scripts/build_manifest.php` | Rebuilds `expected/manifest.json` from the local source database (read-only). |
| `scripts/lib_fingerprint.php` | Order-independent table fingerprints used by the two scripts above. |
| `scripts/create_hosted_account.php` | Creates one new coordinator/developer login. Never changes existing accounts. |
| `sql/01_option_b_mark_brand_kit_migration.sql` | Records the brand-kit column drop as already run, so the column and its data are kept. Idempotent. |
| `expected/manifest.json` | Expected state of the backup: per-table row counts, column lists and content fingerprints, the 4 brand-kit values, a reference timestamp. Contains no row data apart from those. |

## Decisions already taken (and why)

1. **No migrations on start-up.** `railway.json` only runs `storage:link` and `artisan serve`. Migrations are run once, deliberately, by `production_import.sh migrate`.
2. **Option B for the brand kits.** Migration `2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table` would delete `design_brand_kits.associated_projects` (the only record of which projects each kit belongs to). It is recorded as run instead of being executed. Undo: `DELETE FROM migrations WHERE migration = '2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table';`
3. **`DB_TIMEZONE=+05:30` on Railway.** MySQL stores TIMESTAMPs in UTC and shows them in the session time zone. XAMPP runs in IST, Railway in UTC; without this setting every existing date would show 5 h 30 min earlier. Tested: 659/659 date values and the coordinator API match XAMPP.
4. **Access lock.** `DEMO_ALLOWED_LOGIN_EMAILS` (allowlist) + `ALLOW_PUBLIC_REGISTRATION=false`. 20 of the 24 existing accounts use passwords that are public in the repository, so only new hosted-only accounts are allowed to log in online. ⚠️ An **empty or missing** `DEMO_ALLOWED_LOGIN_EMAILS` means **no restriction** – always verify that an existing account gets HTTP 403.
5. **Demo developer permissions** are limited to viewing/approving projects (no `admin.manage_users`).
6. **Import uses the MySQL 9.7.4 client inside the local Docker container** `rlabz-mysql97-rehearsal`: the XAMPP (MariaDB 10.4) client cannot log in to MySQL 9.

## Railway backend service variables

Set in Railway → backend service → Variables. Values in `<…>` are filled in by you; secrets are never written into files or chat.

| Variable | Value |
|---|---|
| `APP_NAME` | `RLabZ ERP` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | `<new key: run "php artisan key:generate --show" locally and paste it only into Railway>` (also signs login tokens) |
| `APP_URL` | `https://<backend>.up.railway.app` |
| `LOG_CHANNEL` | `stderr` |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST` | `${{MySQL.MYSQLHOST}}` |
| `DB_PORT` | `${{MySQL.MYSQLPORT}}` |
| `DB_DATABASE` | `${{MySQL.MYSQLDATABASE}}` |
| `DB_USERNAME` | `${{MySQL.MYSQLUSER}}` |
| `DB_PASSWORD` | `${{MySQL.MYSQLPASSWORD}}` |
| `DB_TIMEZONE` | `+05:30` |
| `CACHE_DRIVER` / `SESSION_DRIVER` | `file` / `file` |
| `QUEUE_CONNECTION` | `sync` |
| `CORS_ALLOWED_ORIGINS` | `https://<frontend>.vercel.app` (no trailing slash; comma-separate several) |
| `DEMO_ALLOWED_LOGIN_EMAILS` | `<teacher>@rajagiri.edu,<you>@rajagiri.edu,<developer>@rajagiri.edu` |
| `ALLOW_PUBLIC_REGISTRATION` | `false` |

(`${{MySQL.…}}` assumes the database service is named `MySQL`; use its actual name.)

Volume: attach one volume to the backend service at `/app/storage/app/public` (uploaded files and profile photos).

## Vercel project settings

- Root Directory: `frontend` (build settings come from `frontend/vercel.json`).
- Environment variable `VITE_API_URL` = `https://<backend>.up.railway.app` – **without** `/api` (the app appends it). It is baked in at build time: redeploy after changing it.

## Production database procedure

Prerequisites: Docker Desktop running with container `rlabz-mysql97-rehearsal`; a Railway MySQL service with **public networking** enabled.

Create a local file **outside the repository**, e.g. `D:\RLabz\railway-target.env`, from the MySQL service's *Connect → Public network* values:

```
TARGET_HOST=<public proxy host>
TARGET_PORT=<public proxy port>
TARGET_DB=railway
TARGET_USER=root
TARGET_PASSWORD=<password>
```

Then, from the repository root in Git Bash (`PHP_BIN=/c/xampp/php/php.exe`), run **one step at a time**; each step stops on the first problem:

| # | Command (`bash deploy/scripts/production_import.sh <env> <step>`) | Writes? | Expected result |
|---|---|---|---|
| 1 | `check` | no | MySQL 9.x, `Target database is empty` PASS |
| 2 | `import` | yes – loads the backup | refuses unless backup fingerprint is `1b879b9e942dacd5…` and target is empty |
| 3 | `verify1` | no | 11/11 PASS: 51 tables, 495 rows, identical content, 103 FKs, brand kits, timestamp |
| 4 | `BACKUP_LABEL=post-import … backup` | local file only | dump in `db_backups/` (rollback point) |
| 5 | `optionb` | 1 row in `migrations` | row for the brand-kit migration, next batch |
| 6 | `migrate` | yes – 10 migrations | refuses unless exactly the 10 rehearsed migrations are pending, Laravel points at the target and `marketing_expenses` is empty |
| 7 | `verify2` | no | all PASS; 4 new tables; 110 FKs |
| 8 | `BACKUP_LABEL=post-migrations … backup` | local file only | dump in `db_backups/` |

Then create the hosted-only accounts (you type the password privately into your own terminal):

```bash
set -a; source <(tr -d '\r' < /d/RLabz/railway-target.env); set +a
export DB_HOST=$TARGET_HOST DB_PORT=$TARGET_PORT DB_DATABASE=$TARGET_DB DB_USERNAME=$TARGET_USER DB_PASSWORD=$TARGET_PASSWORD DB_TIMEZONE=+05:30
read -rs HOSTED_ACCOUNT_PASSWORD; export HOSTED_ACCOUNT_PASSWORD
/c/xampp/php/php.exe deploy/scripts/create_hosted_account.php --email=<address> --name="<Full Name>" --role=coordinator
unset HOSTED_ACCOUNT_PASSWORD
```

Finally set `DEMO_ALLOWED_LOGIN_EMAILS` to the new addresses and redeploy the backend.
Optional: the backup references one existing profile photo; until that file is copied into the volume, that user's avatar simply shows as missing.

## Post-deployment checks

1. `GET https://<backend>/api/health` → `{"status":"ok"}` (does **not** test the database).
2. Log in on the Vercel site with each hosted account → lands on its dashboard.
3. An existing account (e.g. the old coordinator) → **403** "restricted to authorised accounts".
4. Registration → 403.
5. Coordinator → Projects: 28 projects; project 21 shows created 2026-11-17 17:46 (same as local).
6. Coordinator creates a proposal → developer accepts it → coordinator sees "accepted".
7. Brand kits show their linked projects.

## Rollback plan

| Situation | Action |
|---|---|
| Import fails part-way | Target held no data before: drop the partially imported tables in the Railway database and repeat from step 1 (needs approval). |
| Migration step fails or verify2 fails | Restore the **post-import** dump (step 4) into an emptied Railway database, investigate locally on the container before retrying. |
| Bad backend release | Railway → Deployments → redeploy the previous successful deployment (or `git revert` on this branch and push). Code changes never touch the database. |
| Bad frontend release | Vercel → Deployments → *Instant Rollback* to the previous deployment. |
| Unwanted logins | Set `DEMO_ALLOWED_LOGIN_EMAILS` to a single address you control (never empty), redeploy. |
| Take everything offline | Remove the public domains of the backend/frontend in Railway/Vercel. Data stays in the Railway database. |

The original `db_backups/rlabz_erp_2026-12-22.sql` and the local XAMPP database are never modified by any step.

## Evidence (local rehearsal, 2026-12-23, MySQL 9.7.4 in Docker)

- Import of the backup: exit 0, no errors; 261 deprecation warnings only (int display width, utf8mb3 alias/collation, unsigned decimal).
- 51/51 tables, 495/495 rows, every value identical to XAMPP (content fingerprints), 103 FKs, 0 orphans, 191 indexes, identical AUTO_INCREMENT values.
- Option B + 10 migrations: all DONE; afterwards every original row/column still identical (renamed `marketing_budget` → `design_payroll_budget` values kept), 4 new tables, 110 FKs, 0 orphans.
- Full dress rehearsal of `production_import.sh` (steps 1–8) on a fresh empty database: all PASS; guards refuse a second import, a second migrate run and an unreachable/wrong target.
- PHPUnit on a migrated MySQL 9.7.4 copy: 174 tests – 172 passed, 1 skipped (no suitable test data), 2 failed: both are the known missing `design_work_logs` table (Design module, pre-existing, out of scope).
- Coordinator HTTP smoke test: 19/19; hosted-account flow (allowlist, registration off, coordinator proposal → developer accept): 10/10.

## Known issues (not deployment blockers, intentionally unchanged)

- Design module: `design_work_logs` table is used but never created by a migration → some Design views return 500.
- Projects with identical `created_at` (the 16 imported projects 21–36) are listed in an engine-dependent order (MySQL vs MariaDB); data is identical.
- `TrustProxies` is unchanged: behind Railway's proxy all clients may share one rate-limit bucket (60 requests/min). To be revisited once Railway's proxy addresses are observed.
- `/api/health` does not check the database.
- `php artisan serve` is single-process: fine for a demo, not for heavy traffic.
