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
 * Gatekeeper for the {fbExpr ...} shortcode, which evaluates JavaScript from campaign
 * content in the visitor's browser.
 *
 * "{fbExpr ...}" is plain text, so kses passes it through untouched — it is the one way a
 * user without unfiltered_html could smuggle executable JavaScript into a campaign. The
 * feature is therefore limited to campaigns whose author holds that capability, which is
 * the same bar WordPress applies to writing raw script anywhere else.
 *
 * The check is deliberately a plain function of the post author, with no stored state:
 * an earlier version recorded the decision at save time and that machinery twice grew
 * bugs of its own. The trade is documented — see docs/audits/security-audit.md F10.
 *
 * The author check alone is not enough: an Editor without unfiltered_html (multisite,
 * DISALLOW_UNFILTERED_HTML) can still edit an Administrator's campaign. Two pieces close
 * that side without any stored state:
 *
 * - On save, such a user cannot add an expression the campaign did not already
 *   contain (guardContent()).
 * - In the browser, expression.js evaluates only the expressions written literally in
 *   the stored content (getAllowedExpressions()). Text that merely renders as an
 *   expression — an HTML entity, the value of a Smart Tag elsewhere in the content — is
 *   never run.
 *
 * A Smart Tag inside an expression is replaced by its value as text (replaceSmartTags()):
 * whoever controls the value — a visitor, a user who can only rename the campaign —
 * controls what the expression reads (unquoted, at most one variable name), never what
 * it does: it cannot call, assign or reach into anything (see toScriptText()).
 */
class Expression
{
	/**
	 * Marker that switches the feature on for a campaign.
	 *
	 * @var  string
	 */
	const SHORTCODE_PREFIX = '{fbExpr';

	/**
	 * The expression syntax in stored content. expression.js reads an expression up to
	 * the first "}", in the rendered content, where Smart Tags have been replaced. In
	 * the stored content they have not, so a "{...}" inside an expression is part of
	 * it: {fbExpr "{user.name}".length} is one expression.
	 *
	 * The quantifiers are possessive so that a long line cannot exhaust the regex engine.
	 *
	 * @var  string
	 */
	const PATTERN = '/\{fbExpr ((?:[^{}\n]++|\{[^{}\n]*+\}|\{)*)\}/';

	/**
	 * Hooks the save-time content guard.
	 *
	 * @return  void
	 */
	public static function registerWriteGuard()
	{
		add_filter('wp_insert_post_data', [self::class, 'guardContent'], 10, 2);
	}

	/**
	 * wp_insert_post_data filter: removes every expression a user without
	 * unfiltered_html adds to a campaign whose author may run expressions. Expressions
	 * the campaign already contains are kept, so such a user can still edit the rest
	 * of an Administrator's campaign.
	 *
	 * A campaign whose author may not run expressions is left alone: its expressions
	 * never run and keep showing as plain text, exactly as before. Handing such a
	 * campaign to an author who may run them is a save too: when the user doing it may
	 * not write expressions either, none of them were ever trusted, so all are removed.
	 * A user who may write expressions and takes the campaign over keeps them, as their
	 * own.
	 *
	 * @param   array  $data     Slashed post data about to be saved.
	 * @param   array  $postarr  Slashed post data as passed in.
	 *
	 * @return  array
	 */
	public static function guardContent($data, $postarr)
	{
		if (!isset($data['post_type']) || $data['post_type'] !== 'firebox' || !isset($data['post_content']))
		{
			return $data;
		}

		if (CodeGuard::isTrustedWriteContext() || current_user_can('unfiltered_html'))
		{
			return $data;
		}

		$content = wp_unslash($data['post_content']);

		if (!is_string($content) || strpos($content, self::SHORTCODE_PREFIX) === false)
		{
			return $data;
		}

		$author_id = isset($data['post_author']) ? (int) $data['post_author'] : 0;

		if (!$author_id || !user_can($author_id, 'unfiltered_html'))
		{
			return $data;
		}

		// Only the expressions the campaign already had while its author was trusted.
		$post_id    = isset($postarr['ID']) ? (int) $postarr['ID'] : 0;
		$old_author = $post_id ? (int) get_post_field('post_author', $post_id) : 0;
		$allowed    = $old_author && user_can($old_author, 'unfiltered_html')
			? (array) self::findExpressions(get_post_field('post_content', $post_id, 'raw'))
			: [];

		// Compared decoded: the block editor writes a block attribute back with its own
		// JSON escapes, which is not a change of the expression.
		$allowed = array_map([self::class, 'decodeBlockAttribute'], $allowed);

		$changed = false;

		// Repeat until nothing is removed: taking one expression out can join the text
		// around it into a new one ("{fb{fbExpr x}Expr y}").
		do
		{
			$removed = false;
			$found   = self::findExpressions($content, true);

			// Content that cannot be read cannot be checked, so it keeps no expression.
			if ($found === null)
			{
				$content = str_replace(self::SHORTCODE_PREFIX, '', $content);
				$removed = $changed = true;
				continue;
			}

			foreach ($found as $expression => $shortcode)
			{
				if (!in_array(self::decodeBlockAttribute((string) $expression), $allowed, true))
				{
					$content = str_replace($shortcode, '', $content);
					$removed = $changed = true;
				}
			}
		}
		while ($removed);

		if ($changed)
		{
			$data['post_content'] = wp_slash($content);
		}

		return $data;
	}

