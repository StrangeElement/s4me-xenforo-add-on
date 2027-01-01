<?php

namespace S4ME\SearchFixes\XF\Search\Source;

use XF\Util\Str;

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
}
