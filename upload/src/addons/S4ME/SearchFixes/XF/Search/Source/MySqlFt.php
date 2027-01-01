<?php

namespace S4ME\SearchFixes\XF\Search\Source;

use XF\Util\Str;

use function get_parent_class;

/**
 * @extends \XF\Search\Source\MySqlFt
 */
class MySqlFt extends XFCP_MySqlFt
{
	/**
	 * Inclusive XenForo version_id range whose XF\Search\Source\MySqlFt::isUserIndexSearchSupported()
	 * implementation has been audited as checking only `static::class === self::class`.
	 * Covers the 2.3.14.x series (2031400-2031499).
	 *
	 * On newer unreviewed XenForo versions, this override automatically falls back
	 * to parent::isUserIndexSearchSupported() (false) until audited and bumped.
	 */
	public const MIN_REVIEWED_USER_INDEX_XF_VERSION_ID = 2031400;
	public const MAX_REVIEWED_USER_INDEX_XF_VERSION_ID = 2031499;

	public function isValidKeyword(string $word): bool
	{
		if (!parent::isValidKeyword($word))
		{
			return false;
		}

		$lowerWord = Str::strtolower($word);
		if ($lowerWord !== $word && !parent::isValidKeyword($lowerWord))
		{
			return false;
		}

		return true;
	}

	/**
	 * This extension only overrides keyword validation and does not alter
	 * metadata or permission constraints. Preserve XenForo 2.3.14's user-index
	 * fast path strictly within audited XenForo versions and only when no other
	 * extension wraps MySqlFt.
	 */
	protected function isUserIndexSearchSupported(): bool
	{
		if (
			\XF::$versionId < self::MIN_REVIEWED_USER_INDEX_XF_VERSION_ID
			|| \XF::$versionId > self::MAX_REVIEWED_USER_INDEX_XF_VERSION_ID
		)
		{
			return parent::isUserIndexSearchSupported();
		}

		if (static::class !== self::class)
		{
			return false;
		}

		if (get_parent_class(self::class) === \XF\Search\Source\MySqlFt::class)
		{
			return true;
		}

		return parent::isUserIndexSearchSupported();
	}
}
