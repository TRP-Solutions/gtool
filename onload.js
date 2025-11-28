function bodyload() {
	Ufo.callback_add('dialog','get','dialog_get');
	Ufo.callback_add('dialog','abort','dialog_abort');
	Ufo.callback_add('dialog','reply','reset_ai_button');
	Ufo.callback_add('action','reply','reset_action_button');
}
Ufo.callback_functions.dialog_abort = function(){
	document.getElementById('dialog').style.display = 'none';
	document.getElementById('dialog').innerHTML='';
}
Ufo.callback_functions.dialog_get = function(){
	document.getElementById('dialog').style.display = 'block';
}
Ufo.callback_functions.alert = function(string){
	alert(string);
}

Ufo.callback_functions.reset_ai_button = function(){
	var dialog = document.getElementById('dialog');
	if(!dialog) return;
	var inputs = dialog.getElementsByTagName('input');
	for(var i = 0; i < inputs.length; i++){
		var btn = inputs[i];
		if(btn.type === 'button' && btn.disabled && btn.value.indexOf('Generating') === 0){
			btn.disabled = false;
			btn.value = 'Generate Context with AI';
			if(btn.classList){
				btn.classList.remove('btn-working');
			}
		}
	}
}

Ufo.callback_functions.reset_deepl_button = function(){
	var dialog = document.getElementById('dialog');
	if(!dialog) return;
	var inputs = dialog.getElementsByTagName('input');
	for(var i = 0; i < inputs.length; i++){
		var btn = inputs[i];
		if(btn.type === 'button' && btn.disabled && btn.value.indexOf('Translating') === 0){
			btn.disabled = false;
			btn.value = 'Translate with DeepL';
			if(btn.classList){
				btn.classList.remove('btn-working');
			}
		}
	}
}

Ufo.callback_functions.reset_action_button = function(){
	var navs = document.getElementsByTagName('nav');
	if(!navs.length) return;
	var nav = navs[0];
	var buttons = nav.getElementsByTagName('button');
	for(var i = 0; i < buttons.length; i++){
		var btn = buttons[i];
		if(btn.disabled && btn.innerText.indexOf('Creating context') === 0){
			btn.disabled = false;
			btn.innerText = 'Create Context with AI';
			if(btn.classList){
				btn.classList.remove('btn-working');
			}
		}
	}
}
