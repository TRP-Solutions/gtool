#!/usr/bin/env php
<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line." . PHP_EOL);
    exit(1);
}

$rootDir = dirname(__DIR__);
$configFiles = [
    $rootDir . '/config.php',
    dirname($rootDir) . '/gtool-config.php',
];
foreach ($configFiles as $file) {
    if (file_exists($file)) {
        require_once $file;
    }
}

if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS') || !defined('DB_BASE')) {
    fwrite(STDERR, "Database constants (DB_HOST, DB_USER, DB_PASS, DB_BASE) must be defined." . PHP_EOL);
    exit(1);
}

$mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_BASE);
if ($mysqli->connect_errno) {
    fwrite(STDERR, 'Database connection failed: ' . $mysqli->connect_error . PHP_EOL);
    exit(1);
}
$mysqli->set_charset('utf8mb4');

// Parse CLI arguments (only --force for now)
$force = false;
foreach ($argv as $arg) {
    if ($arg === '--force') {
        $force = true;
        break;
    }
}

$backupTable = 'msgstr_backup';

// Check if backup table already exists
$checkSql = "SHOW TABLES LIKE '" . $mysqli->real_escape_string($backupTable) . "'";
$checkResult = $mysqli->query($checkSql);
if ($checkResult && $checkResult->num_rows > 0 && !$force) {
    fwrite(STDERR, "Backup table '{$backupTable}' already exists. Use --force to overwrite it." . PHP_EOL);
    $checkResult->free();
    $mysqli->close();
    exit(1);
}
if ($checkResult) {
    $checkResult->free();
}

// If force and table exists, drop it first
if ($force) {
    $dropSql = "DROP TABLE IF EXISTS `{$backupTable}`";
    if (!$mysqli->query($dropSql)) {
        fwrite(STDERR, 'Failed to drop existing backup table: ' . $mysqli->error . PHP_EOL);
        $mysqli->close();
        exit(1);
    }
}

// Create backup table with same structure as msgstr
$createSql = "CREATE TABLE `{$backupTable}` LIKE `msgstr`";
if (!$mysqli->query($createSql)) {
    fwrite(STDERR, 'Failed to create backup table: ' . $mysqli->error . PHP_EOL);
    $mysqli->close();
    exit(1);
}

// Copy all data into backup table
$copySql = "INSERT INTO `{$backupTable}` SELECT * FROM `msgstr`";
if (!$mysqli->query($copySql)) {
    fwrite(STDERR, 'Failed to copy data into backup table: ' . $mysqli->error . PHP_EOL);
    $mysqli->close();
    exit(1);
}

$rowsCopied = $mysqli->affected_rows;
$mysqli->close();

fwrite(STDOUT, "msgstr backup completed" . PHP_EOL);
fwrite(STDOUT, "  Backup table: {$backupTable}" . PHP_EOL);
fwrite(STDOUT, "  Rows copied:  {$rowsCopied}" . PHP_EOL);
