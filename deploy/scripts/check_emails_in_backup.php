<?php
/**
 * READ-ONLY: reports whether e-mail addresses already exist as accounts in the SQL backup
 * (the `users` INSERT of db_backups/rlabz_erp_2026-12-22.sql). Prints only the addresses given.
 *
 *   php deploy/scripts/check_emails_in_backup.php a@rajagiri.edu b@rajagiri.edu ...
 *
 * Exit code 0 = none of them exists (safe to create), 1 = at least one exists or is invalid.
 */
$backup = __DIR__ . '/../../db_backups/rlabz_erp_2026-12-22.sql';
$emails = array_slice($argv, 1);
if (!$emails) { fwrite(STDERR, "usage: php check_emails_in_backup.php <email> [...]\n"); exit(2); }
$sql = file_get_contents($backup);
if ($sql === false || !preg_match('/^INSERT INTO `users` VALUES (.*);\r?$/m', $sql, $m)) { fwrite(STDERR, "cannot read the users table from the backup\n"); exit(2); }
// Collect every quoted string in the users INSERT, lower-cased (emails are compared case-insensitively).
preg_match_all("/'((?:[^'\\\\]|\\\\.|'')*)'/", $m[1], $q);
$strings = array_flip(array_map('strtolower', $q[1]));
$rows = preg_match_all('/\((\d+),/', $m[1]);
echo "Backup users table: $rows accounts\n";
$bad = 0;
foreach ($emails as $e) {
    $e = strtolower(trim($e));
    if (!filter_var($e, FILTER_VALIDATE_EMAIL) || !str_ends_with($e, '@rajagiri.edu')) { echo "  INVALID   $e (must be an @rajagiri.edu address to log in)\n"; $bad++; continue; }
    if (isset($strings[$e])) { echo "  EXISTS    $e (already an account in the backup - choose another address)\n"; $bad++; }
    else echo "  available $e\n";
}
exit($bad ? 1 : 0);
