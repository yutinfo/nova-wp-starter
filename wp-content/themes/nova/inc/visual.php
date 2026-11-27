<?php
/**
 * Visual block enhancements for the front end.
 */

declare(strict_types=1);

add_action('init', static function (): void {
    register_block_style('core/button', [
        'name' => 'glow',
        'label' => __('Glow', 'nova'),
    ]);
    register_block_style('core/button', [
        'name' => 'ghost-light',
        'label' => __('Ghost Light', 'nova'),
    ]);

    foreach (['theme', 'counter', 'effects'] as $module) {
        wp_register_script_module(
            'nova/' . $module,
            get_theme_file_uri('assets/js/' . $module . '.js'),
            $module === 'effects' ? [] : ['@wordpress/interactivity'],
            wp_get_theme()->get('Version')
        );
    }
});

add_action('wp_head', static function (): void {
    wp_print_inline_script_tag(
        "try{const t=localStorage.getItem('nova-theme');if(t==='dark'||t==='light')document.documentElement.dataset.theme=t}catch{}"
    );
}, 0);

/**
 * Insert decoration immediately inside a rendered block's wrapper.
 */
function nova_prepend_block_child(string $content, string $child): string {
    return preg_replace_callback(
        '/\A(\s*<[a-z][a-z0-9-]*(?:[^>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>)/i',
        static fn (array $match): string => $match[1] . $child,
        $content,
        1
    ) ?? $content;
}

function nova_theme_button(): string {
    return '<button type="button" class="nova-theme-toggle" data-wp-interactive="nova/theme"'
        . ' data-wp-init="callbacks.watchTheme" data-wp-on--click="actions.toggleTheme"'
        . ' data-wp-bind--aria-pressed="state.isDark" aria-pressed="false" aria-label="'
        . esc_attr__('Dark mode', 'nova') . '">'
        . '<svg class="nova-theme-moon" aria-hidden="true" focusable="false" viewBox="0 0 24 24"><path d="M20.4 15.1A8.5 8.5 0 0 1 8.9 3.6a8.5 8.5 0 1 0 11.5 11.5Z"/></svg>'
        . '<svg class="nova-theme-sun" aria-hidden="true" focusable="false" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>'
        . '</button>';
}

/**
 * Keep Polylang's links and expose compact language labels in the header.
 */
function nova_compact_language_switcher(string $content): string {
    $tags = new WP_HTML_Tag_Processor($content);
    $list_language = '';
    $current = false;

    while ($tags->next_tag()) {
        // Some Polylang outputs identify the language on the list item only.
        if ($tags->get_tag() === 'LI') {
            $classes = (string) $tags->get_attribute('class');
            $list_language = preg_match('/(?:^|\s)lang-item-(th|en)(?:\s|$)/', $classes, $match) ? $match[1] : '';
            $current = $tags->has_class('current-lang');
            continue;
        }
        if ($tags->get_tag() !== 'A') {
            continue;
        }

        $locale = $tags->get_attribute('hreflang') ?: $tags->get_attribute('lang');
        $language = is_string($locale) ? strtolower(substr($locale, 0, 2)) : $list_language;
        if ($language !== 'th' && $language !== 'en') {
            continue;
        }

        $short_name = strtoupper($language);
        $full_name = $language === 'th' ? __('Thai', 'nova') : __('English', 'nova');
        $tags->set_attribute('data-nova-lang', $short_name);
        $tags->set_attribute('aria-label', $short_name . ' - ' . $full_name);
        if ($current && $tags->get_attribute('aria-current') === null) {
            $tags->set_attribute('aria-current', 'page');
        }
    }

    return $tags->get_updated_html();
}

