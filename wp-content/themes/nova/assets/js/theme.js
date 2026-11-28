import { store } from '@wordpress/interactivity';

const root = document.documentElement;
const scheme = matchMedia('(prefers-color-scheme: dark)');
const storageKey = 'nova-theme';

const { state } = store('nova/theme', {
  state: { isDark: false },
  actions: {
    toggleTheme() {
      const theme = state.isDark ? 'light' : 'dark';
      root.dataset.theme = theme;
      state.isDark = theme === 'dark';
      try {
        localStorage.setItem(storageKey, theme);
      } catch {
        // The choice still works for the current page.
      }
    },
  },
  callbacks: {
    watchTheme() {
      const sync = () => {
        const choice = root.dataset.theme;
        state.isDark = choice
          ? choice === 'dark'
          : scheme.matches
            || getComputedStyle(document.body).getPropertyValue('--wp--custom--color-scheme').trim() === 'dark';
      };
      const syncStorage = (event) => {
        if (event.key !== storageKey && event.key !== null) return;
        if (event.newValue === 'dark' || event.newValue === 'light') {
          root.dataset.theme = event.newValue;
        } else {
          delete root.dataset.theme;
        }
        sync();
      };
      sync();
      scheme.addEventListener('change', sync);
      window.addEventListener('storage', syncStorage);
      window.addEventListener('pageshow', sync);
      return () => {
        scheme.removeEventListener('change', sync);
        window.removeEventListener('storage', syncStorage);
        window.removeEventListener('pageshow', sync);
      };
    },
  },
});

const header = document.querySelector(
  '.wp-site-blocks:has(> .nova-front > .wp-block-post-content > .nova-hero:first-child) > .nova-header',
);
if (header) {
  let frame = 0;
  const update = () => {
    if (frame) cancelAnimationFrame(frame);
    frame = 0;
    header.classList.toggle('is-scrolled', window.scrollY >= 64);
  };
  const onScroll = () => {
    if (!frame) frame = requestAnimationFrame(update);
  };
  update();
  window.addEventListener('scroll', onScroll, { passive: true });
  window.addEventListener('pageshow', update);
  const dispose = (event) => {
    if (event.persisted) return;
    window.removeEventListener('scroll', onScroll);
    window.removeEventListener('pageshow', update);
    window.removeEventListener('pagehide', dispose);
    cancelAnimationFrame(frame);
  };
  window.addEventListener('pagehide', dispose);
}
