<?php
require_once __DIR__.'/header.php';

$html = new healDocument();
$form = $html->form(null);
$form->button('Update usage',"Ufo.get('action','update_usage.php')");
$form->button('Update PO/MO',"Ufo.get('action','update_pomo.php')");
$form->button('Create Context with AI',"Ufo.get('action','update_create_context_ai.php?action=status')");
$form->button('Translate with DeepL',"Ufo.get('action','update_translate_deepl.php?action=status')");

$html->el('br');
$output = $html->el('div',['id'=>'output']);

Ufo::output('main',$html);
