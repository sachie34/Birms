<?php
/**
 * tests/run_tests.php  Automated checks for the B-batches built so far.
 *   php tests/run_tests.php [base_url] [--root=http://localhost/birms]
 *   default base_url: http://127.0.0.1:8080     (XAMPP example: http://localhost/birms/public)
 * Needs: PHP CLI with curl and pdo_mysql, and the web server running.
 * SAFETY: refuses to run unless the configured database name ends in _work or _test.
 * It creates users named zz_test_* and deletes them at the end.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit("Command line only.\n"); }
require __DIR__ . '/../app/core.php';
date_default_timezone_set((string) config('timezone', 'Asia/Manila'));   // same clock as the app, or date checks fail for 8 hours a day
require __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../tools/schema_lib.php';
if (!function_exists('curl_init')) { fwrite(STDERR, "The PHP curl extension is required.\n"); exit(2); }

$dbName = (string) config('db.name');
if (!preg_match('/(_work|_test)$/', $dbName)) { fwrite(STDERR, "REFUSED: database '{$dbName}' does not end in _work or _test. Tests only run on a working copy.\n"); exit(2); }

$base = trim((string) (getenv('BIRMS_TEST_BASE_URL') ?: 'http://127.0.0.1:8080')); $root = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--root=')) {
        $root = rtrim(substr($a, 7), '/');
    } elseif (str_starts_with($a, '--base=')) {
        $base = substr($a, 7);
    } elseif (!str_starts_with($a, '--')) {
        $base = $a;
    }
}
$base = rtrim($base, '/');
$baseParts = parse_url($base);
if (!is_array($baseParts) || !in_array(strtolower((string) ($baseParts['scheme'] ?? '')), ['http', 'https'], true)
    || empty($baseParts['host'])) {
    fwrite(STDERR, "REFUSED: invalid test base URL. Pass http://localhost/<project>/public or set BIRMS_TEST_BASE_URL.\n");
    exit(2);
}
$basePath = (string) ($baseParts['path'] ?? '');

require __DIR__ . '/lib.php';

// Fail before creating test accounts if the configured application URL is unavailable.
$probe = curl_init($base . '/index.php');
curl_setopt_array($probe, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 8,
    CURLOPT_NOBODY => true,
]);
$probeResult = curl_exec($probe);
$probeStatus = (int) curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
$probeError = curl_error($probe);
curl_close($probe);
if ($probeResult === false || $probeStatus < 200 || $probeStatus >= 400) {
    fwrite(STDERR, "REFUSED: BIRMS test server did not return a successful response from {$base}/index.php (HTTP {$probeStatus}). {$probeError}\n");
    fwrite(STDERR, "Start Apache or the CI PHP server, then pass the correct public base URL, for example: php tests/run_tests.php http://localhost/<project>/public --root=http://localhost/<project>\n");
    exit(2);
}

echo "BIRMS test run  base={$base}  db={$dbName}\n" . str_repeat('-', 78) . "\n";

/* ------------------------------------------------------------ fixtures */
defined('TP') || define('TP', 'Test-Pass-2026a');
db_exec("DELETE FROM users WHERE username LIKE 'zz\\_test\\_%'");   // leftovers from an aborted run
$fx = [];
foreach (['admin', 'captain', 'secretary', 'clerk'] as $role) {
    $u = 'zz_test_' . $role; db_exec('DELETE FROM users WHERE username = ?', [$u]);
    db_exec("INSERT INTO users (username, password_hash, full_name, role, status, must_change_password) VALUES (?, ?, ?, ?, 'active', 0)", [$u, password_hash(TP, PASSWORD_DEFAULT), 'Test ' . ucfirst($role), $role]);
    $fx[$role] = $u;
}
db_exec("DELETE FROM login_failures WHERE username LIKE 'zz\\_test\\_%'");
$sessions = [];
foreach ($fx as $role => $u) { $sessions[$role] = new Http($base); $sessions[$role]->login($u, TP); }

/* ------------------------------------------------------------ unit checks */
$map = permission_map();
$chairmanWrites = array_values(array_filter($map['captain'] ?? [], static fn(string $p): bool =>
    !in_array($p, ['dashboard.view', 'certificates.history', 'reports.export', 'cash_ledger.view'], true)
    && !str_ends_with($p, '.view')));
$rolePolicyOk = array_keys($map) === ['admin', 'captain', 'secretary', 'clerk']
    && role_can('admin', 'users.manage') && role_can('admin', 'settings.edit')
    && role_can('admin', 'backup.run') && role_can('admin', 'audit.export')
    && role_can('captain', 'reports.view') && role_can('captain', 'cash_ledger.view') && !$chairmanWrites
    && role_can('secretary', 'documents.templates.manage') && role_can('secretary', 'requests.review')
    && role_can('secretary', 'blotters.edit') && !role_can('secretary', 'requests.approve')
    && !role_can('secretary', 'settings.view') && !role_can('secretary', 'settings.edit') && !role_can('secretary', 'users.manage')
    && role_can('clerk', 'requests.approve') && role_can('clerk', 'certificates.issue')
    && role_can('clerk', 'queue.manage') && role_can('clerk', 'requests.tracker')
    && !role_can('clerk', 'settings.edit') && !role_can('clerk', 'users.manage');
record('U1', 'Role policy maps legacy account IDs to Admin, Chairman, Secretary and Staff capabilities without granting unauthorized operational access',
    $rolePolicyOk, 'permission counts=' . json_encode(array_map('count', $map)) . '; Chairman write permissions=' . json_encode($chairmanWrites));
