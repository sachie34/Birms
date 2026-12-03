<?php
/**
 * tools/create_admin.php  Create the FIRST administrator, or reset a forgotten password.
 *   php tools/create_admin.php --username=admin --name="Full Name"
 *   php tools/create_admin.php --reset=username
 * The password is read with terminal echo disabled, or supplied through the
 * BIRMS_ADMIN_PASSWORD environment variable. There is no default password.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit("Command line only.\n");
}
require __DIR__ . '/../app/core.php';
require_once __DIR__ . '/cli_prompt.php';

function die_msg(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(2);
}
$runtimeIssue = php_runtime_security_issue(PHP_VERSION_ID);
if ($runtimeIssue !== null) {
    die_msg($runtimeIssue);
}
$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $matches) !== 1) {
        continue;
    }
    $options[$matches[1]] = $matches[2] ?? '1';
}

$databaseName = (string) config('db.name');
if (!preg_match('/(_work|_test)$/', $databaseName) && !isset($options['i-have-a-backup'])) {
    die_msg("'{$databaseName}' is not a _work/_test database. Back it up, then add --i-have-a-backup.");
}

try {
    db();
} catch (PDOException $e) {
    die_msg('Cannot connect: ' . $e->getMessage() . "\nRun: php tools/migrate.php up");
}

$password = getenv('BIRMS_ADMIN_PASSWORD');
if ($password === false || $password === '') {
    try {
        $password = cli_prompt_secret('New password (min ' . config('security.password_min_length') . ' characters, letters and numbers)');
    } catch (Throwable $e) {
        die_msg($e->getMessage());
    }
}
$username = isset($options['reset']) ? strtolower((string) $options['reset']) : strtolower((string) ($options['username'] ?? ''));
if (!v_username($username)) {
    die_msg('Give a valid --username (3-30 characters: a-z, 0-9, dot, dash, underscore).');
}
$errs = password_policy_errors($password, $username);
if ($errs) {
    die_msg("Password not accepted:\n - " . implode("\n - ", $errs));
}

if (isset($options['reset'])) {
    $userId = db_transaction(function () use ($password, $username): ?int {
        $row = db_one('SELECT user_id FROM users WHERE username = ? FOR UPDATE', [$username]);
        if ($row === null) {
            return null;
        }

        $userId = (int) $row['user_id'];
        $changed = db_exec(
            "UPDATE users SET password_hash = ?, must_change_password = 1, status = 'active' WHERE user_id = ?",
            [password_hash($password, PASSWORD_DEFAULT), $userId]
        );
        if ($changed !== 1) {
            throw new RuntimeException('The selected account changed before its password could be reset.');
        }
        db_exec('DELETE FROM login_failures WHERE username = ?', [$username]);
        audit(
            'password_reset_cli',
            'Users',
            'Success',
            'Password reset from the command line for ' . $username,
            'user',
            $userId,
            'cli'
        );
        return $userId;
    });
    if ($userId === null) {
        die_msg("No user named {$username}.");
    }
    echo "Password reset. {$username} must choose a new password at the next sign-in.\n";
    exit(0);
}
$fullName = trim((string) ($options['name'] ?? ''));
if (!v_person_name($fullName)) {
    die_msg('Give the full name with --name="Juan Dela Cruz".');
}
// Serialize bootstrap so two CLI setup processes cannot both create a first administrator.
$lockName = 'birms_first_admin_creation';
$lockAcquired = (int) db_val('SELECT GET_LOCK(?, 15)', [$lockName]) === 1;
if (!$lockAcquired) {
    die_msg('Could not acquire the first-administrator setup lock. Check for another setup process and try again.');
}

$created = false;
try {
    $created = db_transaction(function () use ($username, $password, $fullName): bool {
        $existingAdmin = db_one(
            "SELECT user_id FROM users WHERE role = 'admin' LIMIT 1 FOR UPDATE"
        );
        if ($existingAdmin !== null) {
            return false;
        }

        db_exec(
            "INSERT INTO users (username, password_hash, full_name, role, status, must_change_password)
             VALUES (?, ?, ?, 'admin', 'active', 0)",
            [$username, password_hash($password, PASSWORD_DEFAULT), $fullName]
        );
        audit(
            'user_created',
            'Users',
            'Success',
            'First administrator created from the command line: ' . $username,
            'user',
            (int) db()->lastInsertId(),
            'cli'
        );
        return true;
    });
} finally {
    db_val('SELECT RELEASE_LOCK(?)', [$lockName]);
}

if (!$created) {
    die_msg('An administrator already exists. Add users from the web page, or use --reset=username.');
}

echo "Administrator '{$username}' created. Open the system and sign in.\n";
