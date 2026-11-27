(() => {
	'use strict';

	const wp = window.wp;
	if (!wp) {
		return;
	}

	const settingsFields = document.querySelectorAll('[data-nova-seo-media]');
	for (const field of settingsFields) {
		const input = field.querySelector('input');
		const select = field.querySelector('[data-nova-seo-select]');
		const clear = field.querySelector('[data-nova-seo-clear]');
		if (!input) {
			continue;
		}
		if (select && wp.media) {
			select.addEventListener('click', () => {
				const frame = wp.media({ library: { type: 'image' }, multiple: false });
				frame.on('select', () => {
					const image = frame.state().get('selection').first();
					if (image) {
						input.value = String(image.id);
					}
				});
				frame.open();
			});
		}
		if (clear) {
			clear.addEventListener('click', () => {
				input.value = '0';
				input.focus();
			});
		}
	}

	const config = window.novaSeoEditor;
	const Panel = wp.editor?.PluginDocumentSettingPanel || wp.editPost?.PluginDocumentSettingPanel;
	if (!config || !Panel || !wp.plugins || !wp.blockEditor) {
		return;
	}

	const { createElement: el } = wp.element;
	const { useSelect, useDispatch } = wp.data;
	const { Button, TextControl, TextareaControl, ToggleControl } = wp.components;
	const { MediaUpload, MediaUploadCheck } = wp.blockEditor;
	const { decodeEntities } = wp.htmlEntities;
	const { __, sprintf } = wp.i18n;
	const domain = 'nova-core';

	const keys = {
		title: '_nova_seo_title',
		description: '_nova_seo_description',
		noindex: '_nova_seo_noindex',
		canonical: '_nova_seo_canonical',
		image: '_nova_seo_og_image',
	};

	function plain(text) {
		return decodeEntities((text || '')
			.replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, '')
			.replace(/<[^>]*>/g, ''))
			.replace(/\s+/gu, ' ')
			.trim();
	}

	function previewDescription(text) {
		const characters = Array.from(text);
		if (characters.length <= 155) {
			return text;
		}
		let prefix = characters.slice(0, 154).join('');
		if (characters[154] !== ' ' && !/\p{Script=Thai}$/u.test(prefix)) {
			prefix = prefix.replace(/ \S*$/u, '') || prefix;
		}
		return prefix.trimEnd() + '…';
	}

	function counter(value, maximum) {
		const count = Array.from(value).length;
		return el('span', {
			'aria-live': 'polite',
			style: { color: count <= maximum ? '#006b3b' : '#805500' },
		}, sprintf(__('%1$d / %2$d characters', domain), count, maximum));
	}

	function SeoPanel() {
		const { meta, postId, postTitle, excerpt, content, permalink, image } = useSelect((select) => {
			const editor = select('core/editor');
			const meta = editor.getEditedPostAttribute('meta') || {};
			return {
				meta,
				postId: editor.getCurrentPostId(),
				postTitle: editor.getEditedPostAttribute('title') || '',
				excerpt: editor.getEditedPostAttribute('excerpt') || '',
				content: editor.getEditedPostContent() || '',
				permalink: editor.getPermalink() || '',
				image: meta[keys.image] ? select('core').getMedia(meta[keys.image]) : null,
			};
		}, []);
		const { editPost } = useDispatch('core/editor');
		const set = (key, value) => editPost({ meta: { [key]: value } });
		const title = meta[keys.title] || '';
		const description = meta[keys.description] || '';
		const canonical = meta[keys.canonical] || '';
		const imageId = meta[keys.image] || 0;
		const isFront = postId > 0 && postId === config.frontId;
		const fallbackTitle = isFront
			? [config.siteName, config.tagline].filter(Boolean).join(' — ')
			: [plain(postTitle) || __('Untitled', domain), config.siteName].filter(Boolean).join(' ' + config.separator + ' ');
		const paragraph = content.match(/<p(?:\s[^>]*)?>([\s\S]*?)<\/p\s*>/i);
		const fallbackDescription = (isFront ? config.tagline : '') || plain(excerpt)
			|| plain(paragraph ? paragraph[1] : content.trim().split(/\n\s*\n/u, 1)[0]);
		const imageUrl = image?.media_details?.sizes?.thumbnail?.source_url || image?.source_url;

		return el(Panel, { name: 'nova-seo', title: __('Nova SEO', domain) },
			el(TextControl, {
				label: __('SEO title', domain),
				value: title,
				help: counter(title, 60),
				onChange: (value) => set(keys.title, value),
			}),
			el(TextareaControl, {
				label: __('Meta description', domain),
				value: description,
				help: counter(description, 155),
				onChange: (value) => set(keys.description, value),
			}),
			el(ToggleControl, {
				label: __('Discourage search engines from indexing this content', domain),
				checked: Boolean(meta[keys.noindex]),
				onChange: (value) => set(keys.noindex, value),
			}),
			el(TextControl, {
				label: __('Canonical URL', domain),
				type: 'url',
				value: canonical,
				onChange: (value) => set(keys.canonical, value),
			}),
			el('p', null, __('Open Graph image', domain)),
			imageUrl && el('img', { src: imageUrl, alt: image?.alt_text || '', style: { display: 'block', maxWidth: '100%', height: 'auto' } }),
			el(MediaUploadCheck, {},
				el(MediaUpload, {
					allowedTypes: ['image'],
					value: imageId,
					onSelect: (media) => set(keys.image, Number(media.id)),
					render: ({ open }) => el(Button, { variant: 'secondary', onClick: open },
						imageId ? __('Replace image', domain) : __('Choose image', domain)),
				}),
			),
			imageId > 0 && el(Button, { variant: 'tertiary', onClick: () => set(keys.image, 0) }, __('Remove image', domain)),
			el('div', {
				role: 'group',
				'aria-label': __('Search result preview', domain),
				style: { marginTop: '16px', padding: '12px', border: '1px solid #dcdcde', overflowWrap: 'anywhere' },
			},
				el('p', { style: { margin: '0 0 6px', color: '#3c4043', fontSize: '12px' } },
					plain(canonical) || permalink || config.homeUrl),
				el('p', { style: { margin: '0 0 6px', color: '#1a0dab', fontSize: '16px' } },
					plain(title) || fallbackTitle),
				el('p', { style: { margin: 0, color: '#3c4043' } },
					previewDescription(plain(description) || fallbackDescription)),
			),
		);
	}

	wp.plugins.registerPlugin('nova-seo', { render: SeoPanel });
})();
