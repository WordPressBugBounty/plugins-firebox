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
 * One rule for every piece of code a campaign's meta can carry — PHP display
 * conditions, PHP Scripts, Custom JavaScript and "Run Javascript" actions: only a user
 * who holds the capability to write that code can add or change it. For everyone else
 * those fields are read-only: whatever they send, the code that ends up stored is code
 * the campaign already contained.
 *
 * PHPExecution and CustomCode decide whether a campaign may run its code from the
 * capabilities of its author. That alone is not enough, because anyone who can edit a
 * campaign can write its meta: an Editor could put code into an Administrator's
 * campaign and have it run under the Administrator's capability. This guard closes that
 * side on the meta writes themselves, so it holds for every way of saving (REST, the
 * block editor, import, duplication, the Custom Fields form, XML-RPC), whoever authored
 * the campaign.
 *
 * Because code runs on the author's capability, changing the author can start code
 * running too: a user who may not write code cannot hand a campaign that holds code to
 * an author who may run it (keepAuthor()).
 */
class CodeGuard
{
	/**
	 * Campaign meta keys that can carry code: the current format and the legacy one,
	 * which is still read when a campaign has no current-format meta.
	 *
	 * @var  array
	 */
	const META_KEYS = ['firebox_meta', 'fpframework_meta_settings'];

	/**
	 * What a PHP condition becomes when its code may not be stored: a condition that is
	 * never met, which is how a PHP condition that may not run already behaves
	 * (Box::pass()). It is kept in place rather than removed, because removing it would
	 * let an "all" group pass on its other conditions and show the campaign more widely.
	 *
	 * @var  string
	 */
	const NEUTRAL_PHP = 'return false;';

	/**
	 * True while a write runs that the guard must not inspect (see unguarded()).
	 *
	 * @var  bool
	 */
	private static $writing = false;

	/**
	 * Hooks the guard into every campaign meta write and author change.
	 *
	 * @return  void
	 */
	public static function register()
	{
		add_filter('add_post_metadata', [self::class, 'onMetaWrite'], 10, 5);
		add_filter('update_post_metadata', [self::class, 'onMetaWrite'], 10, 5);
		add_filter('update_post_metadata_by_mid', [self::class, 'onMetaWriteByID'], 10, 4);
		add_filter('wp_insert_post_data', [self::class, 'keepAuthor'], 10, 2);
	}

	/**
	 * Runs a write the guard must not inspect: the value the guard itself has locked,
	 * or one of the plugin's own data migrations, which only rewrite what is already
	 * stored and take nothing from the request.
	 *
	 * @param   callable  $write
	 *
	 * @return  mixed
	 */
	public static function unguarded(callable $write)
	{
		$writing = self::$writing;

		self::$writing = true;

		try
		{
			return $write();
		}
		finally
		{
			self::$writing = $writing;
		}
	}

	/**
	 * Writes that are not made on behalf of a logged-in user but are trusted anyway.
	 * WP-CLI needs shell access, which already allows running any PHP. Cron is
	 * deliberately not trusted: anything can schedule a cron event.
	 *
	 * @return  bool
	 */
	public static function isTrustedWriteContext()
	{
		return defined('WP_CLI') && WP_CLI;
	}

	/**
	 * add_post_metadata / update_post_metadata filter: when the value carries code the
	 * current user may not write, stores the locked value instead.
	 *
	 * @param   mixed   $check
	 * @param   int     $post_id
	 * @param   string  $meta_key
	 * @param   mixed   $meta_value  Unslashed value.
	 * @param   mixed   $extra       $unique (add) or $prev_value (update).
	 *
	 * @return  mixed
	 */
	public static function onMetaWrite($check, $post_id, $meta_key, $meta_value, $extra)
	{
		if ($check !== null || !self::guards($post_id, $meta_key))
		{
			return $check;
		}

		$php = self::mayWritePHP(get_current_user_id());
		$js  = self::mayWriteJS(get_current_user_id());

		$meta   = self::toArray($meta_value);
		$stored = self::toArray(get_post_meta($post_id, $meta_key, true));
		$locked = self::lock($meta, $stored, $php, $js);

		if ($locked === $meta)
		{
			return $check;
		}

		$adding = current_filter() === 'add_post_metadata';

		// The user only changed code they may not write, so there is nothing to store.
		// Core would report the unchanged value as a failed update.
		if (!$adding && $locked === $stored)
		{
			return true;
		}

		return self::unguarded(function() use ($adding, $post_id, $meta_key, $locked, $extra)
		{
			return $adding
				? add_metadata('post', $post_id, $meta_key, wp_slash($locked), $extra)
				: update_metadata('post', $post_id, $meta_key, wp_slash($locked), $extra);
		});
	}