record('U2', 'Chairman is read-only; Secretary reviews and manages records; Staff approves requests, issues certificates and manages queues; Admin manages accounts and settings',
    !role_can('ghost', 'dashboard.view')
    && role_can('secretary', 'requests.review') && !role_can('secretary', 'requests.approve')
    && role_can('clerk', 'requests.approve') && role_can('clerk', 'certificates.issue')
    && !role_can('clerk', 'settings.edit') && !role_can('clerk', 'users.manage')
    && role_can('clerk', 'queue.manage') && role_can('clerk', 'venues.approve')
     && role_can('admin', 'requests.tracker') && role_can('clerk', 'requests.tracker')
     && !role_can('secretary', 'requests.tracker') && !role_can('captain', 'requests.tracker')
    && !role_can('secretary', 'residents.add') && !role_can('secretary', 'residents.edit')
    && !role_can('secretary', 'residents.archive') && !role_can('secretary', 'residents.restore')
    && role_can('admin', 'residents.restore') && role_can('admin', 'settings.edit')
    && role_can('admin', 'users.manage') && !role_can('captain', 'requests.approve')
    && !role_can('captain', 'residents.edit') && !role_can('captain', 'queue.manage')
    && role_can('captain', 'reports.view') && role_can('captain', 'venues.view'));
$bad = ['short1', 'allletterspassword', '12345678901', 'zz_test_admin1X', 'Password123'];
$okPw = ['Tidy-Horse-2026'];
$pwOk = true; foreach ($bad as $p) { if (!password_policy_errors($p, 'zz_test_admin')) { $pwOk = false; } } foreach ($okPw as $p) { if (password_policy_errors($p, 'x')) { $pwOk = false; } }
record('U3', 'Password policy rejects weak passwords and accepts a good one', $pwOk);

$expectedConstraints = [
    'indexes' => [
        'primary' => ['unique' => true, 'columns' => ['id']],
        'idx_parent' => ['unique' => false, 'columns' => ['parent_id']],
    ],
    'fks' => [
        'fk_parent' => [
            'columns' => ['parent_id'],
            'ref' => 'parents(id)',
            'on_delete' => 'RESTRICT',
            'on_update' => 'CASCADE',
        ],
    ],
];
$sameConstraints = [
    'indexes' => [
        'PRIMARY' => ['unique' => true, 'columns' => ['id']],
        'ix_parent_lookup' => ['unique' => false, 'columns' => ['parent_id']],
    ],
    'fks' => [
        'renamed_fk' => [
            'columns' => ['parent_id'],
            'ref' => 'parents(id)',
            'on_delete' => 'RESTRICT',
            'on_update' => 'CASCADE',
        ],
    ],
];
$extraConstraints = $sameConstraints;
$extraConstraints['indexes']['idx_unexpected'] = ['unique' => false, 'columns' => ['secret']];
$extraConstraints['fks']['fk_unexpected'] = [
    'columns' => ['owner_id'],
    'ref' => 'users(user_id)',
    'on_delete' => 'RESTRICT',
    'on_update' => 'CASCADE',
];
$ruleMismatch = $sameConstraints;
$ruleMismatch['fks']['renamed_fk']['on_delete'] = 'CASCADE';
$missingConstraints = ['indexes' => [], 'fks' => []];
$expectedImplicitFk = [
    'indexes' => ['primary' => ['unique' => true, 'columns' => ['id']]],
    'fks' => ['fk_parent' => $expectedConstraints['fks']['fk_parent']],
];
$actualImplicitFk = [
    'indexes' => [
        'PRIMARY' => ['unique' => true, 'columns' => ['id']],
        'fk_parent_auto_index' => ['unique' => false, 'columns' => ['parent_id']],
    ],
    'fks' => ['renamed_fk' => $sameConstraints['fks']['renamed_fk']],
];
$schemaConstraintComparisonOk = schema_compare_table_constraints('sample_table', $expectedConstraints, $sameConstraints) === []
    && count(schema_compare_table_constraints('sample_table', $expectedConstraints, $extraConstraints)) === 2
    && count(schema_compare_table_constraints('sample_table', $expectedConstraints, $missingConstraints)) === 3
    && schema_compare_table_constraints('sample_table', $expectedImplicitFk, $actualImplicitFk) === []
    && str_contains(
        implode(' ', schema_compare_table_constraints('sample_table', $expectedConstraints, $ruleMismatch)),
        'DIFFERENT DELETE RULE'
    );
record(
    'U18',
    'Schema checker recognizes renamed equivalent constraints and reports missing, extra and rule-mismatched indexes/foreign keys',
    $schemaConstraintComparisonOk
);

$generatedPasswords = array_map(static fn(): string => random_password(), range(1, 40));
$generatedPasswordOk = count($generatedPasswords) === 40;
foreach ($generatedPasswords as $generatedPassword) {
    $generatedPasswordOk = $generatedPasswordOk
        && strlen($generatedPassword) === 12
        && preg_match('/^[A-HJ-KM-NP-Za-hj-km-np-z2-9]{12}$/', $generatedPassword) === 1
        && preg_match('/[A-Za-z]/', $generatedPassword) === 1
        && preg_match('/[0-9]/', $generatedPassword) === 1
        && password_policy_errors($generatedPassword) === [];
}
$invalidPasswordLengthRejected = true;
foreach ([1, 73] as $invalidLength) {
    try {
        random_password($invalidLength);
        $invalidPasswordLengthRejected = false;
    } catch (InvalidArgumentException) {
        // Expected: generated passwords must fit the selected hash's 72-byte limit.
    }
}
record(
    'U3A',
    'Temporary password generation enforces its length bounds and returns policy-compliant passwords',
    $generatedPasswordOk && $invalidPasswordLengthRejected
);
$basePathOk = public_root_base_path('/var/www/html', '/var/www/html/BIRMS/public') === '/BIRMS/public'
    && public_root_base_path('/var/www/html', '/var/www/html-old/public') === ''
    && public_root_base_path('/var/www/html', '/var/www/html') === ''
    && public_root_base_path('C:\xampp\htdocs', 'C:\xampp\htdocs\BIRMS\public') === '/BIRMS/public'
    && public_root_base_path('/var/www/html', '/var/www/HTML/BIRMS/public')
        === (PHP_OS_FAMILY === 'Windows' ? '/BIRMS/public' : '');
