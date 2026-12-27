(() => {
	'use strict';

	const startTimes = new WeakMap();

	const stampForm = (event) => {
		const target = event.target;
		if (!(target instanceof Element)) {
			return;
		}

		if (target.getAttribute('name') === 'nova_hp_url') {
			return;
		}

		const form = target.closest('.wpcf7-form');
		if (!form) {
			return;
		}

		if (!startTimes.has(form)) {
			startTimes.set(form, performance.now());
		}

		const input = form.querySelector('input[name="nova_ts"]');
		if (input instanceof HTMLInputElement && input.value === '') {
			input.value = String(Date.now());
		}
	};

	const stampElapsed = (event) => {
		const target = event.target;
		if (!(target instanceof Element)) {
			return;
		}

		const form = target.matches('.wpcf7-form') ? target : target.closest('.wpcf7-form');
		if (!form) {
			return;
		}

		const start = startTimes.get(form);
		if (typeof start !== 'number') {
			return;
		}

		const input = form.querySelector('input[name="nova_elapsed"]');
		if (input instanceof HTMLInputElement) {
			input.value = String(Math.round(performance.now() - start));
		}
	};

	const resetTimestamp = (event) => {
		const container = event.target;
		if (!(container instanceof Element)) {
			return;
		}

		const form = container.matches('.wpcf7-form')
			? container
			: container.querySelector('.wpcf7-form');
		if (form) {
			startTimes.delete(form);
		}

		const tsInput = container.querySelector('input[name="nova_ts"]');
		if (tsInput instanceof HTMLInputElement) {
			tsInput.value = '';
		}

		const elapsedInput = container.querySelector('input[name="nova_elapsed"]');
		if (elapsedInput instanceof HTMLInputElement) {
			elapsedInput.value = '';
		}
	};

	document.addEventListener('focusin', stampForm, true);
	document.addEventListener('input', stampForm, true);
	document.addEventListener('submit', stampElapsed, true);
	document.addEventListener('wpcf7mailsent', resetTimestamp);
})();
