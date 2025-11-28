<?php
require_once __DIR__.'/header.php';
require_once __DIR__.'/lib/ai/ContextAi.php';

$stateDir = __DIR__.'/storage';
$stateFile = $stateDir.'/context_ai_state.json';
if (!is_dir($stateDir)) {
	mkdir($stateDir, 0777, true);
}

function context_ai_default_state(): array {
	return [
		'running' => false,
		'last_id' => 0,
		'found'   => 0,
		'updated' => 0,
		'heartbeat' => 0,
	];
}

function context_ai_load_state(string $file): array {
	$default = context_ai_default_state();
	if (!file_exists($file)) {
		return $default;
	}
	$data = json_decode(file_get_contents($file), true);
	if (!is_array($data)) {
		return $default;
	}
	return array_merge($default, $data);
}

function context_ai_save_state(string $file, array $state): void {
	file_put_contents($file, json_encode($state), LOCK_EX);
}

function context_ai_current_state(string $file): array {
	$state = context_ai_load_state($file);
	if ($state['running']) {
		$heartbeat = (int) $state['heartbeat'];
		$threshold = 30; // seconds
		if ($heartbeat <= 0 || (time() - $heartbeat) > $threshold) {
			$state['running'] = false;
			$state['heartbeat'] = time();
			context_ai_save_state($file, $state);
		}
	}
	return $state;
}

$action = isset($_GET['action']) ? $_GET['action'] : 'status';
$primaryLocale = LOCALES[0];
$limit = 10;

switch ($action) {
	case 'start':
		context_ai_handle_start($stateFile);
		break;
	case 'stop':
		context_ai_handle_stop($stateFile);
		break;
	case 'run':
		context_ai_handle_run($mysqli, $stateFile, $primaryLocale, $limit);
		break;
	case 'status':
	default:
		context_ai_render_status($mysqli, $stateFile);
		break;
}

function context_ai_render_status(mysqli $mysqli, string $stateFile): void {
	$state = context_ai_current_state($stateFile);
	$sql = "SELECT COUNT(*) AS total FROM `msgid` WHERE (`context` IS NULL OR `context` = '')";
	$result = $mysqli->query($sql);
	$pending = $result ? (int) $result->fetch_row()[0] : 0;

	$html = new healDocument();
	$html->te('Entries without context: ' . $pending)->el('br');
	if ($state['running']) {
		$html->te('Processing is running. Total processed: ' . $state['found'] . ', updated: ' . $state['updated'] . '.')->el('br');
	} else {
		$html->te('Processing is idle. Last totals - processed: ' . $state['found'] . ', updated: ' . $state['updated'] . '.')->el('br');
	}

	$form = $html->form(null);
	if ($state['running']) {
		$form->button('Stop processing', "Ufo.get('action','update_create_context_ai.php?action=stop')");
	} else {
		if ($pending > 0) {
			$form->button('Start processing', "Ufo.get('action','update_create_context_ai.php?action=start')");
		} else {
			$form->button('Start processing')->at(['disabled']);
		}
	}

	Ufo::output('output', $html);
}

function context_ai_handle_start(string $stateFile): void {
	$state = context_ai_current_state($stateFile);
	$html = new healDocument();
	if ($state['running']) {
		$html->te('Processing is already running.')->el('br');
	} else {
		$state = context_ai_default_state();
		$state['running'] = true;
		$state['heartbeat'] = time();
		context_ai_save_state($stateFile, $state);
		$html->te('Context generation started.')->el('br');
	}
	Ufo::output('output', $html);
	if ($state['running']) {
		Ufo::get('action', 'update_create_context_ai.php?action=status');
		Ufo::get('action', 'update_create_context_ai.php?action=run');
	}
}

function context_ai_handle_stop(string $stateFile): void {
	$state = context_ai_current_state($stateFile);
	$state['running'] = false;
	$state['heartbeat'] = time();
	context_ai_save_state($stateFile, $state);
	$html = new healDocument();
	$html->te('Processing stopped.')->el('br');
	Ufo::output('output', $html);
	Ufo::get('action', 'update_create_context_ai.php?action=status');
}

function context_ai_handle_run(mysqli $mysqli, string $stateFile, string $primaryLocale, int $limit): void {
	$state = context_ai_current_state($stateFile);
	if (!$state['running']) {
		$html = new healDocument();
		html_message($html, 'Processing is not running.');
		Ufo::output('output', $html);
		Ufo::get('action', 'update_create_context_ai.php?action=status');
		return;
	}

	$lastId = (int) $state['last_id'];

	$sql = "SELECT `msgid`.`id`,
			   `msgid`.`msgid`,
			   `msgid`.`context`,
			   `primary`.`str` AS `primary`
	        FROM `msgid`
	        LEFT JOIN `msgstr` AS `primary`
	          ON `msgid`.`id` = `primary`.`msgid_id`
	         AND `primary`.`locale` = '$primaryLocale'
	        WHERE (`msgid`.`context` IS NULL OR `msgid`.`context` = '')
	          AND `msgid`.`id` > $lastId
	        ORDER BY `msgid`.`id` ASC
	        LIMIT $limit";

	$query = $mysqli->query($sql);
	$batchFound = 0;
	$batchUpdated = 0;
	$newLastId = $lastId;

	if ($query) {
		$contextAi = new ContextAi('en', 'order management');
		while ($row = $query->fetch_assoc()) {
			$batchFound++;
			$newLastId = (int) $row['id'];
			$id = $newLastId;
			$msgid = (string) $row['msgid'];
			$primaryText = isset($row['primary']) ? trim((string) $row['primary']) : '';
			if ($primaryText === '') {
				continue;
			}

			$extraContext = 'Main text/translation used for context: "' . $primaryText . '"';
			$extraContext .= ' Original msgid/key used in source code: "' . $msgid . '"';

			$result = $contextAi->generateContext($primaryText, 'en', 'order management', $extraContext);
			$contextText = trim((string) ($result['description'] ?? ''));
			if ($contextText === '') {
				continue;
			}

			$contextEscaped = $mysqli->real_escape_string($contextText);
			$updateSql = "UPDATE `msgid` SET `context` = '$contextEscaped' WHERE `id` = $id";
			$mysqli->query($updateSql);
			if ($mysqli->affected_rows > 0) {
				$batchUpdated++;
			}
		}
	}

	$latestState = context_ai_current_state($stateFile);
	$latestState['found'] += $batchFound;
	$latestState['updated'] += $batchUpdated;
	$latestState['last_id'] = $newLastId;
	$latestState['heartbeat'] = time();
	context_ai_save_state($stateFile, $latestState);

	$html = new healDocument();
	$html->te('Processed: ' . $latestState['found'] . ', updated: ' . $latestState['updated'] . '.')->el('br');
	if ($latestState['running']) {
		$form = $html->form(null);
		$form->button('Stop processing', "Ufo.get('action','update_create_context_ai.php?action=stop')");
	}
	Ufo::output('output', $html);

	$shouldContinue = $latestState['running'] && $batchFound === $limit && $batchFound > 0;
	if ($shouldContinue) {
		Ufo::get('action', 'update_create_context_ai.php?action=run');
	} else {
		$latestState['running'] = false;
		$latestState['last_id'] = 0;
		$latestState['heartbeat'] = time();
		context_ai_save_state($stateFile, $latestState);
		Ufo::get('action', 'update_create_context_ai.php?action=status');
	}
}

function html_message(healDocument $html, string $text): void {
	$html->te($text)->el('br');
}
