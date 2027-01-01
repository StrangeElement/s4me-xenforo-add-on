<?php
/**
 * Seeds deterministic [SearchTest] threads, replies, tags, and a soft-deleted
 * thread in the local XenForo instance for verifying S4ME/SearchFixes (idempotent).
 */

$xfDir = getenv('XF_DIR') ?: '/var/www/xenforo';
require $xfDir . '/src/XF.php';
XF::start($xfDir);
$app = XF::setupApp('XF\Cli\App');

$boardUrl = (string) $app->options()->boardUrl;
$boardHost = strtolower((string) parse_url($boardUrl, PHP_URL_HOST));
if ($boardHost === 's4me.info' || str_ends_with($boardHost, '.s4me.info'))
{
	fwrite(STDERR, "SAFETY ABORT: Refusing to run seed.php against live production boardUrl ({$boardUrl}). Run only on local/staging copies.\n");
	exit(1);
}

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
		'tags' => ['fatigue', 'clinical'],
		'replies' => [
			[
				'message' => '[SearchTest Reply 1] Follow-up discussion on fatigue endpoints and biomarkers.',
				'post_date' => $now - (29 * 86400),
			],
			[
				'message' => '[SearchTest Reply 2] Additional cohort statistics confirming fatigue trends.',
				'post_date' => $now - (28 * 86400),
			],
		],
	],
	[
		'key' => 'B',
		'title' => '[SearchTest] Sleep quality in recent clinical study',
		'message' => 'A follow-up study with patients reporting unrefreshing sleep, cognitive symptoms, and mild fatigue compared to healthy controls.',
		'post_date' => $now - (10 * 86400),
		'tags' => ['fatigue', 'sleep'],
	],
	[
		'key' => 'D',
		'title' => '[SearchTest] Biomarker therapy overview',
		'message' => 'Overview of immunological biomarkers with notes from recent conferences for researchers interested in therapeutic pathways.',
		'post_date' => $now - (5 * 86400),
		'tags' => ['clinical'],
	],
	[
		'key' => 'C',
		'title' => '[SearchTest] New newsletter update',
		'message' => 'Short monthly community update briefly mentioning fatigue research funding news for this quarter.',
		'post_date' => $now - (1 * 86400),
	],
	[
		'key' => 'E_HIDDEN',
		'title' => '[SearchTest] Soft deleted fatigue draft',
		'message' => 'Internal draft discussing fatigue protocol that has been soft deleted by a moderator.',
		'post_date' => $now - (2 * 86400),
		'soft_delete' => true,
	],
];

XF::asVisitor($user, function () use ($app, $db, $em, $forum, $fixtures)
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

		// Ensure seeded replies exist idempotently
		$lastPostDate = $fixture['post_date'];
		if (!empty($fixture['replies']))
		{
			foreach ($fixture['replies'] as $replySpec)
			{
				$existingReply = $db->fetchRow(
					'SELECT post_id FROM xf_post WHERE thread_id = ? AND message = ?',
					[$thread->thread_id, $replySpec['message']]
				);
				if ($existingReply)
				{
					$replyId = (int) $existingReply['post_id'];
				}
				else
				{
					/** @var \XF\Service\Thread\ReplierService $replier */
					$replier = $app->service('XF:Thread\Replier', $thread);
					$replier->setIsAutomated();
					$replier->setMessage($replySpec['message']);
					if (!$replier->validate($errors))
					{
						fwrite(STDERR, "Reply validation failed: " . implode(', ', $errors) . "\n");
						exit(1);
					}
					$reply = $replier->save();
					$replyId = (int) $reply->post_id;
					echo "  Added reply post_id={$replyId} to thread_id={$thread->thread_id}\n";
				}

				$db->update('xf_post', [
					'post_date' => $replySpec['post_date'],
				], 'post_id = ?', $replyId);

				if ($replySpec['post_date'] > $lastPostDate)
				{
					$lastPostDate = $replySpec['post_date'];
				}
			}
		}

		// Apply soft delete if requested
		if (!empty($fixture['soft_delete']) && $thread->discussion_state !== 'deleted')
		{
			$thread->softDelete('Seeded hidden fixture for search permission smoke tests');
			echo "  Soft-deleted thread_id={$thread->thread_id}\n";
		}

		// Apply tags if tagging is enabled
		if (!empty($fixture['tags']) && $app->options()->enableTagging)
		{
			/** @var \XF\Service\Tag\ChangerService $tagger */
			$tagger = $app->service('XF:Tag\Changer', 'thread', $thread);
			$tagger->setEditableTags($fixture['tags']);
			if ($tagger->canEdit() && !$tagger->hasErrors())
			{
				$tagger->save();
			}
		}

		// Backdate thread and first post deterministically
		$db->update('xf_thread', [
			'post_date' => $fixture['post_date'],
			'last_post_date' => $lastPostDate,
		], 'thread_id = ?', $thread->thread_id);

		$db->update('xf_post', [
			'post_date' => $fixture['post_date'],
		], 'post_id = ?', $thread->first_post_id);
	}
});

// Flush deferred runOnce search indexing triggered by CreatorService/ReplierService first
XF::triggerRunOnce();

// Rebuild search index cleanly so backdated post_date, replies, tags, and hidden states are authoritative
$exitCode = 0;
passthru('php ' . escapeshellarg($xfDir . '/cmd.php') . ' xf-rebuild:search --truncate', $exitCode);
if ($exitCode !== 0)
{
	fwrite(STDERR, "xf-rebuild:search failed with exit code {$exitCode}\n");
	exit($exitCode);
}

echo "Search index rows: " . $db->fetchOne('SELECT COUNT(*) FROM xf_search_index') . "\n";
echo "Seed complete.\n";
