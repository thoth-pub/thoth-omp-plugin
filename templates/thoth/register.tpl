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
<p id="register-error-{$uuid}" class="pkpFormField__error" role="alert" hidden></p>
<div id="register-{$uuid}" class="pkpWorkflow__thothRegisterModal">
  <thoth-register-form v-bind="components.register" @set="set" />
  <script type="text/javascript">
    (() => {
      const config = {$registerData|json_encode};
      const containerId = 'register-{$uuid}';
      config.components.register.linkErrorId = 'register-error-{$uuid}';
      {literal}
      if (!pkp.Vue.component('ThothRegisterForm')) {
        const form = pkp.controllers.Container.components.PkpForm;
        pkp.Vue.component('ThothRegisterForm', {
          extends: form,
          props: {
            linkTarget: {type: [Array, Object], required: true},
            linkErrorId: {type: String, required: true},
          },
          computed: {
            submitValues() {
              return {
                ...form.computed.submitValues.call(this),
                ...this.linkTarget,
                disableErrorNotification: 1,
              };
            },
          },
          methods: {
            submit() {
              if (this.linkTarget.workId) {
                document.getElementById(this.linkErrorId).hidden = true;
              }
              return form.methods.submit.apply(this, arguments);
            },
            success(data) {
              if (this.linkTarget.workId && data.warning) {
                pkp.eventBus.$emit('notify', data.warning, 'warning');
              }
              return form.methods.success.apply(this, arguments);
            },
            error(response) {
              if (this.linkTarget.workId) {
                const message = document.getElementById(this.linkErrorId);
                if (message) {
                  message.textContent = (response.responseJSON || {}).errorMessage || this.__('common.unknownError');
                  message.hidden = false;
                }
                return;
              }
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
      pkp.registry.init(containerId, 'Container', config);
      {/literal}
    })();
  </script>
</div>
