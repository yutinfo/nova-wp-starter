<?php
/**
 * Title: Services page
 * Slug: nova/page-services
 * Categories: nova
 * Keywords: page, services, process, pricing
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
<p class="nova-eyebrow"><?php esc_html_e('Services', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":1,"className":"nova-display"} -->
<h1 class="wp-block-heading nova-display"><?php
printf(
    /* translators: %s: highlighted phrase */
    esc_html__('Design and engineering %s', 'nova'),
    '<mark class="nova-accent-text">' . esc_html__('end to end', 'nova') . '</mark>'
);
?></h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('We help teams plan, design, and build websites and digital products, from an initial idea to an established service.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->

<!-- wp:pattern {"slug":"nova/services-grid"} /-->

<!-- wp:pattern {"slug":"nova/process-route"} /-->

<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Engagement guides', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('Transparent starting ranges', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Every proposal is scoped to your exact deliverables, with fixed milestones and zero hidden retainers.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->

<!-- wp:columns {"align":"wide","className":"nova-stagger"} -->
<div class="wp-block-columns alignwide nova-stagger">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} -->
<p class="has-glow-color has-text-color has-small-font-size"><?php esc_html_e('4–6 weeks', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e('Corporate Web & Brand', 'nova'); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><strong><?php esc_html_e('From THB 45,000', 'nova'); ?></strong></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"textColor":"glow"} -->
<p class="has-glow-color has-text-color"><?php esc_html_e('Bilingual block theme, brand alignment, technical SEO setup, and full editor training.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-ghost-light"} -->
<div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Request scope', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} -->
<p class="has-glow-color has-text-color has-small-font-size"><?php esc_html_e('8–12 weeks', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e('Product & Mobile App', 'nova'); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><strong><?php esc_html_e('From THB 120,000', 'nova'); ?></strong></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"textColor":"glow"} -->
<p class="has-glow-color has-text-color"><?php esc_html_e('Clickable UX prototypes, iOS/Android or web app build, API integration, and store launch.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-glow"} -->
<div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Start discovery', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} -->
<p class="has-glow-color has-text-color has-small-font-size"><?php esc_html_e('Monthly retainer', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e('Growth, SEO & Care', 'nova'); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><strong><?php esc_html_e('From THB 25,000/mo', 'nova'); ?></strong></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"textColor":"glow"} -->
<p class="has-glow-color has-text-color"><?php esc_html_e('Ongoing conversion optimization, bilingual content SEO, backups, and security updates.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-ghost-light"} -->
<div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Explore retainers', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->
</div>
<!-- /wp:group -->

<!-- wp:pattern {"slug":"nova/faq"} /-->

<!-- wp:pattern {"slug":"nova/cta-ring"} /-->
