(() => {
	'use strict';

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

		const input = form.querySelector('input[name="nova_ts"]');
		if (!(input instanceof HTMLInputElement) || input.value !== '') {
			return;
		}

		input.value = String(Date.now());
	};

	const resetTimestamp = (event) => {
		const container = event.target;
		if (!(container instanceof Element)) {
			return;
		}

		const input = container.querySelector('input[name="nova_ts"]');
		if (input instanceof HTMLInputElement) {
			input.value = '';
		}
	};

	document.addEventListener('focusin', stampForm, true);
	document.addEventListener('input', stampForm, true);
	document.addEventListener('wpcf7mailsent', resetTimestamp);
})();
