<?php
/**
 * Non-destructive differential smoke-test suite for S4ME/SearchFixes.
 *
 * Designed to be run after any XenForo upgrade (e.g., 2.3.15, 2.4.x) against
 * any local XenForo instance (default /var/www/xenforo, or e.g. XF_DIR=/var/www/s4me.test):
 *
 *   php tests/smoke.php
 *   XF_DIR=/var/www/s4me.test php tests/smoke.php
 *   XF_DIR=/var/www/s4me.test XF_HTTP_BASE=https://127.0.0.1 php tests/smoke.php
 *   SKIP_HTTP=1 php tests/smoke.php
 *
 * SAFETY: Never run against a live production forum. The script refuses to run
 * if boardUrl resolves to s4me.info (*.s4me.info).
 *
 * What it checks:
 *  1. Core upgrade compatibility (reflection signatures, class extension loading,
 *     version-bounded XF 2.3.14+ user-index fast path & core method body check, icon health).
 *  2. Differential zero-side-effect audit: snapshots 18+ non-target XenForo search
 *     features with S4ME/SearchFixes DISABLED vs ENABLED and verifies identical output.
 *  3. Target fix verification: confirms capitalized stop-word handling, default `date`
 *     sorting, and Advanced Search preselection (and notifies if upstream XF fixes stop words).
 *  4. Zero new entries in xf_error_log; always restores the add-on's initial enabled state.
 */

$xfDir = rtrim(getenv('XF_DIR') ?: '/var/www/xenforo', '/');
$skipHttp = (bool) getenv('SKIP_HTTP');

if (!file_exists($xfDir . '/src/XF.php'))
{
	fwrite(STDERR, "XenForo not found at XF_DIR={$xfDir}\n");
	exit(1);
}

require $xfDir . '/src/XF.php';
XF::start($xfDir);
$app = XF::setupApp('XF\Cli\App');

$boardUrl = rtrim((string) $app->options()->boardUrl, '/');
$boardHost = strtolower((string) parse_url($boardUrl, PHP_URL_HOST));
if ($boardHost === 's4me.info' || str_ends_with($boardHost, '.s4me.info'))
{
	fwrite(STDERR, "SAFETY ABORT: Refusing to run smoke.php against live production boardUrl ({$boardUrl}). Run only on local/staging copies.\n");
	exit(1);
}

$db = $app->db();

$parsedBoard = parse_url($boardUrl);
$xfHost = getenv('XF_HOST') ?: ($parsedBoard['host'] ?? 'xenforo.test');
$defaultScheme = $parsedBoard['scheme'] ?? 'http';
$defaultPort = isset($parsedBoard['port']) ? ':' . $parsedBoard['port'] : '';
$xfHttpBase = rtrim(getenv('XF_HTTP_BASE') ?: ($defaultScheme . '://127.0.0.1' . $defaultPort), '/');

$passed = 0;
$failed = 0;
$warnings = 0;

function pass(string $label, string $detail = ''): void
{
	global $passed;
	$passed++;
	echo "  [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
}

