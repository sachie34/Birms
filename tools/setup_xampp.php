<?php
/**
 * BIRMS local XAMPP setup helper.
 *
 * Safe defaults:
 * - targets barangay_db_work only;
 * - refuses to adopt a non-empty database without schema_migrations;
 * - never stores the MySQL root password in app/config.local.php;
 * - gives the web application a limited CRUD account;
 * - keeps official barangay wording, fees and signatories unset until the owner configures them.
 *
 * Usage:
 *   php tools/setup_xampp.php --check
 *   php tools/setup_xampp.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Command-line only.\n");
    exit(2);
}

// Fail early on an incomplete or mixed-version project folder. This check runs before
// loading application code so a missing bootstrap/core/provider file gets a clear message.
$includeChecker = __DIR__ . '/check_php_includes.php';
if (!is_file($includeChecker)) {
    fwrite(STDERR, "ERROR: tools/check_php_includes.php is missing. Download a fresh ZIP of the exact BIRMS release branch or approved tag you intend to install before running setup.\n");
    exit(2);
}
$includeCheckCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($includeChecker);
passthru($includeCheckCommand, $includeCheckExit);
if ($includeCheckExit !== 0) {
    fwrite(STDERR, "ERROR: This BIRMS folder failed its PHP include-path integrity check. Do not continue setup with an incomplete copy. Download a fresh ZIP of the same reviewed BIRMS release branch or approved tag, preserve private local configuration, and retry.\n");
    exit(2);
}

require_once __DIR__ . '/../app/core.php';
require_once __DIR__ . '/cli_prompt.php';

function setup_out(string $message): void
{
    fwrite(STDOUT, $message . PHP_EOL);
}

function setup_fail(string $message, int $exitCode = 2): never
{
    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);
    exit($exitCode);
}

function setup_prompt(string $message): string
{
    fwrite(STDOUT, $message);
    $value = fgets(STDIN);
    return trim($value === false ? '' : $value);
}

function setup_require_extensions(): array
{
    $missing = [];
    foreach (['pdo_mysql', 'fileinfo', 'zip'] as $extension) {
        if (!extension_loaded($extension)) {
            $missing[] = $extension;
        }
    }
    return $missing;
}

function setup_check(): int
{
    $missing = setup_require_extensions();
    $runtimeIssue = php_runtime_security_issue(PHP_VERSION_ID);
    if ($runtimeIssue !== null) {
        setup_out('FAIL: ' . $runtimeIssue . ' Current version: ' . PHP_VERSION);
        return 1;
    }
    if ($notice = php_runtime_upgrade_notice(PHP_VERSION_ID)) {
        setup_out($notice);
    }
    if ($missing) {
        setup_out('FAIL: Required PHP extension(s) missing (zip is required for complete system backup/restore): ' . implode(', ', $missing));
        return 1;
    }
    $requiredFiles = [
        '/database/migrations/001_core.sql',
        '/database/migrations/019_certificate_draft_generation.sql',
        '/database/migrations/020_reporting_date_indexes.sql',
        '/database/migrations/021_directory_order_indexes.sql',
        '/app/bootstrap.php',
        '/app/core.php',
        '/app/config.local.php.example',
        '/public/.htaccess',
        '/tools/check_php_includes.php',
        '/tools/migrate.php',
        '/tools/create_admin.php',
        '/tools/cli_prompt.php',
    ];
    foreach ($requiredFiles as $relative) {
        if (!is_file(APP_ROOT . $relative)) {
            setup_out('FAIL: Required BIRMS file is missing: ' . ltrim($relative, '/'));
            return 1;
        }
    }
    foreach (['app', 'database', 'docs', 'storage', 'tests', 'tools'] as $privateDirectory) {
        $denyFile = APP_ROOT . '/' . $privateDirectory . '/.htaccess';
        $denyRules = is_file($denyFile) ? (string) file_get_contents($denyFile) : '';
        if (!str_contains($denyRules, 'Require all denied') || !str_contains($denyRules, 'Deny from all')) {
            setup_out('FAIL: ' . $privateDirectory . '/.htaccess must deny direct web access. Do not expose the repository root as Apache DocumentRoot.');
            return 1;
        }
    }
    $publicRules = (string) file_get_contents(APP_ROOT . '/public/.htaccess');
    if (!str_contains($publicRules, 'Options -Indexes')) {
        setup_out('FAIL: public/.htaccess must disable directory indexes.');
        return 1;
    }
    setup_out('PASS: PHP ' . PHP_VERSION . ' and required extensions are available.');
    setup_out('PASS: Database migrations and local configuration template are present.');
    setup_out('NOTE: This preflight does not connect to MySQL or prove the site works in a browser.');
    return 0;
}

if (in_array('--check', $argv, true)) {
    exit(setup_check());
}
if (in_array('--help', $argv, true)) {
    setup_out('BIRMS XAMPP installer');
    setup_out('1. Extract the repository under C:\xampp\htdocs\birms_work.');
    setup_out('2. Start Apache and MySQL in the XAMPP Control Panel.');
    setup_out('3. Run SETUP_XAMPP.bat or php tools/setup_xampp.php.');
    setup_out('4. The installer creates barangay_db_work, applies migrations, and creates the first administrator.');
    setup_out('Run php tools/setup_xampp.php --check for a local preflight.');
    exit(0);
}

$missing = setup_require_extensions();
if (php_runtime_security_issue(PHP_VERSION_ID) !== null || $missing) {
    setup_check();
    setup_fail('Fix the PHP security patch level/extensions listed above before continuing.');
}

$configPath = APP_ROOT . '/app/config.local.php';
$resuming = false;
$existingLocalConfig = null;
if (is_file($configPath)) {
    $existingContents = (string) file_get_contents($configPath);
    if (!str_contains($existingContents, 'Generated by tools/setup_xampp.php for this local installation.')) {
        setup_fail('app/config.local.php already exists and was not created by this setup wizard. It was not overwritten. Follow the repository-root README_XAMPP.md for manual setup.');
    }
    $existingLocalConfig = require $configPath;
    $existingDb = is_array($existingLocalConfig) ? ($existingLocalConfig['db'] ?? []) : [];
    if (($existingDb['name'] ?? null) !== 'barangay_db_work'
        || ($existingDb['host'] ?? null) !== '127.0.0.1'
        || (int) ($existingDb['port'] ?? 0) !== 3306
        || ($existingDb['user'] ?? null) !== 'birms_app'
        || !is_string($existingDb['pass'] ?? null)
        || $existingDb['pass'] === '') {
        setup_fail('The existing generated app/config.local.php has custom connection settings. It was not changed; inspect it manually before continuing.');
    }
    $resuming = true;
}

$dbName = 'barangay_db_work';
$dbHost = '127.0.0.1';
$dbPort = 3306;
$dbUser = 'birms_app';
$appPassword = $resuming ? (string) $existingLocalConfig['db']['pass'] : bin2hex(random_bytes(24));
$rootPassword = getenv('BIRMS_MYSQL_ROOT_PASSWORD');
if ($rootPassword === false) {
    setup_out('Target database: ' . $dbName);
    setup_out('Enter the MySQL root password for this local XAMPP installation.');
    setup_out('On a fresh XAMPP installation this is often blank; submit an empty value if it has not been set.');
    try {
        $rootPassword = cli_prompt_secret('MySQL root password (blank if none)');
    } catch (Throwable $e) {
        setup_fail($e->getMessage());
    }
}

try {
    $rootPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbHost, $dbPort),
        'root',
        $rootPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    setup_fail('Could not connect to MySQL as root. Confirm MySQL is running in XAMPP and the password is correct. Details: ' . $e->getMessage());
}

try {
    $rootPdo->exec("CREATE DATABASE IF NOT EXISTS barangay_db_work CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $rootPdo->exec('USE barangay_db_work');
    $tables = $rootPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
    $tableNames = array_map(static fn(array $row): string => (string) $row[0], $tables);
    if ($tableNames && !in_array('schema_migrations', $tableNames, true)) {
        setup_fail(
            "barangay_db_work already contains tables but has no schema_migrations record. Nothing in that database was altered. Choose an empty _work/_test database or inspect it first."
        );
    }

    // Never reset a pre-existing account unless this wizard's private config proves it owns the account.
    if (!$resuming) {
        $existingAppUsers = (int) $rootPdo->query(
            "SELECT COUNT(*) FROM mysql.user WHERE User = 'birms_app' AND Host IN ('localhost', '127.0.0.1')"
        )->fetchColumn();
        if ($existingAppUsers > 0) {
            setup_fail(
                "A MySQL account named birms_app already exists but no setup-generated app/config.local.php was found. Its password was not changed. Use the existing configuration or have the database administrator verify that the account is unused before adjusting it."
            );
        }

        $localConfig = [
            'env' => 'production',
            'timezone' => 'Asia/Manila',
            'base_url' => null,
            'db' => [
                'host' => $dbHost,
                'port' => $dbPort,
                'name' => $dbName,
                'user' => $dbUser,
                'pass' => $appPassword,
                'charset' => 'utf8mb4',
            ],
            'session' => ['idle_minutes' => 30, 'secure' => null],
            'backup' => ['webdav_url' => '', 'webdav_username' => '', 'webdav_password' => ''],
        ];
        $configContents = "<?php\n/** Generated by tools/setup_xampp.php for this local installation. Do not commit or share this file. */\nreturn "
            . var_export($localConfig, true) . ";\n";
        $configBytesWritten = file_put_contents($configPath, $configContents, LOCK_EX);
        if ($configBytesWritten !== strlen($configContents)) {
            // This file was created by the current setup attempt; remove a partial secret/config artifact.
            if (is_file($configPath)) {
                @unlink($configPath);
            }
            setup_fail('Could not write the complete app/config.local.php file. Check Windows folder permissions and available disk space.');
        }
        @chmod($configPath, 0600);
    }

    // The account is restricted to this local working database and ordinary application CRUD.
    // Both hosts are created because localhost and 127.0.0.1 can match different MySQL accounts.
    foreach (['localhost', '127.0.0.1'] as $accountHost) {
        $quotedPassword = $rootPdo->quote($appPassword);
        $account = "'birms_app'@'" . $accountHost . "'";
        if ($resuming) {
            $rootPdo->exec('CREATE USER IF NOT EXISTS ' . $account . ' IDENTIFIED BY ' . $quotedPassword);
            $rootPdo->exec('ALTER USER ' . $account . ' IDENTIFIED BY ' . $quotedPassword);
        } else {
            $rootPdo->exec('CREATE USER ' . $account . ' IDENTIFIED BY ' . $quotedPassword);
        }
        $rootPdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON barangay_db_work.* TO ' . $account);
    }
} catch (Throwable $e) {
    setup_fail('Could not prepare the working database/application account. Nothing was deleted. Details: ' . $e->getMessage());
} finally {
    unset($rootPdo);
}

