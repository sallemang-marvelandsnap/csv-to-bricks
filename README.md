# CSV to Bricks Translation

A [Marvel & Snap](https://www.marvelandsnap.com) WP-CLI plugin: extract translatable strings from a Bricks page into a CSV, fill the language columns, then apply that CSV onto a Polylang translation of the page.

Command: `wp mns bricks-i18n`

Requires [Bricks](https://bricksbuilder.io/). Apply uses [Polylang](https://polylang.pro/) to resolve the target post, and writes Yoast title/description when those rows are present.

## Workflow

1. Activate this plugin. Copy the English Bricks page to the target language in Polylang (so apply has a post to write to). Polylang copies often get new Bricks element IDs; apply remaps those by matching the English and target trees.
2. Extract a CSV from the English page.
3. Fill the target language column (`nl`, `de`, `ja`, …). Keep `row_key`, `type`, `element_id`, and `field` intact — those are the join keys. `row_name` is display-only.
4. Dry-run apply (default) and read the skipped/failed lists.
5. Apply for real with `--apply`.

Pass `--url` when the site is not at `http://localhost`.

```bash
wp mns bricks-i18n extract --url=http://example.localhost --post=<id> --out=home.csv

wp mns bricks-i18n apply --url=http://example.localhost --post=<id> --to=nl --file=home.csv
wp mns bricks-i18n apply --url=http://example.localhost --post=<id> --to=nl --file=home.csv --apply
```

`--post` is the **source** (usually English) post ID. Apply resolves the target via Polylang unless you pass `--target=<id>`. Use `--area=header` or `--area=footer` for those Bricks areas (default `content`).

Optional: `wp --user=<admin> mns bricks-i18n apply …` so Bricks sees a builder-capable user. If WP-CLI has no user, apply temporarily removes Bricks’ meta-update guard for that save only, then verifies the stored document changed.

## CSV

Columns: `row_name`, `row_key`, `type`, `element_id`, `field`, `element_name`, `path`, `notes`, then one column per language (`en`, `ja`, `de`, `nl` by default). `row_name` is a readable label from `row_key` (e.g. `solutions.learn-more.url` → `Solutions: Learn More: URL`). Each dotted segment is title-cased and cut at two words or 20 characters.

Rows follow the Bricks structure panel (top to bottom), including copy slotted into Bricks components. Apply ignores row order and matches on `element_id` + `field`.

CSV cannot hide columns. Hide join columns in Google Sheets after import if translators should not see them.

| `type` | What it is | Apply behaviour |
| --- | --- | --- |
| `post_title` | WordPress title | Written |
| `seo_title` / `seo_desc` | Yoast title / meta description | Written |
| `bricks_text` / `bricks_html` / `bricks_url` | Bricks text, HTML, or URL string | Written when `element_id` + `field` match |
| `bricks_internal` | Internal Bricks link (post ID) | Always skipped (IDs are not rewritten) |
| `dynamic_skip` | Dynamic / query-loop copy | Skipped unless `--include-dynamic` |

Apply requires the current value on the target to still equal the source-language column, unless you pass `--force`. Empty target cells are skipped. Default is a dry run; nothing is saved without `--apply`.

If a Bricks field already stores paragraph HTML (`<p>…</p>` in the English/source column) and the translation is plain text, apply wraps it in `<p>` automatically. Line breaks in the cell become separate paragraphs. Translations that already contain `<p>` or other block tags are left as-is. Plain text controls (headings, buttons) are not wrapped.

Do not change `wp-config.php` for this tool. The command cannot pick a PHP binary; it runs under whatever PHP already launched WP-CLI.

## WP-CLI and local MySQL

WP-CLI uses your **terminal** PHP, not MAMP’s Apache PHP. If `DB_HOST` is `localhost`, that PHP connects over a Unix socket. Homebrew PHP looks for `/tmp/mysql.sock`. MAMP’s MySQL is `/Applications/MAMP/tmp/mysql/mysql.sock`. That mismatch shows up as `mysqli_real_connect(): (HY000/2002): No such file or directory` and `Error establishing a database connection`.

**Do not** fix it by editing `php.ini` (that points every Homebrew PHP process at MAMP, including Local sites). **Do not** put a socket path in `wp-config.php` (that breaks teammates on Herd, Local, DDEV, and Valet).

| Stack | Command |
| --- | --- |
| Laravel Herd | `wp` |
| DDEV | `ddev wp` |
| Lando | `lando wp` |
| Local by Flywheel | **Open site shell**, then `wp` |
| MAMP + Homebrew PHP | personal `~/bin/wp` wrapper (below) |

```bash
mkdir -p ~/bin
cp wp-content/plugins/csv-to-bricks-translation/bin/wp-wrapper.sh ~/bin/wp
chmod +x ~/bin/wp
```

`~/bin` must come before `/usr/local/bin` on `PATH`. Confirm `which wp` prints `$HOME/bin/wp`. The wrapper is not site-specific.

## Filters

- `mns_bricks_i18n_exclude_keys` — setting keys to skip
- `mns_bricks_i18n_control_types` — Bricks control types to extract

The extract/apply engine (`Mns\CsvToBricks\Bricks_I18n`) is independent of WP-CLI, so other code can call it directly.

## Structure

| Path | Description |
| --- | --- |
| `csv-to-bricks-translation.php` | Plugin bootstrap and headers |
| `includes/class-plugin.php` | Loads the engine, textdomain, and WP-CLI |
| `includes/class-bricks-i18n.php` | Extract, remap, apply, and save |
| `includes/CLI/class-bricks-i18n-command.php` | `wp mns bricks-i18n` |
| `bin/wp-wrapper.sh` | Optional Homebrew PHP / MySQL socket wrapper |
| `uninstall.php` | No stored data to remove |

## License

GPL v2 or later.
