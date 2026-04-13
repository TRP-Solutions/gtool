<?php
require_once __DIR__.'/header.php';
require_once __DIR__.'/lib/deepl/DeeplTranslator.php';

$source = array_merge($_GET ?? [], $_POST ?? []);

$locales = LOCALES;
$sourceLocale = $locales[0];
$sourceLocaleField = strtolower($sourceLocale);
$mapLocaleToSourceLang = function (string $locale): string {
    $parts = explode('_', $locale, 2);
    return strtoupper($parts[0]);
};
$mapLocaleToDeepL = function (string $locale): string {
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
};

$sourceLangCode = $mapLocaleToSourceLang($sourceLocale);

$context = isset($source['context']) ? trim((string) $source['context']) : '';

$translator = new DeeplTranslator(DEEPL_API_KEY, DEEPL_API_URL);

$translations = [];
$errors = [];

// Skel mellem new og edit via msg_id
$msgId = isset($source['msg_id']) ? (int) $source['msg_id'] : 0;

// Kildetekst
if ($msgId > 0) {
    // Edit: kildetekst er feltet for sourceLocale
    $sourceText = isset($source[$sourceLocaleField]) ? trim((string) $source[$sourceLocaleField]) : '';
} else {
    // New: kildetekst er msgstr
    $sourceText = isset($source['msgstr']) ? trim((string) $source['msgstr']) : '';
}

if ($sourceText !== '') {
    foreach ($locales as $index => $locale) {
        if ($index === 0) {
            // Spring kildesproget over
            continue;
        }
        $fieldName = strtolower($locale);
        $currentValue = isset($source[$fieldName]) ? trim((string) $source[$fieldName]) : '';
        if ($currentValue !== '') {
            // Allerede oversat, spring over
            continue;
        }

        $targetLang = $mapLocaleToDeepL($locale);
        $translated = $translator->translate($sourceText, $targetLang, $sourceLangCode, $context);
        if ($translated === null || trim($translated) === '') {
            $lastError = $translator->getLastError();
            if ($lastError !== null && $lastError !== '') {
                $errors[] = $locale . ': ' . $lastError;
            }
            continue;
        }

        $translations[$fieldName] = $translated;

        // Hvis vi er i edit-mode, opdater databasen også
        if ($msgId > 0) {
            $localeEsc = $mysqli->real_escape_string($locale);
            $strEsc = $mysqli->real_escape_string($translated);

            $checkSql = "SELECT 1 FROM `msgstr` WHERE `msgid_id` = '$msgId' AND `locale` = '$localeEsc'";
            $check = $mysqli->query($checkSql);
            if ($check && $check->num_rows > 0) {
                $updateSql = "UPDATE `msgstr` SET `str` = '$strEsc' WHERE `msgid_id` = '$msgId' AND `locale` = '$localeEsc'";
                $mysqli->query($updateSql);
            } else {
                $insertSql = "INSERT INTO `msgstr` (`msgid_id`, `locale`, `str`) VALUES ('$msgId', '$localeEsc', '$strEsc')";
                $mysqli->query($insertSql);
            }
        }
    }
}

// Sæt oversættelser ind i formularfelterne i dialogen
foreach ($translations as $fieldName => $value) {
    Ufo::attribute($fieldName, 'value', $value);
}

if (empty($translations)) {
    if ($sourceText === '') {
        Ufo::log('DeepL translation skipped: source text is empty.');
    } elseif (!empty($errors)) {
        Ufo::log('DeepL translation failed.', $errors);
    } else {
        Ufo::log('DeepL translation returned no values.');
    }
}

// Reset DeepL-knappen når svaret er modtaget
Ufo::callbackadd('dialog','reply','reset_deepl_button');

