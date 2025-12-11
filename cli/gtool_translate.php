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
if (!defined('DEEPL_API_KEY') || DEEPL_API_KEY === '') {
    fwrite(STDERR, "DEEPL_API_KEY must be defined in config.php." . PHP_EOL);
    exit(1);
}

require_once $rootDir . '/lib/deepl/DeeplTranslator.php';

$mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_BASE);
if ($mysqli->connect_errno) {
    fwrite(STDERR, 'Database connection failed: ' . $mysqli->connect_error . PHP_EOL);
    exit(1);
}
$mysqli->set_charset('utf8mb4');

// Parse CLI arguments
$reset = false;
$maxMsgids = null;
$langArg = 'all';

foreach ($argv as $arg) {
    if ($arg === '--reset') {
        $reset = true;
        continue;
    }
    if (preg_match('/^--limit=(\d+)$/', (string)$arg, $m)) {
        $maxMsgids = (int)$m[1];
        continue;
    }
    if (preg_match('/^--lang=([^\s]+)$/', (string)$arg, $m)) {
        $langArg = $m[1];
        continue;
    }
}

$locales = array_map('strval', LOCALES);
$sourceLocale = $locales[0];
$allTargetLocales = array_slice($locales, 1);
if (empty($allTargetLocales)) {
    fwrite(STDERR, 'Only one locale configured; nothing to translate.' . PHP_EOL);
    exit(1);
}

// Determine target locales from --lang
$targetLocales = [];
if ($langArg === 'all') {
    $targetLocales = $allTargetLocales;
} else {
    $requestedCodes = array_filter(array_map('trim', explode(',', $langArg)), static function ($v) {
        return $v !== '';
    });
    if (empty($requestedCodes)) {
        $requestedCodes = ['all'];
    }
    foreach ($allTargetLocales as $locale) {
        [$langCode] = explode('_', $locale, 2) + [1 => ''];
        $langCode = strtolower($langCode);
        foreach ($requestedCodes as $code) {
            $code = strtolower($code);
            if ($code === 'all' || $code === $langCode) {
                $targetLocales[] = $locale;
                break;
            }
        }
    }
}

