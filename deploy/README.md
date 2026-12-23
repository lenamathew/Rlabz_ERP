# RLabZ ERP – Railway + Vercel deployment

Branch: `deploy/railway-vercel` on the personal fork `lenamathew/Rlabz_ERP`
(never pushed to `ann-jo-mathew/Rlabz_ERP`).

| Part | Where | Status (2026-12-23) |
|---|---|---|
| Backend (Laravel 9) | Railway project **Rlabz-ERP-Deployment**, service **Rlabz_ERP**, Root Directory `backend`, URL `https://rlabzerp-production-1793a53b.up.railway.app` | Live, auto-deploys every push. Variables not set yet (no `APP_KEY`, default `APP_NAME`): authentication answers 503 until `APP_KEY` is set. |
| Database | Railway MySQL 9.x | Not imported yet. |
| Frontend (Vite) | Vercel project **rlabz-erp** (scope `lenamatjames-6790`), Root Directory `frontend` | Connected; builds every commit successfully. All its URLs are behind Vercel Authentication (not public). |

Nothing in this folder contains passwords, keys or tokens.

## Files

| File | Purpose |
|---|---|
| `railway/backend-variables.env` | Backend variables to paste into Railway's *Raw Editor* (placeholders only, no secrets). |
| `scripts/new_app_key.sh` | Generates `APP_KEY` straight onto the Windows clipboard, never displayed; `--clear` wipes the clipboard. |
| `scripts/check_emails_in_backup.php` | Read-only: do proposed demo e-mails already exist as accounts in the backup? |
| `scripts/production_import.sh` | The database procedure as separate, guarded steps (table below). |
| `scripts/verify_database.php` | Read-only checks: `--stage=empty`, `--stage=imported`, `--stage=migrated`. Exit 0 = pass. |
| `scripts/build_manifest.php`, `scripts/lib_fingerprint.php`, `expected/manifest.json` | Expected state of the backup (per-table row counts, column lists, content fingerprints, brand-kit values, a reference timestamp) and the code that builds/uses it. |
| `scripts/create_hosted_account.php` | Creates one new coordinator/developer login; never changes existing accounts; password only via an environment variable. |
| `sql/01_option_b_mark_brand_kit_migration.sql` | Records the brand-kit column drop as already run so the column and its data are kept. Idempotent. |

## Decisions (and why)

1. **No migrations on start-up.** `backend/railway.json` only runs `storage:link` and `artisan serve`.
2. **Option B for the brand kits.** Migration `2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table` would delete `design_brand_kits.associated_projects`, the only record of which projects each kit belongs to. It is recorded as run instead of executed. Undo: delete that row from `migrations`.
3. **`DB_TIMEZONE=+05:30`.** MySQL shows TIMESTAMPs in the session time zone; XAMPP runs in IST, Railway in UTC. Without it every existing date would display 5 h 30 min earlier.
4. **Login lock fails closed.** When `APP_ENV=production` **or the app runs on Railway** (Railway injects `RAILWAY_ENVIRONMENT_NAME`), logins are limited to `DEMO_ALLOWED_LOGIN_EMAILS` and registration is off unless explicitly enabled. An empty or forgotten allowlist therefore blocks everyone instead of opening the 20 accounts whose passwords are public. Locally nothing changes. Only `/api/auth/login`, `/api/auth/register` and `/api/health` are reachable without a token, so this lock covers all data.
5. **Demo developer permissions** are limited to viewing/approving projects (no user management).
6. **Database import uses the MySQL 9.7.4 client in the local Docker container** `rlabz-mysql97-rehearsal`; the XAMPP (MariaDB 10.4) client cannot log in to MySQL 9.
7. `APP_DEBUG=false` is mandatory: it also disables Laravel's debug routes (`/_ignition/*`).
8. **No authentication without `APP_KEY`.** Tokens are signed with `APP_KEY`; with a missing or short key, login and every token check return 503 instead of accepting tokens signed with an empty key.

## Order of operations (lock before data, data before frontend)

