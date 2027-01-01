# SPEC.md — XenForo Add-on `S4ME/SearchFixes`

## 1. Context and Goals

This project builds a minimal, upgrade-safe XenForo add-on for **XenForo 2.3+** (targeted at **XenForo 2.3.14**, **PHP 8.3**, and native **MySQL/MariaDB InnoDB Full-Text Search**) for the `s4me.info` forum.

The add-on fixes two search issues using only standard XenForo *Class Extensions*—with **no core file edits**, **no template modifications**, **no database schema changes**, and **no Admin CP options**:

1. **Case-insensitive stop-word filtering:** Queries containing a capitalized stop word (e.g., `The`, `For`, `With`, `From`, `Or`) currently return 0 results in MySQL/MariaDB Full-Text Search.
2. **Default sort order set to "Date" (`date`):** Searches should default to most recent first (`date`) instead of *Relevance* (`relevance`), while keeping *Relevance* selectable in Advanced Search and via explicit query parameters.

---

## 2. Functional Specifications

### Feature A: Case-Insensitive Stop-Word Filtering
- **Root cause:** In `XF\Search\Source\AbstractSource::isValidKeyword()`, keyword validation uses a case-sensitive `in_array($word, $this->getStopWords(), true)` check against a lowercase stop-word list. When a user enters a capitalized stop word (e.g., `The fatigue` or `With fatigue`), XenForo fails to strip it and emits it as a required boolean term (`+The`). MySQL/MariaDB Full-Text ignores stop words in its index, causing the required term to match nothing and returning **0 results**.
- **Expected behavior:**
  - Stop words are detected and filtered **case-insensitively** using `XF\Util\Str::strtolower()`.
  - Original casing is preserved for non-stop-word terms and in XenForo's standard warning message (*"The following words were not included in your search..."*).
  - Quoted phrases (e.g., `"The fatigue"`), wildcards (e.g., `The*`), and boolean modifiers (`+`, `-`, `|`, uppercase `AND`/`OR`/`NOT`) continue to behave normally.
  - Queries consisting solely of stop words or too-short words (e.g., `The of`) retain XenForo's standard error message without failing.
  - Works in both InnoDB (`$config['searchInnoDb'] = true`) and MyISAM (`false`) modes because `getStopWords()` adapts to the active engine. *(Note: InnoDB's stop-word list contains 36 words such as `the`, `for`, `with`, `from`, `or`, `this`, `that`, `was`; `and` is indexed by InnoDB and is not an InnoDB stop word, while exact uppercase `AND`/`OR`/`NOT` are already stripped by core `parseKeywords()`.)*

### Feature B: Default Sort Order Set to Most Recent (`date`)
- **Current behavior:** When InnoDB full-text search is active (`isRelevanceSupported() === true`), XenForo initializes queries with `relevance` and preselects *Relevance* on the Advanced Search form.
- **Expected behavior:**
  - Any search submitted from the **Quick Search** bar (header menu) or via a search URL without an explicit `order` / `o` parameter sorts by **`date`** (newest first).
  - Opening the **Advanced Search** page (directly, via any search tab, or via *"Advanced search..."* from the Quick Search menu) preselects **`date`** in the *Order by* radio group.
  - Explicitly selecting **`relevance`** (or another type-specific order such as `replies`) in Advanced Search—or passing an explicit `order=relevance` / `o=relevance` parameter—is honored, including when clicking *"Search again"* (`?o=relevance&searchform=1`) from a relevance-sorted result page.

---

## 3. Technical Architecture (XenForo 2.3)

- **Add-on ID:** `S4ME/SearchFixes`
- **PHP Namespace:** `S4ME\SearchFixes`
- **Requirements:** XenForo `>= 2.3.0` (tested on `2.3.14`), PHP `>= 8.3`

### Class Extensions (3 total, 0 template modifications)

1. **`XF\Search\Source\MySqlFt` → `S4ME\SearchFixes\XF\Search\Source\MySqlFt`**
   - Overrides `isValidKeyword(string $word): bool`:
     - Calls `parent::isValidKeyword($word)` first (preserving core length/wildcard checks and any upstream or third-party add-on checks).
     - If valid and `Str::strtolower($word) !== $word`, re-validates via `parent::isValidKeyword($lowerWord)`.
   - Overrides `isUserIndexSearchSupported(): bool` (introduced in XenForo 2.3.14) with an explicit audited version bound (`MIN_REVIEWED_USER_INDEX_XF_VERSION_ID = 2031400`, `MAX_REVIEWED_USER_INDEX_XF_VERSION_ID = 2031499`):
     - Within the audited `2.3.14.x` series and only when no other extension wraps `MySqlFt`, returns `true` so single-user keywordless searches keep XenForo 2.3.14's user-index performance optimization.
     - Outside that version range (including any unreviewed future XenForo `2.3.15+` / `2.4.x` release), automatically falls back to `parent::isUserIndexSearchSupported()` (`false`) until audited and bumped, ensuring future core guards can never be bypassed.

2. **`XF\ControllerPlugin\SearchPlugin` → `S4ME\SearchFixes\XF\ControllerPlugin\SearchPlugin`**
   - Overrides `prepareSearchQuery(array $data, &$urlConstraints = []): KeywordQuery`:
     - When `$data['order']` is missing, non-string, or blank after trimming, sets `$data['order'] = 'date'` before delegating to `parent::prepareSearchQuery($data, $urlConstraints)`.
     - Covers Quick Search, Advanced Search, shared search result URLs without `o=`, and the REST API (`POST /api/search`), without altering unrelated programmatic `KeywordQuery` consumers (such as `TagController`).

3. **`XF\Pub\Controller\SearchController` → `S4ME\SearchFixes\XF\Pub\Controller\SearchController`**
   - Overrides `actionIndex(ParameterBag $params): AbstractReply`:
     - When the parent returns an `XF\Mvc\Reply\View` and `$input['order']` is missing or blank, sets `$input['order'] = 'date'` on the view's `input` parameter.
     - Because `search_form_macros::order` already reads `$input.order`, **Date** is preselected across all Advanced Search tabs without requiring any *Template Modification*, ensuring full compatibility with custom styles and future XenForo upgrades.

---

## 4. Acceptance Criteria and Verification

1. **Case-insensitive stop words:**
   - Searching `The fatigue`, `THE fatigue`, and `the fatigue` returns identical results (never 0 results).
   - Searching `With fatigue`, `For study`, and `AND study` returns matching results.
   - Searching a quoted phrase `"The fatigue"` preserves phrase matching and produces the same warning behavior as `"the fatigue"`.
   - Searching a wildcard `The*` remains valid and matches words starting with `the`.
   - Searching only stop words (`The of`) produces XenForo's standard keyword error message.
2. **Default sort order (`date`):**
   - Quick Search returns results ordered newest-first (`date`), even when an older post has higher full-text relevance.
   - Advanced Search opens with `Date` selected by default across tabs (`Search everything`, `Search threads`, etc.).
   - Explicitly choosing `Relevance` in Advanced Search (or passing `o=relevance`) sorts results by relevance score.
   - Re-opening the search form from a relevance-sorted search preserves `Relevance` as selected.
3. **Quality, safety, and compatibility:**
   - Single-user keywordless searches (*Find all content by member* / *Recent content*) keep XenForo 2.3.14's user-index fast path within audited version bounds (`2031400..2031499`) and automatically fall back to `false` on unreviewed future XenForo versions (verified by test simulation and `tests/smoke.php` core method body inspection).
   - Zero PHP 8.3 errors, warnings, or deprecations in the XenForo server error log.
   - Clean install, disable/enable, uninstall, and *File health check* (`hashes.json`) pass in the Admin CP.
   - Distributable release archive generated via `php cmd.php xf-addon:build-release S4ME/SearchFixes`.

---

## 5. Out of Scope

- Elasticsearch / XenForo Enhanced Search support (`s4me.info` uses native InnoDB Full-Text Search).
- Server-side MySQL/MariaDB stop-word table customization (`innodb_ft_server_stopword_table`, `ft_stopword_file`).
- Admin CP configuration options (not required at this stage; can be added cleanly later if needed).
