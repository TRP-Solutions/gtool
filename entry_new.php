<?php
require_once __DIR__.'/header.php';

$html = new healDocument();
$form = $html->form(null);
$onsubmit = "Ufo.post('dialog','entry_new.script.php',this);return false;";
$create_context_ai = "this.disabled=true;this.value='Generating…';this.classList.add('btn-working');Ufo.post('dialog','entry_create_context_ai.php',this.form);return false;";
$translate_deepl = "this.disabled=true;this.value='Translating…';this.classList.add('btn-working');Ufo.post('dialog','entry_translate_deepl.php',this.form);return false;";
$form->at(['onsubmit'=>$onsubmit]);

$form->label('msgid: ','msgid');
$form->input('msgid','msgid')->at(['required']);
$form->el('br');

$primary = LOCALES[0];
$form->label($primary.': ','msgstr');
$form->textarea('msgstr','')->at(['required']);
$form->el('br');

$form->label('Context: ','context');
$form->textarea('context','');
$form->el('br');

$form->label();
$form->submit('Create');
$form->button('Cancel',"Ufo.abort('dialog')");
$form->button('Generate Context with AI',$create_context_ai);
$form->button('Translate with DeepL',$translate_deepl);

Ufo::output('dialog',$html);