setup_out('');
setup_out('Applying database migrations to barangay_db_work as MySQL root (root credentials are not saved in the app config)...');
putenv('BIRMS_DB_HOST=' . $dbHost);
putenv('BIRMS_DB_PORT=' . (string) $dbPort);
putenv('BIRMS_DB_NAME=' . $dbName);
putenv('BIRMS_DB_USER=root');
putenv('BIRMS_DB_PASS=' . $rootPassword);
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/migrate.php') . ' up';
passthru($command, $migrationExit);
putenv('BIRMS_DB_USER');
putenv('BIRMS_DB_PASS');
putenv('BIRMS_DB_HOST');
putenv('BIRMS_DB_PORT');
putenv('BIRMS_DB_NAME');
unset($rootPassword);

if ($migrationExit !== 0) {
    setup_fail('Migration did not complete. The new local config is preserved. Review the error above before trying again.');
}

try {
    $appPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName),
        $dbUser,
        $appPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $appPdo->query('SELECT 1');
    $hasAdmin = (int) $appPdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0;
} catch (Throwable $e) {
    setup_fail('Migrations completed, but the limited application account could not connect. Check app/config.local.php and the MySQL grants. Details: ' . $e->getMessage());
}
unset($appPdo);

if (!$hasAdmin) {
    setup_out('');
    setup_out('Create the first administrator. This is a local account; do not use a shared/default password.');
    $username = strtolower(setup_prompt('Administrator username [admin]: '));
    if ($username === '') {
        $username = 'admin';
    }
    $fullName = setup_prompt('Administrator full name: ');
    if (!v_username($username)) {
        setup_fail('Invalid username. Use 3-30 letters, numbers, dots, dashes or underscores. Configuration/migrations remain in place.');
    }
    if (!v_person_name($fullName)) {
        setup_fail('Enter a valid full name. Configuration/migrations remain in place.');
    }
    try {
        $adminPassword = cli_prompt_secret('Administrator password (10+ characters with letters and numbers)');
        $adminConfirm = cli_prompt_secret('Re-enter administrator password');
    } catch (Throwable $e) {
        setup_fail($e->getMessage());
    }
    if (!hash_equals($adminPassword, $adminConfirm)) {
        setup_fail('The passwords did not match. Configuration/migrations remain in place; rerun tools/create_admin.php after correcting the password.');
    }
    $passwordErrors = password_policy_errors($adminPassword, $username);
    if ($passwordErrors) {
        setup_fail('The administrator password did not meet policy: ' . implode('; ', $passwordErrors));
    }

    putenv('BIRMS_ADMIN_PASSWORD=' . $adminPassword);
    $adminCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/create_admin.php')
        . ' --username=' . escapeshellarg($username)
        . ' --name=' . escapeshellarg($fullName);
    passthru($adminCommand, $adminExit);
    putenv('BIRMS_ADMIN_PASSWORD');
    unset($adminPassword, $adminConfirm);

    if ($adminExit !== 0) {
        setup_fail('The administrator could not be created. Configuration/migrations remain in place. See tools/create_admin.php for manual recovery.');
    }
} else {
    setup_out('An administrator already exists in barangay_db_work; it was not changed.');
}

