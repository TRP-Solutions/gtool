<?php
require_once __DIR__.'/header.php';

if(empty($_GET['msg_id'])) exit;
$msg_id = (int) $_GET['msg_id'];

$join = '';
$field = [];
foreach(LOCALES as $value) {
	$name = 'tbl_'.strtolower($value);
	$field[] = "`$name`.`str` as ".strtolower($value);
	$join .= "LEFT JOIN `msgstr` as $name ON `$name`.`msgid_id`=`msgid`.`id` AND `$name`.`locale`='$value'".PHP_EOL;
}

$field = implode(',',$field);
$sql = "SELECT `msgid`,`usage`,`context`,`locked`,$field
	FROM `msgid`
	$join
	WHERE `id` = $msg_id";
$query = $mysqli->query($sql);
$rs = $query->fetch_object();

$html = new healDocument();
$form = $html->form(null);
$onsubmit = "Ufo.post('dialog','entry_edit.script.php',this);return false;";
$create_context_ai = "this.disabled=true;this.value='Generating…';this.classList.add('btn-working');Ufo.post('dialog','entry_create_context_ai.php',this.form);return false;";
$translate_deepl = "this.disabled=true;this.value='Translating…';this.classList.add('btn-working');Ufo.post('dialog','entry_translate_deepl.php',this.form);return false;";
$form->at(['onsubmit'=>$onsubmit]);

$form->hidden('msg_id',$msg_id);

$form->label('msgid: ','msgid');
$form->input('msgid','msgid',$rs->msgid)->at(['required']);

foreach(LOCALES as $value) {
	$name = strtolower($value);

	$form->el('br');
	$form->label($value.": ",$name);
	$form->textarea($name,$rs->$name);
}

$form->el('br');

$form->label('Context: ','context');
$form->textarea('context',$rs->context);

$form->el('br');

$form->label('Usage: ','usage');
$form->textarea('usage',$rs->usage)->at(['disabled']);

$form->el('br');
$form->label('Locked: ','locked');
$checked = $rs->locked > 0 ? true : false;
$form->checkbox('locked','locked',$checked);

$form->el('br');

$form->label();
$form->button('Generate Context with AI',$create_context_ai);
$form->button('Translate with DeepL',$translate_deepl);
$form->el('br');
$form->submit('Save')->at(['class'=>'btn-primary'],true);
$form->button('Close',"Ufo.abort('dialog')");


Ufo::output('dialog',$html);
