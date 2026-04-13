<?php
// Entry point for background translation using the DeepL API.
// This script is called via AJAX from the UI and can start, stop,
// run a translation batch or show the current status.

require_once __DIR__.'/header.php';
require_once __DIR__.'/lib/deepl/DeeplTranslator.php';

// Simple JSON state file used to coordinate batches and avoid overlaps.
$stateDir = __DIR__.'/storage';
$stateFile = $stateDir.'/deepl_state.json';
if (!is_dir($stateDir)) {
	mkdir($stateDir, 0777, true);
}

// Validate locales and DeepL API configuration before doing anything.
$locales = LOCALES;
if (empty($locales)) {
	$html = new healDocument();
	$html->te('No locales configured.')->el('br');
	Ufo::output('output', $html);
	return;
}

// First locale is treated as the source language, the rest as targets.
$sourceLocale = $locales[0];
$targetLocales = array_slice($locales, 1);
if (empty($targetLocales)) {
	$html = new healDocument();
	$html->te('Only one locale configured, nothing to translate.')->el('br');
	Ufo::output('output', $html);
	return;
}

// DeepL must be configured globally in config.php for this script to run.
if (!defined('DEEPL_API_KEY') || DEEPL_API_KEY === '') {
	$html = new healDocument();
	$html->te('DEEPL_API_KEY is not configured in config.php.')->el('br');
	Ufo::output('output', $html);
	return;
}

// Default structure for the JSON state file.
function deepl_state_defaults(): array {
	return [
		'running'   => false, // whether a background run is active
		'last_id'   => 0,     // last processed msgid.id
		'found'     => 0,     // total entries passed to DeepL
		'updated'   => 0,     // total translations written to DB
		'heartbeat' => 0,     // last activity timestamp
	];
}

// Read state from disk and merge with defaults.
function deepl_load_state(string $file): array {
	$default = deepl_state_defaults();
	if (!file_exists($file)) {
		return $default;
	}
	$data = json_decode(file_get_contents($file), true);
	if (!is_array($data)) {
		return $default;
	}
	return array_merge($default, $data);
}

// Persist state atomically to the JSON file.
function deepl_save_state(string $file, array $state): void {
	file_put_contents($file, json_encode($state), LOCK_EX);
}

// Get current state and auto-stop stale "running" sessions.
function deepl_current_state(string $file): array {
	$state = deepl_load_state($file);
	if ($state['running']) {
		$heartbeat = (int) $state['heartbeat'];
		$threshold = 30; // seconds without heartbeat before we mark it as stopped
		if ($heartbeat <= 0 || (time() - $heartbeat) > $threshold) {
			$state['running'] = false;
			$state['heartbeat'] = time();
			deepl_save_state($file, $state);
		}
	}
	return $state;
}

// Main controller: decides what to do based on the `action` query parameter.
$action = isset($_GET['action']) ? $_GET['action'] : 'status';
$limit = 10; // maximum number of msgid rows processed per batch

switch ($action) {
	case 'start':
		deepl_handle_start($stateFile, $targetLocales);
		break;
	case 'stop':
		deepl_handle_stop($stateFile);
		break;
	case 'run':
		deepl_handle_run($mysqli, $stateFile, $sourceLocale, $targetLocales, $limit);
		break;
	case 'status':
	default:
		deepl_render_status($mysqli, $stateFile, $sourceLocale, $targetLocales);
		break;
}

// Build a SQL condition that matches msgid rows where at least one
// of the target locales has no non-empty translation yet.
function deepl_missing_condition(mysqli $mysqli, array $targetLocales): string {
	$parts = [];
	foreach ($targetLocales as $locale) {
		$loc = $mysqli->real_escape_string($locale);
		$parts[] = "NOT EXISTS (SELECT 1 FROM `msgstr` AS t WHERE t.`msgid_id` = `msgid`.`id` AND t.`locale` = '$loc' AND t.`str` <> '')";
	}
	return '(' . implode(' OR ', $parts) . ')';
}

