<?php
/**
 * End-to-end automated verification suite for S4ME/SearchFixes.
 *
 * Tests:
 *  1. Baseline bug reproduction when S4ME/SearchFixes is disabled.
 *  2. Case-insensitive stop-word filtering (unit + live InnoDB FT + HTTP).
 *  3. Default sort order = date, explicit relevance preserved (in-process + HTTP).
 *  4. XenForo 2.3.14+ isUserIndexSearchSupported() fast path preserved.
 *  5. Zero new XenForo server error log entries.
 */

require '/var/www/xenforo/src/XF.php';
XF::start('/var/www/xenforo');

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label, string $detail = ''): void
{
	global $passed, $failed;
	if ($cond)
	{
		$passed++;
		echo "  [PASS] {$label}\n";
	}
	else
	{
		$failed++;
		echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
	}
}

function httpRequest(string $method, string $path, array $postFields = [], string &$cookieJar = ''): array
{
	if ($cookieJar === '')
	{
		$cookieJar = tempnam(sys_get_temp_dir(), 'xf_test_cookie_');
	}

	$ch = curl_init('http://127.0.0.1' . $path);
	curl_setopt_array($ch, [
		CURLOPT_HTTPHEADER => ['Host: xenforo.test'],
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_COOKIEJAR => $cookieJar,
		CURLOPT_COOKIEFILE => $cookieJar,
	]);

	if ($method === 'POST')
	{
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
	}

	$raw = curl_exec($ch);
	if ($raw === false)
	{
		throw new RuntimeException('cURL error: ' . curl_error($ch));
	}

	$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	$headers = substr($raw, 0, $headerSize);
	$body = substr($raw, $headerSize);
	curl_close($ch);

	$location = '';
	if (preg_match('/^Location:\s*(.+)$/im', $headers, $m))
	{
		$location = trim($m[1]);
	}

	return [
		'status' => $status,
		'headers' => $headers,
		'location' => $location,
		'body' => $body,
	];
}

function extractCsrfToken(string $html): string
{
	if (preg_match('/name="_xfToken"\s+value="([^"]+)"/', $html, $m))
	{
		return $m[1];
	}
	if (preg_match('/data-csrf="([^"]+)"/', $html, $m))
	{
		return $m[1];
	}
	throw new RuntimeException('Could not extract _xfToken from page HTML.');
}

function isOrderRadioChecked(string $html, string $orderValue): bool
{
	// Match <input type="radio" name="order" value="..." ... checked="checked" ...>
	$pattern = '/<input\b[^>]*\bname="order"[^>]*\bvalue="' . preg_quote($orderValue, '/') . '"[^>]*>/i';
	if (!preg_match($pattern, $html, $m))
	{
		return false;
	}
	return stripos($m[0], 'checked') !== false;
}

function hasOrderRadio(string $html, string $orderValue): bool
{
	$pattern = '/<input\b[^>]*\bname="order"[^>]*\bvalue="' . preg_quote($orderValue, '/') . '"[^>]*>/i';
	return (bool) preg_match($pattern, $html);
}

function extractResultOrder(string $html, array $titles): array
{
	$plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	$positions = [];
	foreach ($titles as $key => $title)
	{
		$pos = strpos($plain, $title);
		if ($pos !== false)
		{
			$positions[$key] = $pos;
		}
	}
	asort($positions);
	return array_keys($positions);
}

function setAddOnActive(bool $active): void
{
	$cmd = $active ? 'xf-addon:enable' : 'xf-addon:disable';
	exec('php /var/www/xenforo/cmd.php ' . $cmd . ' S4ME/SearchFixes --no-interaction 2>&1', $out, $code);
	if ($code !== 0)
	{
		throw new RuntimeException("Failed to run {$cmd}: " . implode("\n", $out));
	}
}

function runSubprocessPhp(string $code): array
{
	$tmp = tempnam(sys_get_temp_dir(), 'xf_sub_');
	file_put_contents($tmp, "<?php\n" . $code);
	$out = [];
	exec('php ' . escapeshellarg($tmp) . ' 2>&1', $out, $exitCode);
	unlink($tmp);
	$joined = implode("\n", $out);
	$decoded = json_decode($joined, true);
	if (!is_array($decoded))
	{
		throw new RuntimeException("Subprocess failed (exit {$exitCode}): {$joined}");
	}
	return $decoded;
}

