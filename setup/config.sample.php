<?php
define('TITLE','GetText Tool');
define('LOCALES',['en_US','da_DK','sv_SE']);
//define('EMAIL','user@example.com');

define('PATH_BIN','/usr/bin');
define('PATH_SOURCE',__DIR__.'/test');
define('PATH_OUTPUT',__DIR__.'/language');

define('DB_HOST','localhost');
define('DB_USER','gtool');
define('DB_PASS','Pa55w0rd');
define('DB_BASE','language');

// define('OPENAI_API_KEY','');
// define('DEEPL_API_KEY','');
// define('DEEPL_API_URL','https://api-free.deepl.com/v2/translate');

// Context AI: project-specific product description used in prompts (no GUI)
define('CONTEXT_AI_PRODUCT', 'an order management system for car paint shops and auto repair workshops');
define('CONTEXT_AI_DEFAULT_DOMAIN', 'order management');
define('CONTEXT_AI_SOURCE_LANGUAGE', 'en');
