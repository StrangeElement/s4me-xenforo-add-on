# `[S4ME] Search Fixes` (`S4ME/SearchFixes`)

A minimal, upgrade-safe XenForo 2.3 add-on built for `s4me.info` running native MySQL/MariaDB InnoDB Full-Text Search.

## What It Fixes

1. **Case-insensitive stop-word filtering**
   - In XenForo 2.3's `XF\Search\Source\AbstractSource::isValidKeyword()`, keyword validation checks `in_array($word, $this->getStopWords(), true)` case-sensitively against a lowercase stop-word list.
   - Capitalized stop words (such as `The`, `For`, `With`, `From`, `Or`) slip past the filter and are emitted as required MySQL boolean terms (`+The`). Because MySQL/MariaDB Full-Text ignores stop words in the index, those queries return **0 results**.
   - This add-on extends `XF\Search\Source\MySqlFt::isValidKeyword()` to re-validate mixed/uppercase words after UTF-8 lowercasing (`XF\Util\Str::strtolower()`), while preserving original casing in warnings, quoted phrases, and wildcards (`The*`).
   - *XenForo 2.3.14+ user-index fast path:* XenForo 2.3.14 introduced `MySqlFt::searchByUserIndex()` to accelerate single-user keywordless searches (*Find all content by member* / profile *Recent content*), gated by `isUserIndexSearchSupported()`. Because this add-on only overrides `isValidKeyword()` and never touches metadata or permission constraints, it re-enables this fast path **strictly within audited XenForo versions** (`2.3.14.x`, `2031400–2031499`) and only when no other extension wraps `MySqlFt`. On any newer unreviewed XenForo version (e.g., `2.3.15+`), it automatically falls back to `parent::isUserIndexSearchSupported()` (`false`) until audited and bumped.

2. **Default search sort order set to Date (most recent first)**
   - Quick Search, shared search URLs without an explicit `o=` parameter, and REST API searches default to `date` instead of `relevance`.
   - The Advanced Search form preselects **Date** across all tabs without any template modifications (so it works seamlessly with custom styles and XenForo upgrades).
   - Explicitly selecting **Relevance** (or another sort option such as *Most replies*) in Advanced Search—or passing `order=relevance` / `o=relevance`—continues to work normally.

## Requirements

- **XenForo:** 2.3.0+ (developed and verified on 2.3.14)
- **PHP:** 8.3+
- **Search engine:** Native MySQL / MariaDB Full-Text Search (InnoDB or MyISAM; XenForo Enhanced Search / Elasticsearch is out of scope)

## Architecture

Zero core edits, zero template modifications, zero database changes, and zero Admin CP options. The add-on registers three minimal Class Extensions:

| Extended Core Class | Extension Class | Purpose |
| --- | --- | --- |
| `XF\Search\Source\MySqlFt` | `S4ME\SearchFixes\XF\Search\Source\MySqlFt` | Case-insensitive stop-word validation; preserves XF 2.3.14 user-index fast path within audited version bounds |
| `XF\ControllerPlugin\SearchPlugin` | `S4ME\SearchFixes\XF\ControllerPlugin\SearchPlugin` | Defaults blank/omitted `order` to `date` in `prepareSearchQuery()` |
| `XF\Pub\Controller\SearchController` | `S4ME\SearchFixes\XF\Pub\Controller\SearchController` | Preselects `date` in Advanced Search `actionIndex()` when `input.order` is empty |

See [SPEC.md](SPEC.md) for full functional and technical specifications.

## Installation (Production)

