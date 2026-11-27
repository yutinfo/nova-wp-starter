const motion = matchMedia('(prefers-reduced-motion: reduce)');
const finePointer = matchMedia('(any-hover: hover) and (any-pointer: fine)');
const cleanups = [];

const scrollReveal = CSS.supports('animation-timeline: view()')
  && CSS.supports('animation-range: entry 0% entry 60%');

if (!scrollReveal && 'IntersectionObserver' in window) {
  const mobile = matchMedia('(width < 782px)');
  // Match the CSS reveal targets and leave section backgrounds opaque.
  const surface = ':is(.has-background, .alignfull, .nova-section-night, .nova-dark-section, .nova-hero, .nova-cta-ring)';
  const candidates = ':is(.nova-reveal, .nova-stagger > *)';
  const targets = document.querySelectorAll(
    `:is(${candidates}, ${candidates}${surface} > *):not(${surface}, .nova-stagger, .nova-marquee *)`,
  );
  const observer = new IntersectionObserver((entries) => {
    for (const { target, isIntersecting } of entries) {
      if (!isIntersecting) continue;
      target.classList.add('nova-is-visible');
      observer.unobserve(target);
    }
  });
  for (const target of targets) {
    if (mobile.matches && target.closest('.nova-hero')) continue;
    target.classList.add('nova-reveal-pending');
    observer.observe(target);
  }
  cleanups.push(() => observer.disconnect());
}

for (const card of document.querySelectorAll('.nova-spotlight')) {
  let frame = 0;
  const update = (event) => {
    if (!finePointer.matches || motion.matches || event.pointerType === 'touch') return;
    cancelAnimationFrame(frame);
    frame = requestAnimationFrame(() => {
      const bounds = card.getBoundingClientRect();
      card.style.setProperty('--mx', `${event.clientX - bounds.left}px`);
      card.style.setProperty('--my', `${event.clientY - bounds.top}px`);
    });
  };
  card.addEventListener('pointermove', update, { passive: true });
  cleanups.push(() => {
    card.removeEventListener('pointermove', update);
    cancelAnimationFrame(frame);
  });
}

for (const marquee of document.querySelectorAll('.nova-marquee')) {
  const query = marquee.classList.contains('wp-block-query');
  const list = query ? marquee.querySelector('.wp-block-post-template') : null;
  if (query && !list) continue;

  const items = [...(list ?? marquee).children];
  if (items.length < 2) continue;

  const viewport = document.createElement('div');
  viewport.className = 'nova-marquee__viewport';
  viewport.tabIndex = 0;
  const track = list ?? document.createElement('div');
  const clones = items.map((item) => {
    const clone = item.cloneNode(true);
    for (const element of [clone, ...clone.querySelectorAll('*')]) {
      element.removeAttribute('id');
      for (const { name } of [...element.attributes]) {
        if (name.startsWith('data-wp-')) element.removeAttribute(name);
      }
    }
    clone.setAttribute('aria-hidden', 'true');
    clone.inert = true;
    return clone;
  });

  const pause = document.createElement('button');
  pause.type = 'button';
  pause.className = 'nova-marquee__pause';
  pause.textContent = marquee.dataset.novaPauseLabel;
  pause.setAttribute('aria-pressed', 'false');
  const togglePause = () => {
    const paused = marquee.classList.toggle('nova-marquee--paused');
    pause.setAttribute('aria-pressed', String(paused));
  };
  const syncMotion = () => {
    if (motion.matches) {
      clones.forEach((clone) => clone.remove());
      marquee.classList.remove('nova-marquee--loop');
      return;
    }
    track.append(...clones);
    marquee.classList.add('nova-marquee--loop');
  };

  if (list) list.before(viewport);
  else {
    marquee.prepend(viewport);
    track.append(...items);
  }
  viewport.append(track);
  track.classList.add('nova-marquee__track');
  track.style.setProperty('--nova-marquee-count', items.length);
  marquee.classList.add('nova-marquee--ready');
  marquee.append(pause);
  syncMotion();

  pause.addEventListener('click', togglePause);
  motion.addEventListener('change', syncMotion);
  cleanups.push(() => {
    pause.removeEventListener('click', togglePause);
    motion.removeEventListener('change', syncMotion);
  });
}

const dispose = (event) => {
  if (event.persisted) return;
  for (const cleanup of cleanups) cleanup();
  window.removeEventListener('pagehide', dispose);
};
window.addEventListener('pagehide', dispose);
