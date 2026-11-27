<?php
/**
 * Title: Contact page
 * Slug: nova/page-contact
 * Categories: nova
 * Keywords: page, contact, enquiry
 * Viewport Width: 1400
 * Block Types: core/post-content
 * Post Types: page
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">
<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} -->
<div class="wp-block-group alignwide nova-stagger">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Contact', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":1,"className":"nova-display"} -->
<h1 class="wp-block-heading nova-display"><?php
printf(
    /* translators: %s: highlighted phrase */
    esc_html__('Let us map out your %s', 'nova'),
    '<mark class="nova-accent-text">' . esc_html__('next launch', 'nova') . '</mark>'
);
?></h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Planning a new website, app, or brand system? Send us a brief and we will respond within one business day.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->

<!-- wp:pattern {"slug":"nova/contact"} /-->

<!-- wp:pattern {"slug":"nova/faq"} /-->
