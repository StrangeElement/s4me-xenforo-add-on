# `[S4ME] Search Fixes` (`S4ME/SearchFixes`)

A minimal, upgrade-safe XenForo 2.3 add-on built for `s4me.info` running native MySQL/MariaDB InnoDB Full-Text Search.

## What It Fixes

1. **Case-insensitive stop-word filtering**
   - In XenForo 2.3's `XF\Search\Source\AbstractSource::isValidKeyword()`, keyword validation checks `in_array($word, $this->getStopWords(), true)` case-sensitively against a lowercase stop-word list.
   - Capitalized stop words (such as `The`, `For`, `With`, `From`, `Or`) slip past the filter and are emitted as required MySQL boolean terms (`+The`). Because MySQL/MariaDB Full-Text ignores stop words in the index, those queries return **0 results**.
   - This add-on extends `XF\Search\Source\MySqlFt::isValidKeyword()` to re-validate mixed/uppercase words after UTF-8 lowercasing (`XF\Util\Str::strtolower()`), while preserving original casing in warnings, quoted phrases, wildcards (`The*`), and XenForo 2.3.14+'s user-index search fast path (`isUserIndexSearchSupported()`).

2. **Default search sort order set to Date (most recent first)**
   - Quick Search, shared search URLs without an explicit `o=` parameter, and REST API searches default to `date` instead of `relevance`.
   - The Advanced Search form preselects **Date** across all tabs without any template modifications (so it works seamlessly with custom styles and XenForo upgrades).
   - Explicitly selecting **Relevance** (or another sort option such as *Most replies*) in Advanced Search—or passing `order=relevance` / `o=relevance`—continues to work normally.

## Requirements

- **XenForo:** 2.3.0+ (developed and verified on 2.3.14)
- **PHP:** 8.3+
- **Search engine:** Native MySQL / MariaDB Full-Text Search (InnoDB or MyISAM)

## Architecture

Zero core edits, zero template modifications, zero database changes, and zero Admin CP options. The add-on registers three minimal Class Extensions:

| Extended Core Class | Extension Class | Purpose |
| --- | --- | --- |
| `XF\Search\Source\MySqlFt` | `S4ME\SearchFixes\XF\Search\Source\MySqlFt` | Case-insensitive stop-word validation; preserves XF 2.3.14+ user-index fast path |
| `XF\ControllerPlugin\SearchPlugin` | `S4ME\SearchFixes\XF\ControllerPlugin\SearchPlugin` | Defaults blank/omitted `order` to `date` in `prepareSearchQuery()` |
| `XF\Pub\Controller\SearchController` | `S4ME\SearchFixes\XF\Pub\Controller\SearchController` | Preselects `date` in Advanced Search `actionIndex()` when `input.order` is empty |

See [SPEC.md](SPEC.md) for full functional and technical specifications.

## Installation (Production)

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

# Seed local test fixtures and run the full verification suite
php tests/seed.php
php tests/verify.php
```

The generated archive is written to `/var/www/xenforo/src/addons/S4ME/SearchFixes/_releases/`.

### Post-Upgrade Differential Smoke Test

After upgrading XenForo to a newer version (e.g., 2.3.15 or 2.4.x), run the non-destructive differential smoke test to verify core method contracts and confirm zero side effects across unrelated search features (comparing **disabled** vs **enabled** side by side):

```bash
# Against the default local XenForo instance (/var/www/xenforo)
php tests/smoke.php

# Or against another local copy (e.g., a staging clone of s4me.info)
XF_DIR=/var/www/s4me.test php tests/smoke.php
```

`tests/smoke.php` does not create or modify forum content; it checks PHP reflection signatures, compares 18+ non-target search flows (member recent content, find all content/threads via the XF 2.3.14+ user-index fast path, tag search, title-only, grouped results, node/date/reply filters, guest vs moderator hidden-content visibility, explicit sort orders, and Admin CP search), verifies both fixes, checks `xf_error_log` for new errors, and restores the add-on's original enabled state.

## License

Apache License 2.0 — see [LICENSE](LICENSE).