1. Backend code with the fail-closed lock is deployed (automatic on push).
2. Set the backend variables (`railway/backend-variables.env`, including the allowlist) and `APP_KEY`; Railway redeploys.
3. **[approval]** Import + Option B + migrations (procedure below).
4. Immediately check: an existing account → HTTP 403, registration → 403.
5. **[approval]** Create the hosted-only accounts.
6. **[approval]** Point the Vercel production deployment at the backend and make it reachable for the teacher.

## Railway

**Backend URL.** Railway → *Rlabz-ERP-Deployment* → service *Rlabz_ERP* → *Settings* → *Networking* → *Public Networking*. If no domain is listed, click *Generate Domain* (no port needed; the app listens on Railway's `$PORT`). Current domain: `rlabzerp-production-1793a53b.up.railway.app` (also shown in the GitHub commit status of each deployment). Check: `https://<domain>/api/health` → `{"status":"ok",...}` (this does not test the database).

**Variables.** Service → *Variables* → *Raw Editor*: paste `railway/backend-variables.env`, replace the three placeholders (backend domain, Vercel domain, three e-mails), *Update Variables*.

**APP_KEY** (never displayed or sent anywhere):

```bash
bash deploy/scripts/new_app_key.sh          # key is now on the clipboard
# Railway -> Variables -> New Variable -> name APP_KEY -> Ctrl+V -> Add
bash deploy/scripts/new_app_key.sh --clear  # wipe the clipboard
```

**Volume.** Attach one volume to the backend service at `/app/storage/app/public` (uploads, profile photos).

**Database access for the import.** MySQL service → *Settings* → *Networking* → enable the TCP proxy; its *Connect* tab shows the public host, port, user, password and database. Save them in a file **outside the repository**, e.g. `D:\RLabz\railway-target.env`:

```
TARGET_HOST=<public proxy host>
TARGET_PORT=<public proxy port>
TARGET_DB=railway
TARGET_USER=root
TARGET_PASSWORD=<password>
```

## Vercel

The project already builds every commit (clean `npm ci` + build of this branch verified; all 422 local imports have exact-case paths, so Linux builds behave like Windows). Remaining settings, in the Vercel project *rlabz-erp*:

1. *Settings → Environment Variables*: `VITE_API_URL` = `https://<backend-domain>.up.railway.app` (**without** `/api`) for Production (and Preview). It is baked in at build time → redeploy afterwards.
2. *Settings → Environments → Production → Branch Tracking*: production branch `deploy/railway-vercel` (the default `main` lacks the deployment fixes). Alternative without changing this: *Promote to Production* on the latest `deploy/railway-vercel` deployment.
3. *Settings → Deployment Protection*: currently all URLs require a Vercel login. To let the teacher in, either turn protection off for Production or share a protected link. This is the "expose the frontend" step.
4. The production domain shown under *Settings → Domains* goes into `CORS_ALLOWED_ORIGINS` on Railway.

Note: `https://rlabz-erp.vercel.app` is public but serves an **older** build (old Source options, hard-coded fallback login) pointing at a Railway backend that no longer exists. It is not built from this fork; it appears to be the earlier deployment by the original team.

## Production database procedure

Git Bash, repository root, `export PHP_BIN=/c/xampp/php/php.exe`, Docker Desktop running. One step at a time:
`bash deploy/scripts/production_import.sh /d/RLabz/railway-target.env <step>`

| # | Step | Writes? | Refuses when / expected result |
|---|---|---|---|
| 1 | `check` | no | target not empty → expect `Target database is empty` PASS, MySQL 9.x |
| 2 | `import` | loads the backup | backup fingerprint ≠ `1b879b9e942dacd5…` or target not empty |
| 3 | `verify1` | no | 11/11 PASS (51 tables, 495 rows, identical content, 103 FKs, brand kits, timestamp, 86 migrations) |
| 4 | `backup` with `BACKUP_LABEL=post-import` | local file in `db_backups/` | dump incomplete → this is the rollback point |
| 5 | `optionb` | 1 row in `migrations` | idempotent |
| 6 | `migrate` | 10 migrations | Laravel not pointing at the target, pending set ≠ the 10 rehearsed ones, `marketing_expenses` not empty |
| 7 | `verify2` | no | all PASS, 4 new tables, 110 FKs |
| 8 | `backup` with `BACKUP_LABEL=post-migrations` | local file | — |

Then create the accounts (you type each password privately; nothing is shown):

```bash
/c/xampp/php/php.exe deploy/scripts/check_emails_in_backup.php <e-mail 1> <e-mail 2> <e-mail 3>
set -a; source <(tr -d '\r' < /d/RLabz/railway-target.env); set +a
export DB_HOST=$TARGET_HOST DB_PORT=$TARGET_PORT DB_DATABASE=$TARGET_DB DB_USERNAME=$TARGET_USER DB_PASSWORD=$TARGET_PASSWORD DB_TIMEZONE=+05:30
read -rs HOSTED_ACCOUNT_PASSWORD; export HOSTED_ACCOUNT_PASSWORD
/c/xampp/php/php.exe deploy/scripts/create_hosted_account.php --email=<address> --name="<Full Name>" --role=coordinator   # or developer
unset HOSTED_ACCOUNT_PASSWORD
```

## Rollback plan

| Situation | Action |
|---|---|
| Import fails part-way, or `verify1` fails | `CONFIRM_RESET="<db>@<host>" … reset` (drops only this database's tables), fix the cause, start again at `check`. |
| `migrate` or `verify2` fails | `reset` as above, then `RESTORE_FILE=db_backups/<post-import dump> … restore`, `verify1`, investigate on the local container before retrying `optionb`/`migrate`. |
| Bad backend release | Railway → *Deployments* → redeploy the previous successful one (or `git revert` + push). Code releases never change the database. |
| Bad frontend release | Vercel → *Deployments* → *Instant Rollback*. |
| Unwanted logins | Remove addresses from `DEMO_ALLOWED_LOGIN_EMAILS` (an empty list blocks everyone in production), redeploy. |
| Take everything offline | Remove the public domain (Railway) / re-enable Deployment Protection (Vercel). Data stays. |

`reset`, `restore`, `import` and `migrate` against Railway each need explicit approval. Rehearsed end-to-end, including a full reset → restore → re-migrate drill.

## Post-deployment checks

1. `/api/health` → ok. 2. Each hosted account logs in on the Vercel site. 3. Existing account (e.g. the old coordinator) → 403. 4. Registration → 403. 5. Coordinator → Projects: 28 projects; project 21 created 2026-11-17 17:46. 6. Coordinator proposal → developer accepts → coordinator sees "accepted". 7. Brand kits show their projects.

## Evidence (local, MySQL 9.7.4 in Docker, 2026-12-23)

- Backup import: exit 0, no errors (deprecation warnings only). 51/51 tables, 495/495 rows, identical content, 103 FKs, 0 orphans.
- Option B + 10 migrations: every original row/column unchanged; 4 new tables; 110 FKs; 0 orphans.
- `production_import.sh`: two complete runs on fresh databases plus a reset → restore → re-migrate drill; all guards refused unsafe repeats, wrong targets, unconfirmed resets and restores into non-empty databases.
- PHPUnit on a migrated MySQL 9.7.4 copy: 177 tests – 174 passed, 1 skipped (no suitable test data), 2 failed (known missing `design_work_logs` table, Design module, out of scope).
- Production-mode HTTP checks: with no access variables every login and registration → 403, `/_ignition/*` → 404; with the Railway template values: lock, registration, time zone and CORS behave as intended.
- Coordinator API smoke test 19/19; hosted-account flow (allowlist, coordinator proposal → developer accept) 10/10; `APP_KEY` clipboard procedure validated (key accepted by Laravel, never shown).

## Known issues (not blockers, intentionally unchanged)

- Design module: `design_work_logs` table used but never created → some Design views return 500.
- The 16 imported projects (21–36) share one `created_at`, so their list order can differ from local.
- `TrustProxies` unchanged: behind Railway's proxy all clients may share one rate-limit bucket (60 requests/min). Revisit after observing Railway's proxy addresses.
- `/api/health` does not check the database; `php artisan serve` is single-process (fine for a demo).