setup_out('');
setup_out('SETUP COMPLETE');
setup_out('Database: barangay_db_work');
setup_out('Application database account: birms_app (limited local CRUD permissions)');
setup_out('Official Puroks, certificate/summons wording, official fees and signatory names remain unset until entered by the authorized owner.');
setup_out('Start Apache and MySQL in XAMPP if they are not already running, then open the URL that matches your folder under htdocs:');
$htdocs = realpath('C:/xampp/htdocs');
$project = realpath(APP_ROOT);
if ($htdocs !== false && $project !== false) {
    $htdocsNorm = rtrim(str_replace('\\', '/', $htdocs), '/');
    $projectNorm = str_replace('\\', '/', $project);
    if (stripos($projectNorm, $htdocsNorm . '/') === 0) {
        $relative = trim(substr($projectNorm, strlen($htdocsNorm)), '/');
        $webPath = '/' . ($relative !== '' ? $relative . '/' : '') . 'public/';
        setup_out('http://localhost' . $webPath);
    } else {
        setup_out('http://localhost/birms_work/public/ (if you placed this folder at C:\xampp\htdocs\birms_work)');
    }
} else {
    setup_out('http://localhost/birms_work/public/ (if you placed this folder at C:\xampp\htdocs\birms_work)');
}
setup_out('Before presenting: review docs/PANEL_DEMO_STATUS.md and complete the target-PC checks in docs/MSIT_XAMPP_ACCEPTANCE_RUNBOOK.md.');