> [!IMPORTANT]
> Always install from the **built release ZIP** (`S4ME-SearchFixes-1.0.0.zip`), **not** from a raw copy of the GitHub repository. The release ZIP is built via `xf-addon:build-release` and includes `hashes.json` (required for XenForo's *File health check*) and all exported `_data/*.xml` files.

1. Download the release archive (`S4ME-SearchFixes-1.0.0.zip`).
2. In the XenForo Admin CP, go to **Add-ons → Install/upgrade from archive** and upload the ZIP file (or extract the contents of `upload/` to your XenForo root directory and install `[S4ME] Search Fixes` from **Add-ons**).
3. Verify the add-on passes **Tools → File health check** with no warnings.

## Development & Building a Release

With a local XenForo 2.3 installation configured with `$config['development']['enabled'] = true;`:

```bash
# Sync repository files into local XenForo installation
./scripts/sync-to-xf.sh push

# Export metadata & build distributable release ZIP (includes hashes.json)
php /var/www/xenforo/cmd.php xf-addon:build-release S4ME/SearchFixes

# Pull any exported _data/_output changes back to the repository (automatically prunes empty _data/*.xml files)
./scripts/sync-to-xf.sh pull
```

The generated archive is written to `/var/www/xenforo/src/addons/S4ME/SearchFixes/_releases/`.

### Local / Staging Test Scripts

> [!CAUTION]
> **Never run `tests/seed.php`, `tests/verify.php`, or `tests/smoke.php` on the live production forum.**
> - `tests/verify.php` disables, uninstalls, and reinstalls the add-on and truncates `xf_search`.
> - `tests/smoke.php` temporarily disables and re-enables the add-on and deletes `xf_search` entries created during the run.
> - `tests/seed.php` creates `[SearchTest]` threads/posts and rebuilds the search index.
>
> All three scripts also include a hardcoded safety guard that immediately aborts if `boardUrl` resolves to `s4me.info` (or any `*.s4me.info` host). Run them only on local or staging copies.

```bash
# Seed local test fixtures and run the full verification suite (local dev only)
php tests/seed.php
php tests/verify.php

# Run the non-destructive differential smoke test (DISABLED vs ENABLED)
php tests/smoke.php

# Or run the smoke test against another local/staging copy (e.g., s4me.test)
XF_DIR=/var/www/s4me.test php tests/smoke.php
```

`tests/smoke.php` does not create or modify forum content; it verifies PHP method signatures by reflection, compares 18+ non-target search flows disabled vs enabled (member recent content, find all content/threads, tag search, title-only, grouped results, node/date/reply filters, guest vs moderator hidden-content visibility, explicit sort orders, and Admin CP search), verifies both fixes, checks `xf_error_log` for new errors, and restores the add-on's original enabled state.

## After Every XenForo Upgrade

1. **Test on a staging copy first**: run `php tests/smoke.php` (pointing `XF_DIR` to the staging install), try manual searches, and check **Tools → Server error log**.
2. **Audit `MySqlFt::isUserIndexSearchSupported()` and `searchByUserIndex()` explicitly**:
   - On any XenForo version newer than the audited `2.3.14.x` ceiling (`MAX_REVIEWED_USER_INDEX_XF_VERSION_ID = 2031499`), `MySqlFt.php` automatically falls back to `false` (safe full-text index path) and `tests/smoke.php` prints an explicit `[WARN]`.
   - `tests/smoke.php` also inspects the core method body of `XF\Search\Source\MySqlFt::isUserIndexSearchSupported()` and fails if core adds any new condition beyond `return static::class === self::class;`.
   - Review the diff in `MySqlFt.php` (especially `isUserIndexSearchSupported()`, `searchByUserIndex()`, and hidden-post/metadata filtering). Only if core's check and constraints remain safe for a keyword-only extension, bump `MAX_REVIEWED_USER_INDEX_XF_VERSION_ID` in `MySqlFt.php`, re-run `tests/smoke.php`, and rebuild the release ZIP.
3. **Review upstream changes** in `XF\Search\Source\AbstractSource`, `XF\ControllerPlugin\SearchPlugin`, and `XF\Pub\Controller\SearchController`.
4. **Retire the stop-word fix if fixed upstream**: `tests/smoke.php` prints an `[INFO]` notice if XenForo natively handles capitalized stop words; if that happens, remove the `MySqlFt` extension from the add-on.
5. **Retest if another search add-on is installed**: if another add-on wraps `MySqlFt`, `isUserIndexSearchSupported()` automatically defers to `false`/`parent`. Note that the capitalized stop-word fix applies only to native `MySqlFt` and does not cover XenForo Enhanced Search.

## License

Apache License 2.0 — see [LICENSE](LICENSE).