$app = XF::setupApp('XF\Cli\App');

$boardUrl = (string) $app->options()->boardUrl;
$boardHost = strtolower((string) parse_url($boardUrl, PHP_URL_HOST));
if ($boardHost === 's4me.info' || str_ends_with($boardHost, '.s4me.info'))
{
	fwrite(STDERR, "SAFETY ABORT: Refusing to run verify.php against live production boardUrl ({$boardUrl}). Run only on local/staging copies.\n");
	exit(1);
}

$db = $app->db();

$initialErrorCount = (int) $db->fetchOne('SELECT COUNT(*) FROM xf_error_log');

// Lookup seeded fixture thread/post IDs
$titles = [
	'A' => '[SearchTest] Older study on fatigue and fatigue mechanisms',
	'B' => '[SearchTest] Sleep quality in recent clinical study',
	'C' => '[SearchTest] New newsletter update',
	'D' => '[SearchTest] Biomarker therapy overview',
];
$fixtureThreads = [];
foreach ($titles as $k => $title)
{
	$row = $db->fetchRow('SELECT thread_id, first_post_id FROM xf_thread WHERE title = ?', $title);
	if (!$row)
	{
		fwrite(STDERR, "Missing fixture {$k} ({$title}). Run tests/seed.php first.\n");
		exit(1);
	}
	$fixtureThreads[$k] = $row;
}

$cookieJar = '';

