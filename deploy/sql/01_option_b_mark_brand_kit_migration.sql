-- Option B: keep design_brand_kits.associated_projects (and its data) on the deployed copy.
--
-- Migration 2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table would
-- DROP the column design_brand_kits.associated_projects, which holds the only record of which
-- projects each brand kit belongs to. This statement records that migration as already run,
-- so `php artisan migrate` skips it and the column and its values are kept.
--
-- * Touches ONLY the `migrations` table (at most one INSERT). No application data is changed.
-- * Idempotent: running it again inserts nothing (tested 3x on MySQL 9.7.4).
-- * Reversible: DELETE FROM migrations WHERE migration =
--     '2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table';
-- * Must run AFTER importing the backup and BEFORE `php artisan migrate --force`.

INSERT INTO migrations (migration, batch)
SELECT n.migration, n.batch
FROM (
    SELECT '2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table' AS migration,
           COALESCE(MAX(batch), 0) + 1 AS batch
    FROM migrations
) AS n
WHERE NOT EXISTS (
    SELECT 1 FROM (SELECT migration FROM migrations) AS m
    WHERE m.migration = n.migration
);

SELECT id, migration, batch
FROM migrations
WHERE migration = '2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table';
