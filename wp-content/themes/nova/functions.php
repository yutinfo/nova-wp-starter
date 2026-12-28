<?php
/**
 * Theme setup and block rendering.
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/visual.php';
require_once __DIR__ . '/inc/performance.php';

add_action('after_setup_theme', static function (): void {
    load_theme_textdomain('nova', get_template_directory() . '/languages');

    // WordPress loads editor styles inside the editor canvas.
    add_editor_style('style.css');
});

add_action('init', static function (): void {
    register_block_pattern_category('nova', [
        'label' => esc_html__('Nova', 'nova'),
    ]);
});

add_filter('render_block_core/paragraph', static function (string $content, array $block): string {
    $class_name = $block['attrs']['className'] ?? '';
    $classes = preg_split('/\s+/', is_string($class_name) ? $class_name : '') ?: [];

    if (!in_array('nova-copyright', $classes, true)) {
        return $content;
    }

    return preg_replace('/<\/p>(\s*)$/', ' ' . esc_html(wp_date('Y')) . '</p>$1', $content) ?? $content;
}, 10, 2);


/*
 * Template parts are static HTML, so their fixed labels cannot use __().
 * Blocks with class `nova-i18n` get their visible text run through the theme
 * text domain (strings live in languages/th.po). Blocks with class
 * `nova-contact-link` point at the contact page of the current language.
 */
add_filter('render_block', static function (string $content, array $block): string {
    $class_name = $block['attrs']['className'] ?? '';
    $classes = preg_split('/\s+/', is_string($class_name) ? $class_name : '') ?: [];

    if (in_array('nova-i18n', $classes, true)) {
        $content = preg_replace_callback(
            '/>([^<>]*\S[^<>]*)</u',
            static function (array $m): string {
                $text = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- labels from template parts.
                return '>' . esc_html(translate($text, 'nova')) . '<';
            },
            $content
        ) ?? $content;
    }

    $url = match (true) {
        in_array('nova-contact-link', $classes, true) => nova_contact_url(),
        in_array('nova-home-link', $classes, true) => function_exists('pll_home_url') ? pll_home_url() : home_url('/'),
        in_array('nova-projects-link', $classes, true) => get_post_type_archive_link('nova_project'),
        default => '',
    };

    if (is_string($url) && $url !== '') {
        $tags = new WP_HTML_Tag_Processor($content);
        if ($tags->next_tag('a')) {
            $tags->set_attribute('href', esc_url($url));
            $content = $tags->get_updated_html();
        }
    }

    return $content;
}, 10, 2);

/**
 * Permalink of the contact page in the current language ('' if not found).
 */
function nova_contact_url(): string {
    $page = get_page_by_path('contact');

    if (!$page instanceof WP_Post) {
        return '';
    }

    $id = $page->ID;

    if (function_exists('pll_get_post')) {
        $translated = pll_get_post($id);
        $id = is_int($translated) && $translated > 0 ? $translated : $id;
    }

    $url = get_permalink($id);

    return is_string($url) ? $url : '';
}

// Fill the footer's empty social links from Nova Settings. Editor URLs take precedence.
add_filter('render_block_data', static function (array $block): array {
    if (($block['blockName'] ?? '') !== 'core/social-links') {
        return $block;
    }

    $class_name = $block['attrs']['className'] ?? '';
    $classes = preg_split('/\s+/', is_string($class_name) ? $class_name : '') ?: [];

    if (!in_array('nova-company-socials', $classes, true)) {
        return $block;
    }

    $company = get_option('nova_company', []);

    if (!is_array($company)) {
        return $block;
    }

    foreach ($block['innerBlocks'] ?? [] as $index => $link) {
        $service = $link['attrs']['service'] ?? '';

        if (($link['blockName'] ?? '') !== 'core/social-link'
            || !in_array($service, ['facebook', 'instagram', 'linkedin'], true)
            || !empty($link['attrs']['url'])
        ) {
            continue;
        }

        $url = $company[$service] ?? '';

        if (is_string($url) && $url !== '') {
            $block['innerBlocks'][$index]['attrs']['url'] = sanitize_url($url, ['http', 'https']);
        }
    }

    return $block;
});
