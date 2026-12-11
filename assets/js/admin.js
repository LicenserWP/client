/* Accessible, product-scoped SDK forms. No dependencies or inline handlers. */
(function () {
	'use strict';
	if (window.licenserSdkV2Loaded) return;
	window.licenserSdkV2Loaded = true;

	function setBusy(form, busy) {
		form.setAttribute('aria-busy', String(busy));
		form.classList.toggle('is-loading', busy);
		form.querySelectorAll('button').forEach(function (button) { button.disabled = busy; });
		var betaInput = form.querySelector('[data-sdk-beta]');
		if (betaInput) betaInput.disabled = busy;
		var spinner = form.querySelector('.spinner');
		if (spinner) spinner.classList.toggle('is-active', busy);
	}

	function setState(form, state) {
		if (!state || typeof state.active !== 'boolean' || typeof state.has_key !== 'boolean') return;
		form.querySelector('[data-sdk-key-field]').hidden = state.active;
		form.querySelector('[data-sdk-activate]').hidden = state.active;
		form.querySelectorAll('[data-sdk-saved]').forEach(function (button) { button.hidden = !state.has_key; });
		var status = form.querySelector('[data-sdk-status]');
		status.textContent = state.active ? form.dataset.activeLabel : form.dataset.inactiveLabel;
		status.classList.toggle('is-active', state.active);
		var betaInput = form.querySelector('[data-sdk-beta]');
		if (betaInput && typeof state.beta_enabled === 'boolean') {
			betaInput.checked = state.beta_enabled;
		}
		var renewBanner = form.querySelector('[data-sdk-renew-banner]');
		if (renewBanner) {
			var hasRenew = typeof state.renewal_url === 'string' && /^https?:\/\//i.test(state.renewal_url);
			renewBanner.hidden = !hasRenew;
			renewBanner.classList.toggle('is-expired', state.renewal_state === 'expired');
			var renewLink = form.querySelector('[data-sdk-renew-link]');
			if (renewLink && hasRenew) renewLink.href = state.renewal_url;
			var renewText = form.querySelector('[data-sdk-renew-text]');
			if (renewText && typeof state.renewal_text === 'string') renewText.textContent = state.renewal_text;
		}
	}

	async function post(form, data) {
		var controller = new AbortController();
		var timeout = window.setTimeout(function () { controller.abort(); }, 30000);
		try {
			var response = await window.fetch(form.dataset.ajaxUrl, {
				method: 'POST', credentials: 'same-origin', redirect: 'error', body: data, signal: controller.signal
			});
			var payload = await response.json();
			if (!payload || !payload.data || typeof payload.data.message !== 'string') {
				if (payload && payload.success === true) return payload;
				throw new Error(form.dataset.failure);
			}
			return payload;
		} finally {
			window.clearTimeout(timeout);
		}
	}

	function confirmDeactivation(form) {
		var dialog = form.querySelector('dialog');
		if (!dialog || typeof dialog.showModal !== 'function') return Promise.resolve(false);
		return new Promise(function (resolve) {
			dialog.returnValue = '';
			dialog.addEventListener('close', function () { resolve(dialog.returnValue === 'confirm'); }, { once: true });
			dialog.showModal();
		});
	}

	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!target.closest) return;
		var cancel = target.closest('[data-sdk-cancel], [data-sdk-feedback-cancel]');
		var confirm = target.closest('[data-sdk-confirm]');
		if (cancel || confirm) {
			(cancel || confirm).closest('dialog').close(confirm ? 'confirm' : 'cancel');
			return;
		}
		var link = target.closest('a[data-sdk-feedback]');
		if (!link) return;
		var dialog = Array.from(document.querySelectorAll('[data-sdk-feedback-dialog]')).find(function (item) {
			return item.dataset.sdkFeedbackDialog === link.dataset.sdkFeedback;
		});
		if (!dialog || typeof dialog.showModal !== 'function') return;
		event.preventDefault();
		dialog.querySelector('[data-sdk-feedback-skip]').href = link.href;
		dialog.addEventListener('close', function () { link.focus(); }, { once: true });
		dialog.showModal();
	});

	document.addEventListener('change', async function (event) {
		var target = event.target;
		if (!target || !target.matches || !target.matches('[data-sdk-beta]')) return;
		var form = target.closest('.licenser-sdk-form');
		if (!form || form.getAttribute('aria-busy') === 'true') return;
		var output = form.querySelector('.licenser-sdk-response');
		var data = new FormData(form);
		data.set('action', 'licenser-validate_' + form.dataset.product);
		data.set('_action', 'toggle_beta');
		data.set('beta_updates', target.checked ? '1' : '0');
		setBusy(form, true);
		try {
			var payload = await post(form, data);
			setState(form, payload.data.state);
			if (payload.success !== true) {
				target.checked = !target.checked;
				output.textContent = payload.data.message || form.dataset.failure;
				output.focus();
			} else {
				output.innerHTML = payload.data.message;
			}
		} catch (error) {
			target.checked = !target.checked;
			output.textContent = form.dataset.failure;
			output.focus();
		} finally {
			setBusy(form, false);
		}
	});

	document.addEventListener('submit', async function (event) {
		var form = event.target;
		if (!form.matches('.licenser-sdk-form, [data-sdk-feedback-form]')) return;
		event.preventDefault();
		if (form.getAttribute('aria-busy') === 'true') return;
		var feedback = form.matches('[data-sdk-feedback-form]');
		var button = event.submitter;
		var action = button && button.value ? button.value : 'active';
		var output = form.querySelector(feedback ? '[data-sdk-feedback-response]' : '.licenser-sdk-response');
		if (!feedback && action === 'active') {
			var input = form.querySelector('[name="license_key"]');
			if (!input.value.trim()) {
				input.required = true;
				input.reportValidity();
				input.required = false;
				input.focus();
				return;
			}
		}
		if (!feedback && action === 'deactive') {
			form.setAttribute('aria-busy', 'true');
			var confirmed = await confirmDeactivation(form);
			form.setAttribute('aria-busy', 'false');
			if (button) button.focus();
			if (!confirmed) return;
		}
		var data = new FormData(form);
		if (!feedback) {
			data.set('action', 'licenser-validate_' + form.dataset.product);
			data.set('_action', action);
		}
		setBusy(form, true);
		try {
			var payload = await post(form, data);
			if (!feedback) setState(form, payload.data.state);
			if (payload.success !== true) {
				output.textContent = payload.data.message || form.dataset.failure;
				if (!feedback) output.focus();
			} else if (feedback) {
				window.location.assign(form.querySelector('[data-sdk-feedback-skip]').href);
			} else {
				// Only successful, administrator-only responses contain escaped server-rendered markup.
				output.innerHTML = payload.data.message;
				form.querySelector('[name="license_key"]').value = '';
			}
		} catch (error) {
			output.textContent = form.dataset.failure;
			if (!feedback) output.focus();
		} finally {
			setBusy(form, false);
		}
	});
}());
