(function () {
	'use strict';

	var data = window.ConsentinelAdmin || {};
	var i18n = data.i18n || {};

	// First-party action feedback is rendered as compact, dismissible toasts
	// instead of a persistent wp-admin notice bar. Third-party notices are
	// removed only on the Consentinel screen in class-admin.php.
	document.querySelectorAll('.cg-toast__close').forEach(function (button) {
		button.addEventListener('click', function () {
			var toast = button.closest('.cg-toast');
			if (toast) toast.remove();
		});
	});

	// Instant-save toggle switches (saved over admin-ajax, no page reload).
	document.querySelectorAll('.cg-admin .cg-toggle__input[data-cg-toggle]').forEach(function (input) {
		var status = input.closest('td') ? input.closest('td').querySelector('.cg-toggle__status') : null;

		function setStatus(text, state) {
			if (!status) return;
			status.textContent = text || '';
			status.className = 'cg-toggle__status' + (state ? ' is-' + state : '');
		}

		input.addEventListener('change', function () {
			var key = input.getAttribute('data-cg-toggle');
			var desired = input.checked;
			input.disabled = true;
			setStatus(i18n.saving || 'Saving…', 'saving');

			var body = new URLSearchParams();
			body.set('action', 'consentinel_toggle');
			body.set('nonce', data.nonce || '');
			body.set('key', key);
			body.set('value', desired ? '1' : '0');

			fetch(window.ajaxurl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			})
				.then(function (r) { return r.json(); })
				.then(function (res) {
					input.disabled = false;
					if (res && res.success && res.data && res.data.value === desired) {
						setStatus(i18n.saved || 'Saved', 'saved');
						setTimeout(function () { setStatus('', ''); }, 2000);
					} else {
						revert();
					}
				})
				.catch(revert);

			function revert() {
				input.disabled = false;
				input.checked = !desired; // roll back the visual state
				setStatus(i18n.error || 'Save failed', 'error');
			}
		});
	});
})();
