<?php
/**
 * Front-end stylesheet and image loading for the block theme.
 */

declare(strict_types=1);

const NOVA_HERO_IMAGE_SIZES = '(min-width: 1200px) 580px, (min-width: 782px) 46vw, 92vw';

add_action('wp_enqueue_scripts', static function (): void {
    $file = get_stylesheet_directory() . '/style.css';
    $version = is_file($file) ? filemtime($file) : false;
    $css = $version !== false ? nova_inline_stylesheet($file, $version) : '';

    if ($css === '') {
        wp_enqueue_style('nova', get_stylesheet_uri(), [], $version !== false ? (string) $version : null);
        return;
    }

    wp_register_style('nova', false, [], (string) $version);
    wp_enqueue_style('nova');
    wp_add_inline_style('nova', $css);
});

function nova_inline_stylesheet(string $file, int $version): string {
    $directory_uri = get_stylesheet_directory_uri();
    $key = 'nova_css_' . md5($file . '|' . $version . '|' . $directory_uri);
    $cached = get_transient($key);
    if (is_string($cached)) {
        return $cached;
    }

    $source = file_get_contents($file);
    if ($source === false) {
        return '';
    }

    // Keep strings, descendant selectors and calc() whitespace intact when compacting CSS.
    $tokens = <<<'REGEX'
~url\(\s*(?:"(?<double>[^"\\]*)"|'(?<single>[^'\\]*)'|(?<bare>[^"'()\s]+))\s*\)|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|(?<comment>/\*.*?\*/)|\s*(?<separator>[{};])\s*|(?<space>\s+)~is
REGEX;

    $css = preg_replace_callback($tokens, static function (array $token) use ($file, $directory_uri): string {
        if ($token['comment'] ?? '') {
            return '';
        }
        if ($token['separator'] ?? '') {
            return $token['separator'];
        }
        if ($token['space'] ?? '') {
            return ' ';
        }

        $url = ($token['double'] ?? '') ?: (($token['single'] ?? '') ?: ($token['bare'] ?? ''));
        if ($url === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|/|#)~i', $url)) {
            return $token[0];
        }

        // An inline stylesheet resolves relative URLs against the page rather than the theme.
        $absolute = trailingslashit($directory_uri) . $url;
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $asset = dirname($file) . '/' . $path;
        if ($path !== '' && is_file($asset)) {
            $mtime = filemtime($asset);
            if ($mtime !== false) {
                $absolute = add_query_arg('ver', (string) $mtime, $absolute);
            }
        }
        $absolute = esc_url_raw($absolute, ['http', 'https']);
        return $absolute !== '' ? 'url("' . str_replace('"', '%22', $absolute) . '")' : $token[0];
    }, $source);

    $css = trim($css ?? '');
    if ($css !== '') {
        set_transient($key, $css, DAY_IN_SECONDS);
    }
    return $css;
}

add_action('wp_head', static function (): void {
    $language = function_exists('pll_current_language') ? pll_current_language('slug') : 'th';
    $fonts = $language === 'en'
        ? ['sora-latin-wght-normal.woff2', 'ibm-plex-sans-thai-latin-400-normal.woff2', 'ibm-plex-sans-thai-latin-600-normal.woff2']
        : ['ibm-plex-sans-thai-thai-700-normal.woff2', 'ibm-plex-sans-thai-thai-600-normal.woff2', 'ibm-plex-sans-thai-thai-400-normal.woff2'];

    foreach ($fonts as $font) {
        printf(
            '<link rel="preload" as="font" type="font/woff2" href="%s" crossorigin>' . "\n",
            esc_url(get_theme_file_uri('assets/fonts/' . $font))
        );
    }
}, 2);

add_filter('render_block', static function (string $content, array $block): string {
    static $found = false;
    if ($found || is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $content;
    }

    $class_name = $block['attrs']['className'] ?? '';
    $classes = preg_split('/\s+/', trim(is_string($class_name) ? $class_name : '')) ?: [];
    if (!in_array('nova-hero', $classes, true)) {
        return $content;
    }

    $tags = new WP_HTML_Tag_Processor($content);
    if (!$tags->next_tag('img') || !is_string($src = $tags->get_attribute('src')) || $src === '') {
        return $content;
    }

    $found = true;
    $srcset = (string) $tags->get_attribute('srcset');
    if ($srcset === '' && preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $tags->get_attribute('class'), $match)) {
        $id = (int) $match[1];
        $metadata = wp_get_attachment_metadata($id);
        if (is_array($metadata)) {
            $width = (int) $tags->get_attribute('width') ?: (int) ($metadata['width'] ?? 0);
            $height = (int) $tags->get_attribute('height') ?: (int) ($metadata['height'] ?? 0);
            if ($width > 0 && $height > 0) {
                $srcset = wp_calculate_image_srcset([$width, $height], $src, $metadata, $id) ?: '';
            }
        }
    }

    if ($srcset !== '') {
        $tags->set_attribute('srcset', $srcset);
    }
    $tags->add_class('nova-hero-image');
    $tags->set_attribute('sizes', NOVA_HERO_IMAGE_SIZES);
    $tags->set_attribute('fetchpriority', 'high');
    $tags->set_attribute('loading', 'eager');
    $tags->set_attribute('decoding', 'async');

    // Block templates render before wp_head, so the preload uses the hero's actual candidates.
    add_action('wp_head', static function () use ($src, $srcset): void {
        if ($srcset !== '') {
            printf(
                '<link rel="preload" as="image" imagesrcset="%s" imagesizes="%s" fetchpriority="high">' . "\n",
                esc_attr($srcset),
                esc_attr(NOVA_HERO_IMAGE_SIZES)
            );
        } else {
            printf('<link rel="preload" as="image" href="%s" fetchpriority="high">' . "\n", esc_url($src));
        }
    }, 2);

    return $tags->get_updated_html();
}, 30, 2);

add_filter('wp_content_img_tag', static function (string $image): string {
    if (is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $image;
    }

    $tags = new WP_HTML_Tag_Processor($image);
    if (
        $tags->next_tag('img')
        && $tags->get_attribute('fetchpriority') !== 'high'
        && !$tags->has_class('nova-hero-image')
        && !$tags->has_class('nova-feature-image')
        && !$tags->has_class('custom-logo')
    ) {
        $tags->set_attribute('loading', 'lazy');
        $tags->remove_attribute('fetchpriority');
    }
    return $tags->get_updated_html();
});

add_filter('wp_get_attachment_image_attributes', static function (array $attributes, mixed $attachment = null): array {
    if (is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $attributes;
    }
    if (($attributes['fetchpriority'] ?? '') === 'high') {
        return $attributes;
    }

    $class_name = $attributes['class'] ?? '';
    $classes = preg_split('/\s+/', trim(is_string($class_name) ? $class_name : '')) ?: [];
    if (
        in_array('custom-logo', $classes, true)
        || in_array('nova-hero-image', $classes, true)
        || in_array('nova-feature-image', $classes, true)
    ) {
        return $attributes;
    }
    if (in_array('wp-post-image', $classes, true) && is_singular() && is_main_query()) {
        $featured_id = (int) get_post_thumbnail_id(get_queried_object_id());
        if ($featured_id === 0 || ($attachment instanceof WP_Post && (int) $attachment->ID === $featured_id)) {
            return $attributes;
        }
    }

    $attributes['loading'] = 'lazy';
    unset($attributes['fetchpriority']);
    return $attributes;
}, 10, 2);