record(
    'U17',
    'Automatic public base-URL detection accepts child paths and rejects similarly prefixed sibling paths',
    $basePathOk
);
record('U4', 'Input helpers never return arrays (finding M4)', input_str(['a' => ['x']], 'a') === '' && input_int(['a' => ['1']], 'a') === null && input_str(['a' => "ab\x00c"], 'a') === 'abc');
record('U5', 'Every database connection uses strict SQL mode: too-long data is rejected, not cut (finding M10)', str_contains((string) db_val('SELECT @@SESSION.sql_mode'), 'STRICT_ALL_TABLES') && (function (): bool { try { db_exec("INSERT INTO users (username, password_hash, full_name, role) VALUES (?, 'h', 'n', 'clerk')", ['zz_test_' . str_repeat('x', 40)]); return false; } catch (Throwable $e) { return true; } })());
$noExtScript = tempnam(sys_get_temp_dir(), 'birms-no-mb-');
$noExt = 'Unable to create the no-mbstring probe script.';
if ($noExtScript !== false) {
    try {
        $probe = "<?php\nrequire " . var_export(APP_ROOT . '/app/core.php', true)
            . ";\necho str_len(" . var_export('Niño Dela Cruz', true)
            . "), \"|\", mb_substr_safe(" . var_export('Niño Dela', true)
            . ", 4), \"|\", mb_substr_safe(" . var_export('Ñoño', true) . ", 1);\n";
        if (file_put_contents($noExtScript, $probe) !== false) {
            $noExt = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($noExtScript) . ' 2>&1');
        } else {
            $noExt = 'Unable to write the no-mbstring probe script.';
        }
    } finally {
        @unlink($noExtScript);
    }
}
record('U6', 'Text helpers still work (by character) when the mbstring extension is missing (finding L3)', trim($noExt) === '14|Niño|Ñ', trim($noExt));
$csvGuardOk = csv_safe_cell('=1+1') === "'=1+1"
    && csv_safe_cell("\t=1+1") === "'\t=1+1"
    && csv_safe_cell('  @SUM(1,1)') === "'  @SUM(1,1)"
    && csv_safe_cell('ordinary text') === 'ordinary text'
    && csv_safe_cell(42) === 42;
record('U7', 'CSV formula guard neutralizes leading whitespace/control characters and preserves ordinary values', $csvGuardOk);
$smsProviderRemoved = !function_exists('sms_provider_is_enabled')
    && !is_file(APP_ROOT . '/app/sms_provider.php')
    && !is_file(APP_ROOT . '/public/admin/sms.php');
record('U8', 'SMS provider configuration, send functions and administration endpoint are removed from the active application', $smsProviderRemoved);
record('U9', 'Database-backed rate limiter enforces a fixed window, separates identities and resets at the next window', (function (): bool {
    $scope = 'unit-test-' . bin2hex(random_bytes(4));
    $now = time(); $window = 60; $nextWindow = (intdiv($now, $window) + 1) * $window;
    $hashA = hash('sha256', $scope . "\0" . 'synthetic-user-a');
    $hashB = hash('sha256', $scope . "\0" . 'synthetic-user-b');
    try {
        $a = rate_limit_allow($scope, 'synthetic-user-a', 2, $window, $now);
        $b = rate_limit_allow($scope, 'synthetic-user-a', 2, $window, $now);
        $c = rate_limit_allow($scope, 'synthetic-user-a', 2, $window, $now);
        $other = rate_limit_allow($scope, 'synthetic-user-b', 2, $window, $now);
        $reset = rate_limit_allow($scope, 'synthetic-user-a', 2, $window, $nextWindow);
        return $a && $b && !$c && $other && $reset;
    } finally {
        db_exec('DELETE FROM rate_limit_buckets WHERE bucket_hash IN (?, ?)', [$hashA, $hashB]);
    }
})());

record('U10', 'PHP runtime guard enforces current security patch levels and accepts supported stable PHP 8.2 through 8.6 branches', (function (): bool {
    $cases = [
        80100 => false,
        80235 => false, 80236 => true,
        80336 => false, 80337 => true,
        80427 => false, 80428 => true,
        80512 => false, 80513 => true,
        80600 => true, 80601 => true,
        80700 => false,
        90000 => false,
    ];
    foreach ($cases as $version => $expectedSafe) {
        if ((php_runtime_security_issue($version, '2026-11-19') === null) !== $expectedSafe) { return false; }
    }
    return php_runtime_upgrade_notice(80235, '2026-11-19') !== null
        && php_runtime_upgrade_notice(80337, '2026-11-19') === null
        && php_runtime_security_issue(80235, '2027-01-01') !== null
        && php_runtime_security_issue(80236, '2027-01-01') !== null
        && php_runtime_upgrade_notice(80235, '2027-01-01') === null;
})());

