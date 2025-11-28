<?php
require_once __DIR__.'/header.php';
require_once __DIR__.'/lib/ai/ContextAi.php';

$source = array_merge($_GET ?? [], $_POST ?? []);

$msgid = isset($source['msgid']) ? trim((string) $source['msgid']) : '';
$msgstr = isset($source['msgstr']) ? trim((string) $source['msgstr']) : '';

// If msgstr is not present (edit form), fall back to primary locale field (e.g. en_us)
if ($msgstr === '' && defined('LOCALES') && is_array(LOCALES) && !empty(LOCALES[0])) {
    $primaryLocale = strtolower(LOCALES[0]);
    if (isset($source[$primaryLocale])) {
        $msgstr = trim((string) $source[$primaryLocale]);
    }
}

$extraContextParts = [];
if ($msgstr !== '') {
    $extraContextParts[] = 'Main text/translation used for context: "' . $msgstr . '"';
}
if ($msgid !== '') {
    $extraContextParts[] = 'Original msgid/key used in source code.';
}
$extraContext = $extraContextParts ? implode(' ', $extraContextParts) : null;

$contextAi = new ContextAi('en', 'software UI');
$result = $contextAi->generateContext($msgstr, 'en', 'software UI', $extraContext);

$contextText = $result['description'] ?? '';

Ufo::attribute('context', 'value', $contextText);

Ufo::callbackadd('dialog','reply','reset_ai_button');