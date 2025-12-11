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
if (!defined('LOCALES') || !is_array(LOCALES) || count(LOCALES) < 1) {
    fwrite(STDERR, "LOCALES must be defined as a non-empty array." . PHP_EOL);
    exit(1);
}

$mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_BASE);
if ($mysqli->connect_errno) {
    fwrite(STDERR, 'Database connection failed: ' . $mysqli->connect_error . PHP_EOL);
    exit(1);
}
$mysqli->set_charset('utf8mb4');

// Parse CLI arguments
$langArg = 'all';
$batchSize = 5;
$restart = false;
$summaryOnly = false;
$outputCsvPath = null;

foreach ($argv as $arg) {
    if (preg_match('/^--lang=([^\s]+)$/', (string)$arg, $m)) {
        $langArg = $m[1];
        continue;
    }
    if (preg_match('/^--batch=(\d+)$/', (string)$arg, $m)) {
        $batchSize = max(1, (int)$m[1]);
        continue;
    }
    if ($arg === '--restart') {
        $restart = true;
        continue;
    }
    if ($arg === '--summary') {
        $summaryOnly = true;
        continue;
    }
    if (preg_match('/^--output=([^\s]+)$/', (string)$arg, $m)) {
        $outputCsvPath = $m[1];
        continue;
    }
}

$locales = array_map('strval', LOCALES);

// Determine locales to compare based on --lang
$compareLocales = [];
if ($langArg === 'all') {
    $compareLocales = $locales;
} else {
    $requestedCodes = array_filter(array_map('trim', explode(',', $langArg)), static function ($v) {
        return $v !== '';
    });
    if (empty($requestedCodes)) {
        $requestedCodes = ['all'];
    }
    foreach ($locales as $locale) {
        [$langCode] = explode('_', $locale, 2) + [1 => ''];
        $langCode = strtolower($langCode);
        foreach ($requestedCodes as $code) {
            $code = strtolower($code);
            if ($code === 'all' || $code === $langCode) {
                $compareLocales[] = $locale;
                break;
            }
        }
    }
}

$compareLocales = array_values(array_unique($compareLocales));
if (empty($compareLocales)) {
    fwrite(STDERR, 'No locales selected based on --lang option.' . PHP_EOL);
    $mysqli->close();
    exit(1);
}

// Ensure backup table exists
$backupTable = 'msgstr_backup';
$checkSql = "SHOW TABLES LIKE '" . $mysqli->real_escape_string($backupTable) . "'";
$checkResult = $mysqli->query($checkSql);
if (!$checkResult || $checkResult->num_rows === 0) {
    fwrite(STDERR, "Backup table '{$backupTable}' does not exist. Run gtool_backup.php first." . PHP_EOL);
    if ($checkResult) {
        $checkResult->free();
    }
    $mysqli->close();
    exit(1);
}
$checkResult->free();

// State handling for resume
$stateDir = $rootDir . '/storage/cli_state';
if (!is_dir($stateDir) && !mkdir($stateDir, 0777, true) && !is_dir($stateDir)) {
    fwrite(STDERR, 'Unable to create state directory: ' . $stateDir . PHP_EOL);
    $mysqli->close();
    exit(1);
}
$stateFile = $stateDir . '/gtool_compare_state.json';

// Prepare CSV output if requested
$csvHandle = null;
$csvPath = null;
if ($outputCsvPath !== null) {
    $exportDir = $rootDir . '/storage/cli_exports';
    if (!is_dir($exportDir) && !mkdir($exportDir, 0777, true) && !is_dir($exportDir)) {
        fwrite(STDERR, 'Unable to create export directory: ' . $exportDir . PHP_EOL);
        $mysqli->close();
        exit(1);
    }

    if ($outputCsvPath === '' || $outputCsvPath === 'csv') {
        $timestamp = date('Ymd_His');
        $csvPath = $exportDir . "/compare_diff_{$timestamp}.csv";
    } else {
        // If no directory separator, place inside exportDir
        if (!str_contains($outputCsvPath, DIRECTORY_SEPARATOR)) {
            $csvPath = $exportDir . '/' . ltrim($outputCsvPath, '/');
        } else {
            $csvPath = $outputCsvPath;
        }
    }

    $csvHandle = fopen($csvPath, 'w');
    if ($csvHandle === false) {
        fwrite(STDERR, 'Unable to open CSV file for writing: ' . $csvPath . PHP_EOL);
        $mysqli->close();
        exit(1);
    }
    // Header: msgid_id, msgid, locale, backup, current
    fputcsv($csvHandle, ['msgid_id', 'msgid', 'locale', 'backup_str', 'current_str']);
}

