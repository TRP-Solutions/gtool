# GTool (GetText Tool)

Web and CLI tool for managing gettext-style translation strings in a MySQL database. Search and edit entries, export/import CSV, generate PO/MO files, create AI context for translators, and batch-translate with DeepL.

## Features

- **Search & edit** translation entries (`msgid`, per-locale strings, usage, context, lock)
- **New entries** via the web UI
- **CSV download / upload** per locale
- **Update usage** from source code paths
- **Update PO/MO** files from the database
- **Create Context with AI** (OpenAI) — machine-oriented English descriptions to improve translation quality
- **Translate with DeepL** — batch fill missing translations
- **CLI tools** for backup, compare, and DeepL translate (see [`cli/CLI_SCRIPTS.md`](cli/CLI_SCRIPTS.md))

## Requirements

- PHP with `mysqli` and `curl`
- MySQL / MariaDB
- gettext tools (`msgfmt` / related binaries) if you use PO/MO generation (`PATH_BIN`)
- Optional: OpenAI API key (Context AI)
- Optional: DeepL API key (machine translation)

## Setup

1. Create a database and import the schema:

   ```bash
   mysql -u USER -p DATABASE < setup/dbstructure.sql
   ```

   Adjust locale columns in `msgid` to match the locales you configure.

2. Copy the sample config and edit it:

   ```bash
   cp setup/config.sample.php config.php
   ```

3. Point a web server (or PHP built-in server) at the project root and open the app in a browser.

Optional: place a shared config one level above the project as `../gtool-config.php`. It is loaded after `config.php` and can override values (useful when the same install is reused for multiple deployments).

## Configuration

Defined in `config.php` (or `gtool-config.php`):

| Constant | Purpose |
|---|---|
| `TITLE` | UI title |
| `LOCALES` | Array of locale codes (first entry is treated as primary where relevant) |
| `PATH_BIN` | Path to gettext binaries |
| `PATH_SOURCE` | Source tree scanned for usage |
| `PATH_OUTPUT` | Output directory for PO/MO (and related) files |
| `DB_*` | Database connection |
| `OPENAI_API_KEY` | OpenAI key for Context AI |
| `DEEPL_API_KEY` / `DEEPL_API_URL` | DeepL translation |
| `CONTEXT_AI_PRODUCT` | Project/product description injected into AI prompts |
| `CONTEXT_AI_DEFAULT_DOMAIN` | Default domain/module for Context AI |
| `CONTEXT_AI_SOURCE_LANGUAGE` | Default source language for Context AI |

### Reusing GTool for another project

Change the Context AI product description (and usually `LOCALES`, DB, and paths) in config — no GUI:

```php
define('CONTEXT_AI_PRODUCT', 'a billing portal for SaaS customers');
define('CONTEXT_AI_DEFAULT_DOMAIN', 'invoicing');
define('CONTEXT_AI_SOURCE_LANGUAGE', 'en');
```

Do not commit real API keys. Keep secrets in local `config.php` / `gtool-config.php` outside version control when possible.

## Web UI

| Nav | Description |
|---|---|
| **Search** | Find and open entries |
| **New** | Create a new `msgid` |
| **Action** | Batch jobs: usage, PO/MO, Context AI, DeepL |
| **Download** | CSV export per locale |
| **Upload** | CSV import per locale |

Entry dialogs can generate context with AI or translate a single string with DeepL when keys are configured.

## CLI

Run from the project root:

```bash
php cli/gtool_backup.php
php cli/gtool_compare.php
php cli/gtool_translate.php
```

Full options and workflows: [`cli/CLI_SCRIPTS.md`](cli/CLI_SCRIPTS.md).

## Project layout

```
├── index.php                 # Main UI shell
├── config.php                # Local config (not for public secrets in git)
├── setup/
│   ├── config.sample.php     # Config template
│   └── dbstructure.sql       # Schema
├── lib/
│   ├── ai/ContextAi.php      # OpenAI context generation
│   └── deepl/DeeplTranslator.php
├── cli/                      # Backup, compare, translate scripts
└── storage/                  # Runtime state / CLI exports
```

## License

Internal / project-specific tool. Add a license here if you publish the repository.