$targetLocales = array_values(array_unique($targetLocales));
if (empty($targetLocales)) {
    fwrite(STDERR, 'No target locales selected based on --lang option.' . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "gtool_translate starting" . PHP_EOL);
fwrite(STDOUT, "  Source locale: {$sourceLocale}" . PHP_EOL);
fwrite(STDOUT, "  Target locales: " . implode(', ', $targetLocales) . PHP_EOL);
fwrite(STDOUT, "  Reset mode: " . ($reset ? 'YES' : 'NO (only empty translations)' ) . PHP_EOL);
if ($maxMsgids !== null) {
    fwrite(STDOUT, "  Limit: {$maxMsgids} msgid rows" . PHP_EOL);
}

// Utility: detect locked column
function table_has_column(mysqli $mysqli, string $table, string $column): bool
{
    $tableEsc = $mysqli->real_escape_string($table);
    $columnEsc = $mysqli->real_escape_string($column);
    $sql = "SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$columnEsc}'";
    $result = $mysqli->query($sql);
    return $result && $result->num_rows > 0;
}

function deepl_locale_to_lang(string $locale): string
{
    $parts = explode('_', $locale, 2);
    $lang = strtoupper($parts[0]);
    $region = isset($parts[1]) ? strtoupper($parts[1]) : '';
    if ($lang === 'EN' && in_array($region, ['GB', 'US'], true)) {
        return $lang . '-' . $region;
    }
    if ($lang === 'PT' && $region === 'BR') {
        return 'PT-BR';
    }
    return $lang;
}

$hasLocked = table_has_column($mysqli, 'msgid', 'locked');

// Load msgids
$msgidSql = 'SELECT `id`, `msgid`, `context`' . ($hasLocked ? ', `locked`' : ', 0 AS `locked`') . ' FROM `msgid` ORDER BY `id`';
$msgidResult = $mysqli->query($msgidSql);
if (!$msgidResult) {
    fwrite(STDERR, 'Failed to load msgid data: ' . $mysqli->error . PHP_EOL);
    $mysqli->close();
    exit(1);
}

$msgids = [];
$loadedCount = 0;
while ($row = $msgidResult->fetch_assoc()) {
    $row['id'] = (int)$row['id'];
    $row['locked'] = (int)$row['locked'];
    $msgids[$row['id']] = $row;
    $loadedCount++;
    if ($maxMsgids !== null && $loadedCount >= $maxMsgids) {
        break;
    }
}
$msgidResult->free();

if (empty($msgids)) {
    fwrite(STDOUT, 'No msgid rows found.' . PHP_EOL);
    $mysqli->close();
    exit(0);
}

// Reset translations if requested
if ($reset) {
    fwrite(STDOUT, 'Resetting existing translations for selected target locales...' . PHP_EOL);
    $ids = array_keys($msgids);
    $idList = implode(',', array_map('intval', $ids));
    $localesEsc = array_map(static function ($locale) use ($mysqli) {
        return "'" . $mysqli->real_escape_string($locale) . "'";
    }, $targetLocales);
    $localeList = implode(',', $localesEsc);

    $deleteSql = "DELETE FROM `msgstr` WHERE `msgid_id` IN ({$idList}) AND `locale` IN ({$localeList})";
    if (!$mysqli->query($deleteSql)) {
        fwrite(STDERR, 'Failed to reset translations: ' . $mysqli->error . PHP_EOL);
        $mysqli->close();
        exit(1);
    }
    fwrite(STDOUT, 'Reset complete.' . PHP_EOL);
}

// Load existing translations (after optional reset)
$translations = [];
foreach ($msgids as $id => $_) {
    foreach ($targetLocales as $locale) {
        $translations[$id][$locale] = '';
    }
}

$transSql = 'SELECT `msgid_id`, `locale`, `str` FROM `msgstr`';
$transResult = $mysqli->query($transSql);
if (!$transResult) {
    fwrite(STDERR, 'Failed to load msgstr data: ' . $mysqli->error . PHP_EOL);
    $mysqli->close();
    exit(1);
}
while ($row = $transResult->fetch_assoc()) {
    $msgidId = (int)$row['msgid_id'];
    $locale = (string)$row['locale'];
    $value = (string)$row['str'];
    if (isset($translations[$msgidId][$locale])) {
        $translations[$msgidId][$locale] = $value;
    }
}
$transResult->free();

$translator = new DeeplTranslator(DEEPL_API_KEY, defined('DEEPL_API_URL') ? DEEPL_API_URL : 'https://api-free.deepl.com/v2/translate');
// DeepL only supports base language codes as source_lang (e.g. EN, DE, DA),
// not regional variants like EN-GB. Therefore we derive the source language
// from the locale by taking only the language part.
[$sourceBaseLang] = explode('_', $sourceLocale, 2) + [1 => ''];
$sourceLangCode = strtoupper($sourceBaseLang);

$totalMsgidsProcessed = 0;
$totalAttempts = 0;
$totalUpdated = 0;
// Delay between DeepL calls (in microseconds) to reduce rate limiting (HTTP 429).
// Adjust if needed; higher value = slower but safer.
$deeplDelayMicros = 500000; // 0.5 sec

foreach ($msgids as $id => $meta) {
    if ($meta['locked'] === 1) {
        fwrite(STDOUT, "SKIP msgid_id={$id} (locked)" . PHP_EOL);
        continue;
    }

    $sourceTextSql = "SELECT `str` FROM `msgstr` WHERE `msgid_id` = {$id} AND `locale` = '" . $mysqli->real_escape_string($sourceLocale) . "' LIMIT 1";
    $sourceRes = $mysqli->query($sourceTextSql);
    $sourceText = '';
    if ($sourceRes && $row = $sourceRes->fetch_assoc()) {
        $sourceText = trim((string)$row['str']);
    }
    if ($sourceRes) {
        $sourceRes->free();
    }

    if ($sourceText === '') {
        fwrite(STDOUT, "SKIP msgid_id={$id} (no source text for {$sourceLocale})" . PHP_EOL);
        continue;
    }

    $context = isset($meta['context']) ? trim((string)$meta['context']) : '';

    foreach ($targetLocales as $locale) {
        $current = trim((string)($translations[$id][$locale] ?? ''));
        if (!$reset && $current !== '') {
            fwrite(STDOUT, "SKIP [{$locale}] msgid_id={$id} (already translated)" . PHP_EOL);
            continue;
        }

        $targetLang = deepl_locale_to_lang($locale);
        $totalAttempts++;
        fwrite(STDOUT, "TRANSLATE [{$locale}] msgid_id={$id}..." . PHP_EOL);
        $translation = $translator->translate($sourceText, $targetLang, $sourceLangCode, $context);
        if ($translation === null) {
            $error = $translator->getLastError() ?? 'Unknown DeepL error.';
            fwrite(STDERR, "ERROR [{$locale}] msgid_id={$id}: {$error}" . PHP_EOL);
            $mysqli->close();
            exit(1);
        }

        $translated = trim($translation);
        if ($translated === '') {
            fwrite(STDOUT, "SKIP [{$locale}] msgid_id={$id} (empty result)" . PHP_EOL);
            if ($deeplDelayMicros > 0) {
                usleep($deeplDelayMicros);
            }
            continue;
        }

        $localeEsc = $mysqli->real_escape_string($locale);
        $strEsc = $mysqli->real_escape_string($translated);
        $query = "INSERT INTO `msgstr` (`msgid_id`,`locale`,`str`) VALUES ({$id}, '{$localeEsc}', '{$strEsc}')
                  ON DUPLICATE KEY UPDATE `str` = VALUES(`str`)";
        if (!$mysqli->query($query)) {
            fwrite(STDERR, 'Failed to update translation: ' . $mysqli->error . PHP_EOL);
            continue;
        }

        $translations[$id][$locale] = $translated;
        $totalUpdated++;
        fwrite(STDOUT, "OK    [{$locale}] msgid_id={$id}" . PHP_EOL);

        if ($deeplDelayMicros > 0) {
            usleep($deeplDelayMicros);
        }
    }

    $totalMsgidsProcessed++;
}

$mysqli->close();

fwrite(STDOUT, "gtool_translate complete" . PHP_EOL);
fwrite(STDOUT, "  Msgids processed: {$totalMsgidsProcessed}" . PHP_EOL);
fwrite(STDOUT, "  Attempts:         {$totalAttempts}" . PHP_EOL);
fwrite(STDOUT, "  Updated rows:     {$totalUpdated}" . PHP_EOL);