add_filter('render_block', static function (string $content, array $block): string {
    if (is_admin() || $content === '') {
        return $content;
    }

    $name = $block['blockName'] ?? '';
    $classes = preg_split('/\s+/', trim($block['attrs']['className'] ?? '')) ?: [];

    if ($name === 'core/group' && in_array('nova-hero', $classes, true)) {
        if (!in_array('nova-hero--short', $classes, true)) {
            // Prioritize the first real image in a full-height hero, including seeded pages.
            $tags = new WP_HTML_Tag_Processor($content);
            if ($tags->next_tag('img')) {
                $tags->set_attribute('loading', 'eager');
                $tags->set_attribute('fetchpriority', 'high');
                $content = $tags->get_updated_html();
            }
        }

        static $transit;
        $transit ??= file_get_contents(__DIR__ . '/../assets/img/transit.svg');
        if (is_string($transit)) {
            $content = nova_prepend_block_child($content, trim($transit));
        }
    }

    if ($name === 'core/group' && in_array('nova-theme-control', $classes, true)) {
        wp_enqueue_script_module('nova/theme');
        wp_interactivity_state('nova/theme', ['isDark' => false]);
        $content = nova_prepend_block_child($content, nova_theme_button());
    }

    if ($name === 'core/group' && in_array('nova-language-switcher', $classes, true)) {
        $content = nova_compact_language_switcher($content);
    }

    if ($name === 'core/paragraph' && in_array('nova-counter', $classes, true)) {
        $tags = new WP_HTML_Tag_Processor($content);
        if ($tags->next_tag('p')) {
            wp_enqueue_script_module('nova/counter');
            $tags->set_attribute('data-wp-interactive', 'nova/counter');
            $tags->set_attribute('data-wp-init', 'callbacks.countWhenVisible');
            $content = $tags->get_updated_html();
        }
    }

    if ($name === 'core/paragraph' && in_array('nova-wordmark', $classes, true)) {
        $tags = new WP_HTML_Tag_Processor($content);
        if ($tags->next_tag('p')) {
            $tags->set_attribute('aria-hidden', 'true');
            $content = $tags->get_updated_html();
        }
    }

    if (array_intersect(['nova-reveal', 'nova-stagger', 'nova-spotlight', 'nova-marquee'], $classes)) {
        wp_enqueue_script_module('nova/effects');
    }

    if (in_array('nova-marquee', $classes, true)) {
        $tags = new WP_HTML_Tag_Processor($content);
        if ($tags->next_tag()) {
            $tags->set_attribute('data-nova-pause-label', __('Pause animation', 'nova'));
            $content = $tags->get_updated_html();
        }
    }

    return $content;
}, 20, 2);

add_filter('render_block_core/post-featured-image', static function (
    string $content,
    array $block,
    WP_Block $instance
): string {
    if (is_admin() || $content === '') {
        return $content;
    }

    $classes = preg_split('/\s+/', trim($block['attrs']['className'] ?? '')) ?: [];
    $post_id = (int) ($instance->context['postId'] ?? 0);
    $eligible = in_array('nova-transition-single', $classes, true)
        ? is_single() && $post_id === get_queried_object_id()
        : in_array('nova-transition-card', $classes, true) && (is_archive() || is_home() || is_search());

    static $named = [];
    if (!$eligible || $post_id < 1 || isset($named[$post_id])) {
        return $content;
    }

    $tags = new WP_HTML_Tag_Processor($content);
    if ($tags->next_tag('figure')) {
        $style = rtrim((string) $tags->get_attribute('style'), "; \t\r\n");
        $tags->set_attribute('style', ($style === '' ? '' : $style . ';') . 'view-transition-name: nova-media-' . $post_id);
        $named[$post_id] = true;
    }

    return $tags->get_updated_html();
}, 10, 3);

add_filter('query_loop_block_query_vars', static function (array $query, WP_Block $block): array {
    if (empty($block->context['query']['novaRelated']) || !is_singular('post')) {
        return $query;
    }

    $post_id = get_queried_object_id();
    $categories = wp_get_post_categories($post_id);
    $query['post__not_in'] = [$post_id];
    $query['ignore_sticky_posts'] = true;

    if (is_array($categories) && $categories !== []) {
        $query['category__in'] = $categories;
    } else {
        $query['post__in'] = [0];
    }

    if (function_exists('pll_current_language')) {
        $language = pll_current_language('slug');
        if (is_string($language) && $language !== '') {
            $query['lang'] = $language;
        }
    }

    return $query;
}, 10, 2);

add_filter('render_block_core/query', static function (string $content, array $block): string {
    if (empty($block['attrs']['query']['novaRelated']) || is_admin()) {
        return $content;
    }

    $tags = new WP_HTML_Tag_Processor($content);
    return $tags->next_tag(['class_name' => 'wp-block-post-template']) ? $content : '';
}, 10, 2);

add_filter('render_block_data', static function (array $block): array {
    if (($block['blockName'] ?? '') === 'core/search' && ($block['attrs']['className'] ?? '') === 'nova-search') {
        $block['attrs']['label'] = __('Search', 'nova');
        $block['attrs']['buttonText'] = __('Search', 'nova');
    }

    return $block;
});
