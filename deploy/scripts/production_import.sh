#!/usr/bin/env bash
# Step-by-step, guarded import of the 2026-12-22 backup into a target MySQL database
# (Railway in production; a scratch database in the local rehearsal container for dress rehearsals).
#
#   bash deploy/scripts/production_import.sh <target.env> <step>
#
# Steps (run in this order; each one stops on the first problem):
#   check     read-only: connect, show server version, require an EMPTY database
#   import    import the backup (original file is only read)
#   verify1   read-only: verify the import against deploy/expected/manifest.json
#   backup    dump the target to db_backups/ (or BACKUP_DIR; label via BACKUP_LABEL)
#   optionb   record the brand-kit column drop as already run (keeps associated_projects)
#   migrate   php artisan migrate --force (only if exactly the 10 expected migrations are pending)
#   verify2   read-only: verify every original row survived the migrations
#
# Rollback steps (only after explicit approval):
#   reset     DESTRUCTIVE: drop every table in the target database. Refuses unless
#             CONFIRM_RESET="<TARGET_DB>@<TARGET_HOST>" is set exactly. Take a `backup` first.
#   restore   load a dump (RESTORE_FILE=path) into the target; refuses unless the target is empty
#             and the dump is complete. Use the post-import dump, then repeat optionb/migrate/verify2.
#
# <target.env> is a local file that is NEVER committed (keep it outside the repository). It holds:
#   TARGET_HOST=...  TARGET_PORT=...  TARGET_DB=...  TARGET_USER=...  TARGET_PASSWORD=...
# Optional when the MySQL client container reaches the server at a different address than this PC:
#   TARGET_HOST_FROM_CONTAINER=...  TARGET_PORT_FROM_CONTAINER=...
# The password is passed only through environment variables and is never printed.
#
# The MySQL 9.7.4 command-line client inside the container `rlabz-mysql97-rehearsal` is used for
# import/backup, because the local XAMPP (MariaDB 10.4) client cannot authenticate to MySQL 9.
set -euo pipefail

ENV_FILE="${1:?usage: production_import.sh <target.env> <step>}"
STEP="${2:?usage: production_import.sh <target.env> <step>}"
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BACKUP_FILE="$REPO/db_backups/rlabz_erp_2026-12-22.sql"
BACKUP_SHA256_PREFIX="1b879b9e942dacd5"
CONTAINER="${MYSQL_CLIENT_CONTAINER:-rlabz-mysql97-rehearsal}"
PHP="${PHP_BIN:-php}"
BRAND_KIT_MIGRATION="2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table"
EXPECTED_PENDING="2026_12_05_000001_create_design_budget_allocations_table
2026_12_05_000002_create_design_rates_table
2026_12_05_000003_create_design_rate_histories_table
2026_12_05_000004_create_design_payments_table
2026_12_08_000001_add_next_plan_and_challenges_to_student_reports_table
2026_12_08_000002_add_phase2_performance_indexes
2026_12_13_000001_rename_marketing_budget_and_clear_marketing_expenses
2026_12_13_000002_add_project_id_to_design_payments_table
2026_12_14_000001_add_external_design_fields_to_invoices_table
2026_12_14_000002_add_design_ticket_id_to_design_payments_table"

# Load the target settings without echoing them.
set -a; # shellcheck disable=SC1090
source <(tr -d '\r' < "$ENV_FILE"); set +a
: "${TARGET_HOST:?missing in env file}" "${TARGET_PORT:?}" "${TARGET_DB:?}" "${TARGET_USER:?}" "${TARGET_PASSWORD:?}"
CHOST="${TARGET_HOST_FROM_CONTAINER:-$TARGET_HOST}"
CPORT="${TARGET_PORT_FROM_CONTAINER:-$TARGET_PORT}"
export MYSQL_PWD="$TARGET_PASSWORD"
# Same target for the PHP scripts and Laravel (DB_TIMEZONE so timestamps behave as on XAMPP).
export DB_CONNECTION=mysql DB_HOST="$TARGET_HOST" DB_PORT="$TARGET_PORT" DB_DATABASE="$TARGET_DB" \
       DB_USERNAME="$TARGET_USER" DB_PASSWORD="$TARGET_PASSWORD" DB_TIMEZONE="${DB_TIMEZONE:-+05:30}"
unset MYSQLHOST MYSQLPORT MYSQLDATABASE MYSQLUSER MYSQLPASSWORD

mysql_client() { MSYS_NO_PATHCONV=1 docker exec -i -e MYSQL_PWD "$CONTAINER" mysql -h "$CHOST" -P "$CPORT" -u "$TARGET_USER" "$@"; }
say() { printf '\n== %s\n' "$*"; }

