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

namespace FireBox\Core\FB\Actions;

if (!defined('ABSPATH'))
{
	exit; // Exit if accessed directly.
}

use FPFramework\Libs\Registry;

abstract class Actions
{
    /**
     * The Actions
     *
     * @var mixed
     */
    protected $actions;

    /**
     * Returns the actions
     * 
     * @return  mixed
     */
    public function get_actions()
    {
        return $this->actions;
    }

    public function clear()
    {
        $this->actions = [];
    }

    /**
     * A campaign value as a JavaScript string literal, for the script an action
     * generates: whatever the value holds, it stays inside the string.
     *
     * The braces are escaped too. ActionsBase replaces Smart Tags in the finished
     * script, where the replaced text is not encoded, so a value must not carry a Smart
     * Tag into it.
     *
     * @param   string  $value
     *
     * @return  string
     */
    public static function toScriptString($value)
    {
        $string = wp_json_encode((string) $value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

        return $string === false ? '""' : str_replace(['{', '}'], ['\\u007b', '\\u007d'], $string);
    }
}