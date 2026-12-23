<?php
/**
 * Creates ONE new login account on the deployed database. Never modifies existing accounts.
 *
 *   HOSTED_ACCOUNT_PASSWORD='(typed privately, min 10 chars)' \
 *   php deploy/scripts/create_hosted_account.php --email=name@rajagiri.edu --name="Full Name" --role=coordinator
 *
 * - Roles: coordinator | developer.
 *   coordinator: same permissions as the existing coordinator account (copied, not shared).
 *   developer:   view/approve projects only; deliberately NO user-management permission.
 * - The password is read from the HOSTED_ACCOUNT_PASSWORD environment variable, hashed with
 *   bcrypt (Laravel-compatible) and never printed.
 * - Refuses to run if the e-mail already exists, is not an @rajagiri.edu address (the app's
 *   login rule), or the password is shorter than 10 characters.
 * - Timestamps are written the way the app writes them (app clock UTC, session DB_TIMEZONE).
 * - Afterwards add the e-mail to DEMO_ALLOWED_LOGIN_EMAILS on the Railway backend service.
 *
 * Connection: MYSQLHOST/MYSQLPORT/MYSQLDATABASE/MYSQLUSER/MYSQLPASSWORD (Railway) or DB_* variables.
 */
$o = getopt('', ['email:', 'name:', 'role:']);
$email = strtolower(trim($o['email'] ?? ''));
$name = trim($o['name'] ?? '');
$role = $o['role'] ?? '';
$password = getenv('HOSTED_ACCOUNT_PASSWORD') ?: '';
$errors = [];
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !str_ends_with($email, '@rajagiri.edu')) $errors[] = '--email must be a valid @rajagiri.edu address';
if ($name === '' || mb_strlen($name) > 150) $errors[] = '--name is required (max 150 characters)';
if (!in_array($role, ['coordinator', 'developer'], true)) $errors[] = '--role must be coordinator or developer';
if (strlen($password) < 10) $errors[] = 'HOSTED_ACCOUNT_PASSWORD must be set (min 10 characters)';
if ($errors) { fwrite(STDERR, "Refusing to run:\n - " . implode("\n - ", $errors) . "\n"); exit(2); }

$e = function (array $keys, $default = null) { foreach ($keys as $k) { $v = getenv($k); if ($v !== false && $v !== '') return $v; } return $default; };
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $e(['MYSQLHOST', 'DB_HOST'], '127.0.0.1'), $e(['MYSQLPORT', 'DB_PORT'], '3306'), $e(['MYSQLDATABASE', 'DB_DATABASE'])),
    $e(['MYSQLUSER', 'DB_USERNAME'], 'root'), $e(['MYSQLPASSWORD', 'DB_PASSWORD'], ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tz = $e(['DB_TIMEZONE']);
if ($tz) $pdo->exec('SET time_zone = ' . $pdo->quote($tz));

$exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ?');
$exists->execute([$email]);
if ($exists->fetchColumn()) { fwrite(STDERR, "Refusing: an account with this e-mail already exists. Nothing changed.\n"); exit(3); }

if ($role === 'coordinator') {
    $permissions = $pdo->query("SELECT permissions FROM users WHERE role = 'coordinator' AND status = 'active' AND permissions IS NOT NULL ORDER BY id LIMIT 1")->fetchColumn();
    if ($permissions === false) { fwrite(STDERR, "Refusing: no existing coordinator to copy permissions from.\n"); exit(4); }
} else {
    $permissions = json_encode(['view-dashboard', 'view-projects', 'project.view_global', 'project.create', 'project.assign_faculty',
        'project.client_requirements.view', 'project.client_requirements.create', 'view-audit-notifications', 'view-finance-readonly']);
}
$now = gmdate('Y-m-d H:i:s');
$ins = $pdo->prepare("INSERT INTO users (name, email, password, role, status, permissions, created_at, updated_at) VALUES (?, ?, ?, ?, 'active', ?, ?, ?)");
$ins->execute([$name, $email, password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]), $role, $permissions, $now, $now]);
printf("Created account id %d: %s (%s). Password not shown. Add this e-mail to DEMO_ALLOWED_LOGIN_EMAILS.\n", $pdo->lastInsertId(), $email, $role);