function fail(string $label, string $detail = ''): void
{
	global $failed;
	$failed++;
	echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function warn(string $label, string $detail = ''): void
{
	global $warnings;
	$warnings++;
	echo "  [WARN] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function info(string $msg): void
{
	echo "  [INFO] {$msg}\n";
}

function assertCheck(bool $cond, string $label, string $failDetail = '', string $passDetail = ''): void
{
	if ($cond)
	{
		pass($label, $passDetail);
	}
	else
	{
		fail($label, $failDetail);
	}
}

function setAddOnActive(string $xfDir, bool $active): void
{
	$cmd = $active ? 'xf-addon:enable' : 'xf-addon:disable';
	$out = [];
	$code = 0;
	exec('php ' . escapeshellarg($xfDir . '/cmd.php') . ' ' . $cmd . ' S4ME/SearchFixes --no-interaction 2>&1', $out, $code);
	if ($code !== 0)
	{
		throw new RuntimeException("Failed to run {$cmd}: " . implode("\n", $out));
	}
}

function runSubprocessJson(string $xfDir, string $phpBody, array $env = []): array
{
	$tmp = tempnam(sys_get_temp_dir(), 'xf_smoke_');
	$header = "<?php\n"
		. "\$xfDir = " . var_export($xfDir, true) . ";\n"
		. "\$env = " . var_export($env, true) . ";\n"
		. "require \$xfDir . '/src/XF.php';\n"
		. "XF::start(\$xfDir);\n";
	file_put_contents($tmp, $header . $phpBody);

	$out = [];
	$code = 0;
	exec('php ' . escapeshellarg($tmp) . ' 2>&1', $out, $code);
	unlink($tmp);

	$joined = implode("\n", $out);
	$decoded = json_decode($joined, true);
	if (!is_array($decoded))
	{
		throw new RuntimeException("Subprocess failed (exit {$code}): {$joined}");
	}
	return $decoded;
}

function httpReq(string $baseUrl, string $host, string $method, string $urlOrPath, array $postFields = [], string &$cookieJar = ''): array
{
	if ($cookieJar === '')
	{
		$cookieJar = tempnam(sys_get_temp_dir(), 'xf_smoke_cookie_');
	}

	if (preg_match('#^https?://#i', $urlOrPath))
	{
		$p = parse_url($urlOrPath);
		$pathAndQuery = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
	}
	else
	{
		$pathAndQuery = $urlOrPath;
	}

	$ch = curl_init($baseUrl . $pathAndQuery);
	curl_setopt_array($ch, [
		CURLOPT_HTTPHEADER => ['Host: ' . $host],
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => 0,
		CURLOPT_TIMEOUT => 15,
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
		$err = curl_error($ch);
		curl_close($ch);
		return ['status' => 0, 'location' => '', 'body' => '', 'error' => $err];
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
		'location' => $location,
		'body' => $body,
		'error' => '',
	];
}

function isOrderRadioChecked(string $html, string $orderValue): bool
{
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

function extractCsrfToken(string $html): ?string
{
	if (preg_match('/name="_xfToken"\s+value="([^"]+)"/', $html, $m))
	{
		return $m[1];
	}
	if (preg_match('/data-csrf="([^"]+)"/', $html, $m))
	{
		return $m[1];
	}
	return null;
}

// -----------------------------------------------------------------------------
// Inspect target XenForo installation & discover real non-destructive fixtures
// -----------------------------------------------------------------------------
$addOnRow = $db->fetchRow('SELECT addon_id, version_string, active FROM xf_addon WHERE addon_id = ?', 'S4ME/SearchFixes');
if (!$addOnRow)
{
	fwrite(STDERR, "S4ME/SearchFixes is not installed in {$xfDir}.\n");
	exit(1);
}
$wasInitiallyActive = (bool) $addOnRow['active'];
$initialErrorCount = (int) $db->fetchOne('SELECT COUNT(*) FROM xf_error_log');
$maxSearchIdBefore = (int) $db->fetchOne('SELECT COALESCE(MAX(search_id), 0) FROM xf_search');

$dbVersion = (string) $db->fetchOne('SELECT VERSION()');
$searchInnoDb = (bool) XF::config('searchInnoDb');
$minWordLength = (int) $app->options()->searchMinWordLength;

// Auto-discover a sample searchable word from existing xf_search_index
$stopWords = $app->get('search.source')->getStopWords();
$sampleWord = '';
if ($db->fetchOne("SELECT COUNT(*) FROM xf_search_index WHERE MATCH(title, message, metadata) AGAINST ('+fatigue' IN BOOLEAN MODE)") > 0)
{
	$sampleWord = 'fatigue';
}
else
{
	$sampleRows = $db->fetchAll('SELECT title, message FROM xf_search_index ORDER BY item_date DESC LIMIT 30');
	foreach ($sampleRows as $r)
	{
		if (preg_match_all('/\b([a-z]{' . max(4, $minWordLength) . ',15})\b/i', $r['title'] . ' ' . $r['message'], $m))
		{
			foreach ($m[1] as $candidate)
			{
				$lc = strtolower($candidate);
				if (!in_array($lc, $stopWords, true))
				{
					$hits = (int) $db->fetchOne(
						'SELECT COUNT(*) FROM xf_search_index WHERE MATCH(title, message, metadata) AGAINST (? IN BOOLEAN MODE)',
						'+' . $lc
					);
					if ($hits > 0)
					{
						$sampleWord = $lc;
						break 2;
					}
				}
			}
		}
	}
}

// Auto-discover a real user with indexed content
$sampleUser = $db->fetchRow('
	SELECT u.user_id, u.username, COUNT(*) AS cnt
	FROM xf_search_index AS si
	INNER JOIN xf_user AS u ON u.user_id = si.user_id
	GROUP BY u.user_id
	ORDER BY cnt DESC
	LIMIT 1
');

// Auto-discover a moderator/admin user (for hidden-content permission check)
$modUser = $db->fetchRow('SELECT user_id, username FROM xf_user WHERE is_moderator = 1 OR is_admin = 1 ORDER BY user_id ASC LIMIT 1');

// Auto-discover a forum with threads
$sampleForum = $db->fetchRow("
	SELECT n.node_id, n.title
	FROM xf_node AS n
	INNER JOIN xf_thread AS t ON t.node_id = n.node_id
	WHERE n.node_type_id = 'Forum' AND t.discussion_state = 'visible'
	GROUP BY n.node_id
	ORDER BY COUNT(*) DESC
	LIMIT 1
");

// Auto-discover tags (if any exist)
$sampleTags = $db->fetchAll('SELECT tag_id, tag FROM xf_tag WHERE use_count > 0 ORDER BY use_count DESC LIMIT 2');

// Auto-discover date midpoint from rows matching sampleWord for newer_than / older_than checks
$dateBounds = $sampleWord !== ''
	? $db->fetchRow(
		'SELECT MIN(item_date) AS min_d, MAX(item_date) AS max_d FROM xf_search_index WHERE MATCH(title, message, metadata) AGAINST (? IN BOOLEAN MODE)',
		'+' . $sampleWord
	)
	: $db->fetchRow('SELECT MIN(item_date) AS min_d, MAX(item_date) AS max_d FROM xf_search_index');
$midDate = ($dateBounds && $dateBounds['min_d'] && $dateBounds['max_d'] && $dateBounds['max_d'] > $dateBounds['min_d'])
	? (int) floor(($dateBounds['min_d'] + $dateBounds['max_d']) / 2)
	: 0;

// Check if any hidden items exist in search index
$hasHiddenInIndex = (int) $db->fetchOne(
	"SELECT COUNT(*) FROM xf_search_index WHERE MATCH(title, message, metadata) AGAINST ('+_md_hidden_1' IN BOOLEAN MODE)"
) > 0;

echo "================================================================\n";
echo "S4ME/SearchFixes Differential Smoke Test\n";
echo "  XF_DIR      : {$xfDir}\n";
echo "  XenForo     : " . XF::$version . " (" . XF::$versionId . ")\n";
echo "  PHP / DB    : " . PHP_VERSION . " / {$dbVersion}\n";
echo "  Search mode : " . ($searchInnoDb ? 'InnoDB FT' : 'MyISAM FT') . " (minWordLength={$minWordLength})\n";
echo "  HTTP target : " . ($skipHttp ? '(skipped)' : "{$xfHttpBase} (Host: {$xfHost})") . "\n";
echo "  Sample word : " . ($sampleWord ?: '(none)') . "\n";
echo "================================================================\n";

if ($sampleWord === '')
{
	fwrite(STDERR, "Could not find any indexed searchable word in xf_search_index.\n");
	exit(1);
}

$cookieJar = '';

// Shared snapshot probe script executed once DISABLED and once ENABLED
$snapshotProbeCode = <<<'PHP'
	$app = XF::setupApp('XF\Pub\App');
	$source = $app->get('search.source');
	$searcher = $app->search();
	$router = $app->router('public');
	$controller = $app->controller('XF:Search', $app->request());
	$plugin = $controller->plugin('XF:Search');

	$word = $env['sampleWord'];
	$capStop = 'The ' . $word;
	$lowStop = 'the ' . $word;
	$withCapStop = 'With ' . $word;
	$withLowStop = 'with ' . $word;

	$execPlugin = function (array $data, bool $applyPerms = false) use ($plugin, $searcher) {
		$q = $plugin->prepareSearchQuery($data, $constraints);
		$res = $q->getErrors() ? [] : $searcher->search($q, 50, $applyPerms);
		return [
			'order' => $q->getOrderName(),
			'parsed' => $q->getParsedKeywords(),
			'errors' => array_map('strval', $q->getErrors()),
			'warnings' => array_map('strval', $q->getWarnings()),
			'results' => array_values($res),
		];
	};

	$data = [
		'classes' => [
			'source' => get_class($source),
			'plugin' => get_class($plugin),
			'controller' => get_class($controller),
			'adminSearch' => get_class($app->controller('XF:Search', $app->request())),
		],
		'links' => [
			'search' => $router->buildLink('search'),
			'searchPost' => $router->buildLink('search', null, ['type' => 'post']),
			'searchProfilePost' => $router->buildLink('search', null, ['type' => 'profile_post']),
			'searchAction' => $router->buildLink('search/search'),
			'searchAgainRel' => $router->buildLink('search', null, ['q' => $word, 'o' => 'relevance', 'searchform' => '1']),
			'memberContent' => $env['userId'] ? $router->buildLink('search/member', null, ['user_id' => $env['userId']]) : '',
			'memberThreads' => $env['userId'] ? $router->buildLink('search/member', null, ['user_id' => $env['userId'], 'content' => 'thread']) : '',
			'memberRecent' => $env['userId'] ? $router->buildLink('members/recent-content', ['user_id' => $env['userId'], 'username' => $env['username']]) : '',
			'tags' => $router->buildLink('tags'),
		],
		'diff' => [
			'D01_explicit_date' => $execPlugin(['keywords' => $word, 'order' => 'date']),
			'D02_explicit_relevance' => $execPlugin(['keywords' => $word, 'order' => 'relevance']),
			'D03_explicit_replies' => $execPlugin(['search_type' => 'post', 'keywords' => $word, 'order' => 'replies']),
			'D04_title_only' => $execPlugin(['keywords' => $word, 'c' => ['title_only' => 1], 'order' => 'date']),
			'D05_grouped' => $execPlugin(['search_type' => 'post', 'keywords' => $word, 'grouped' => 1, 'order' => 'date']),
			'D17_all_stop_words' => $execPlugin(['keywords' => 'the of', 'order' => 'date']),
			'D18_wildcard' => $execPlugin(['keywords' => 'the*', 'order' => 'date']),
		],
		'target' => [
			'T01_cap_the' => $execPlugin(['keywords' => $capStop, 'order' => 'date']),
			'T01_low_the' => $execPlugin(['keywords' => $lowStop, 'order' => 'date']),
			'T01_cap_with' => $execPlugin(['keywords' => $withCapStop, 'order' => 'date']),
			'T01_low_with' => $execPlugin(['keywords' => $withLowStop, 'order' => 'date']),
			'T02_default_omitted' => $execPlugin(['keywords' => $word]),
		],
	];

	// D06: Node constraint
	if ($env['forumId'])
	{
		$data['diff']['D06_node_filter'] = $execPlugin([
			'search_type' => 'post',
			'keywords' => $word,
			'c' => ['nodes' => [$env['forumId']]],
			'order' => 'date',
		]);
	}

	// D07 & D14: Date range (newer_than / older_than)
	if ($env['midDate'] > 0)
	{
		$data['diff']['D07_newer_than'] = $execPlugin([
			'keywords' => $word,
			'c' => ['newer_than' => date('Y-m-d', $env['midDate'])],
			'order' => 'date',
		]);
		$data['diff']['D14_older_than'] = $execPlugin([
			'keywords' => $word,
			'c' => ['older_than' => date('Y-m-d', $env['midDate'])],
			'order' => 'date',
		]);
	}

	// D08: Minimum reply count
	$data['diff']['D08_min_replies'] = $execPlugin([
		'search_type' => 'post',
		'keywords' => $word,
		'c' => ['min_reply_count' => 1],
		'order' => 'date',
	]);

	// D09, D10, D11: Member recent content, find all content, find all threads
	if ($env['userId'])
	{
		$data['diff']['D09_member_recent'] = $execPlugin([
			'search_type' => 'post',
			'c' => ['users' => $env['username']],
			'order' => 'date',
		]);
		$data['diff']['D10_member_all'] = $execPlugin([
			'c' => ['users' => $env['username']],
			'order' => 'date',
		]);
		$data['diff']['D11_member_threads'] = $execPlugin([
			'search_type' => 'thread',
			'c' => ['users' => $env['username']],
			'order' => 'date',
		]);
	}

	// D12: Direct $searcher->getQuery() (TagController / unrelated internal callers)
	$directQ = $searcher->getQuery();
	$data['diff']['D12_direct_query_default_order'] = $directQ->getOrderName();
	if (!empty($env['tagIds']))
	{
		$tagQ = $searcher->getQuery()->withTags($env['tagIds']);
		$data['diff']['D12_tag_search'] = [
			'order' => $tagQ->getOrderName(),
			'results' => array_values($searcher->search($tagQ, 50, false)),
		];
	}

	// D13: Hidden / soft-deleted content visibility (guest vs moderator)
	$guest = $app->repository('XF:User')->getGuestUser();
	$guestHidden = XF::asVisitor($guest, function () use ($plugin, $searcher, $word) {
		$q = $plugin->prepareSearchQuery(['keywords' => $word, 'order' => 'date']);
		return array_values($searcher->search($q, 50, true));
	});
	$data['diff']['D13_guest_visibility'] = $guestHidden;

	if ($env['modUserId'])
	{
		$mod = $app->em()->find('XF:User', $env['modUserId']);
		if ($mod)
		{
			$modHidden = XF::asVisitor($mod, function () use ($plugin, $searcher, $word) {
				$q = $plugin->prepareSearchQuery(['keywords' => $word, 'order' => 'date']);
				return array_values($searcher->search($q, 50, true));
			});
			$data['diff']['D13_mod_visibility'] = $modHidden;
		}
	}

	// Reflection & XF 2.3.14+ user-index fast path check
	$data['userIndexSupported'] = null;
	if (method_exists($source, 'isUserIndexSearchSupported'))
	{
		$rm = new ReflectionMethod($source, 'isUserIndexSearchSupported');
		$rm->setAccessible(true);
		$data['userIndexSupported'] = $rm->invoke($source);
		$data['sourceParent'] = get_parent_class($source);
		if (defined($data['classes']['source'] . '::MAX_REVIEWED_USER_INDEX_XF_VERSION_ID'))
		{
			$data['minReviewedVersionId'] = constant($data['classes']['source'] . '::MIN_REVIEWED_USER_INDEX_XF_VERSION_ID');
			$data['maxReviewedVersionId'] = constant($data['classes']['source'] . '::MAX_REVIEWED_USER_INDEX_XF_VERSION_ID');
		}
	}

	// Verify Admin SearchController is not accidentally extended
	$adminCtrlClass = $app->extendClass('XF\Admin\Controller\SearchController');
	$data['diff']['D19_admin_search_class'] = $adminCtrlClass;

	echo json_encode($data);
PHP;

$probeEnv = [
	'sampleWord' => $sampleWord,
	'userId' => $sampleUser ? (int) $sampleUser['user_id'] : 0,
	'username' => $sampleUser ? (string) $sampleUser['username'] : '',
	'modUserId' => $modUser ? (int) $modUser['user_id'] : 0,
	'forumId' => $sampleForum ? (int) $sampleForum['node_id'] : 0,
	'tagIds' => array_map(fn($t) => (int) $t['tag_id'], $sampleTags),
	'midDate' => $midDate,
];

try
{
	// -------------------------------------------------------------------------
	// 1. UPGRADE CONTRACT & REFLECTION CHECKS
	// -------------------------------------------------------------------------
	echo "\n=== 1. XenForo Upgrade & Contract Checks ===\n";

	$contract = runSubprocessJson($xfDir, <<<'PHP'
		$app = XF::setupApp('XF\Cli\App');
		$checks = [];

		$reflect = function (string $class, string $method) {
			if (!class_exists($class) || !method_exists($class, $method)) {
				return ['exists' => false];
			}
			$rm = new ReflectionMethod($class, $method);
			$params = [];
			foreach ($rm->getParameters() as $p) {
				$params[] = [
					'name' => $p->getName(),
					'type' => $p->hasType() ? (string) $p->getType() : null,
					'byRef' => $p->isPassedByReference(),
					'optional' => $p->isOptional(),
				];
			}
			return [
				'exists' => true,
				'visibility' => $rm->isPublic() ? 'public' : ($rm->isProtected() ? 'protected' : 'private'),
				'returnType' => $rm->hasReturnType() ? (string) $rm->getReturnType() : null,
				'params' => $params,
			];
		};

		$checks['MySqlFt::isValidKeyword'] = $reflect('XF\Search\Source\MySqlFt', 'isValidKeyword');
		$checks['MySqlFt::isUserIndexSearchSupported'] = $reflect('XF\Search\Source\MySqlFt', 'isUserIndexSearchSupported');
		if (!empty($checks['MySqlFt::isUserIndexSearchSupported']['exists'])) {
			$rmBody = new ReflectionMethod('XF\Search\Source\MySqlFt', 'isUserIndexSearchSupported');
			$lines = array_slice(file($rmBody->getFileName()), $rmBody->getStartLine() - 1, $rmBody->getEndLine() - $rmBody->getStartLine() + 1);
			$checks['MySqlFt::isUserIndexSearchSupported']['body'] = trim(implode('', $lines));
		}
		$checks['SearchPlugin::prepareSearchQuery'] = $reflect('XF\ControllerPlugin\SearchPlugin', 'prepareSearchQuery');
		$checks['SearchController::actionIndex'] = $reflect('XF\Pub\Controller\SearchController', 'actionIndex');

		$addOn = $app->addOnManager()->getById('S4ME/SearchFixes');
		$checks['hasIcon'] = $addOn ? $addOn->hasIcon() : false;
		$checks['iconUriValid'] = $addOn && str_starts_with((string) $addOn->getIconUri(), 'data:image/png;base64,');

		echo json_encode($checks);
PHP
	);

	$m1 = $contract['MySqlFt::isValidKeyword'];
	assertCheck(
		!empty($m1['exists']) && $m1['visibility'] === 'public' && $m1['returnType'] === 'bool' && count($m1['params']) === 1,
		'Core contract: XF\Search\Source\MySqlFt::isValidKeyword(string): bool',
		json_encode($m1)
	);

	$m2 = $contract['MySqlFt::isUserIndexSearchSupported'];
	if (XF::$versionId >= 2031400)
	{
		assertCheck(
			!empty($m2['exists']) && $m2['visibility'] === 'protected' && $m2['returnType'] === 'bool',
			'Core contract: XF\Search\Source\MySqlFt::isUserIndexSearchSupported(): bool (XF 2.3.14+)',
			json_encode($m2)
		);
	}
	else
	{
		info('XenForo < 2.3.14: isUserIndexSearchSupported() not present in core (harmless).');
	}

	$m3 = $contract['SearchPlugin::prepareSearchQuery'];
	assertCheck(
		!empty($m3['exists']) && $m3['visibility'] === 'public'
			&& $m3['returnType'] === 'XF\Search\Query\KeywordQuery'
			&& count($m3['params']) === 2 && $m3['params'][1]['byRef'] === true,
		'Core contract: XF\ControllerPlugin\SearchPlugin::prepareSearchQuery(array, &$urlConstraints): KeywordQuery',
		json_encode($m3)
	);

	$m4 = $contract['SearchController::actionIndex'];
	assertCheck(
		!empty($m4['exists']) && $m4['visibility'] === 'public'
			&& count($m4['params']) === 1
			&& ($m4['returnType'] === null || $m4['returnType'] === 'XF\Mvc\Reply\AbstractReply'),
		'Core contract: XF\Pub\Controller\SearchController::actionIndex(ParameterBag): AbstractReply|untyped',
		json_encode($m4)
	);

	assertCheck($contract['hasIcon'] === true && $contract['iconUriValid'] === true, 'Add-on icon.png loads as valid data:image/png URI');

	// -------------------------------------------------------------------------
	// 2. CAPTURE DISABLED SNAPSHOT, THEN ENABLED SNAPSHOT
	// -------------------------------------------------------------------------
	setAddOnActive($xfDir, false);
	$snapDisabled = runSubprocessJson($xfDir, $snapshotProbeCode, $probeEnv);

	$httpDisabled = [];
	if (!$skipHttp)
	{
		$httpDisabled['search'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['search'], [], $cookieJar);
		$httpDisabled['searchPost'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['searchPost'], [], $cookieJar);
		$httpDisabled['searchProfilePost'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['searchProfilePost'], [], $cookieJar);
		$httpDisabled['searchAgainRel'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['searchAgainRel'], [], $cookieJar);
		if ($snapDisabled['links']['memberRecent'])
		{
			$httpDisabled['memberRecent'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['memberRecent'], [], $cookieJar);
		}
		if ($snapDisabled['links']['memberContent'])
		{
			$httpDisabled['memberContent'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['memberContent'], [], $cookieJar);
		}
		if ($snapDisabled['links']['memberThreads'])
		{
			$httpDisabled['memberThreads'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['memberThreads'], [], $cookieJar);
		}
		$httpDisabled['tags'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapDisabled['links']['tags'], [], $cookieJar);
	}

	setAddOnActive($xfDir, true);
	$snapEnabled = runSubprocessJson($xfDir, $snapshotProbeCode, $probeEnv);

	$httpEnabled = [];
	if (!$skipHttp)
	{
		$httpEnabled['search'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['search'], [], $cookieJar);
		$httpEnabled['searchPost'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['searchPost'], [], $cookieJar);
		$httpEnabled['searchProfilePost'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['searchProfilePost'], [], $cookieJar);
		$httpEnabled['searchAgainRel'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['searchAgainRel'], [], $cookieJar);
		if ($snapEnabled['links']['memberRecent'])
		{
			$httpEnabled['memberRecent'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['memberRecent'], [], $cookieJar);
		}
		if ($snapEnabled['links']['memberContent'])
		{
			$httpEnabled['memberContent'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['memberContent'], [], $cookieJar);
		}
		if ($snapEnabled['links']['memberThreads'])
		{
			$httpEnabled['memberThreads'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['memberThreads'], [], $cookieJar);
		}
		$httpEnabled['tags'] = httpReq($xfHttpBase, $xfHost, 'GET', $snapEnabled['links']['tags'], [], $cookieJar);
	}

	// Verify active class extensions & XF 2.3.14+ fast path
	assertCheck(
		str_contains($snapEnabled['classes']['source'], 'S4ME\SearchFixes\XF\Search\Source\MySqlFt')
			|| is_subclass_of($snapEnabled['classes']['source'], 'XF\Search\Source\MySqlFt'),
		'MySqlFt extension active in runtime chain',
		$snapEnabled['classes']['source'],
		$snapEnabled['classes']['source']
	);
	if ($snapEnabled['userIndexSupported'] !== null)
	{
		$minRev = $snapEnabled['minReviewedVersionId'] ?? 0;
		$maxRev = $snapEnabled['maxReviewedVersionId'] ?? 0;
		$coreBody = $m2['body'] ?? '';
		$coreBodyUnchanged = (bool) preg_match('/return\s+static::class\s*===\s*self::class\s*;/', $coreBody)
			&& substr_count($coreBody, 'return') === 1;

		assertCheck(
			$coreBodyUnchanged,
			'Core MySqlFt::isUserIndexSearchSupported() body unchanged (only checks static::class === self::class)',
			'Core body changed — re-audit before allowing user-index fast path: ' . preg_replace('/\s+/', ' ', $coreBody)
		);

		if (XF::$versionId > $maxRev && $maxRev > 0)
		{
			assertCheck(
				$snapEnabled['userIndexSupported'] === false,
				'Unreviewed XF version safely falls back to isUserIndexSearchSupported() === false',
				'Expected false above MAX_REVIEWED_USER_INDEX_XF_VERSION_ID=' . $maxRev
			);
			warn(
				'XenForo ' . XF::$version . ' (' . XF::$versionId . ') exceeds audited user-index ceiling (' . $maxRev . ')',
				'Safely falling back to full-text index. Re-audit MySqlFt::isUserIndexSearchSupported() & searchByUserIndex(), then bump MAX_REVIEWED_USER_INDEX_XF_VERSION_ID to re-enable the fast path.'
			);
		}
		elseif (XF::$versionId >= $minRev && XF::$versionId <= $maxRev)
		{
			if ($snapEnabled['userIndexSupported'] === true)
			{
				pass("XF 2.3.14+ user-index fast path active within audited range ({$minRev}..{$maxRev})");
			}
			elseif ($snapDisabled['classes']['source'] !== 'XF\Search\Source\MySqlFt')
			{
				warn(
					'isUserIndexSearchSupported() is false because another add-on also extends MySqlFt',
					'disabled source class was ' . $snapDisabled['classes']['source']
				);
			}
			else
			{
				fail('XF 2.3.14+ user-index fast path unexpectedly disabled within audited version range', 'parent=' . ($snapEnabled['sourceParent'] ?? 'unknown'));
			}
		}
	}

	// -------------------------------------------------------------------------
	// 2. DIFFERENTIAL ZERO-SIDE-EFFECT AUDIT (DISABLED vs ENABLED)
	// -------------------------------------------------------------------------
	echo "\n=== 2. Differential Zero-Side-Effect Audit (DISABLED vs ENABLED) ===\n";

	$diffLabels = [
		'D01_explicit_date' => 'Lowercase search with explicit order=date',
		'D02_explicit_relevance' => 'Lowercase search with explicit order=relevance',
		'D03_explicit_replies' => 'Thread search with explicit order=replies (SqlOrder)',
		'D04_title_only' => 'Title-only search (c[title_only]=1)',
		'D05_grouped' => 'Grouped-as-threads search (grouped=1)',
		'D06_node_filter' => 'Forum/node-filtered search (c[nodes])',
		'D07_newer_than' => 'Date-range search (c[newer_than])',
		'D08_min_replies' => 'Minimum-replies filter (c[min_reply_count]=1)',
		'D09_member_recent' => 'Member Recent Content (MemberController::actionRecentContent)',
		'D10_member_all' => 'Member Find All Content (SearchController::actionMember)',
		'D11_member_threads' => 'Member Find All Threads (content=thread)',
		'D12_direct_query_default_order' => 'Direct $searcher->getQuery() default order untouched',
		'D12_tag_search' => 'Tag search via $searcher->getQuery()->withTags()',
		'D13_guest_visibility' => 'Guest search visibility (excludes soft-deleted/hidden content)',
		'D13_mod_visibility' => 'Moderator search visibility (includes soft-deleted/hidden content)',
		'D14_older_than' => 'Older-results date filter (c[older_than] / actionOlder)',
		'D17_all_stop_words' => 'All-stop-words error handling ("the of")',
		'D18_wildcard' => 'Wildcard keyword search ("the*")',
		'D19_admin_search_class' => 'Admin CP SearchController untouched',
	];

	foreach ($diffLabels as $key => $label)
	{
		if (!array_key_exists($key, $snapDisabled['diff']) || !array_key_exists($key, $snapEnabled['diff']))
		{
			info("Skipped {$key} ({$label}): no matching fixture data in this database.");
			continue;
		}
		$a = $snapDisabled['diff'][$key];
		$b = $snapEnabled['diff'][$key];
		$detail = '';
		if (is_array($b) && isset($b['results']))
		{
			$detail = count($b['results']) . ' hits';
		}
		elseif (is_array($b) && !isset($b['order']))
		{
			$detail = count($b) . ' hits';
		}
		assertCheck($a === $b, "{$key}: {$label} — identical disabled vs enabled", 'DIFF: disabled=' . json_encode($a) . ' | enabled=' . json_encode($b), $detail);
	}

	// Extra sanity check when hidden fixtures exist: moderator sees strictly more (or at least hidden) than guest
	if ($hasHiddenInIndex && isset($snapEnabled['diff']['D13_mod_visibility']))
	{
		$gCount = count($snapEnabled['diff']['D13_guest_visibility']);
		$mCount = count($snapEnabled['diff']['D13_mod_visibility']);
		assertCheck(
			$mCount >= $gCount,
			'Hidden-content sanity: moderator sees >= guest results',
			"guest={$gCount}, mod={$mCount}",
			"guest={$gCount}, mod={$mCount}"
		);
	}

	if (!$skipHttp)
	{
		foreach (['searchPost' => 'D15a: HTTP Advanced Search (Threads tab)', 'searchProfilePost' => 'D15b: HTTP Advanced Search (Profile Posts tab)', 'memberRecent' => 'D09h: HTTP Member Recent Content', 'memberContent' => 'D10h: HTTP Member Find All Content', 'memberThreads' => 'D11h: HTTP Member Find All Threads', 'tags' => 'D12h: HTTP Tags page'] as $hKey => $hLabel)
		{
			if (!isset($httpDisabled[$hKey], $httpEnabled[$hKey]))
			{
				continue;
			}
			$stDis = $httpDisabled[$hKey]['status'];
			$stEn = $httpEnabled[$hKey]['status'];
			assertCheck(
				$stDis === $stEn && $stEn > 0 && $stEn < 500,
				"{$hLabel} — same HTTP status disabled vs enabled",
				"disabled={$stDis} ({$httpDisabled[$hKey]['error']}), enabled={$stEn} ({$httpEnabled[$hKey]['error']})",
				"HTTP {$stEn}"
			);
		}

		// D16: "Search again" from relevance search keeps Relevance checked identically
		$disAgainRel = isOrderRadioChecked($httpDisabled['searchAgainRel']['body'], 'relevance');
		$enAgainRel = isOrderRadioChecked($httpEnabled['searchAgainRel']['body'], 'relevance');
		if ($searchInnoDb)
		{
			assertCheck(
				$disAgainRel === true && $enAgainRel === true,
				'D16: HTTP "Search again" (o=relevance&searchform=1) preserves Relevance checked in both states',
				'disabled=' . var_export($disAgainRel, true) . ', enabled=' . var_export($enAgainRel, true)
			);
		}
	}

	// -------------------------------------------------------------------------
	// 3. TARGET FIX VERIFICATION (EXPECTED DELTA DISABLED -> ENABLED)
	// -------------------------------------------------------------------------
	echo "\n=== 3. Target Fix Verification ===\n";

	$disCap = $snapDisabled['target']['T01_cap_the'];
	$enCap = $snapEnabled['target']['T01_cap_the'];
	$enLow = $snapEnabled['target']['T01_low_the'];

	if (count($disCap['results']) > 0 && $disCap['results'] === $enLow['results'])
	{
		info('Upstream XenForo now handles capitalized stop words ("The ' . $sampleWord . '") natively! S4ME/SearchFixes remains harmlessly compatible.');
	}
	assertCheck(
		count($enCap['results']) > 0 && $enCap['results'] === $enLow['results'],
		"T01a: Capitalized \"The {$sampleWord}\" returns identical results to \"the {$sampleWord}\"",
		'cap=' . count($enCap['results']) . ', low=' . count($enLow['results']),
		count($enCap['results']) . ' hits'
	);

	$enWithCap = $snapEnabled['target']['T01_cap_with'];
	$enWithLow = $snapEnabled['target']['T01_low_with'];
	assertCheck(
		count($enWithCap['results']) > 0 && $enWithCap['results'] === $enWithLow['results'],
		"T01b: Capitalized \"With {$sampleWord}\" returns identical results to \"with {$sampleWord}\"",
		'cap=' . count($enWithCap['results']) . ', low=' . count($enWithLow['results']),
		count($enWithCap['results']) . ' hits'
	);

	$disDefOrder = $snapDisabled['target']['T02_default_omitted']['order'];
	$enDefOrder = $snapEnabled['target']['T02_default_omitted']['order'];
	if ($searchInnoDb)
	{
		assertCheck(
			$disDefOrder === 'relevance' && $enDefOrder === 'date',
			'T02: Default order without explicit param flips relevance (disabled) -> date (enabled)',
			"disabled={$disDefOrder}, enabled={$enDefOrder}"
		);
	}
	else
	{
		assertCheck($enDefOrder === 'date', 'T02: Default order is date', "got {$enDefOrder}");
	}

	if (!$skipHttp)
	{
		$disFormRel = isOrderRadioChecked($httpDisabled['search']['body'], 'relevance');
		$enFormDate = isOrderRadioChecked($httpEnabled['search']['body'], 'date');
		$enFormRelPresent = hasOrderRadio($httpEnabled['search']['body'], 'relevance');
		$enFormRelChecked = isOrderRadioChecked($httpEnabled['search']['body'], 'relevance');

		if ($searchInnoDb)
		{
			assertCheck(
				$disFormRel === true && $enFormDate === true && $enFormRelPresent === true && $enFormRelChecked === false,
				'T03: HTTP Advanced Search flips default radio relevance -> date while keeping Relevance selectable',
				'disRel=' . var_export($disFormRel, true) . ', enDate=' . var_export($enFormDate, true) . ', enRelPresent=' . var_export($enFormRelPresent, true)
			);
		}

		$csrf = extractCsrfToken($httpEnabled['search']['body']);
		if ($csrf !== null)
		{
			$qs = httpReq($xfHttpBase, $xfHost, 'POST', $snapEnabled['links']['searchAction'], [
				'keywords' => 'The ' . $sampleWord,
				'_xfToken' => $csrf,
			], $cookieJar);
			assertCheck(
				in_array($qs['status'], [302, 303], true) && str_contains($qs['location'], 'o=date'),
				"T04: HTTP Quick Search POST \"The {$sampleWord}\" redirects with o=date",
				"status={$qs['status']}, location={$qs['location']}",
				$qs['location']
			);
		}
		else
		{
			warn('T04: Could not extract CSRF token from Advanced Search page (guests may not have search permission on this board)');
		}
	}

	// -------------------------------------------------------------------------
	// 4. ERROR LOG CHECK
	// -------------------------------------------------------------------------
	echo "\n=== 4. Server Error Log Check ===\n";
	$finalErrorCount = (int) $db->fetchOne('SELECT COUNT(*) FROM xf_error_log');
	assertCheck(
		$finalErrorCount === $initialErrorCount,
		'H01: Zero new entries in xf_error_log',
		"before={$initialErrorCount}, after={$finalErrorCount}"
	);
}
finally
{
	if ($cookieJar !== '' && file_exists($cookieJar))
	{
		unlink($cookieJar);
	}
	// Clean up only xf_search rows created during this smoke run (non-destructive to pre-existing searches)
	$db->delete('xf_search', 'search_id > ?', $maxSearchIdBefore);
	// Always restore the add-on's original enabled/disabled state
	setAddOnActive($xfDir, $wasInitiallyActive);
}

echo "\n================================================================\n";
echo "Smoke test summary: {$passed} passed, {$failed} failed, {$warnings} warning(s).\n";
echo "================================================================\n";
exit($failed === 0 ? 0 : 1);