// Convert application locale (e.g. en_GB) into DeepL language codes.
function deepl_locale_to_lang(string $locale): string {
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

function deepl_source_locale_to_lang(string $locale): string {
	$parts = explode('_', $locale, 2);
	return strtoupper($parts[0]);
}

// Render a small status page showing pending entries and current state.
function deepl_render_status(mysqli $mysqli, string $stateFile, string $sourceLocale, array $targetLocales): void {
	$state = deepl_current_state($stateFile);
	$missingCondition = deepl_missing_condition($mysqli, $targetLocales);
	$sourceLocaleEsc = $mysqli->real_escape_string($sourceLocale);
	$sql = "SELECT COUNT(*) AS total
			FROM `msgid`
			LEFT JOIN `msgstr` AS `source`
			  ON `msgid`.`id` = `source`.`msgid_id`
			 AND `source`.`locale` = '$sourceLocaleEsc'
			WHERE `source`.`str` IS NOT NULL AND $missingCondition";
	$result = $mysqli->query($sql);
	$pending = $result ? (int) $result->fetch_row()[0] : 0;

	$html = new healDocument();
	$html->te('Entries needing translation: ' . $pending)->el('br');
	if ($state['running']) {
		$html->te('Processing is running. Total translations attempted: ' . $state['found'] . ', updated: ' . $state['updated'] . '.')->el('br');
	} else {
		$html->te('Processing is idle. Last totals - attempted: ' . $state['found'] . ', updated: ' . $state['updated'] . '.')->el('br');
	}

	$form = $html->form(null);
	if ($state['running']) {
		$form->button('Stop processing', "Ufo.get('action','update_translate_deepl.php?action=stop')");
	} else {
		if ($pending > 0) {
			$form->button('Start processing', "Ufo.get('action','update_translate_deepl.php?action=start')");
		} else {
			$form->button('Start processing')->at(['disabled']);
		}
	}

	Ufo::output('output', $html);
}

// Initialize a new translation run and immediately trigger status + first batch.
function deepl_handle_start(string $stateFile, array $targetLocales): void {
	$state = deepl_current_state($stateFile);
	$html = new healDocument();
	if ($state['running']) {
		$html->te('Processing is already running.')->el('br');
	} else {
		$state = deepl_state_defaults();
		$state['running'] = true;
		$state['heartbeat'] = time();
		deepl_save_state($stateFile, $state);
		$html->te('DeepL translation started for ' . count($targetLocales) . ' target locales.')->el('br');
	}
	Ufo::output('output', $html);
	if ($state['running']) {
		Ufo::get('action', 'update_translate_deepl.php?action=status');
		Ufo::get('action', 'update_translate_deepl.php?action=run');
	}
}

// Stop the current run gracefully and refresh the status view.
function deepl_handle_stop(string $stateFile): void {
	$state = deepl_current_state($stateFile);
	$state['running'] = false;
	$state['heartbeat'] = time();
	deepl_save_state($stateFile, $state);
	$html = new healDocument();
	$html->te('Translation processing stopped.')->el('br');
	Ufo::output('output', $html);
	Ufo::get('action', 'update_translate_deepl.php?action=status');
}

// Process a single batch of msgid records and send them to DeepL.
// This function is re-called via AJAX as long as there are more rows
// and the state is still marked as running.
function deepl_handle_run(mysqli $mysqli, string $stateFile, string $sourceLocale, array $targetLocales, int $limit): void {
	$state = deepl_current_state($stateFile);
	if (!$state['running']) {
		$html = new healDocument();
		$html->te('Processing is not running.')->el('br');
		Ufo::output('output', $html);
		Ufo::get('action', 'update_translate_deepl.php?action=status');
		return;
	}

	$lastId = (int) $state['last_id'];
	$missingCondition = deepl_missing_condition($mysqli, $targetLocales);
	$sourceLocaleEsc = $mysqli->real_escape_string($sourceLocale);

	$sql = "SELECT `msgid`.`id`,
			   `msgid`.`msgid`,
			   `msgid`.`context`,
			   `source`.`str` AS `source_str`
			FROM `msgid`
			LEFT JOIN `msgstr` AS `source`
			  ON `msgid`.`id` = `source`.`msgid_id`
			 AND `source`.`locale` = '$sourceLocaleEsc'
			WHERE `source`.`str` IS NOT NULL
			  AND $missingCondition
			  AND `msgid`.`id` > $lastId
			ORDER BY `msgid`.`id` ASC
			LIMIT $limit";

	$query = $mysqli->query($sql);
	$rowsInBatch = $query ? (int) $query->num_rows : 0;
	$batchFound = 0;
	$batchUpdated = 0;
	$batchErrors = [];
	$newLastId = $lastId;

	if ($query) {
		$translator = new DeeplTranslator(DEEPL_API_KEY, DEEPL_API_URL ?? 'https://api-free.deepl.com/v2/translate');
		$sourceLangCode = deepl_source_locale_to_lang($sourceLocale);

		while ($row = $query->fetch_assoc()) {
			$newLastId = (int) $row['id'];
			$sourceText = trim((string) $row['source_str']);
			if ($sourceText === '') {
				continue;
			}
			$context = isset($row['context']) ? trim((string) $row['context']) : '';

			// Load existing translations for this msgid so we only
			// call DeepL for locales that are still empty.
			$values = [];
			$sub = $mysqli->query("SELECT `locale`,`str` FROM `msgstr` WHERE `msgid_id` = $newLastId");
			if ($sub) {
				while ($subRow = $sub->fetch_assoc()) {
					$values[$subRow['locale']] = trim((string) $subRow['str']);
				}
			}

			foreach ($targetLocales as $locale) {
				$current = $values[$locale] ?? '';
				if ($current !== '') {
					continue; // skip already translated values
				}

				$targetLang = deepl_locale_to_lang($locale);
				$translation = $translator->translate($sourceText, $targetLang, $sourceLangCode, $context);
				$state = deepl_current_state($stateFile);
				$state['found']++;
				$state['heartbeat'] = time();
				deepl_save_state($stateFile, $state);

				if ($translation === null || trim($translation) === '') {
					continue;
				}

				$translated = trim($translation);
				$localeEsc = $mysqli->real_escape_string($locale);
				$strEsc = $mysqli->real_escape_string($translated);

				$writeSql = "INSERT INTO `msgstr` (`msgid_id`,`locale`,`str`) VALUES ($newLastId,'$localeEsc','$strEsc')
					ON DUPLICATE KEY UPDATE `str` = VALUES(`str`)";
				$writeResult = $mysqli->query($writeSql);
				if (!$writeResult) {
					$batchErrors[] = 'DB write failed for msgid_id ' . $newLastId . ', locale ' . $locale . ': ' . $mysqli->error;
					continue;
				}

				$values[$locale] = $translated;
				if ($mysqli->affected_rows > 0 || $values[$locale] !== '') {
					$state = deepl_current_state($stateFile);
					$state['updated']++;
					$state['heartbeat'] = time();
					deepl_save_state($stateFile, $state);
				}

				$batchFound++;
				$batchUpdated++;
			}
		}
	}

	// Persist progress for the next batch.
	$latestState = deepl_current_state($stateFile);
	$latestState['last_id'] = $newLastId;
	$latestState['heartbeat'] = time();
	deepl_save_state($stateFile, $latestState);

	$html = new healDocument();
	$html->te('Processed batch: ' . $batchFound . ' entries, updated ' . $batchUpdated . '.')->el('br');
	$html->te('Total so far - attempted: ' . $latestState['found'] . ', updated: ' . $latestState['updated'] . '.')->el('br');
	if (!empty($batchErrors)) {
		$html->te($batchErrors[0])->el('br');
	}
	if ($latestState['running']) {
		$form = $html->form(null);
		$form->button('Stop processing', "Ufo.get('action','update_translate_deepl.php?action=stop')");
	}
	Ufo::output('output', $html);

	// Decide whether to trigger the next batch or finish the run.
	$shouldContinue = $latestState['running'] && $rowsInBatch >= $limit;
	if ($shouldContinue) {
		Ufo::get('action', 'update_translate_deepl.php?action=run');
	} else {
		$latestState['running'] = false;
		$latestState['last_id'] = 0;
		$latestState['heartbeat'] = time();
		deepl_save_state($stateFile, $latestState);
		Ufo::get('action', 'update_translate_deepl.php?action=status');
	}
}
