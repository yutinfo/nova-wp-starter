<?php
/**
 * Title: Split section intro
 * Slug: nova/split-intro
 * Categories: nova
 * Keywords: intro, split, heading, section header
 * Viewport Width: 1400
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|40"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--40)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Section label', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('Sharp headline that frames the section', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Use this asymmetric split intro to pair a concise heading on the left with supporting context and an optional action on the right.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-outline"} -->
<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Learn more', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->
</div>
<!-- /wp:group -->
