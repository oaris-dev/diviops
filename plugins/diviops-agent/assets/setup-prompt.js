(function () {
	'use strict';
	const button = document.getElementById('diviops-copy-setup');
	const prompt = document.getElementById('diviops-setup-prompt');
	const status = document.getElementById('diviops-copy-status');
	if (!button || !prompt || !status) return;
	function fitPrompt() {
		prompt.style.height = 'auto';
		prompt.style.height = (prompt.scrollHeight + prompt.offsetHeight - prompt.clientHeight) + 'px';
	}
	fitPrompt();
	if (window.ResizeObserver) {
		new ResizeObserver(fitPrompt).observe(prompt.parentElement);
	} else {
		window.addEventListener('resize', fitPrompt);
	}
	button.disabled = false;
	button.addEventListener('click', async () => {
		status.textContent = '';
		try {
			await navigator.clipboard.writeText(prompt.value);
			status.textContent = button.dataset.copied;
		} catch {
			prompt.focus();
			prompt.select();
			status.textContent = button.dataset.manual;
		}
	});
})();