	/**
	 * The expressions the campaign may run: those written literally in its stored
	 * content, when its author may write expressions at all. expression.js evaluates
	 * nothing else.
	 *
	 * Read from the database rather than taken from the caller: by render time the
	 * content has been through the_content, where block attributes and entities have
	 * already been turned into text.
	 *
	 * @param   int  $post_id
	 *
	 * @return  array
	 */
	public static function getAllowedExpressions($post_id)
	{
		$content = get_post_field('post_content', (int) $post_id, 'raw');

		if (!self::isAllowedForCampaign($post_id, $content))
		{
			return [];
		}

		$allowed = [];

		foreach ((array) self::findExpressions($content) as $expression)
		{
			// expression.js reads the rendered HTML, where an expression appears decoded:
			// HTML entities as characters, and block-attribute JSON escapes as the
			// characters they stand for. Each form of a stored expression is the same
			// trusted code.
			$decoded = self::decodeBlockAttribute($expression);

			$allowed[] = $expression;
			$allowed[] = html_entity_decode($expression, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$allowed[] = $decoded;
			$allowed[] = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		return array_values(array_unique($allowed));
	}

	/**
	 * Replaces the Smart Tags inside the campaign's expressions with their values, written
	 * as text (toScriptText()). Called before the campaign's other Smart Tags are replaced,
	 * for the rendered content and the list of allowed expressions alike, so an expression
	 * still reads the same in both.
	 *
	 * @param   object  $box   The campaign about to be rendered.
	 * @param   object  $tags  The campaign's Smart Tags.
	 *
	 * @return  void
	 */
	public static function replaceSmartTags($box, $tags)
	{
		if (empty($box->expressions) || !is_array($box->expressions) || !is_string($box->post_content))
		{
			return;
		}

		$replace = function($code) use ($tags)
		{
			return preg_replace_callback('/\{[^{}\n]*+\}/', function($tag) use ($tags)
			{
				$value = $tags->replace($tag[0]);

				// Not a Smart Tag: braces that belong to the expression's own code.
				return $value === $tag[0] ? $value : self::toScriptText($value);
			}, $code);
		};

		$box->expressions = array_map($replace, $box->expressions);

		$content = preg_replace_callback(self::PATTERN, function($match) use ($replace)
		{
			return self::SHORTCODE_PREFIX . ' ' . $replace($match[1]) . '}';
		}, $box->post_content);

		// Content that cannot be read keeps its expressions as they are: they no longer
		// match the list, so none of them runs.
		if (is_string($content))
		{
			$box->post_content = $content;
		}
	}

	/**
	 * A Smart Tag's value as it is written inside an expression. A number is written as
	 * it is. Any other value is text: it reads as the browser hands it to expression.js
	 * (entities decoded, then "&", "<", ">" and non-breaking spaces as entities again),
	 * with every character other than a letter or a digit written as a JavaScript escape.
	 * Inside a quoted string an escape is the character it stands for, so the value can
	 * neither end the string nor add to the expression. Outside a string the value can at
	 * most be read as one name (an escaped "$" or "_" still belongs to a name; any other
	 * escape is a syntax error): it can read a variable such as `location`, but never call,
	 * assign or reach into anything. A Smart Tag that is not a number belongs in quotes.
	 *
	 * @param   mixed  $value
	 *
	 * @return  string
	 */
	private static function toScriptText($value)
	{
		if (!is_scalar($value))
		{
			return '';
		}

		if (is_numeric($value))
		{
			return trim($value);
		}

		$text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
		$text = str_replace("\xC2\xA0", '&nbsp;', $text);

		return (string) preg_replace_callback('/[^A-Za-z0-9]/u', function($char)
		{
			return strlen($char[0]) === 1 ? sprintf('\\u%04x', ord($char[0])) : substr(wp_json_encode($char[0]), 1, -1);
		}, $text);
	}

	/**
	 * An expression as it reads once its block attribute is rendered. Block attributes
	 * are stored as JSON, whose escapes the block editor (" as \u0022) and PHP (" as \",
	 * / as \/) write differently, and a backslash is always \\. An expression that is
	 * not valid JSON string content is not inside a block attribute and is returned as
	 * it is.
	 *
	 * JSON escapes mean the same inside JavaScript strings and names, so either form
	 * is the same code.
	 *
	 * @param   string  $expression
	 *
	 * @return  string
	 */
	private static function decodeBlockAttribute($expression)
	{
		$decoded = json_decode('"' . $expression . '"');

		return is_string($decoded) ? $decoded : $expression;
	}

	/**
	 * The code of every {fbExpr ...} expression in the given content.
	 *
	 * @param   mixed  $content
	 * @param   bool   $with_shortcode  Key each expression's code by its full shortcode.
	 *
	 * @return  array|null  Null when the content cannot be read.
	 */
	private static function findExpressions($content, $with_shortcode = false)
	{
		if (!is_string($content) || strpos($content, self::SHORTCODE_PREFIX) === false)
		{
			return [];
		}

		if (preg_match_all(self::PATTERN, $content, $matches) === false)
		{
			return null;
		}

		return $with_shortcode ? array_combine($matches[1], $matches[0]) : array_values(array_unique($matches[1]));
	}

	/**
	 * Returns whether the given campaign may run expressions.
	 *
	 * @param   int     $post_id
	 * @param   string  $content
	 *
	 * @return  bool
	 */
	public static function isAllowedForCampaign($post_id, $content = '')
	{
		// Nothing to run.
		if (!is_string($content) || strpos($content, self::SHORTCODE_PREFIX) === false)
		{
			return false;
		}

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

		return user_can($author_id, 'unfiltered_html');
	}

	/**
	 * Whether the feature is enabled site-wide.
	 *
	 * @return  bool
	 */
	public static function isFeatureEnabled()
	{
		/**
		 * Allows a site to switch off JavaScript expressions entirely, regardless of who
		 * authored the campaign.
		 *
		 * @param  bool  $enabled
		 */
		return (bool) apply_filters('firebox/expressions/enabled', true);
	}
}
