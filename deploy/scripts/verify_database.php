<?php
/**
 * READ-ONLY verification of a deployed/rehearsal database against deploy/expected/manifest.json.
 *
 *   --stage=empty     before importing: the target database must contain no tables.
 *   --stage=imported  right after importing the backup (before Option B / migrations):
 *                     exact table list, exact row counts, identical content fingerprints.
 *   --stage=migrated  after Option B + `php artisan migrate --force`:
 *                     every ORIGINAL table, row and value still present and identical
 *                     (renamed column mapped), brand-kit column kept, new tables listed.
 *
 * Connection (environment variables, never arguments). Railway's MySQL variables are used
 * automatically when present: MYSQLHOST, MYSQLPORT, MYSQLDATABASE, MYSQLUSER, MYSQLPASSWORD.
 * Otherwise: DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD.
 *
 *   php deploy/scripts/verify_database.php --stage=migrated [--manifest=deploy/expected/manifest.json]
 *
 * Exit code 0 = all checks passed, 1 = at least one check failed.
 */
require __DIR__ . '/lib_fingerprint.php';
$opts = getopt('', ['stage:', 'manifest::']);
$stage = $opts['stage'] ?? '';
if (!in_array($stage, ['empty', 'imported', 'migrated'], true)) { fwrite(STDERR, "usage: --stage=empty|imported|migrated\n"); exit(2); }
$manifest = json_decode(file_get_contents($opts['manifest'] ?? __DIR__ . '/../expected/manifest.json'), true);
$e = function (array $keys, $default = null) { foreach ($keys as $k) { $v = getenv($k); if ($v !== false && $v !== '') return $v; } return $default; };
$db = $e(['MYSQLDATABASE', 'DB_DATABASE']);
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $e(['MYSQLHOST', 'DB_HOST'], '127.0.0.1'), $e(['MYSQLPORT', 'DB_PORT'], '3306'), $db),
    $e(['MYSQLUSER', 'DB_USERNAME'], 'root'), $e(['MYSQLPASSWORD', 'DB_PASSWORD'], ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true, PDO::ATTR_STRINGIFY_FETCHES => true]);