$state = [
    'backup_table'   => $backupTable,
    'lang_arg'       => $langArg,
    'batch'          => $batchSize,
    'last_msgid_id'  => null,
    'last_locale'    => null,
];

if (!$summaryOnly && !$restart && file_exists($stateFile)) {
    $raw = file_get_contents($stateFile);
    if ($raw !== false) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)
            && ($decoded['backup_table'] ?? null) === $backupTable
            && ($decoded['lang_arg'] ?? null) === $langArg
            && (int)($decoded['batch'] ?? 0) === $batchSize
        ) {
            $state = array_merge($state, $decoded);
        }
    }
}

fwrite(STDOUT, "gtool_compare starting" . PHP_EOL);
fwrite(STDOUT, "  Backup table: {$backupTable}" . PHP_EOL);
fwrite(STDOUT, "  Locales:      " . implode(', ', $compareLocales) . PHP_EOL);
fwrite(STDOUT, "  Batch size:   {$batchSize}" . PHP_EOL);
if ($summaryOnly) {
    fwrite(STDOUT, "  Mode:         summary (count only)" . PHP_EOL);
}
if ($csvPath !== null) {
    fwrite(STDOUT, "  CSV output:   {$csvPath}" . PHP_EOL);
}
elseif ($state['last_msgid_id'] !== null && $state['last_locale'] !== null) {
    fwrite(STDOUT, "  Resuming after msgid_id={$state['last_msgid_id']}, locale={$state['last_locale']}" . PHP_EOL);
} elseif ($restart && file_exists($stateFile)) {
    fwrite(STDOUT, "  Restart requested: ignoring previous state." . PHP_EOL);
}

// Load all msgids to have a stable ordering
$msgidSql = 'SELECT `id`, `msgid` FROM `msgid` ORDER BY `id`';
$msgidResult = $mysqli->query($msgidSql);
if (!$msgidResult) {
    fwrite(STDERR, 'Failed to load msgid data: ' . $mysqli->error . PHP_EOL);
    $mysqli->close();
    exit(1);
}
$msgids = [];
while ($row = $msgidResult->fetch_assoc()) {
    $msgids[(int)$row['id']] = (string)$row['msgid'];
}
$msgidResult->free();

if (empty($msgids)) {
    fwrite(STDOUT, 'No msgid rows found.' . PHP_EOL);
    $mysqli->close();
    if (file_exists($stateFile)) {
        unlink($stateFile);
    }
    exit(0);
}

// Build a streaming query that joins msgstr and msgstr_backup per msgid_id + locale
$localeSelects = [];
foreach ($compareLocales as $locale) {
    $localeEsc = $mysqli->real_escape_string($locale);
    $localeSelects[] = "SELECT '{$localeEsc}' AS locale";
}
$localeListSql = implode(' UNION ALL ', $localeSelects);

// Prepare ordered msgid list for limit of scope
$orderedMsgids = array_keys($msgids);
sort($orderedMsgids, SORT_NUMERIC);
$minId = reset($orderedMsgids);
$maxId = end($orderedMsgids);

$sql = "SELECT m.id AS msgid_id,
               locales.locale AS locale,
               cur.str AS current_str,
               bak.str AS backup_str
        FROM msgid AS m
        CROSS JOIN ({$localeListSql}) AS locales
        LEFT JOIN msgstr AS cur
          ON cur.msgid_id = m.id AND cur.locale = locales.locale
        LEFT JOIN {$backupTable} AS bak
          ON bak.msgid_id = m.id AND bak.locale = locales.locale
        WHERE m.id BETWEEN {$minId} AND {$maxId}
        ORDER BY m.id, locales.locale";

