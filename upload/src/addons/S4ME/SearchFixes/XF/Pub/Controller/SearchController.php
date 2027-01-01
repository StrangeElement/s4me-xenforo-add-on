<?php

namespace S4ME\SearchFixes\XF\Pub\Controller;

use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\AbstractReply;
use XF\Mvc\Reply\View;

use function is_array, is_string;

/**
 * @extends \XF\Pub\Controller\SearchController
 */
class SearchController extends XFCP_SearchController
{
	public function actionIndex(ParameterBag $params): AbstractReply
	{
		$reply = parent::actionIndex($params);

		if ($reply instanceof View)
		{
			$input = $reply->getParam('input');
			if (
				is_array($input)
				&& (!isset($input['order']) || !is_string($input['order']) || trim($input['order']) === '')
			)
			{
				$input['order'] = 'date';
				$reply->setParam('input', $input);
			}
		}

		return $reply;
	}
}
