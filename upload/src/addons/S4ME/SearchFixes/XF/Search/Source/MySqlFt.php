<?php

namespace S4ME\SearchFixes\XF\Search\Source;

use XF\Util\Str;

use function get_parent_class;

/**
 * @extends \XF\Search\Source\MySqlFt
 */
class MySqlFt extends XFCP_MySqlFt
{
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
	 * metadata or permission constraints. Preserve XenForo 2.3.14+'s user-index
	 * fast path when no other unverified extension wraps MySqlFt.
	 */
	protected function isUserIndexSearchSupported(): bool
	{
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
