<?php
/**
 * Title: Hero night
 * Slug: nova/hero-night
 * Categories: nova
 * Keywords: hero, night, bangkok, flagship, showcase
 * Viewport Width: 1400
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-hero has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"verticalAlignment":"center","align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide are-vertically-aligned-center nova-split">
<!-- wp:column {"verticalAlignment":"center","className":"nova-stagger"} -->
<div class="wp-block-column is-vertically-aligned-center nova-stagger">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Booking new projects for Q1 2027', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":1,"className":"nova-display"} -->
<h1 class="wp-block-heading nova-display"><?php
printf(
    /* translators: %s: highlighted phrase */
    esc_html__('Digital products engineered to %s', 'nova'),
    '<mark class="nova-accent-text">' . esc_html__('move fast', 'nova') . '</mark>'
);
?></h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Nova Studio is a Bangkok digital product studio turning complex business goals into crisp, high-speed websites and apps.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-glow"} -->
<div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="/contact/"><?php esc_html_e('Start a project', 'nova'); ?></a></div>
<!-- /wp:button -->

<!-- wp:button {"className":"is-style-ghost-light"} -->
<div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="/projects/"><?php esc_html_e('View our work', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
</div>
<!-- /wp:column -->

<!-- wp:column {"verticalAlignment":"center"} -->
<div class="wp-block-column is-vertically-aligned-center">
<!-- wp:group {"layout":{"type":"default"}} -->
<div class="wp-block-group">
<!-- wp:image {"sizeSlug":"large","linkDestination":"none","className":"nova-frame"} -->
<figure class="wp-block-image size-large nova-frame"><img src="<?php echo esc_url(get_theme_file_uri('assets/images/placeholder.svg')); ?>" alt="<?php echo esc_attr__('Bangkok skyline and Nova Studio digital product preview', 'nova'); ?>"/></figure>
<!-- /wp:image -->

<!-- wp:group {"className":"nova-float-chip","layout":{"type":"default"}} -->
<div class="wp-block-group nova-float-chip">
<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e('+42% conversion · Siam Retail', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->
</div>
<!-- /wp:group -->