try
{
	// -------------------------------------------------------------------------
	// 1. BASELINE CHECK (add-on DISABLED) — prove both bugs reproduce on XF 2.3.14
	// -------------------------------------------------------------------------
	echo "\n=== 1. Baseline reproduction (S4ME/SearchFixes DISABLED) ===\n";
	setAddOnActive(false);
	$db->emptyTable('xf_search');

	$baseline = runSubprocessPhp('
		require "/var/www/xenforo/src/XF.php";
		XF::start("/var/www/xenforo");
		$app = XF::setupApp("XF\\Pub\\App");
		$source = $app->get("search.source");
		$searcher = $app->search();

		$qCap = $searcher->getQuery()->withKeywords("The fatigue")->orderedBy("date");
		$resCap = $searcher->search($qCap, 50, false);

		$qLow = $searcher->getQuery()->withKeywords("the fatigue")->orderedBy("date");
		$resLow = $searcher->search($qLow, 50, false);

		$controller = $app->controller("XF:Search", $app->request());
		$plugin = $controller->plugin("XF:Search");
		$qDefault = $plugin->prepareSearchQuery(["keywords" => "fatigue"]);
		$resDefault = $searcher->search($qDefault, 50, false);

		echo json_encode([
			"sourceClass" => get_class($source),
			"isValidThe" => $source->isValidKeyword("The"),
			"capCount" => count($resCap),
			"lowCount" => count($resLow),
			"defaultOrder" => $qDefault->getOrderName(),
			"defaultResults" => array_values($resDefault),
		]);
	');

	assertTrue($baseline['sourceClass'] === 'XF\Search\Source\MySqlFt', 'Baseline uses unextended MySqlFt', $baseline['sourceClass']);
	assertTrue($baseline['isValidThe'] === true, 'Baseline bug reproduced: isValidKeyword("The") === true');
	assertTrue($baseline['capCount'] === 0, 'Baseline bug reproduced: "The fatigue" returns 0 results', "got {$baseline['capCount']}");
	assertTrue($baseline['lowCount'] >= 3, 'Baseline control: "the fatigue" returns >= 3 results', "got {$baseline['lowCount']}");
	assertTrue($baseline['defaultOrder'] === 'relevance', 'Baseline default search order is relevance', $baseline['defaultOrder']);

	$baseForm = httpRequest('GET', '/index.php?search/', [], $cookieJar);
	assertTrue($baseForm['status'] === 200, 'Baseline GET /search/ returns 200');
	assertTrue(isOrderRadioChecked($baseForm['body'], 'relevance'), 'Baseline Advanced Search preselects relevance');

	// -------------------------------------------------------------------------
	// 2. ENABLE S4ME/SearchFixes — run full verification
	// -------------------------------------------------------------------------
	echo "\n=== 2. In-process & live InnoDB FT checks (S4ME/SearchFixes ENABLED) ===\n";
	setAddOnActive(true);
	$db->emptyTable('xf_search');

	$active = runSubprocessPhp('
		require "/var/www/xenforo/src/XF.php";
		XF::start("/var/www/xenforo");
		$app = XF::setupApp("XF\\Pub\\App");
		$source = $app->get("search.source");
		$searcher = $app->search();
		$controller = $app->controller("XF:Search", $app->request());
		$plugin = $controller->plugin("XF:Search");

		$refMethod = new ReflectionMethod($source, "isUserIndexSearchSupported");
		$refMethod->setAccessible(true);
		$userIndexSupported = $refMethod->invoke($source);

		$origVersionId = XF::$versionId;
		XF::$versionId = 2031570; // Simulate unreviewed XenForo 2.3.15
		$userIndexSupportedUnreviewed = $refMethod->invoke($source);
		XF::$versionId = $origVersionId;

		$kwValid = [
			"the" => $source->isValidKeyword("the"),
			"The" => $source->isValidKeyword("The"),
			"THE" => $source->isValidKeyword("THE"),
			"tHe" => $source->isValidKeyword("tHe"),
			"With" => $source->isValidKeyword("With"),
			"For" => $source->isValidKeyword("For"),
			"From" => $source->isValidKeyword("From"),
			"Or" => $source->isValidKeyword("Or"),
			"Fatigue" => $source->isValidKeyword("Fatigue"),
			"The*" => $source->isValidKeyword("The*"),
			"TurkishShort" => $source->isValidKeyword("İa"),
		];

		$run = function (array $data) use ($plugin, $searcher) {
			$q = $plugin->prepareSearchQuery($data);
			$res = $q->getErrors() ? [] : $searcher->search($q, 50, false);
			return [
				"order" => $q->getOrderName(),
				"parsed" => $q->getParsedKeywords(),
				"errors" => array_map("strval", $q->getErrors()),
				"warnings" => array_map("strval", $q->getWarnings()),
				"results" => array_values($res),
			];
		};

		// Single-user keywordless search (exercises XF 2.3.14 user-index fast path)
		$qUser = $searcher->getQuery()->byUserId(1)->orderedBy("date");
		$resUser = $searcher->search($qUser, 50, false);

		echo json_encode([
			"sourceClass" => get_class($source),
			"pluginClass" => get_class($plugin),
			"controllerClass" => get_class($controller),
			"userIndexSupported" => $userIndexSupported,
			"userIndexSupportedUnreviewed" => $userIndexSupportedUnreviewed,
			"kwValid" => $kwValid,
			"the_cap" => $run(["keywords" => "The fatigue"]),
			"the_allcaps" => $run(["keywords" => "THE fatigue"]),
			"the_low" => $run(["keywords" => "the fatigue"]),
			"with_cap" => $run(["keywords" => "With fatigue"]),
			"with_low" => $run(["keywords" => "with fatigue"]),
			"for_cap" => $run(["keywords" => "For study"]),
			"and_allcaps" => $run(["keywords" => "AND study"]),
			"and_mixed" => $run(["keywords" => "And study"]),
			"from_cap" => $run(["keywords" => "From biomarkers"]),
			"or_cap" => $run(["keywords" => "Or biomarkers"]),
			"phrase_cap" => $run(["keywords" => "\"The fatigue\""]),
			"phrase_low" => $run(["keywords" => "\"the fatigue\""]),
			"wildcard" => $run(["keywords" => "The*"]),
			"negated_stop" => $run(["keywords" => "-The fatigue"]),
			"pipe_stop" => $run(["keywords" => "The | fatigue"]),
			"only_stops" => $run(["keywords" => "The of"]),
			"only_stops_quoted" => $run(["keywords" => "\"The of\""]),
			"order_omitted" => $run(["keywords" => "fatigue"]),
			"order_empty" => $run(["keywords" => "fatigue", "order" => ""]),
			"order_spaces" => $run(["keywords" => "fatigue", "order" => "   "]),
			"order_null" => $run(["keywords" => "fatigue", "order" => null]),
			"order_relevance" => $run(["keywords" => "fatigue", "order" => "relevance"]),
			"order_replies" => $run(["search_type" => "post", "keywords" => "fatigue", "order" => "replies"]),
			"user_search_results" => array_values($resUser),
		]);
	');

	assertTrue($active['sourceClass'] === 'S4ME\SearchFixes\XF\Search\Source\MySqlFt', 'MySqlFt class extension active');
	assertTrue($active['pluginClass'] === 'S4ME\SearchFixes\XF\ControllerPlugin\SearchPlugin', 'SearchPlugin class extension active');
	assertTrue($active['controllerClass'] === 'S4ME\SearchFixes\XF\Pub\Controller\SearchController', 'SearchController class extension active');
	assertTrue($active['userIndexSupported'] === true, 'XF 2.3.14 isUserIndexSearchSupported() === true (within audited version range)');
	assertTrue($active['userIndexSupportedUnreviewed'] === false, 'Unreviewed XF 2.3.15 (simulated) safely falls back to isUserIndexSearchSupported() === false');

	// Keyword validity assertions
	foreach (['the', 'The', 'THE', 'tHe', 'With', 'For', 'From', 'Or', 'TurkishShort'] as $k)
	{
		assertTrue($active['kwValid'][$k] === false, "isValidKeyword('{$k}') === false");
	}
	assertTrue($active['kwValid']['Fatigue'] === true, "isValidKeyword('Fatigue') === true");
	assertTrue($active['kwValid']['The*'] === true, "isValidKeyword('The*') === true");

	// Stop-word search parity assertions
	assertTrue(count($active['the_cap']['results']) >= 3, '"The fatigue" returns >= 3 results', 'count=' . count($active['the_cap']['results']));
	assertTrue($active['the_cap']['results'] === $active['the_low']['results'], '"The fatigue" matches "the fatigue" identically');
	assertTrue($active['the_allcaps']['results'] === $active['the_low']['results'], '"THE fatigue" matches "the fatigue" identically');
	assertTrue(
		isset($active['the_cap']['warnings']['keywords']) && str_contains($active['the_cap']['warnings']['keywords'], 'The'),
		'Warning for "The fatigue" preserves original casing "The"',
		$active['the_cap']['warnings']['keywords'] ?? '(none)'
	);
	assertTrue($active['with_cap']['results'] === $active['with_low']['results'] && count($active['with_cap']['results']) >= 3, '"With fatigue" matches "with fatigue"');
	assertTrue(count($active['for_cap']['results']) >= 2, '"For study" returns >= 2 results');
	assertTrue(count($active['and_allcaps']['results']) >= 2, '"AND study" returns >= 2 results');
	assertTrue(count($active['and_mixed']['results']) >= 1, '"And study" returns results on InnoDB');
	assertTrue(count($active['from_cap']['results']) >= 1, '"From biomarkers" returns results');
	assertTrue(count($active['or_cap']['results']) >= 1, '"Or biomarkers" returns results');
	assertTrue($active['phrase_cap']['results'] === $active['phrase_low']['results'] && count($active['phrase_cap']['results']) >= 1, 'Quoted phrase "The fatigue" matches "the fatigue"');
	assertTrue(count($active['wildcard']['results']) >= 2, 'Wildcard "The*" matches therapy/therapeutic posts');
	assertTrue($active['negated_stop']['results'] === $active['the_low']['results'], '"-The fatigue" strips stop word cleanly');
	assertTrue($active['pipe_stop']['results'] === $active['the_low']['results'], '"The | fatigue" strips stop word cleanly');
	assertTrue(!empty($active['only_stops']['errors']['keywords']), 'All-stop-words "The of" returns standard XF keyword error');
	assertTrue(!empty($active['only_stops_quoted']['errors']['keywords']), 'Quoted all-stop-words "\"The of\"" returns standard XF keyword error');

	// Ordering assertions (in-process)
	assertTrue($active['order_omitted']['order'] === 'date', 'Omitted order defaults to date');
	assertTrue($active['order_empty']['order'] === 'date', 'Empty string order defaults to date');
	assertTrue($active['order_spaces']['order'] === 'date', 'Whitespace-only order defaults to date');
	assertTrue($active['order_null']['order'] === 'date', 'Null order defaults to date');
	assertTrue($active['order_relevance']['order'] === 'relevance', 'Explicit order=relevance is respected');
	assertTrue($active['order_replies']['order'] === 'replies', 'Explicit order=replies is respected');

	$threadA = (int) $fixtureThreads['A']['thread_id'];
	$threadC = (int) $fixtureThreads['C']['thread_id'];
	$dateThreadIds = array_map(fn($r) => (int) $r[1], array_values(array_filter($active['order_omitted']['results'], fn($r) => $r[0] === 'thread')));
	$relThreadIds = array_map(fn($r) => (int) $r[1], array_values(array_filter($active['order_relevance']['results'], fn($r) => $r[0] === 'thread')));

	$idxDateC = array_search($threadC, $dateThreadIds, true);
	$idxDateA = array_search($threadA, $dateThreadIds, true);
	assertTrue($idxDateC !== false && $idxDateA !== false && $idxDateC < $idxDateA, 'Default (date) order places newest Thread C before older Thread A', "C@{$idxDateC}, A@{$idxDateA}");

	$idxRelA = array_search($threadA, $relThreadIds, true);
	$idxRelC = array_search($threadC, $relThreadIds, true);
	assertTrue($idxRelA !== false && $idxRelC !== false && $idxRelA < $idxRelC, 'Explicit (relevance) order places denser Thread A before newer Thread C', "A@{$idxRelA}, C@{$idxRelC}");

	$userThreadIds = array_map(fn($r) => (int) $r[1], array_values(array_filter($active['user_search_results'], fn($r) => $r[0] === 'thread')));
	assertTrue(!empty($userThreadIds) && $userThreadIds[0] === $threadC, 'Single-user keywordless search returns newest Thread C first', 'got=' . json_encode($userThreadIds));

	// -------------------------------------------------------------------------
	// 3. LIVE HTTP END-TO-END CHECKS
	// -------------------------------------------------------------------------
	echo "\n=== 3. Live HTTP end-to-end checks (http://xenforo.test) ===\n";

	// 3a. Advanced Search GET (default tab)
	$advAll = httpRequest('GET', '/index.php?search/', [], $cookieJar);
	assertTrue($advAll['status'] === 200, 'HTTP GET /search/ returns 200');
	assertTrue(isOrderRadioChecked($advAll['body'], 'date'), 'Advanced Search (Everything) preselects Date');
	assertTrue(!isOrderRadioChecked($advAll['body'], 'relevance') && hasOrderRadio($advAll['body'], 'relevance'), 'Advanced Search (Everything) keeps Relevance selectable and unchecked');

	$csrf = extractCsrfToken($advAll['body']);

	// 3b. Advanced Search GET (Threads tab)
	$advPost = httpRequest('GET', '/index.php?search/&type=post', [], $cookieJar);
	assertTrue($advPost['status'] === 200, 'HTTP GET /search/&type=post returns 200');
	assertTrue(isOrderRadioChecked($advPost['body'], 'date'), 'Advanced Search (Threads tab) preselects Date');

	// 3c. Quick Search POST ("The fatigue", no order param)
	$qs = httpRequest('POST', '/index.php?search/search', [
		'keywords' => 'The fatigue',
		'_xfToken' => $csrf,
	], $cookieJar);
	assertTrue($qs['status'] === 303 || $qs['status'] === 302, 'HTTP Quick Search POST redirects to results', "status={$qs['status']}");
	assertTrue(str_contains($qs['location'], 'o=date'), 'Quick Search redirect URL specifies o=date', $qs['location']);

	$qsPath = parse_url($qs['location'], PHP_URL_PATH) . '?' . parse_url($qs['location'], PHP_URL_QUERY);
	$qsPage = httpRequest('GET', $qsPath, [], $cookieJar);
	assertTrue($qsPage['status'] === 200, 'Quick Search results page returns 200');
	$qsOrder = extractResultOrder($qsPage['body'], $titles);
	assertTrue(
		array_slice($qsOrder, 0, 3) === ['C', 'B', 'A'],
		'Quick Search HTML for "The fatigue" shows C -> B -> A (newest first)',
		'got ' . implode(' -> ', $qsOrder)
	);

	// 3d. Advanced Search POST with explicit order=relevance
	$relPost = httpRequest('POST', '/index.php?search/search', [
		'keywords' => 'The fatigue',
		'order' => 'relevance',
		'_xfToken' => $csrf,
	], $cookieJar);
	assertTrue($relPost['status'] === 303 || $relPost['status'] === 302, 'HTTP Advanced Search (relevance) POST redirects');
	assertTrue(str_contains($relPost['location'], 'o=relevance'), 'Advanced Search (relevance) redirect URL specifies o=relevance', $relPost['location']);

	$relPath = parse_url($relPost['location'], PHP_URL_PATH) . '?' . parse_url($relPost['location'], PHP_URL_QUERY);
	$relPage = httpRequest('GET', $relPath, [], $cookieJar);
	assertTrue($relPage['status'] === 200, 'Relevance results page returns 200');
	$relOrder = extractResultOrder($relPage['body'], $titles);
	assertTrue(
		isset($relOrder[0]) && $relOrder[0] === 'A',
		'Relevance HTML for "The fatigue" places Thread A first',
		'got ' . implode(' -> ', $relOrder)
	);

	// 3e. "Search again" from a relevance search preserves Relevance checked
	$searchAgain = httpRequest('GET', $relPath . '&searchform=1', [], $cookieJar);
	assertTrue($searchAgain['status'] === 200, 'HTTP "Search again" (o=relevance&searchform=1) returns 200');
	assertTrue(isOrderRadioChecked($searchAgain['body'], 'relevance'), '"Search again" from relevance search preserves Relevance checked');

	// 3f. Clicking "Advanced search..." from Quick Search menu (from_search_menu=1, no order)
	$fromMenu = httpRequest('POST', '/index.php?search/search', [
		'keywords' => 'fatigue',
		'from_search_menu' => '1',
		'_xfToken' => $csrf,
	], $cookieJar);
	assertTrue($fromMenu['status'] === 200, 'HTTP Quick Search -> Advanced search... returns 200');
	assertTrue(isOrderRadioChecked($fromMenu['body'], 'date'), 'Quick Search -> Advanced search... preselects Date');

	// 3g. Shared search URL without o= parameter (uncached search ID)
	$shared = httpRequest('GET', '/index.php?search/999999/&q=The+fatigue', [], $cookieJar);
	assertTrue($shared['status'] === 303 || $shared['status'] === 302, 'Shared URL without o= redirects to fresh search');
	assertTrue(str_contains($shared['location'], 'o=date'), 'Shared URL without o= defaults to o=date', $shared['location']);

	// -------------------------------------------------------------------------
	// 4. ADD-ON LIFECYCLE (UNINSTALL -> ZERO RESIDUE -> REINSTALL)
	// -------------------------------------------------------------------------
	echo "\n=== 4. Add-on lifecycle check (uninstall -> verify clean -> reinstall) ===\n";
	exec('php /var/www/xenforo/cmd.php xf-addon:uninstall S4ME/SearchFixes --no-interaction 2>&1', $unOut, $unCode);
	assertTrue($unCode === 0, 'xf-addon:uninstall succeeds cleanly', implode(' | ', $unOut));
	$leftoverExt = (int) $db->fetchOne('SELECT COUNT(*) FROM xf_class_extension WHERE addon_id = ?', 'S4ME/SearchFixes');
	assertTrue($leftoverExt === 0, 'Zero leftover xf_class_extension rows after uninstall', "found={$leftoverExt}");

	exec('php /var/www/xenforo/cmd.php xf-addon:install S4ME/SearchFixes --no-interaction 2>&1', $inOut, $inCode);
	assertTrue($inCode === 0, 'xf-addon:install succeeds cleanly from _data XML', implode(' | ', $inOut));
	$restoredExt = (int) $db->fetchOne('SELECT COUNT(*) FROM xf_class_extension WHERE addon_id = ? AND active = 1', 'S4ME/SearchFixes');
	assertTrue($restoredExt === 3, 'All 3 class extensions restored and active after reinstall', "found={$restoredExt}");

	// -------------------------------------------------------------------------
	// 5. SERVER ERROR LOG CHECK
	// -------------------------------------------------------------------------
	echo "\n=== 5. XenForo server error log check ===\n";
	$finalErrorCount = (int) $db->fetchOne('SELECT COUNT(*) FROM xf_error_log');
	assertTrue($finalErrorCount === $initialErrorCount, 'Zero new entries in xf_error_log', "before={$initialErrorCount}, after={$finalErrorCount}");
}
finally
{
	if ($cookieJar !== '' && file_exists($cookieJar))
	{
		unlink($cookieJar);
	}
	// Always ensure add-on is left enabled
	setAddOnActive(true);
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
