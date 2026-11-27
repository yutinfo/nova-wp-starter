<?php
/**
 * Title: Projects grid
 * Slug: nova/projects-grid
 * Categories: nova
 * Keywords: portfolio, projects, query, showcase
 * Viewport Width: 1400
 */

declare(strict_types=1);

?>
<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">
<!-- wp:columns {"align":"wide","className":"nova-split"} -->
<div class="wp-block-columns alignwide nova-split">
<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-eyebrow"} -->
<p class="nova-eyebrow"><?php esc_html_e('Case studies', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php esc_html_e('Selected projects', 'nova'); ?></h2>
<!-- /wp:heading -->
</div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column">
<!-- wp:paragraph {"className":"nova-lead"} -->
<p class="nova-lead"><?php esc_html_e('Shipped platforms, storefronts, and apps built with measurable business outcomes.', 'nova'); ?></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button {"className":"is-style-outline"} -->
<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="/projects/"><?php esc_html_e('View all projects', 'nova'); ?></a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
</div>
<!-- /wp:column -->
</div>
<!-- /wp:columns -->

<!-- wp:query {"align":"wide","query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_project","order":"desc","orderBy":"date","inherit":false}} -->
<div class="wp-block-query alignwide">
<!-- wp:post-template {"layout":{"type":"grid","columnCount":2}} -->
<!-- wp:group {"className":"nova-media-zoom","style":{"border":{"radius":"20px"}},"layout":{"type":"default"}} -->
<div class="wp-block-group nova-media-zoom" style="border-radius:20px">
<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->

<!-- wp:post-terms {"term":"nova_project_type","fontSize":"small"} /-->

<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->

<!-- wp:paragraph {"fontSize":"small","metadata":{"bindings":{"content":{"source":"nova/meta","args":{"key":"nova_client"}}}}} -->
<p class="has-small-font-size"></p>
<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
<!-- /wp:post-template -->

<!-- wp:query-no-results -->
<!-- wp:paragraph -->
<p><?php esc_html_e('Projects will appear here when published.', 'nova'); ?></p>
<!-- /wp:paragraph -->
<!-- /wp:query-no-results -->
</div>
<!-- /wp:query -->
</div>
<!-- /wp:group -->
