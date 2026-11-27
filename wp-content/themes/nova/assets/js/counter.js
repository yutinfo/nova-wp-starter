import { getElement, store } from '@wordpress/interactivity';

const motion = matchMedia('(prefers-reduced-motion: reduce)');
const thaiDigits = '๐๑๒๓๔๕๖๗๘๙';
const number = /[0-9๐-๙]+(?:,[0-9๐-๙]{3})*(?:\.[0-9๐-๙]+)?/u;
const played = new WeakSet();

store('nova/counter', {
  callbacks: {
    countWhenVisible() {
      const { ref } = getElement();
      if (!ref || motion.matches || !('IntersectionObserver' in window) || played.has(ref)) return;

      const walker = document.createTreeWalker(ref, NodeFilter.SHOW_TEXT);
      let node = walker.nextNode();
      let match = node?.data.match(number);
      while (node && !match) {
        node = walker.nextNode();
        match = node?.data.match(number);
      }
      if (!node || !match) return;

      const original = node.data;
      const [digits] = match;
      const end = match.index + digits.length;
      const normalized = digits.replace(/[๐-๙]/gu, (digit) => thaiDigits.indexOf(digit)).replaceAll(',', '');
      const value = Number(normalized);
      if (!Number.isFinite(value) || value === 0) return;

      const decimals = Math.min(20, normalized.split('.')[1]?.length ?? 0);
      const format = new Intl.NumberFormat(/[๐-๙]/u.test(digits) ? 'th-TH-u-nu-thai' : 'en', {
        useGrouping: digits.includes(','),
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
      });

      let frame = 0;
      const finish = () => {
        cancelAnimationFrame(frame);
        node.data = original;
      };
      const observer = new IntersectionObserver((entries) => {
        if (motion.matches || !entries.some((entry) => entry.intersectionRatio >= 0.4)) return;

        observer.disconnect();
        played.add(ref);
        const start = performance.now();
        const step = (now) => {
          const progress = Math.min(1, (now - start) / 1200);
          if (motion.matches || progress === 1) {
            finish();
            return;
          }
          const count = value * (1 - (1 - progress) ** 3);
          node.data = original.slice(0, match.index) + format.format(count) + original.slice(end);
          frame = requestAnimationFrame(step);
        };
        frame = requestAnimationFrame(step);
      }, { threshold: 0.4 });

      observer.observe(ref);
      return () => {
        observer.disconnect();
        finish();
      };
    },
  },
});