	/**
	 * update_post_metadata_by_mid filter: a write addressed by meta ID (the Custom
	 * Fields form, XML-RPC), which can also rename the row to or from a campaign meta
	 * key. Nothing in the plugin saves a campaign this way, so a user who may not write
	 * all of a campaign's code may not write its meta by ID at all.
	 *
	 * @param   mixed        $check
	 * @param   int          $meta_id
	 * @param   mixed        $meta_value
	 * @param   string|bool  $meta_key    The new key, or false to keep the current one.
	 *
	 * @return  mixed
	 */
	public static function onMetaWriteByID($check, $meta_id, $meta_value, $meta_key)
	{
		if ($check !== null || !$row = get_metadata_by_mid('post', $meta_id))
		{
			return $check;
		}

		return self::guards($row->post_id, $row->meta_key) || self::guards($row->post_id, $meta_key) ? false : $check;
	}

	/**
	 * wp_insert_post_data filter: keeps a campaign's author when the change would start
	 * code running that nobody trusted wrote. Code only runs when the campaign's author
	 * may write it (PHPExecution, CustomCode), so handing a campaign from an author who
	 * may not to one who may, by a user who may not either, is refused — for example code
	 * saved before this guard existed, in a campaign whose author could never run it.
	 * Changes by a user who may write the code, and campaigns that hold none, are left
	 * alone.
	 *
	 * @param   array  $data     Slashed post data about to be saved.
	 * @param   array  $postarr  Slashed post data as passed in.
	 *
	 * @return  array
	 */
	public static function keepAuthor($data, $postarr)
	{
		if (empty($postarr['ID']) || !isset($data['post_type'], $data['post_author']) || $data['post_type'] !== 'firebox' || self::isTrustedWriteContext())
		{
			return $data;
		}

		$post_id    = (int) $postarr['ID'];
		$old_author = (int) get_post_field('post_author', $post_id);
		$new_author = (int) $data['post_author'];

		if ($old_author === $new_author)
		{
			return $data;
		}

		// For each kind of code: whether this change cannot start it running.
		$user = get_current_user_id();
		$php  = self::mayWritePHP($user) || self::mayWritePHP($old_author) || !self::mayWritePHP($new_author);
		$js   = self::mayWriteJS($user) || self::mayWriteJS($old_author) || !self::mayWriteJS($new_author);

		if ($php && $js)
		{
			return $data;
		}

		foreach (self::META_KEYS as $meta_key)
		{
			$meta = self::toArray(get_metadata_raw('post', $post_id, $meta_key, true));

			if (self::lock($meta, [], $php, $js) !== $meta)
			{
				$data['post_author'] = $old_author;

				break;
			}
		}

		return $data;
	}