case "$STEP" in
  check)
    say "Target: database '$TARGET_DB' at $TARGET_HOST:$TARGET_PORT (user and password hidden)"
    mysql_client -N -e "SELECT CONCAT('server ', VERSION(), ', global time_zone ', @@global.time_zone)" "$TARGET_DB"
    "$PHP" "$REPO/deploy/scripts/verify_database.php" --stage=empty
    ;;
  import)
    actual="$(sha256sum "$BACKUP_FILE" | cut -c1-16)"
    [ "$actual" = "$BACKUP_SHA256_PREFIX" ] || { echo "ABORT: backup fingerprint $actual is not the approved $BACKUP_SHA256_PREFIX"; exit 1; }
    "$PHP" "$REPO/deploy/scripts/verify_database.php" --stage=empty >/dev/null || { echo "ABORT: target database is not empty"; exit 1; }
    say "Importing $(basename "$BACKUP_FILE") into '$TARGET_DB' (original file is only read)"
    start=$(date +%s)
    mysql_client --default-character-set=utf8mb4 "$TARGET_DB" < "$BACKUP_FILE"
    echo "import finished in $(( $(date +%s) - start ))s"
    ;;
  verify1)
    "$PHP" "$REPO/deploy/scripts/verify_database.php" --stage=imported
    ;;
  backup)
    out="${BACKUP_DIR:-$REPO/db_backups}/${TARGET_DB}_${BACKUP_LABEL:-snapshot}_$(date +%Y-%m-%d_%H%M%S).sql"
    [ -e "$out" ] && { echo "ABORT: $out exists"; exit 1; }
    say "Dumping '$TARGET_DB' to $out"
    MSYS_NO_PATHCONV=1 docker exec -e MYSQL_PWD "$CONTAINER" mysqldump -h "$CHOST" -P "$CPORT" -u "$TARGET_USER" \
      --single-transaction --set-gtid-purged=OFF --no-tablespaces --routines --triggers "$TARGET_DB" > "$out"
    tail -1 "$out" | grep -q "Dump completed" || { echo "ABORT: dump incomplete"; exit 1; }
    echo "$(wc -c < "$out") bytes, sha256 $(sha256sum "$out" | cut -c1-16)"
    ;;
  optionb)
    say "Recording $BRAND_KIT_MIGRATION as already run (idempotent)"
    mysql_client "$TARGET_DB" < "$REPO/deploy/sql/01_option_b_mark_brand_kit_migration.sql"
    ;;
  migrate)
    cd "$REPO/backend"
    guard="$("$PHP" artisan tinker --execute="echo DB::getDatabaseName().'@'.config('database.connections.mysql.host').'@'.config('database.connections.mysql.port');" 2>/dev/null | tail -1 || true)"
    [ "$guard" = "$TARGET_DB@$TARGET_HOST@$TARGET_PORT" ] || { echo "ABORT: Laravel is connected to '$guard', not the target"; exit 1; }
    status_out="$("$PHP" artisan migrate:status 2>&1)" || { echo "ABORT: cannot read migration status from the target:"; echo "$status_out" | tail -3; exit 1; }
    pending="$(echo "$status_out" | sed 's/\x1b\[[0-9;]*m//g' | grep -E 'Pending' | awk '{print $1}' || true)"
    [ "$pending" = "$EXPECTED_PENDING" ] || { echo "ABORT: pending migrations are not exactly the 10 rehearsed ones (found: ${pending:-none}). Was Option B run? Were they already applied?"; exit 1; }
    marketing_rows="$(mysql_client -N -e 'SELECT COUNT(*) FROM marketing_expenses' "$TARGET_DB")"
    [ "$marketing_rows" = "0" ] || { echo "ABORT: marketing_expenses has $marketing_rows rows; a pending migration would empty it"; exit 1; }
    say "Running the 10 rehearsed migrations on '$TARGET_DB'"
    "$PHP" artisan migrate --force
    left="$("$PHP" artisan migrate:status | grep -c Pending || true)"
    echo "pending after: $left"; [ "$left" = "0" ]
    ;;
  verify2)
    "$PHP" "$REPO/deploy/scripts/verify_database.php" --stage=migrated
    ;;
  reset)
    [ "${CONFIRM_RESET:-}" = "$TARGET_DB@$TARGET_HOST" ] || { echo "ABORT: set CONFIRM_RESET=\"$TARGET_DB@$TARGET_HOST\" to confirm dropping every table in this database"; exit 1; }
    tables="$(mysql_client -N -e "SET SESSION group_concat_max_len = 1000000; SELECT GROUP_CONCAT(CONCAT('\`', table_name, '\`')) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'" "$TARGET_DB")"
    if [ "$tables" = "NULL" ] || [ -z "$tables" ]; then echo "Nothing to drop: database is already empty."; exit 0; fi
    say "Dropping $(echo "$tables" | tr ',' '\n' | wc -l) tables in '$TARGET_DB'"
    mysql_client -e "SET FOREIGN_KEY_CHECKS = 0; DROP TABLE $tables; SET FOREIGN_KEY_CHECKS = 1;" "$TARGET_DB"
    "$PHP" "$REPO/deploy/scripts/verify_database.php" --stage=empty
    ;;
  restore)
    : "${RESTORE_FILE:?set RESTORE_FILE to the dump to restore}"
    [ -f "$RESTORE_FILE" ] || { echo "ABORT: $RESTORE_FILE not found"; exit 1; }
    tail -1 "$RESTORE_FILE" | grep -q "Dump completed" || { echo "ABORT: $RESTORE_FILE is not a complete dump"; exit 1; }
    "$PHP" "$REPO/deploy/scripts/verify_database.php" --stage=empty >/dev/null || { echo "ABORT: target database is not empty (run reset first, after approval)"; exit 1; }
    say "Restoring $(basename "$RESTORE_FILE") ($(sha256sum "$RESTORE_FILE" | cut -c1-16)) into '$TARGET_DB'"
    mysql_client --default-character-set=utf8mb4 "$TARGET_DB" < "$RESTORE_FILE"
    echo "restore finished"
    ;;
  *)
    echo "unknown step: $STEP"; exit 2 ;;
esac
