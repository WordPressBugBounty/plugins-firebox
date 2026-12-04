<?php
/**
 * @package         FirePlugins Framework
 * @version         1.2.12
 * 
 * @author          FirePlugins <info@fireplugins.com>
 * @link            https://www.fireplugins.com
 * @copyright       Copyright © 2026 FirePlugins All Rights Reserved
 * @license         GNU GPLv3 <http://www.gnu.org/licenses/gpl.html> or later
*/

namespace FPFramework\Base\SmartTags;

if (!defined('ABSPATH'))
{
	exit; // Exit if accessed directly.
}

use FPFramework\Base\Filter;

class Post extends SmartTag
{
	/**
	 * Returns the value of a post data as found in the $_POST superglobal array. For example, if you submit a form that consists of the “email” and “name” input fields, you can use {post.email} and {post.name} Smart Tags in the submitted URL to retrieve the value of any form input.
	 * 
	 * @param   string  $key
	 * 
	 * @return  string
	 */
	public function fetchValue($key)
	{
		$default_value = $this->parsedOptions->get('default', '');

		if (!isset($_POST[$key]))
		{
			return $default_value;
		}

		// Sanitize by removing HTML and encoding quotes. The value is substituted into rendered
		// content, so returning it raw would reflect attacker markup or let it break out of an
		// attribute. Mirrors the QueryString tag.
		return $this->escapeQuotes(Filter::getInstance()->clean(wp_unslash($_POST[$key]), 'HTML'));
	}
}