$promptSource = (string) file_get_contents(APP_ROOT . '/tools/cli_prompt.php');
$setupPromptSource = (string) file_get_contents(APP_ROOT . '/tools/setup_xampp.php');
$adminPromptSource = (string) file_get_contents(APP_ROOT . '/tools/create_admin.php');
record('U11', 'Setup/admin password input uses the shared hidden-input helper instead of echoing typed secrets',
    str_contains($promptSource, 'Read-Host -Prompt $prompt -AsSecureString')
    && str_contains($promptSource, 'stty -echo')
    && str_contains($setupPromptSource, 'cli_prompt_secret(')
    && str_contains($adminPromptSource, 'cli_prompt_secret(')
    && !str_contains($setupPromptSource, 'input is visible')
    && !str_contains($adminPromptSource, 'it is visible on Windows'));

record('U13', 'XAMPP setup preflight requires ZIP support for complete system backup and restore',
    str_contains($setupPromptSource, "['pdo_mysql', 'fileinfo', 'zip']")
    && str_contains($setupPromptSource, 'zip is required for complete system backup/restore'));

record('U14', 'XAMPP preflight requires direct-web deny rules for private source/storage folders and disables public directory indexes',
    str_contains($setupPromptSource, "['app', 'database', 'docs', 'storage', 'tests', 'tools']")
    && str_contains($setupPromptSource, "Require all denied")
    && str_contains($setupPromptSource, "Deny from all")
    && str_contains($setupPromptSource, "public/.htaccess")
    && str_contains($setupPromptSource, "Options -Indexes"));

record('U15', 'Production can fail closed on plain HTTP without redirecting to an untrusted Host header',
    str_contains((string) file_get_contents(APP_ROOT . '/app/bootstrap.php'), 'BIRMS requires HTTPS for this deployment')
    && str_contains((string) file_get_contents(APP_ROOT . '/app/core.php'), "'BIRMS_REQUIRE_HTTPS' => ['security', 'require_https']")
    && str_contains((string) file_get_contents(APP_ROOT . '/app/config.local.php.example'), "'require_https' => false"));

$xamppGuideSource = (string) file_get_contents(APP_ROOT . '/README_XAMPP.md');
$legacyXamppGuideSource = (string) file_get_contents(APP_ROOT . '/docs/README_XAMPP.md');
record('U16', 'XAMPP setup messages and documentation direct operators to the reviewed release guide instead of stale branch instructions',
    str_contains($setupPromptSource, 'exact BIRMS release branch or approved tag')
    && !str_contains($setupPromptSource, 'john/phase2-kiosk-no-sms')
    && !str_contains($setupPromptSource, 'current main branch')
    && str_contains($setupPromptSource, 'repository-root README_XAMPP.md')
    && str_contains($xamppGuideSource, 'fresh Windows/XAMPP installation')
    && str_contains($legacyXamppGuideSource, '../README_XAMPP.md')
    && !str_contains($legacyXamppGuideSource, 'current main-branch ZIP'));

$resultsBeforeReporterProbe = $results;
$results = [];
ob_start();
record('U12-PROBE', 'Synthetic failure-reporting probe', false, 'intentional diagnostic probe');
$reportProbeOutput = (string) ob_get_clean();
$reportProbeRows = $results;
$results = $resultsBeforeReporterProbe;
$reportProbeRow = $reportProbeRows[0] ?? null;
record('U12', 'A failed assertion remains recorded as FAIL with its diagnostic text and does not disappear from the result collection',
    is_array($reportProbeRow)
    && ($reportProbeRow[0] ?? '') === 'U12-PROBE'
    && ($reportProbeRow[2] ?? '') === 'FAIL'
    && ($reportProbeRow[3] ?? '') === 'intentional diagnostic probe'
    && str_contains($reportProbeOutput, 'FAIL')
    && str_contains($reportProbeOutput, 'intentional diagnostic probe'));

$emailSettingBefore = db_val("SELECT setting_value FROM settings WHERE setting_key = 'email_enabled'");
$emailGuardOutput = [];
$emailGuardExit = 99;
$emailGuardScript = tempnam(sys_get_temp_dir(), 'birms-email-guard-');
if ($emailGuardScript !== false) {
    try {
        db_exec(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('email_enabled', '1')
             ON DUPLICATE KEY UPDATE setting_value = '1'"
        );
        $emailGuardProbe = "<?php\n"
            . "putenv('BIRMS_EMAIL_ENABLED=false');\n"
            . "putenv('BIRMS_DB_NAME=barangay_db_work');\n"
            . "require " . var_export(APP_ROOT . '/tests/run_modules.php', true) . ";\n";
        if (file_put_contents($emailGuardScript, $emailGuardProbe) !== false) {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($emailGuardScript) . ' 2>&1', $emailGuardOutput, $emailGuardExit);
        } else {
            $emailGuardOutput[] = 'Unable to write the email-preflight probe.';
        }
    } finally {
        @unlink($emailGuardScript);
        if ($emailSettingBefore === null) {
            db_exec("DELETE FROM settings WHERE setting_key = 'email_enabled'");
        } else {
            db_exec("UPDATE settings SET setting_value = ? WHERE setting_key = 'email_enabled'", [(string) $emailSettingBefore]);
        }
    }
}
$emailGuardText = implode("\n", $emailGuardOutput);
record('U13', 'Module tests refuse to run when the saved email setting is enabled, preventing delivery to real residents',
    $emailGuardExit === 2
    && str_contains($emailGuardText, 'REFUSED: real email notifications are enabled.')
    && !str_contains($emailGuardText, 'BIRMS module tests  base='));

