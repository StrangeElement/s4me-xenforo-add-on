<?php

namespace S4ME\SearchFixes\XF\ControllerPlugin;

use XF\Search\Query\KeywordQuery;

use function is_string;

/**
 * @extends \XF\ControllerPlugin\SearchPlugin
 */
class SearchPlugin extends XFCP_SearchPlugin
{
	public function prepareSearchQuery(array $data, &$urlConstraints = []): KeywordQuery
	{
		if (!isset($data['order']) || !is_string($data['order']) || trim($data['order']) === '')
		{
			$data['order'] = 'date';
		}

		return parent::prepareSearchQuery($data, $urlConstraints);
	}
}
