<?php
/**
 * Title: Testimonials
 * Slug: nova/testimonials
 * Categories: nova
 * Keywords: testimonials, reviews, quote, marquee
 * Viewport Width: 1400
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Client voices', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('What our clients say', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Long-term partnerships with founders, product teams, and marketing leaders across Thailand.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->

<!-- wp:query {"align":"wide","className":"nova-marquee","query":{"perPage":6,"pages":0,"offset":0,"postType":"nova_testimonial","order":"desc","orderBy":"date","inherit":false}} -->
<div class="wp-block-query alignwide nova-marquee">
<!-- wp:post-template -->
<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:post-content /-->

<!-- wp:post-title {"level":3,"fontSize":"medium"} /-->

<!-- wp:paragraph {"textColor":"glow","fontSize":"small","metadata":{"bindings":{"content":{"source":"nova/meta","args":{"key":"nova_author_role"}}}}} -->
<p class="has-glow-color has-text-color has-small-font-size"></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
<!-- /wp:post-template -->

<!-- wp:query-no-results -->
<!-- wp:paragraph -->
<p><?php esc_html_e('Client testimonials will appear here when published.', 'nova'); ?></p>
<!-- /wp:paragraph -->
<!-- /wp:query-no-results -->
</div>
<!-- /wp:query -->
</div>
<!-- /wp:group -->
