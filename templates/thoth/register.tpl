{**
 * plugins/generic/thoth/register.tpl
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2003-2021 John Willinsky
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief Final Thoth registration confirmation for a publication
 *}

{assign var="uuid" value=""|uniqid|escape}
{capture assign="unknownRegisterError"}{translate key="common.unknownError"}{/capture}
<p id="register-error-{$uuid}" class="text-negative" role="alert" hidden></p>
<div id="register-{$uuid}" class="pkpWorkflow__thothRegisterModal">
  <pkp-form v-bind="components.register" @set="set" />
	<script type="text/javascript">
		(() => {
			const config = {$registerData|json_encode};
			const unknownError = {$unknownRegisterError|json_encode};
			const modalId = 'register-{$uuid}';
			const linkError = document.getElementById('register-error-{$uuid}');
			{literal}
			const form = config.components.register;
			const isLink = Boolean(form.hiddenFields.workId);
			form.customSubmit = async (values) => {
				linkError.hidden = true;
				try {
					const data = await $.ajax({
						method: 'POST',
						url: form.action,
						headers: {
							'X-Csrf-Token': pkp.currentUser.csrfToken,
							'X-Http-Method-Override': form.method,
						},
						data: {...values, disableErrorNotification: 1},
					});
					if (isLink && data.warning) {
						pkp.eventBus.$emit('notify', data.warning, 'warning');
					}
					return {data};
				} catch (response) {
					const body = response.responseJSON;
					if (isLink) {
						linkError.textContent = body?.error || unknownError;
						linkError.hidden = false;
						return {};
					}
					if ([400, 422].includes(response.status) && body && !Array.isArray(body.errors)) {
						return {validationError: body};
					}
					const message = Array.isArray(body?.errors) ? body.errors.join('\n') : '';
					pkp.eventBus.$emit('notify', message || body?.errorMessage || body?.error || unknownError, 'warning');
					return {};
				}
			};
			{/literal}
			pkp.registry.init(modalId, 'Container', config);
		})();
	</script>
</div>