$phpFiles = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/public', FilesystemIterator::SKIP_DOTS)) as $f) { if (str_ends_with((string) $f, '.php')) { $phpFiles[] = (string) $f; } }
$pdoInPublic = array_filter($phpFiles, fn($f) => preg_match('/new PDO|mysql:host=/', (string) file_get_contents($f)));
record('S1', 'Database connection exists in ONE place, not in any public page (finding L4)', !$pdoInPublic);
$appPhpFiles = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/app', FilesystemIterator::SKIP_DOTS)) as $f) { if (str_ends_with((string) $f, '.php')) { $appPhpFiles[] = (string) $f; } }
$inline = array_filter(array_merge($phpFiles, $appPhpFiles), fn($f) => preg_match('/\sstyle="|\son[a-z]+="|<script(?![^>]*\ssrc=)/i', (string) file_get_contents($f)));
record('S2', 'No inline styles or scripts (strict Content-Security-Policy)', !$inline, $inline ? implode(',', array_map('basename', $inline)) : '');

$bootstrapCss = (string) file_get_contents(APP_ROOT . '/public/assets/vendor/bootstrap/css/bootstrap.min.css');
$bootstrapJs = (string) file_get_contents(APP_ROOT . '/public/assets/vendor/bootstrap/js/bootstrap.bundle.min.js');
$iconsCss = (string) file_get_contents(APP_ROOT . '/public/assets/vendor/bootstrap-icons/bootstrap-icons.min.css');
$fontWoff2 = APP_ROOT . '/public/assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2';
$fontWoff = APP_ROOT . '/public/assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff';
record('S3', 'Bundled Bootstrap assets use pinned reviewed releases and both referenced icon fonts exist',
    str_contains($bootstrapCss, 'Bootstrap  v5.3.8')
    && str_contains($bootstrapJs, 'Bootstrap v5.3.8')
    && str_contains($iconsCss, 'Bootstrap Icons v1.13.1')
    && str_contains($iconsCss, 'fonts/bootstrap-icons.woff2')
    && str_contains($iconsCss, 'fonts/bootstrap-icons.woff')
    && is_file($fontWoff2) && filesize($fontWoff2) > 1000
    && is_file($fontWoff) && filesize($fontWoff) > 1000);

/* ------------------------------------------------------------ http: access control */
$anon = new Http($base);
$prot = ['/dashboard.php', '/admin/users.php', '/admin/user_edit.php', '/admin/audit.php', '/admin/audit_export.php', '/account/password.php', '/search.php'];
$okAll = true; foreach ($prot as $p) { $r = $anon->get($p); if ($r['status'] !== 302 || !str_contains(loc($r), 'index.php')) { $okAll = false; } }
record('H1', 'Protected pages redirect to sign-in when signed out', $okAll);
$r = $anon->get('/index.php'); $h = $r['headers'];
record('H2', 'Sign-in page loads with a CSRF token and security headers', $r['status'] === 200 && str_contains($r['body'], 'name="_csrf"') && ($h['x-content-type-options'] ?? '') === 'nosniff' && ($h['x-frame-options'] ?? '') === 'DENY' && isset($h['content-security-policy'], $h['referrer-policy']));
$r = $anon->post('/index.php', ['username' => $fx['clerk'], 'password' => TP]);
record('H3', 'Sign-in POST without a CSRF token is rejected (403)', $r['status'] === 403);
$r = $anon->login($fx['clerk'], 'Wrong-Pass-1'); $after = $anon->get('/dashboard.php');
record('H4', 'Wrong password: back to sign-in with a fixed message, no session', $r['status'] === 302 && str_contains(loc($r), 'm=invalid') && $after['status'] === 302);
$r = $anon->login("x' OR '1'='1", "x' OR '1'='1");
record('H5', 'SQL injection in the sign-in form is rejected', str_contains(loc($r), 'm=invalid'));
$pre = new Http($base); $pre->get('/index.php'); $before = file_get_contents($pre->jar);
preg_match('/BIRMSSESS\s+(\S+)/', (string) $before, $m1);
$r = $pre->login($fx['clerk'], TP); $cookie = implode(' | ', $r['cookies']); $afterJar = file_get_contents($pre->jar); preg_match('/BIRMSSESS\s+(\S+)/', (string) $afterJar, $m2);
record('H6', 'Sign-in works; cookie is HttpOnly + SameSite; session id changes at login', $r['status'] === 302 && str_contains(loc($r), 'dashboard.php') && stripos($cookie, 'httponly') !== false && stripos($cookie, 'samesite=lax') !== false && ($m1[1] ?? 'a') !== ($m2[1] ?? 'a'), $cookie === '' ? 'no cookie' : '');
$roleLabel = ['admin' => 'Admin', 'captain' => 'Chairman (Punong Barangay)', 'secretary' => 'Secretary', 'clerk' => 'Staff'];
$okAll = true; $dashboardProblems = [];
foreach ($sessions as $role => $s) {
    $r = $s->get('/dashboard.php');
    if ($r['status'] !== 200 || !str_contains($r['body'], $roleLabel[$role]) || leaks($r)) {
        $okAll = false;
        $dashboardProblems[] = $role . ': HTTP ' . $r['status']
            . '; role-label=' . (str_contains($r['body'], $roleLabel[$role]) ? 'yes' : 'no')
            . '; leaks=' . (leaks($r) ? 'yes' : 'no')
            . '; body=' . substr(trim(strip_tags((string) $r['body'])), 0, 600);
    }
}
record('H7', 'Dashboard loads for all four roles with no error text or file paths', $okAll, implode(' | ', $dashboardProblems));

