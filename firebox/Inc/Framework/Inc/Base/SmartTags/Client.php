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

class Client extends SmartTag
{
    /**
     * Returns the client's device
     * 
     * @return  string
     */
    public function getDevice()
    {
        return $this->factory->getDevice();
    }

    /**
     * Returns the client's OS
     * 
     * @return  string
     */
    public function getOS()
    {
        return $this->factory->getOS();
    }

    /**
     * Returns the client's browser
     * 
     * @return  string
     */
    public function getBrowser()
    {
        $browser = $this->factory->getBrowser();

        // getBrowser() returns null when the User-Agent matches no known browser.
        return is_array($browser) && isset($browser['name']) ? $browser['name'] : '';
    }

    /**
     * Returns the client's User Agent
     *
     * The User-Agent header is visitor-controlled and the replacement lands unescaped
     * in page HTML (after the_content has run), so sanitize it the same way as the
     * QueryString, Cookie and Post smart tags: remove HTML and encode quotes. Real user
     * agents contain neither, so this leaves them unchanged.
     *
     * @return  string
     */
    public function getUserAgent()
    {
        $userAgent = $this->factory->getUserAgent();

        if (!is_string($userAgent) || $userAgent === '')
        {
            return '';
        }

        return $this->escapeQuotes(Filter::getInstance()->clean($userAgent, 'HTML'));
    }
}