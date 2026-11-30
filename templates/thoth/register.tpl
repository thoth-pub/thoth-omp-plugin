{**
 * plugins/generic/thoth/register.tpl
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2003-2021 John Willinsky
 * Copyright (c) 2024-2025 Lepidus Tecnologia
 * Copyright (c) 2024-2025 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief Final Thoth registration confirmation for a publication
 *}

{assign var="uuid" value=""|uniqid|escape}
<div id="register-{$uuid}" class="pkpWorkflow__thothRegisterModal">
  <thoth-register-form v-bind="components.register" @set="set" />
	<script type="text/javascript">
		{literal}
		if (!pkp.Vue.component('ThothRegisterForm')) {
			const form = pkp.controllers.Container.components.PkpForm;
			pkp.Vue.component('ThothRegisterForm', {
				extends: form,
				computed: {
					submitValues() {
						return {...form.computed.submitValues.call(this), disableErrorNotification: 1};
					},
				},
				methods: {
					error(response) {
						const errors = response.responseJSON && response.responseJSON.errors;
						if (Array.isArray(errors) && errors.length) {
							pkp.eventBus.$emit('notify', errors.join('\n'), 'warning');
							return;
						}
						form.methods.error.call(this, response);
					},
				},
			});
		}
		{/literal}
		pkp.registry.init('register-{$uuid}', 'Container', {$registerData|json_encode});
	</script>
</div>