/* RBAC matrix aligned with the revised SRS: account and audit administration are Admin-only. */
$matrix = ['/admin/users.php' => ['admin'], '/admin/user_edit.php' => ['admin'], '/admin/audit.php' => ['admin'], '/admin/audit_export.php' => ['admin']];
$okAll = true; $why = '';
foreach ($matrix as $path => $allowed) { foreach ($sessions as $role => $s) {
    $r = $s->get($path); $want = in_array($role, $allowed, true) ? 200 : 403;
    if ($r['status'] !== $want) { $okAll = false; $why .= "{$role} {$path} got {$r['status']} want {$want}; "; }
} }
record('H8', 'Role matrix enforced on the server for every admin page and role', $okAll, $why);
$tok = $sessions['clerk']->token('/dashboard.php'); $nUsers = (int) db_val('SELECT COUNT(*) FROM users');
$r = $sessions['clerk']->post('/admin/user_edit.php', ['_csrf' => $tok, 'username' => 'zz_test_evil', 'full_name' => 'Evil User', 'role' => 'admin']);
record('H9', 'A clerk cannot create users even with a valid token (403, nothing saved)', $r['status'] === 403 && (int) db_val('SELECT COUNT(*) FROM users') === $nUsers);

/* CSRF */
$a = $sessions['admin'];
$r = $a->post('/admin/user_edit.php', ['username' => 'zz_test_nocsrf', 'full_name' => 'No Token', 'role' => 'clerk']);
record('H10', 'POST without a CSRF token is rejected and saves nothing', $r['status'] === 403 && !db_val("SELECT COUNT(*) FROM users WHERE username = 'zz_test_nocsrf'"));
$r = $a->post('/admin/user_edit.php', ['_csrf' => str_repeat('a', 64), 'username' => 'zz_test_badcsrf', 'full_name' => 'Bad Token', 'role' => 'clerk']);
record('H11', 'POST with a WRONG CSRF token is rejected and saves nothing', $r['status'] === 403 && !db_val("SELECT COUNT(*) FROM users WHERE username = 'zz_test_badcsrf'"));
$r = $a->post('/admin/user_edit.php', ['_csrf' => $a->token('/admin/user_edit.php'), 'username' => 'zz_test_new1', 'full_name' => 'Fresh Person', 'role' => 'clerk', 'temp_password' => 'Temp-Pass-2026a', 'contact_number' => '09171234567']);
$created = db_one("SELECT user_id, must_change_password, status FROM users WHERE username = 'zz_test_new1'");
record('H12', 'Admin creates a user with a valid token; forced password change is set', $r['status'] === 302 && $created !== null && (int) $created['must_change_password'] === 1);
$r = $a->post('/admin/user_edit.php', ['_csrf' => $a->token('/admin/user_edit.php'), 'username' => 'bad name!', 'full_name' => '<b>x</b>', 'role' => 'hacker', 'email' => 'nope', 'contact_number' => '---']);
record('H13', 'Invalid user input is rejected with messages (200, nothing saved)', $r['status'] === 200 && str_contains($r['body'], 'alert-danger') && !db_val("SELECT COUNT(*) FROM users WHERE username = 'bad name!'"));

/* forced password change flow */
$f = new Http($base); $f->login('zz_test_new1', 'Temp-Pass-2026a');
$r1 = $f->get('/dashboard.php'); $r2 = $f->get('/admin/users.php'); $r3 = $f->get('/account/password.php');
record('H14', 'Temporary password forces the change page before anything else', str_contains(loc($r1), 'account/password.php') && str_contains(loc($r2), 'account/password.php') && $r3['status'] === 200);
$tk = $f->token('/account/password.php');
$weak = $f->post('/account/password.php', ['_csrf' => $tk, 'current_password' => 'Temp-Pass-2026a', 'new_password' => 'short', 'confirm_password' => 'short']);
$good = $f->post('/account/password.php', ['_csrf' => $f->token('/account/password.php'), 'current_password' => 'Temp-Pass-2026a', 'new_password' => 'Brand-New-Pass-77', 'confirm_password' => 'Brand-New-Pass-77']);
$dash = $f->get('/dashboard.php');
record('H15', 'Weak new password refused; strong one accepted; dashboard then opens', $weak['status'] === 200 && str_contains($weak['body'], 'alert-danger') && $good['status'] === 302 && $dash['status'] === 200);

/* lockout + unlock */
$lk = new Http($base); $lockUser = $fx['secretary'];
for ($i = 0; $i < 5; $i++) { $lk->login($lockUser, 'Wrong-Pass-' . $i); }
$r = $lk->login($lockUser, TP);
$blocked = str_contains(loc($r), 'm=locked');
$uid = (int) db_val('SELECT user_id FROM users WHERE username = ?', [$lockUser]);
$a->post('/admin/user_action.php', ['_csrf' => $a->token('/admin/user_edit.php?id=' . $uid), 'id' => $uid, 'action' => 'unlock']);
$r = $lk->login($lockUser, TP);
record('H16', 'Five wrong passwords lock sign-in (even with the right password); admin unlock restores it', $blocked && str_contains(loc($r), 'dashboard.php'));

/* deactivated account */
$dc = new Http($base); $dc->login($fx['clerk'], TP); $okBefore = $dc->get('/dashboard.php')['status'] === 200;
$cid = (int) db_val('SELECT user_id FROM users WHERE username = ?', [$fx['clerk']]);
$a->post('/admin/user_action.php', ['_csrf' => $a->token('/admin/user_edit.php?id=' . $cid), 'id' => $cid, 'action' => 'deactivate']);
$r = $dc->get('/dashboard.php');
$inactiveLogin = (new Http($base))->login($fx['clerk'], TP);
$unknownLogin = (new Http($base))->login('zz_missing_' . bin2hex(random_bytes(4)), TP);
$genericLoginMessage = (new Http($base))->get('/index.php?m=invalid');
$sameLoginFailure = str_contains(loc($inactiveLogin), 'm=invalid')
    && str_contains(loc($unknownLogin), 'm=invalid')
    && str_contains($genericLoginMessage['body'], 'Invalid username or password.')
    && !str_contains($genericLoginMessage['body'], 'This account is inactive');
