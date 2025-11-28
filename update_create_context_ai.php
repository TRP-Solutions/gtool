<?php
require_once __DIR__.'/header.php';
require_once __DIR__.'/lib/ai/ContextAi.php';

// Batch processing: handle up to 10 rows per request, update DB as we go.
// State is kept via GET params so we can continue across multiple requests.

$primaryLocale = LOCALES[0];

$lastId      = isset($_GET['last_id']) ? (int) $_GET['last_id'] : 0;
$totalFound  = isset($_GET['found']) ? (int) $_GET['found'] : 0;
$totalUpdated = isset($_GET['updated']) ? (int) $_GET['updated'] : 0;

$limit = 10;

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

$totalFound += $batchFound;
$totalUpdated += $batchUpdated;

$html = new healDocument();

if ($totalFound > 0) {
	$html->te('Batch size: ' . $limit)->el('br');
	$html->te('Total so far - found: ' . $totalFound . ', updated: ' . $totalUpdated)->el('br');
} else {
	$html->te('No entries without context were found.')->el('br');
}

Ufo::output('output', $html);

// If we processed a full batch, there might be more rows. Trigger next batch.
if ($batchFound === $limit) {
	$nextUrl = 'update_create_context_ai.php?last_id=' . $newLastId . '&found=' . $totalFound . '&updated=' . $totalUpdated;
	Ufo::get('action', $nextUrl);
}