	/**
	 * Takes the code out of a campaign's legacy meta while its current meta is in use.
	 * That code never runs, but the campaign is read from its legacy meta again once the
	 * current meta is emptied or deleted (Meta::get_legacy_meta()), which would bring it
	 * back. It is removed once, on upgrade (Migrator), rather than guarded on every
	 * write. Legacy meta the campaign is still read from is left alone.
	 *
	 * @param   int  $post_id
	 *
	 * @return  bool  Whether any code was removed.
	 */
	public static function clearInertLegacyCode($post_id)
	{
		// The stored rows: reading firebox_meta through the meta API falls back to the
		// legacy meta when the current meta is not in use (Meta::get_legacy_meta()).
		$rows    = update_meta_cache('post', [$post_id]);
		$rows    = isset($rows[$post_id]) ? $rows[$post_id] : [];
		$current = isset($rows['firebox_meta'][0]) ? maybe_unserialize($rows['firebox_meta'][0]) : null;

		if (!is_array($current) || !$current || !isset($rows['fpframework_meta_settings'][0]))
		{
			return false;
		}

		$legacy = self::toArray(maybe_unserialize($rows['fpframework_meta_settings'][0]));
		$locked = self::lock($legacy, [], false, false);

		if ($locked === $legacy)
		{
			return false;
		}

		update_post_meta($post_id, 'fpframework_meta_settings', wp_slash($locked));

		return true;
	}

	/**
	 * Returns the meta with every code field the user may not write limited to the code
	 * the stored meta already holds.
	 *
	 * - PHP Scripts and Custom JavaScript are single fields: a non-empty value is put
	 *   back to the stored one, so the user can keep or clear the code but not change it.
	 * - PHP conditions and "Run Javascript" actions sit among other items the user may
	 *   freely add, move and remove, so each is checked on its own: one whose code the
	 *   campaign does not already contain keeps its place but loses its code.
	 *
	 * @param   array  $meta    The value being written.
	 * @param   array  $stored  The value in the database.
	 * @param   bool   $php     Whether the user may write PHP.
	 * @param   bool   $js      Whether the user may write JavaScript.
	 *
	 * @return  array
	 */
	private static function lock(array $meta, array $stored, $php, $js)
	{
		if (!$php && isset($meta['rules']))
		{
			$known = [];

			foreach (self::listOf($stored, 'rules') as $group)
			{
				foreach (self::rulesOf($group) as $rule)
				{
					if (PHPExecution::isPHPRule($rule))
					{
						$known[] = $rule['value'];
					}
				}
			}

			$rules = $before = self::toArray($meta['rules']);

			foreach ($rules as $g => $group)
			{
				foreach (self::rulesOf($group) as $r => $rule)
				{
					if (!PHPExecution::isPHPRule($rule) || self::isKnownCode($rule['value'], $known))
					{
						continue;
					}

					// Never met, and not negated into "always met": the operator is read
					// from either place (ConditionBuilder::prepareRules()).
					$rules[$g]['rules'][$r]['value']    = self::NEUTRAL_PHP;
					$rules[$g]['rules'][$r]['operator'] = '';

					if (isset($rule['params']['operator']))
					{
						$rules[$g]['rules'][$r]['params']['operator'] = '';
					}
				}
			}

			$meta['rules'] = $rules === $before ? $meta['rules'] : $rules;
		}

		if (!$php && isset($meta['phpscripts']))
		{
			$old     = self::listOf($stored, 'phpscripts');
			$scripts = $before = self::toArray($meta['phpscripts']);

			foreach ($scripts as $hook => $code)
			{
				if ($code !== '' && $code !== null)
				{
					$scripts[$hook] = isset($old[$hook]) && is_string($old[$hook]) ? $old[$hook] : '';
				}
			}

			$meta['phpscripts'] = $scripts === $before ? $meta['phpscripts'] : $scripts;
		}

		if (!$js && isset($meta['customcode']) && $meta['customcode'] !== '')
		{
			$meta['customcode'] = isset($stored['customcode']) && is_string($stored['customcode']) ? $stored['customcode'] : '';
		}

		if (!$js && isset($meta['actions']))
		{
			$known   = array_column(array_filter(self::listOf($stored, 'actions'), [self::class, 'isCustomAction']), 'customcode');
			$actions = $before = self::toArray($meta['actions']);

			foreach ($actions as $i => $action)
			{
				if (self::isCustomAction($action) && !self::isKnownCode($action['customcode'], $known))
				{
					$actions[$i]['customcode'] = '';
				}
			}

			$meta['actions'] = $actions === $before ? $meta['actions'] : $actions;
		}

		return $meta;
	}

