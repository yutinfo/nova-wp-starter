<?php
/**
 * Title: About page
 * Slug: nova/page-about
 * Categories: nova
 * Keywords: page, about, studio, values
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
<p class="nova-eyebrow"><?php esc_html_e('About Nova Studio', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":1,"className":"nova-display"} -->
<h1 class="wp-block-heading nova-display"><?php
printf(
    /* translators: %s: highlighted phrase */
    esc_html__('A Bangkok studio built on %s', 'nova'),
    '<mark class="nova-accent-text">' . esc_html__('precision and craft', 'nova') . '</mark>'
);
?></h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('We partner directly with founders and product teams to ship fast, resilient websites and digital products.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Our story', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('A digital studio in Bangkok', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph -->
<p><?php esc_html_e('We work with organisations to understand what their customers need and build websites and products that meet those needs.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"textColor":"contrast-2"} -->
<p class="has-contrast-2-color has-text-color"><?php esc_html_e('Our team handles research, design, and development from the first conversation through launch.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->

<!-- wp:group {"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group alignwide" style="margin-top:var(--wp--preset--spacing--50)">
<!-- wp:image {"sizeSlug":"large","linkDestination":"none","className":"nova-frame"} -->
<figure class="wp-block-image size-large nova-frame"><img src="<?php echo esc_url(get_theme_file_uri('assets/images/placeholder.svg')); ?>" alt="<?php echo esc_attr__('Nova Studio workspace in Bangkok', 'nova'); ?>"/></figure>
<!-- /wp:image -->

<!-- wp:group {"className":"nova-float-chip","layout":{"type":"default"}} -->
<div class="wp-block-group nova-float-chip">
<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size"><?php esc_html_e('Sukhumvit, Bangkok · Est. 2019', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Principles', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('How we think about digital craft', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Three non-negotiable standards that guide every prototype, line of code, and handover.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->

<!-- wp:columns {"align":"wide","className":"nova-stagger"} -->
<div class="wp-block-columns alignwide nova-stagger">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:paragraph {"textColor":"primary","fontSize":"xx-large"} -->
<p class="has-primary-color has-text-color has-xx-large-font-size"><?php esc_html_e('1.2s', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e('Speed as a design material', 'nova'); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"textColor":"contrast-2"} -->
<p class="has-contrast-2-color has-text-color"><?php esc_html_e('We budget performance from wireframe stage so every page loads crisp on Bangkok mobile networks.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:paragraph {"fontSize":"large"} -->
<p class="has-large-font-size"><em><?php esc_html_e('"Clarity beats ornament on every screen."', 'nova'); ?></em></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e('Restraint with intent', 'nova'); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"textColor":"contrast-2"} -->
<p class="has-contrast-2-color has-text-color"><?php esc_html_e('Bilingual Thai and English typography balanced for legibility, contrast, and calm decision-making.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
<!-- wp:paragraph {"textColor":"primary","fontSize":"small"} -->
<p class="has-primary-color has-text-color has-small-font-size"><?php esc_html_e('ZERO VENDOR LOCK-IN', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading"><?php esc_html_e('Built for your team to own', 'nova'); ?></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"textColor":"contrast-2"} -->
<p class="has-contrast-2-color has-text-color"><?php esc_html_e('Open-source WordPress architecture, documented blocks, and hands-on training so you never wait on tickets.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->
</div>
<!-- /wp:group -->

<!-- wp:pattern {"slug":"nova/stats"} /-->

<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Studio culture', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('Small senior squads, zero handoff drift', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph -->
<p><?php esc_html_e('Every engagement is led directly by the designers and engineers building the product—no account-layer telephone game and no bloated agencies.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph {"textColor":"contrast-2"} -->
<p class="has-contrast-2-color has-text-color"><?php esc_html_e('We run focused weekly demos in Thai or English, ship staging links early, and keep every decision documented.', 'nova'); ?></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->
</div>
<!-- /wp:group -->

<!-- wp:pattern {"slug":"nova/cta-ring"} /-->