record(
    'H17',
    'Deactivation ends an open session and inactive-account sign-in is indistinguishable from an unknown username',
    $okBefore && $r['status'] === 302 && $sameLoginFailure
);
$a->post('/admin/user_action.php', ['_csrf' => $a->token('/admin/user_edit.php?id=' . $cid), 'id' => $cid, 'action' => 'activate']);

/* self protection */
$aid = (int) db_val('SELECT user_id FROM users WHERE username = ?', [$fx['admin']]);
$a->post('/admin/user_action.php', ['_csrf' => $a->token('/dashboard.php'), 'id' => $aid, 'action' => 'deactivate']);
record('H18', 'An administrator cannot deactivate their own account', db_val('SELECT status FROM users WHERE user_id = ?', [$aid]) === 'active');

/* logout */
$lo = new Http($base); $lo->login($fx['captain'], TP);
$lo->get('/logout.php'); $stay = $lo->get('/dashboard.php')['status'] === 200;
$noTok = $lo->post('/logout.php', []); $stay2 = $lo->get('/dashboard.php')['status'] === 200;
$ok = $lo->post('/logout.php', ['_csrf' => $lo->token('/dashboard.php')]); $gone = $lo->get('/dashboard.php')['status'] === 302;
record('L1', 'Sign-out: GET link does nothing; POST needs a token; then the session is gone (finding L1)', $stay && $noTok['status'] === 403 && $stay2 && str_contains(loc($ok), 'm=bye') && $gone);

/* odd input */
$bad = [];
$resp = [
    $anon->get('/index.php?m[]=x'), $anon->post('/index.php', ['_csrf' => $anon->token('/index.php'), 'username' => ['a'], 'password' => ['b']]),
    $a->get('/admin/users.php?page[]=1&q[]=x&role[]=y&status[]=z'), $a->get('/admin/audit.php?from[]=x&to[]=y&user[]=1&module[]=m&status[]=s&q[]=q&page[]=2'),
    $a->get('/admin/users.php?page=-5&q=' . str_repeat('A', 5000)), $a->get('/admin/user_edit.php?id[]=1'), $a->get('/admin/user_edit.php?id=99999999'),
];
foreach ($resp as $i => $r) { if ($r['status'] >= 500 || leaks($r)) { $bad[] = $i . ':' . $r['status']; } }
record('M4', 'Array / oversized / odd parameters never crash a page or leak errors (finding M4)', !$bad, implode(',', $bad));
$r = $anon->get('/index.php?m=%3Cscript%3Ealert(1)%3C/script%3E'); $r2 = $anon->get('/index.php?m=Account+locked+call+0917');
record('L2', 'Message text in the URL is never displayed (finding L2)', !str_contains($r['body'], '<script>alert') && !str_contains($r2['body'], 'call 0917'));

/* every sidebar link must open for every role: no dead links (finding M6) */
$crawlBad = []; $crawled = 0;
foreach ($sessions as $role => $s) {
    $d = $s->get('/dashboard.php');
    preg_match_all('~class="nav-link-item[^"]*"\s+href="([^"]+)"~', $d['body'], $m);
    foreach (array_unique($m[1]) as $href) {
        $path = html_entity_decode($href);
        if ($basePath !== '' && str_starts_with($path, $basePath)) { $path = substr($path, strlen($basePath)); }
        $r = $s->get($path); $crawled++;
        if ($r['status'] !== 200 || leaks($r)) { $crawlBad[] = "{$role}:{$path}={$r['status']}"; }
    }
}
record('H19', 'Every sidebar link opens for every role; no dead links or error text (finding M6)', $crawled >= 10 && !$crawlBad, $crawlBad ? implode(', ', $crawlBad) : "{$crawled} links checked");

