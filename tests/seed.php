<?php
/**
 * Seeds deterministic [SearchTest] threads in the local XenForo instance
 * for verifying S4ME/SearchFixes (idempotent).
 */

require '/var/www/xenforo/src/XF.php';
XF::start('/var/www/xenforo');
$app = XF::setupApp('XF\Cli\App');

$db = $app->db();
$em = $app->em();

$user = $em->find('XF:User', 1);
$forum = $em->find('XF:Forum', 2);

if (!$user || !$forum)
{
	fwrite(STDERR, "Expected user #1 and forum #2 in local XenForo DB.\n");
	exit(1);
}

$now = time();
$fixtures = [
	[
		'key' => 'A',
		'title' => '[SearchTest] Older study on fatigue and fatigue mechanisms',
		'message' => 'This comprehensive fatigue study examines severe fatigue, post-exertional fatigue, chronic fatigue syndrome, and mitochondrial fatigue across a large patient cohort. The fatigue findings are consistent with prior fatigue studies and therapy trials.',
		'post_date' => $now - (30 * 86400),
	],
	[
		'key' => 'B',
		'title' => '[SearchTest] Sleep quality in recent clinical study',
		'message' => 'A follow-up study with patients reporting unrefreshing sleep, cognitive symptoms, and mild fatigue compared to healthy controls.',
		'post_date' => $now - (10 * 86400),
	],
	[
		'key' => 'D',
		'title' => '[SearchTest] Biomarker therapy overview',
		'message' => 'Overview of immunological biomarkers with notes from recent conferences for researchers interested in therapeutic pathways.',
		'post_date' => $now - (5 * 86400),
	],
	[
		'key' => 'C',
		'title' => '[SearchTest] New newsletter update',
		'message' => 'Short monthly community update briefly mentioning fatigue research funding news for this quarter.',
		'post_date' => $now - (1 * 86400),
	],
];

$createdIds = [];

XF::asVisitor($user, function () use ($app, $db, $em, $forum, $fixtures, &$createdIds)
{
	foreach ($fixtures as $fixture)
	{
		$existing = $em->findOne('XF:Thread', ['title' => $fixture['title']]);
		if ($existing)
		{
			$thread = $existing;
			echo "Existing [{$fixture['key']}] thread_id={$thread->thread_id}: {$thread->title}\n";
		}
		else
		{
			/** @var \XF\Service\Thread\CreatorService $creator */
			$creator = $app->service('XF:Thread\Creator', $forum);
			$creator->setIsAutomated();
			$creator->setContent($fixture['title'], $fixture['message']);
			if (!$creator->validate($errors))
			{
				fwrite(STDERR, "Validation failed for {$fixture['title']}: " . implode(', ', $errors) . "\n");
				exit(1);
			}
			$thread = $creator->save();
			echo "Created  [{$fixture['key']}] thread_id={$thread->thread_id}: {$thread->title}\n";
		}

		// Backdate thread and first post deterministically and re-index search
		$db->update('xf_thread', [
			'post_date' => $fixture['post_date'],
			'last_post_date' => $fixture['post_date'],
		], 'thread_id = ?', $thread->thread_id);

		$db->update('xf_post', [
			'post_date' => $fixture['post_date'],
		], 'post_id = ?', $thread->first_post_id);

		$createdIds[$fixture['key']] = [
			'thread_id' => $thread->thread_id,
			'post_id' => $thread->first_post_id,
			'post_date' => $fixture['post_date'],
		];
	}
});

// Rebuild search index cleanly so backdated post_date values are authoritative
$exitCode = 0;
passthru('php /var/www/xenforo/cmd.php xf-rebuild:search --truncate', $exitCode);
if ($exitCode !== 0)
{
	fwrite(STDERR, "xf-rebuild:search failed with exit code {$exitCode}\n");
	exit($exitCode);
}

echo "Search index rows: " . $db->fetchOne('SELECT COUNT(*) FROM xf_search_index') . "\n";
echo "Seed complete.\n";
