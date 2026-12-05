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

if (!defined('ABSPATH'))
{
	exit; // Exit if accessed directly.
}
$box = $this->data->get('box', []);
$box = new \FPFramework\Libs\Registry($box);

$close_button = (int) $box->get('params.data.closebutton.show', '');

// Name the dialog after its first heading with text, or after the campaign title when there is none.
$dialog_labelledby = $box->getString('dialog_labelledby');
$dialog_label = $dialog_labelledby === '' ? trim(wp_strip_all_tags($box->getString('post_title'))) : '';

// Only campaigns that cover the page are modal. Bars, slide-ins and page slides leave the page usable,
// so they must not tell screen readers the rest of the page is inert (zaccessibility.js traps focus only when modal).
$dialog_modal = $box->get('params.data.mode') === 'fullscreen' || (bool) $box->get('params.data.overlay');

// The {fbExpr} expressions this campaign may run (Helpers\Expression), read by expression.js.
// A <script> element rather than a data attribute: campaign and post content can carry
// data attributes, but never a <script>, so the list cannot be forged.
$expressions = $box->get('expressions');
?>
<?php if (is_array($expressions) && $expressions) { ?>
<script type="application/json" class="fb-expressions" data-id="<?php echo esc_attr($box->get('ID')); ?>"><?php echo wp_json_encode(array_values($expressions), JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
<?php } ?>
<div data-id="<?php echo esc_attr($box->get('ID')); ?>"
	class="fb-inst fb-hide <?php echo esc_attr(implode(' ', (array) $box->get('classes'))); ?>"
	data-options='<?php echo wp_json_encode($box->get('settings'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>'
	data-type='<?php echo esc_attr($box->get('params.data.mode')); ?>'
	role="dialog"<?php if ($dialog_modal) { ?> aria-modal="true"<?php } if ($dialog_labelledby !== '') { ?> aria-labelledby="<?php echo esc_attr($dialog_labelledby); ?>"<?php } if ($dialog_label !== '') { ?> aria-label="<?php echo esc_attr($dialog_label); ?>"<?php } ?>>

	<?php // The dialog role sits on this wrapper so an "Outside" close button is still part of the dialog. ?>
	<?php if ($close_button == 2) { firebox()->renderer->public->render('closebutton', ['box' => $this->data->get('box', [])]); } ?>

	<div class="fb-dialog <?php echo esc_attr(implode(' ', (array) $box->get('dialog_classes', []))); ?>" style="<?php echo esc_attr($box->get('style')); ?>" id="dialog<?php echo esc_attr($box->get('ID')); ?>">
		
		<?php if ($close_button == 1) { firebox()->renderer->public->render('closebutton', ['box' => $this->data->get('box', [])]); } ?>

		<div class="fb-container">
			<div class="fb-content is-layout-constrained">
				<?php echo $box->get('post_content'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
		</div>
	</div>
</div>
<?php
