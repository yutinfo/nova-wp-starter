<?php
/**
 * Title: Call to action
 * Slug: nova/cta
 * Categories: nova
 * Keywords: call to action, contact, enquiry, ring
 * Viewport Width: 1400
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">
<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} -->
<p class="has-text-align-center nova-eyebrow"><?php esc_html_e('Start a conversation', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"textAlign":"center"} -->
<h2 class="wp-block-heading has-text-align-center"><?php esc_html_e('Tell us about your project', 'nova'); ?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"align":"center","className":"nova-lead"} -->
<p class="has-text-align-center nova-lead"><?php esc_html_e('Share what you have in mind and we can map out the timeline, architecture, and next steps together.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-glow"} -->
<div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Contact us', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->

<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} -->
<p class="has-text-align-center has-glow-color has-text-color has-small-font-size"><?php esc_html_e('Or call our Bangkok studio directly:', 'nova'); ?> [nova_company key="phone"]</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->