$result = $mysqli->query($sql);
if (!$result) {
    fwrite(STDERR, 'Failed to compare translations: ' . $mysqli->error . PHP_EOL);
    $mysqli->close();
    exit(1);
}

$lastMsgidId = $state['last_msgid_id'];
$lastLocale = $state['last_locale'];
$resumeActive = !$summaryOnly && $lastMsgidId !== null && $lastLocale !== null;
$hasResumed = $summaryOnly || !$resumeActive; // if summary or no resume, we are already active

$diffCount = 0;
$totalEntries = 0;
$shownInBatch = 0;

while ($row = $result->fetch_assoc()) {
    $msgidId = (int)$row['msgid_id'];
    $locale = (string)$row['locale'];
    $cur = $row['current_str'];
    $bak = $row['backup_str'];

    // Handle resume: skip until we are past the last seen pair (not used in summary mode)
    if (!$hasResumed && $resumeActive) {
        if ($msgidId > (int)$lastMsgidId) {
            $hasResumed = true;
        } elseif ($msgidId === (int)$lastMsgidId && strcmp($locale, (string)$lastLocale) > 0) {
            $hasResumed = true;
        } else {
            continue;
        }
    }

    // Count all entries where at least one side has a value
    if ($cur !== null || $bak !== null) {
        $totalEntries++;
    }

    if ($cur === $bak) {
        continue;
    }

    $diffCount++;
    $shownInBatch++;

    // Always write diff to CSV if requested
    if ($csvHandle !== null) {
        $msgidText = $msgids[$msgidId] ?? '';
        fputcsv($csvHandle, [
            $msgidId,
            $msgidText,
            $locale,
            $bak === null ? '' : $bak,
            $cur === null ? '' : $cur,
        ]);
    }

    if ($summaryOnly) {
        // In summary mode we only count differences and optionally write CSV
        continue;
    }

    fwrite(STDOUT, "msgid_id={$msgidId} locale={$locale}" . PHP_EOL);
    fwrite(STDOUT, "  BACKUP : " . ($bak === null || $bak === '' ? '<empty>' : $bak) . PHP_EOL);
    fwrite(STDOUT, "  CURRENT: " . ($cur === null || $cur === '' ? '<empty>' : $cur) . PHP_EOL);
    fwrite(STDOUT, str_repeat('-', 40) . PHP_EOL);

    $state['last_msgid_id'] = $msgidId;
    $state['last_locale'] = $locale;

    if ($shownInBatch >= $batchSize) {
        // Save state on each batch boundary
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

        fwrite(STDOUT, "Shown {$shownInBatch} differences. Press Enter for next batch, or 'q' + Enter to quit: ");
        $input = fgets(STDIN);
        $input = $input === false ? '' : trim($input);
        if ($input === 'q' || $input === 'Q') {
            fwrite(STDOUT, "Exiting at msgid_id={$msgidId}, locale={$locale}." . PHP_EOL);
            fwrite(STDOUT, "Total differences seen so far: {$diffCount}" . PHP_EOL);
            $result->free();
            if ($csvHandle !== null) {
                fclose($csvHandle);
            }
            $mysqli->close();
            exit(0);
        }

        $shownInBatch = 0;
    }
}

$result->free();
if ($csvHandle !== null) {
    fclose($csvHandle);
}
$mysqli->close();

// Finished all diffs
if ($summaryOnly) {
    fwrite(STDOUT, "Total entries considered for the selected locales: {$totalEntries}" . PHP_EOL);
    fwrite(STDOUT, "Total differences between msgstr and msgstr_backup for the selected locales: {$diffCount}" . PHP_EOL);
} else {
    if ($diffCount === 0) {
        fwrite(STDOUT, 'No differences between msgstr and msgstr_backup for the selected locales.' . PHP_EOL);
    } else {
        fwrite(STDOUT, "All differences shown." . PHP_EOL);
    }
    fwrite(STDOUT, "Total entries considered for the selected locales: {$totalEntries}" . PHP_EOL);
    fwrite(STDOUT, "Total differences between msgstr and msgstr_backup for the selected locales: {$diffCount}" . PHP_EOL);

    // Clear state when finished completely
    if (file_exists($stateFile)) {
        unlink($stateFile);
    }
}

exit(0);
