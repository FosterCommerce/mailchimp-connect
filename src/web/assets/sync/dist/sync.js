document.addEventListener('click', (event) => {
	const button = event.target.closest('.mailchimp-connect-sync');
	if (!button) {
		return;
	}

	button.disabled = true;
	button.classList.add('loading');
	Craft.sendActionRequest('POST', 'mailchimp-connect/edit-screens/sync', {data: {elementId: button.dataset.elementId, siteId: button.dataset.siteId}})
		.then((response) => Craft.cp.displaySuccess(response.data.message))
		.catch(({response}) => Craft.cp.displayError(response?.data?.message))
		.finally(() => {
			button.disabled = false;
			button.classList.remove('loading');
		});
});