	/**
	 * Whether the code is one the campaign already holds. Line endings and surrounding
	 * whitespace are ignored: an editor re-saves a textarea with them normalized.
	 *
	 * @param   mixed  $code
	 * @param   array  $known
	 *
	 * @return  bool
	 */
	private static function isKnownCode($code, array $known)
	{
		$normalize = function($value)
		{
			return is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : null;
		};

		return is_string($code) && in_array($normalize($code), array_map($normalize, $known), true);
	}

	/**
	 * Whether a campaign action is a "Run Javascript" action that carries code. The
	 * action type is matched case-insensitively, because it resolves to a method name
	 * (ActionsBase calls "_" . $do) and PHP method names are case-insensitive.
	 *
	 * @param   mixed  $action
	 *
	 * @return  bool
	 */
	private static function isCustomAction($action)
	{
		return is_array($action)
			&& isset($action['do']) && is_string($action['do']) && strtolower(trim($action['do'])) === 'custom'
			&& isset($action['customcode']) && $action['customcode'] !== '';
	}

	/**
	 * Whether the user may write campaign PHP.
	 *
	 * @param   int  $user_id
	 *
	 * @return  bool
	 */
	private static function mayWritePHP($user_id)
	{
		return user_can($user_id, 'firebox_execute_php');
	}

	/**
	 * Whether the user may write campaign JavaScript.
	 *
	 * @param   int  $user_id
	 *
	 * @return  bool
	 */
	private static function mayWriteJS($user_id)
	{
		return user_can($user_id, 'unfiltered_html') || user_can($user_id, 'firebox_execute_js');
	}

	/**
	 * Whether a write to $meta_key on this post is guarded: it is campaign meta, the
	 * write is neither the guard's own nor a trusted one, and the user may not write all
	 * code.
	 *
	 * @param   int    $post_id
	 * @param   mixed  $meta_key
	 *
	 * @return  bool
	 */
	private static function guards($post_id, $meta_key)
	{
		if (self::$writing || self::isTrustedWriteContext() || !in_array($meta_key, self::META_KEYS, true))
		{
			return false;
		}

		if (!$post_id || get_post_type($post_id) !== 'firebox')
		{
			return false;
		}

		return !(self::mayWritePHP(get_current_user_id()) && self::mayWriteJS(get_current_user_id()));
	}

	/**
	 * The conditions of a condition group. Only an array is read as conditions
	 * anywhere (Box, ConditionBuilder), so nothing else is inspected.
	 *
	 * @param   mixed  $group
	 *
	 * @return  array
	 */
	private static function rulesOf($group)
	{
		return is_array($group) && isset($group['rules']) && is_array($group['rules']) ? $group['rules'] : [];
	}

	/**
	 * A list field of the meta, as an array whatever shape it was stored in.
	 *
	 * @param   mixed   $meta
	 * @param   string  $key
	 *
	 * @return  array
	 */
	private static function listOf($meta, $key)
	{
		return is_array($meta) && isset($meta[$key]) ? self::toArray($meta[$key]) : [];
	}

	/**
	 * Arrays all the way down: campaign meta reaches the guard as arrays, objects or
	 * (legacy) JSON strings. A plain recursive cast on purpose — a JSON round-trip
	 * fails on values such as INF, and a value the guard cannot read is one it cannot
	 * check.
	 *
	 * @param   mixed  $value
	 *
	 * @return  array
	 */
	private static function toArray($value)
	{
		if (is_string($value))
		{
			$value = json_decode($value, true);
		}

		if (is_object($value))
		{
			$value = get_object_vars($value);
		}

		if (!is_array($value))
		{
			return [];
		}

		foreach ($value as $key => $item)
		{
			if (is_object($item) || is_array($item))
			{
				$value[$key] = self::toArray($item);
			}
		}

		return $value;
	}
}
