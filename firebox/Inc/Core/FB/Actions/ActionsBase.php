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

class ActionsBase
{
    use ActionsTrait;
    
    /**
     * All extra actions that will run on the page.
     * 
     * @var  array
     */
    protected $actions;

    /**
     * Currently manipulating action item
     *
     * @var  object
     */
    protected $item;

    /**
     * The campaign whose actions are currently being rendered. The "Run Javascript"
     * action needs it to check the author-based custom code gate.
     *
     * @var  int
     */
    protected $box_id = 0;

    public function __construct($classes = null)
    {
        $this->actions = $classes;

        // renders the Actions per box
        add_filter('firebox/box/before_render', [$this, 'onFireBoxBeforeRender']);
    }

    /**
     * The BeforeRender event fires before the box's layout is ready.
     *
     * @param   object  $box  The box's settings object
     *
     * @return  object
     */
    public function onFireBoxBeforeRender($box)
    {
        if (!isset($box->ID))
        {
            return $box;
        }

        $this->box_id = (int) $box->ID;

        $js = '';

        // get actions
        $this->getActions($js);

        // replace Smart Tags
        $this->replaceSmartTags($js, $box);

        // output JS
        $this->outputActions($js, $box->ID);

        return $box;
    }

    /**
     * Replace Smart Tags in JS code.
     * 
     * @param   string  $js
     * @param   object  $box
     * 
     * @return  void
     */
    private function replaceSmartTags(&$js = '', $box = '')
    {
        $tags = new \FPFramework\Base\SmartTags\SmartTags();

		// register FB Smart Tags
		$tags->register('\FireBox\Core\SmartTags', FBOX_BASE_FOLDER . '/Inc/Core/SmartTags', $box);

		$js = $tags->replace($js);
    }

    /**
     * Append the box actions
     * 
     * @param   string   $js
     * 
     * @return  void
     */
    private function getActions(&$js)
    {
        if (!$this->actions)
        {
            return;
        }

        foreach ($this->actions as $action_item)
        {
            if (!$actions = $action_item->get_actions())
            {
                continue;
            }

            foreach ($actions as $action)
            {
                $this->item = $action;

                $action = new Registry($action);

                // Make sure the action is enabled
                if (!$action->get('enabled', true))
                {
                    continue;
                }
    
                // Validate we have a valid event type
                if (!$action->get('when'))
                {
                    continue;
                }

                // prepare delay: seconds to whole milliseconds, within what setTimeout()
                // accepts. Anything that is not a number is no delay.
                $delay = isset($this->item['delay']) && is_numeric($this->item['delay']) ? $this->item['delay'] * 1000 : 0;

                $this->item['delay'] = (int) max(0, min($delay, 2147483647));
    
                $data = [
                    'when' => $action->get('when'),
                    'action' => $action->get('action', $this->get_default_action())
                ];
    
                $js .= $this->prepare_action_output($data);
            }

            // clear action item
            $action_item->clear();
        }
    }

    /**
     * Tries to generate the action given the current action payload
     * 
     * @return  string
     */
    protected function get_default_action()
    {
        if (!isset($this->item['do']) || !is_string($this->item['do']))
        {
            return;
        }
        
        // Validate action does exist
        $actionMethod = '_' . $this->item['do'];
        if (!method_exists($this, $actionMethod))
        {
            return;
        }

        return $this->$actionMethod();
    }

    /**
     * Prepares the action output
     * 
     * @param   array   $action
     * 
     * @return  string
     */
    private function prepare_action_output($action)
    {
        $action = new Registry($action);
        
        $when = $action->get('when');
        $action_script = $action->get('action');
        $wrap_result = $action->get('wrap_result', true);

        // Wrap the code with the event listener block
        // An event name is letters, digits and underscores; anything else could close the string it is written into.
        $when = is_string($when) ? preg_replace('/[^A-Za-z0-9_]/', '', $when) : '';

        $action_script = $wrap_result ? 'me.on("' . $when . '", function() { ' . $action_script . ' });' : $action_script;

        // Anonymise code block
        return $this->anonymise($action_script);
    }

    /**
     * Outputs the final box actions javascript
     * 
     * @param   string   $js
     * @param   integer  $box_id
     * 
     * @return  void
     */
    private function outputActions($js, $box_id)
    {
        if (empty($js))
        {
            return;
        }

        $js = $this->anonymise(' 
            if (!FireBox) {
                return;
            }

            FireBox.onReady(function() {
                var me = FireBox.getInstance(' . esc_html($box_id) . ');
                
                if (!me) {
                    return;
                }

                ' . $js . '
            });
        ');

        if (did_action('wp_enqueue_scripts'))
        {
            $this->addScript($js);
        }
        else
        {
            add_action('wp_enqueue_scripts', function() use ($js) {
                $this->addScript($js);
            });
        }
    }

    private function addScript($js)
    {
        \FireBox\Core\Helpers\BoxHelper::addInlineScript($js);
    }
}
