<?php
/**
 * Order-independent content fingerprint of one table over a given column list.
 * Each row is JSON-encoded (values as strings, NULL as null), rows are sorted, then hashed.
 * Verified to give identical results on MariaDB 10.4 and MySQL 9.7 for this schema when both
 * sessions use time_zone = '+00:00'.
 * $select may map a manifest column name to an expression (used for renamed columns);
 * $where optionally restricts the rows (trusted, script-internal SQL only).
 */
function table_fingerprint(PDO $pdo, string $table, array $columns, array $select = [], string $where = ''): string
{
    $list = implode(', ', array_map(fn($c) => ($select[$c] ?? "`$c`") . " AS `$c`", $columns));
    $lines = [];
    foreach ($pdo->query("SELECT $list FROM `$table`" . ($where !== '' ? " WHERE $where" : ''), PDO::FETCH_NUM) as $row) {
        $lines[] = json_encode(array_map(fn($v) => $v === null ? null : (string)$v, $row), JSON_UNESCAPED_UNICODE);
    }
    sort($lines, SORT_STRING);
    return hash('sha256', implode("\n", $lines));
}
