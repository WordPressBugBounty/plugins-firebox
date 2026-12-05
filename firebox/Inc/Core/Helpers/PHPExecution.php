<?php
/**
 * @package         FireBox
 * @version         3.1.19 Free
 *
 * @author          FirePlugins <info@fireplugins.com>
 * @link            https://www.fireplugins.com
 * @copyright       Copyright © 2026 FirePlugins All Rights Reserved
 * @license         GNU GPLv3 <http://www.gnu.org/licenses/gpl.html> or later
*/

namespace FireBox\Core\Helpers;

if (!defined('ABSPATH'))
{
	exit; // Exit if accessed directly.
}

/**
 * Decides whether a campaign may run server-side PHP: the "PHP" display condition
 * and the Pro "PHP Scripts" hooks. Both execute campaign-authored PHP through
 * \FPFramework\Base\Executer, so they are limited to campaigns whose author holds
 * the firebox_execute_php capability.
 *
 * That capability is separate from the campaign-editing capabilities on purpose:
 * editing a campaign never grants the ability to run PHP. Administrators hold it by
 * default (see Admin\Capabilities); a site owner can grant it to another role
 * deliberately. On a multisite network only super admins hold it (mapCapability()).
 * The check is a stateless function of the post author, so it applies
 * however the meta was saved (block editor, REST, import, or legacy).
 *
 * Who may write that PHP into a campaign in the first place is enforced separately, by
 * CodeGuard.
 */
class PHPExecution
{
	/**
	 * Hooks the multisite rule for the capability.
	 *
	 * @return  void
	 */
	public static function register()
	{
		add_filter('map_meta_cap', [self::class, 'mapCapability'], 10, 3);
	}

	/**
	 * map_meta_cap filter: on a multisite network only super admins may run campaign
	 * PHP. A site administrator holds the capability through their role, but WordPress
	 * keeps PHP away from site administrators on a network (no plugin or theme editing,
	 * no unfiltered_html): the sites share their files and database, so PHP run on one
	 * site reaches all of them.
	 *
	 * @param   array   $caps     The primitive capabilities the check requires.
	 * @param   string  $cap      The capability being checked.
	 * @param   int     $user_id
	 *
	 * @return  array
	 */
	public static function mapCapability($caps, $cap, $user_id)
	{
		if ($cap === 'firebox_execute_php' && is_multisite() && !is_super_admin($user_id))
		{
			$caps[] = 'do_not_allow';
		}

		return $caps;
	}

	/**
	 * Whether a display condition is a "PHP" condition that carries code. The name is
	 * matched case-insensitively, as the framework resolves it to a class name. Shared
	 * by Box (what runs) and CodeGuard (what may be stored) so both agree on what
	 * counts as PHP.
	 *
	 * @param   mixed  $rule
	 *
	 * @return  bool
	 */
	public static function isPHPRule($rule)
	{
		if (!is_array($rule) || !isset($rule['name']) || !is_string($rule['name']))
		{
			return false;
		}

		if (strtolower(trim($rule['name'])) !== 'php')
		{
			return false;
		}

		if (!isset($rule['value']))
		{
			return false;
		}

		// A string is code when it is not blank. Any other non-empty value is not code
		// that could run, but it still reaches the PHP condition, which expects a
		// string — so it is gated and guarded like code.
		return is_string($rule['value']) ? trim($rule['value']) !== '' : !empty($rule['value']);
	}

	/**
	 * Whether the given campaign's author may run server-side PHP.
	 *
	 * @param   int  $post_id  The campaign (firebox) post ID.
	 *
	 * @return  bool
	 */
	public static function isAllowedForCampaign($post_id)
	{
		if (!self::isFeatureEnabled())
		{
			return false;
		}

		$post_id = (int) $post_id;

		if (!$post_id)
		{
			return false;
		}

		$author_id = (int) get_post_field('post_author', $post_id);

		if (!$author_id)
		{
			return false;
		}

		return user_can($author_id, 'firebox_execute_php');
	}

	/**
	 * Whether server-side PHP features are enabled site-wide. Lets a site switch
	 * them off entirely regardless of who authored the campaign.
	 *
	 * @return  bool
	 */
	public static function isFeatureEnabled()
	{
		/**
		 * @param  bool  $enabled
		 */
		return (bool) apply_filters('firebox/php/enabled', true);
	}
}
