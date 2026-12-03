<?php
/**
 * tools/schema_dump.php  (developer tool) Write database/expected_schema.json from the configured WORKING database
 * after migrations. Read-only on the database. Run after adding a migration.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit("Command line only.\n"); }
require __DIR__ . '/../app/core.php';
require __DIR__ . '/schema_lib.php';
$db = (string) config('db.name');
if (preg_match('/(?:_work|_test)$/', $db) !== 1) {
    fwrite(STDERR, "Refusing to write expected_schema.json from a database that is not named *_work or *_test.\n");
    exit(2);
}

$schema = schema_read(schema_connect($db), $db);
$json = json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
$path = APP_ROOT . '/database/expected_schema.json';
$written = file_put_contents($path, $json, LOCK_EX);
if ($written !== strlen($json)) {
    fwrite(STDERR, "Could not write the complete expected schema file.\n");
    exit(1);
}

echo 'Wrote database/expected_schema.json (' . count($schema) . " tables)\n";