/* audit trail */
db_exec("INSERT INTO audit_log (username_snapshot, action, module, status, remarks) VALUES ('@sneaky', '=SUM(1+1)', 'Test', 'Success', '+cmd|calc')");
db_exec('INSERT INTO audit_log (username_snapshot, action, module, status, remarks) VALUES (?, ?, ?, ?, ?)', ["\t@control_formula", "\t=SUM(1+1)", 'Test', 'Success', "\t+cmd|calc"]);
$csv = $a->get('/admin/audit_export.php');
$lines = preg_split('/\r?\n/', ltrim($csv['body'], "\xEF\xBB\xBF")) ?: []; $formula = false;
foreach ($lines as $ln) { foreach (str_getcsv($ln, ',', '"', '\\') as $cell) { if (is_string($cell) && preg_match('/^[\x00-\x20]*[=+\-@]/', $cell) === 1) { $formula = true; } } }
record('A1', 'CSV export works for the admin and neutralizes spreadsheet formulas', $csv['status'] === 200 && str_contains($csv['headers']['content-type'] ?? '', 'text/csv') && str_starts_with($csv['body'], "\xEF\xBB\xBFWhen,User") && !$formula);
$av = $a->get('/admin/audit.php?status=Failed'); $av2 = $a->get('/admin/audit.php?from=2023-02-31&to=garbage');
record('A2', 'Audit viewer filters work; impossible dates are ignored', $av['status'] === 200 && str_contains($av['body'], 'pill-red') && $av2['status'] === 200);
$need = ['login' => 0, 'login_failed' => 0, 'login_blocked' => 0, 'user_created' => 0, 'access_denied' => 0, 'csrf_rejected' => 0, 'user_deactivated' => 0, 'user_unlocked' => 0, 'password_changed' => 0, 'logout' => 0, 'audit_exported' => 0];
foreach ($need as $k => $_) { $need[$k] = (int) db_val('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$k]); }
$missing = array_keys(array_filter($need, fn($n) => $n < 1));
record('A3', 'Every event type left an audit row (sign-in, failures, lockout, denials, CSRF, user changes, export)', !$missing, implode(',', $missing));
$sameTx = (int) db_val("SELECT COUNT(*) FROM audit_log WHERE action = 'user_created' AND username_snapshot = ? AND entity_id = ?", [$fx['admin'], $created['user_id'] ?? 0]);
record('A4', 'User creation and its audit row were saved together', $sameTx === 1);
$beforeCnt = (int) db_val('SELECT COUNT(*) FROM audit_log WHERE user_id IS NOT NULL AND username_snapshot = ?', [$fx['secretary']]);
db_exec('DELETE FROM users WHERE username = ?', [$fx['secretary']]);
$afterCnt = (int) db_val('SELECT COUNT(*) FROM audit_log WHERE username_snapshot = ?', [$fx['secretary']]);
record('A5', 'Deleting a user keeps their audit rows (username snapshot) (finding H4, audit part)', $beforeCnt > 0 && $afterCnt >= $beforeCnt);


/* M9 failure injection: cause an audit INSERT to fail without DDL privileges. */
$rollbackUsername = 'zz_test_rollback';
db_exec('DELETE FROM users WHERE username = ?', [$rollbackUsername]);
$auditInsertFailed = false;
try {
    db_transaction(function () use ($rollbackUsername): void {
        db_exec(
            "INSERT INTO users (username, password_hash, full_name, role, status, must_change_password) VALUES (?, ?, ?, 'clerk', 'active', 0)",
            [$rollbackUsername, password_hash('Audit-Failure-Test-2026', PASSWORD_DEFAULT), 'Rollback Check']
        );
        // audit_log.remarks is VARCHAR(1000). Strict SQL mode must reject this value,
        // simulating a failed audit write using the restricted application DB account.
        db_exec(
            "INSERT INTO audit_log (username_snapshot, action, module, status, remarks) VALUES (?, 'user_created', 'Users', 'Success', ?)",
            [$rollbackUsername, str_repeat('X', 1001)]
        );
    });
} catch (Throwable $e) {
    $auditInsertFailed = true;
}
$rollbackUserSaved = (int) db_val('SELECT COUNT(*) FROM users WHERE username = ?', [$rollbackUsername]) > 0;
record(
    'A6',
    'A failed audit INSERT rolls back preceding action data without elevated privileges',
    $auditInsertFailed && !$rollbackUserSaved,
    $auditInsertFailed ? ($rollbackUserSaved ? 'audit failed but user row remained' : 'audit INSERT failed; user row rolled back') : 'audit INSERT unexpectedly succeeded'
);

/* exposure check (needs the project root URL, e.g. XAMPP) */
if ($root === null) { record('E1', 'Private folders are not downloadable (needs --root=http://localhost/birms)', null, 'skipped'); }
else {
    $c = new Http($root); $okAll = true; $why = '';
    foreach (['/database/migrations/001_core.sql', '/app/core.php', '/app/config.local.php', '/storage/logs/php-error.log', '/tests/run_tests.php', '/tools/migrate.php', '/docs/README_XAMPP.md'] as $p) {
        $r = $c->get($p); if (!in_array($r['status'], [403, 404], true)) { $okAll = false; $why .= "{$p}={$r['status']} "; }
    }
    record('E1', 'Private folders (database, app, storage, tests, tools, docs) are not downloadable (finding M7)', $okAll, $why);
}

/* ------------------------------------------------------------ cleanup */
db_exec("DELETE FROM users WHERE username LIKE 'zz\\_test\\_%'");
db_exec("DELETE FROM login_failures WHERE username LIKE 'zz\\_test\\_%' OR username LIKE 'x%'");
db_exec("DELETE FROM audit_log WHERE module = 'Test'");

$pass = count(array_filter($results, fn($r) => $r[2] === 'PASS'));
$fail = count(array_filter($results, fn($r) => $r[2] === 'FAIL'));
$skip = count(array_filter($results, fn($r) => $r[2] === 'NOT TESTED'));
echo str_repeat('-', 78) . "\nPASS {$pass}   FAIL {$fail}   NOT TESTED {$skip}   (total " . count($results) . ")\n";
if ($fail > 0) {
    echo "FAILED CHECKS (retained; fix the cause rather than removing the test):\n";
    foreach ($results as [$testId, $testName, $testStatus, $testNote]) {
        if ($testStatus === 'FAIL') {
            echo " - {$testId}: {$testName}" . ($testNote !== '' ? " [{$testNote}]" : '') . "\n";
        }
    }
}
if ($skip > 0) {
    echo "NOT TESTED CHECKS (investigate before release):\n";
    foreach ($results as [$testId, $testName, $testStatus, $testNote]) {
        if ($testStatus === 'NOT TESTED') {
            echo " - {$testId}: {$testName}" . ($testNote !== '' ? " [{$testNote}]" : '') . "\n";
        }
    }
}
exit($fail > 0 || $skip > 0 ? 1 : 0);