$pdo->exec("SET SESSION TRANSACTION READ ONLY");
$pdo->exec("SET time_zone = '+00:00'");
$q = fn($sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$fail = 0;
$check = function (bool $ok, string $label, string $detail = '') use (&$fail) {
    if (!$ok) $fail++;
    printf("[%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail !== '' ? " - $detail" : '');
};
// Columns renamed by pending migrations: table => [old name in manifest => new name after migrate].
$renamed = ['project_finances' => ['marketing_budget' => 'design_payroll_budget']];
$brandKitMigration = '2026_12_12_223000_drop_associated_projects_from_design_brand_kits_table';

echo "Database: $db on MySQL " . $pdo->query('SELECT VERSION()')->fetchColumn() . " | stage: $stage\n";
$tables = $pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
if ($stage === 'empty') {
    // Pre-import safety check: the backup starts with DROP TABLE IF EXISTS for its 51 tables,
    // so it must only ever be imported into an empty database.
    $check(count($tables) === 0, 'Target database is empty (safe to import)', count($tables) . ' table(s) found' . ($tables ? ': ' . implode(', ', array_slice($tables, 0, 10)) : ''));
    echo $fail ? "RESULT: NOT SAFE TO IMPORT\n" : "RESULT: ALL CHECKS PASSED\n";
    exit($fail ? 1 : 0);
}
$expected = array_keys($manifest['tables']);
$missing = array_values(array_diff($expected, $tables));
$extra = array_values(array_diff($tables, $expected));
$check(!$missing, 'All ' . count($expected) . ' original tables present', $missing ? 'missing: ' . implode(', ', $missing) : '');
if ($stage === 'imported') $check(!$extra, 'No unexpected tables', $extra ? implode(', ', $extra) : '');
else echo "[INFO] Tables added by migrations: " . ($extra ? implode(', ', $extra) : 'none') . "\n";

$totalExpected = $totalActual = 0; $countBad = []; $fpBad = [];
foreach ($manifest['tables'] as $t => $info) {
    if (!in_array($t, $tables, true)) continue;
    if ($t === 'migrations' && $stage === 'migrated') {
        // New rows are expected here; the original history rows must still be present unchanged.
        $n = (int)$pdo->query("SELECT COUNT(*) FROM migrations WHERE id <= {$manifest['migrations']['max_id']}")->fetchColumn();
        $totalExpected += $info['rows']; $totalActual += $n;
        if ($n !== $info['rows']) $countBad[] = "migrations (original history) expected {$info['rows']} got $n";
        $fp = table_fingerprint($pdo, 'migrations', $info['columns'], [], 'id <= ' . (int)$manifest['migrations']['max_id']);
        if ($fp !== $info['fingerprint']) $fpBad[] = 'migrations (original history)';
        continue;
    }
    $n = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    $totalExpected += $info['rows']; $totalActual += $n;
    if ($n !== $info['rows']) $countBad[] = "$t expected {$info['rows']} got $n";
    $select = [];
    foreach ($renamed[$t] ?? [] as $old => $new) {
        $have = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$t' AND column_name = '$new'")->fetchColumn();
        if ($have) $select[$old] = "`$new`";
    }
    if (table_fingerprint($pdo, $t, $info['columns'], $select) !== $info['fingerprint']) $fpBad[] = $t;
}
$check(!$countBad, "Row counts of original tables match ($totalActual of $totalExpected)", implode('; ', $countBad));
$check(!$fpBad, 'Content of every original table identical (every row, every original column)', $fpBad ? 'differs: ' . implode(', ', $fpBad) : '');

$fks = $q("SELECT table_name AS t, column_name AS c, referenced_table_name AS rt, referenced_column_name AS rc FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL");
$orphans = [];
foreach ($fks as $f) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM `{$f['t']}` x LEFT JOIN `{$f['rt']}` p ON x.`{$f['c']}` = p.`{$f['rc']}` WHERE x.`{$f['c']}` IS NOT NULL AND p.`{$f['rc']}` IS NULL")->fetchColumn();
    if ($n) $orphans[] = "{$f['t']}.{$f['c']}: $n";
}
$check($stage === 'migrated' ? count($fks) >= $manifest['foreign_keys'] : count($fks) === $manifest['foreign_keys'], 'Foreign keys present', count($fks) . ' (source had ' . $manifest['foreign_keys'] . ')');
$check(!$orphans, 'No orphan rows for any foreign key', implode('; ', $orphans));

$hasCol = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'design_brand_kits' AND column_name = 'associated_projects'")->fetchColumn();
$check($hasCol === 1, 'design_brand_kits.associated_projects column kept');
if ($hasCol) {
    $kits = $pdo->query('SELECT id, associated_projects FROM design_brand_kits ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $bad = [];
    foreach ($manifest['brand_kits'] as $id => $v) if (($kits[$id] ?? null) !== $v) $bad[] = "id $id expected $v got " . ($kits[$id] ?? 'missing');
    $check(!$bad, 'All ' . count($manifest['brand_kits']) . ' brand kits keep their associated_projects', $bad ? implode('; ', $bad) : json_encode($kits));
}

$invalidJson = [];
foreach ($q("SELECT tc.table_name AS t, cc.check_clause AS c FROM information_schema.check_constraints cc JOIN information_schema.table_constraints tc ON tc.constraint_schema = cc.constraint_schema AND tc.constraint_name = cc.constraint_name WHERE cc.constraint_schema = DATABASE()") as $c) {
    if (preg_match('/json_valid\(`([^`]+)`\)/i', $c['c'], $mm)) {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM `{$c['t']}` WHERE `{$mm[1]}` IS NOT NULL AND NOT JSON_VALID(`{$mm[1]}`)")->fetchColumn();
        if ($n) $invalidJson[] = "{$c['t']}.{$mm[1]}: $n";
    }
}
$check(!$invalidJson, 'All JSON columns hold valid JSON', implode('; ', $invalidJson));

$r = $manifest['reference_timestamp'];
$utc = $pdo->query("SELECT created_at FROM `{$r['table']}` WHERE id = {$r['id']}")->fetchColumn();
$pdo->exec("SET time_zone = '+05:30'");
$ist = $pdo->query("SELECT created_at FROM `{$r['table']}` WHERE id = {$r['id']}")->fetchColumn();
$pdo->exec("SET time_zone = '+00:00'");
$check($utc === $r['utc'] && $ist === $r['ist'], 'Reference timestamp intact', "{$r['table']} #{$r['id']}: UTC $utc, shown with DB_TIMEZONE=+05:30 as $ist (local app shows {$r['ist']})");

$mig = $pdo->query('SELECT COUNT(*) AS n, MAX(batch) AS b FROM migrations')->fetch(PDO::FETCH_ASSOC);
$marked = (int)$pdo->query("SELECT COUNT(*) FROM migrations WHERE migration = '$brandKitMigration'")->fetchColumn();
if ($stage === 'imported') {
    $check((int)$mig['n'] === $manifest['migrations']['rows'] && $marked === 0, 'Migration history exactly as in backup', "{$mig['n']} rows, last batch {$mig['b']}");
} else {
    $check($marked === 1, 'Brand-kit drop migration recorded exactly once (Option B)', "$marked row(s)");
    echo "[INFO] Migration history: {$mig['n']} rows, last batch {$mig['b']} (backup had {$manifest['migrations']['rows']})\n";
}
echo $fail ? "RESULT: $fail check(s) FAILED\n" : "RESULT: ALL CHECKS PASSED\n";
exit($fail ? 1 : 0);
