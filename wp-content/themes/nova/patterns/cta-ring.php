<?php
/**
 * Title: CTA ring
 * Slug: nova/cta-ring
 * Categories: nova
 * Keywords: cta, ring, call to action, night, contact
 * Viewport Width: 1400
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">
<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} -->
<p class="has-text-align-center nova-eyebrow"><?php esc_html_e('Ready when you are', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"textAlign":"center"} -->
<h2 class="wp-block-heading has-text-align-center"><?php esc_html_e('Ready to ship your next digital product?', 'nova'); ?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"align":"center","className":"nova-lead"} -->
<p class="has-text-align-center nova-lead"><?php esc_html_e('Tell us what you are building and receive a practical roadmap tailored to your timeline and budget.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-glow"} -->
<div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Book a consultation', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->

<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} -->
<p class="has-text-align-center has-glow-color has-text-color has-small-font-size"><?php esc_html_e('Prefer to talk? Call us at', 'nova'); ?> [nova_company key="phone"]</p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->
