# GTool CLI Scripts

This document describes the three main CLI scripts used for translation backup, comparison, and DeepL-based updates.

All scripts must be run from the project root, for example:

```bash
php cli/gtool_backup.php
php cli/gtool_compare.php
php cli/gtool_translate.php
```

They all require valid database configuration in `config.php` (and optionally `gtool-config.php`).

---

## 1. gtool_backup.php

**File:** `cli/gtool_backup.php`

### Purpose

Creates a full database backup of the `msgstr` table into a fixed backup table named `msgstr_backup` in the same database. This backup is used later by `gtool_compare.php` to detect changes.

### Behavior

- Connects to the configured database (`DB_HOST`, `DB_USER`, `DB_PASS`, `DB_BASE`).
- Uses the fixed backup table name: `msgstr_backup`.
- If `msgstr_backup` does **not** exist, it will be created and filled from `msgstr`.
- If `msgstr_backup` already exists:
  - Without `--force`, the script stops and prints a clear warning.
  - With `--force`, the existing table is dropped and recreated.
- Backup is done as:
  - `CREATE TABLE msgstr_backup LIKE msgstr`
  - `INSERT INTO msgstr_backup SELECT * FROM msgstr`

### CLI options

- `--force`
  - Drop any existing `msgstr_backup` table before creating a new one.

### Example usage

```bash
# First backup (or when no existing backup table)
php cli/gtool_backup.php

# Overwrite existing backup table
php cli/gtool_backup.php --force
```

---

## 2. gtool_compare.php

**File:** `cli/gtool_compare.php`

### Purpose

Compares current translations in `msgstr` with the backup table `msgstr_backup` and reports differences. It can:

- Show differences interactively in the console (with paging).
- Resume where you left off between runs.
- Produce CSV output with all mismatches.
- Provide summary counts per locale selection.

### Requirements

- `msgstr_backup` must exist (created by `gtool_backup.php`).
- `LOCALES` must be defined in `config.php` as an array of locales (e.g. `en_GB`, `da_DK`, `sv_SE`, `de_DE`).

### Locale selection

- Uses `LOCALES` as the full set of locales.
- `--lang` filters which locales to compare.
  - `--lang=all` → all locales from `LOCALES` (default).
  - `--lang=da` → all locales starting with `da` (e.g. `da_DK`).
  - `--lang=da,en` → combination of language codes.

### State and resume behavior

The script maintains a small state file so you can stop and later continue reviewing differences:

- State file: `storage/cli_state/gtool_compare_state.json`.
- Contains:
  - `backup_table`, `lang_arg`, `batch`, `last_msgid_id`, `last_locale`.
- On next run (same `--lang` and `--batch` and not `--summary`):
  - Comparison resumes **after** the last displayed `msgid_id` + `locale`.
- When all differences have been shown in normal mode, the state file is removed.

### Output modes

#### Normal (default)

- Compares for all `msgid_id` × selected `locale` combinations.
- For each mismatch (`msgstr` vs `msgstr_backup`):
  - Prints:
    - `msgid_id`
    - `locale`
    - `BACKUP` string
    - `CURRENT` string
- Uses paging controlled by `--batch`.

At the end, normal mode prints:

- Total entries considered (where at least one side has a value).
- Total number of differences.

#### Summary mode (`--summary`)

- No per-entry output.
- No paging, no resume state.
- Only prints totals:
  - `Total entries considered for the selected locales`
  - `Total differences between msgstr and msgstr_backup for the selected locales`

#### CSV output (`--output=...`)

- When `--output=` is provided, all differences are also written to a CSV file under `storage/cli_exports`.
- Behavior:
  - If `--output=csv` or empty custom name: file is named automatically as
    - `storage/cli_exports/compare_diff_YYYYmmdd_His.csv`
  - If `--output=somefile.csv` (no slash): file path is
    - `storage/cli_exports/somefile.csv`
  - If `--output=/absolute/or/relative/path.csv` contains a directory separator: use that path as-is.
- CSV columns:
  - `msgid_id`
  - `msgid` (key from `msgid.msgid`)
  - `locale`
  - `backup_str` (value from `msgstr_backup`)
  - `current_str` (value from `msgstr`)

CSV is written for all mismatches, in both normal and summary modes (until you quit early with `q` in normal mode).

### CLI options

- `--lang=...`
  - Filter locales by language code, e.g. `da`, `sv`, `de`, or combinations like `da,sv`.
- `--batch=N`
  - Number of differences to show per page in normal mode (default: 5).
- `--restart`
  - Ignore any existing state file and start comparison from the beginning.
- `--summary`
  - Summary mode: only counts and prints totals; still respects `--lang` and can write CSV.
- `--output=...`
  - Enable CSV export of mismatches.

### Example usage

