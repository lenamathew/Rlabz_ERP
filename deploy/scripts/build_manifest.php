<?php
/**
 * Builds deploy/expected/manifest.json from the SOURCE database (READ-ONLY).
 * The manifest records, for every table: row count, original column list and a content
 * fingerprint (sha256 over every row, values read with session time_zone = +00:00 so
 * TIMESTAMPs compare as stored UTC instants). It contains NO row data, except the four
 * brand-kit associated_projects values and two reference timestamps used as spot checks.
 *
 * Usage (credentials via environment variables, never as arguments):
 *   SRC_HOST=127.0.0.1 SRC_PORT=3306 SRC_DB=rlabz_erp SRC_USER=... SRC_PASSWORD=... \
 *   php deploy/scripts/build_manifest.php deploy/expected/manifest.json
 */
$out = $argv[1] ?? die("usage: php build_manifest.php <out.json>\n");
$e = fn($k, $d = null) => getenv($k) !== false ? getenv($k) : $d;
$db = $e('SRC_DB', 'rlabz_erp');
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $e('SRC_HOST', '127.0.0.1'), $e('SRC_PORT', '3306'), $db),
    $e('SRC_USER', 'root'), $e('SRC_PASSWORD', ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true, PDO::ATTR_STRINGIFY_FETCHES => true]);
$pdo->exec("SET SESSION TRANSACTION READ ONLY");
$pdo->exec("SET time_zone = '+00:00'");
require __DIR__ . '/lib_fingerprint.php';

$tables = $pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = " . $pdo->quote($db) . " AND table_type = 'BASE TABLE' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$m = ['source' => ['database' => $db, 'server' => $pdo->query('SELECT VERSION()')->fetchColumn(), 'built_at_utc' => gmdate('c')], 'tables' => []];
foreach ($tables as $t) {
    $cols = $pdo->query("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = " . $pdo->quote($db) . " AND table_name = " . $pdo->quote($t) . " ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
    $m['tables'][$t] = ['rows' => (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(), 'columns' => $cols, 'fingerprint' => table_fingerprint($pdo, $t, $cols)];
}
$m['foreign_keys'] = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.key_column_usage WHERE table_schema = " . $pdo->quote($db) . " AND referenced_table_name IS NOT NULL")->fetchColumn();
$m['migrations'] = ['rows' => (int)$pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn(), 'max_id' => (int)$pdo->query('SELECT MAX(id) FROM migrations')->fetchColumn(), 'max_batch' => (int)$pdo->query('SELECT MAX(batch) FROM migrations')->fetchColumn()];
$m['brand_kits'] = $pdo->query('SELECT id, associated_projects FROM design_brand_kits ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
// Reference timestamps as stored (UTC) and as the app shows them locally (+05:30).
$ref = $pdo->query('SELECT id, created_at FROM audit_logs ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$pdo->exec("SET time_zone = '+05:30'");
$ref['created_at_ist'] = $pdo->query('SELECT created_at FROM audit_logs WHERE id = ' . (int)$ref['id'])->fetchColumn();
$m['reference_timestamp'] = ['table' => 'audit_logs', 'id' => (int)$ref['id'], 'utc' => $ref['created_at'], 'ist' => $ref['created_at_ist']];
file_put_contents($out, json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
printf("manifest: %d tables, %d rows, %d foreign keys -> %s\n", count($m['tables']), array_sum(array_column($m['tables'], 'rows')), $m['foreign_keys'], $out);