```bash
# Interactive review of all locales, 5 diffs per page
php cli/gtool_compare.php --batch=5

# Summary only (no per-entry output), all locales
php cli/gtool_compare.php --summary

# Summary + CSV for all locales
php cli/gtool_compare.php --summary --output=csv

# Only German differences, summary + CSV
php cli/gtool_compare.php --summary --lang=de --output=compare_de.csv

# Restart a long review session from the beginning
php cli/gtool_compare.php --batch=10 --restart
```

---

## 3. gtool_translate.php

**File:** `cli/gtool_translate.php`

### Purpose

Updates translations in `msgstr` using the DeepL API, with control over:

- Which locales to translate (`--lang`).
- Whether to only fill empty translations or fully reset and re-translate (`--reset`).
- How many `msgid` rows to process in one run (`--limit`).

The script uses `LOCALES` to determine the source and target locales:

- `sourceLocale` = first entry in `LOCALES` (primary language, e.g. `en_GB`).
- Target locales = the remaining entries in `LOCALES`, optionally filtered by `--lang`.

### Requirements

- `LOCALES` defined as a non-empty array in `config.php`.
- DeepL API key constants:
  - `DEEPL_API_KEY` (required).
  - Optional `DEEPL_API_URL`, otherwise default is `https://api-free.deepl.com/v2/translate`.
- Database table structure with:
  - `msgid` (including `id`, `msgid`, `context`, and optionally `locked`).
  - `msgstr` (with `msgid_id`, `locale`, `str`).

### How it works

1. Validates CLI environment and configuration.
2. Parses CLI arguments (`--reset`, `--limit`, `--lang`).
3. Determines:
   - `sourceLocale` (primary locale).
   - Target locales based on `--lang`:
     - `--lang=all` (default) → all target locales.
     - `--lang=da` → all target locales where language part is `da`.
     - `--lang=da,en` → combination.
4. Loads all `msgid` rows, including `locked` status if the column exists.
5. If `--reset` is given:
   - Deletes existing translations in `msgstr` for the selected target locales and loaded `msgid_id` values.
6. Loads existing translations from `msgstr` for the selected target locales into memory.
7. For each `msgid`:
   - Skips rows where `locked = 1`.
   - Looks up source text in `msgstr` for `sourceLocale`.
   - If no source text, the row is skipped.
   - For each target locale:
     - If `--reset` is **not** used and there is already a non-empty translation, it is skipped.
     - Otherwise, uses `DeeplTranslator` to translate from source to target language, with context from `msgid.context`.
     - On success, upserts into `msgstr` using `INSERT ... ON DUPLICATE KEY UPDATE`.
8. Simple throttling is applied between DeepL requests to reduce 429 (rate limit) errors.
9. At the end, prints statistics:
   - `Msgids processed`
   - `Attempts` (number of DeepL calls attempted)
   - `Updated rows` (number of translations written).

### DeepL language codes

- Source language is derived from `sourceLocale` by taking only the language part:
  - Example: `en_GB` → `EN`, `da_DK` → `DA`.
- Target language codes use a mapping similar to:
  - `en_GB` → `EN-GB`
  - `en_US` → `EN-US`
  - `pt_BR` → `PT-BR`
  - All others: uppercase language code (e.g. `DA`, `DE`, `SV`).

### CLI options

- `--reset`
  - If set:
    - Existing translations in `msgstr` for the selected target locales and loaded `msgid_id` values are deleted before translating.
    - DeepL is then called for **all** these entries.
  - If not set:
    - Only entries with empty translations are sent to DeepL.

- `--limit=N`
  - Limits the number of `msgid` rows loaded and processed (ordered by `id`).
  - Useful for testing or when you want to process translations in small batches.

- `--lang=...`
  - Controls which target locales are translated.
  - `--lang=all` (default): all target locales (all `LOCALES` except the primary).
  - `--lang=da`: only locales whose language part is `da`.
  - `--lang=da,sv`: combination of languages.

### Logging and behavior

During processing, the script writes informative lines to STDOUT, for example:

- When skipping rows:
  - `SKIP msgid_id=123 (locked)`
  - `SKIP msgid_id=123 (no source text for en_GB)`
  - `SKIP [da_DK] msgid_id=123 (already translated)`
- When translating:
  - `TRANSLATE [da_DK] msgid_id=123...`
  - On success: `OK    [da_DK] msgid_id=123`
- On DeepL errors:
  - `ERROR [da_DK] msgid_id=123: <error message>`

### Example usage

```bash
# Fill only missing translations for all target locales
php cli/gtool_translate.php

# Reset and re-translate all Danish translations
php cli/gtool_translate.php --reset --lang=da

# Reset and re-translate Swedish and Spanish translations, limited to first 100 msgids
php cli/gtool_translate.php --reset --lang=sv,es --limit=100

# Only fill empty translations for German
php cli/gtool_translate.php --lang=de
```
