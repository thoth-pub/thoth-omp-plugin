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
            versionId: {type: Number, required: true},
            versionUrl: {type: String, required: true},
          },
          data() {
            return {refreshingVersion: false, versionRequest: 0};
          },
          computed: {
            submitValues() {
              return {
                ...form.computed.submitValues.call(this),
                ...(this.linkTarget.workId ? this.linkTarget : {publicationId: this.versionId}),
                disableErrorNotification: 1,
              };
            },
          },
          methods: {
            fieldChanged(name, prop, value, localeKey) {
              if (this.isSaving && !this.refreshingVersion) {
                return;
              }
              form.methods.fieldChanged.call(this, name, prop, value, localeKey);
              if (name === 'publicationId' && value) {
                this.refreshVersion(value);
              }
            },
            async refreshVersion(publicationId) {
              const request = ++this.versionRequest;
              this.refreshingVersion = this.isSaving = publicationId !== this.versionId;
              if (!this.refreshingVersion) {
                return;
              }
              document.getElementById(this.linkErrorId).hidden = true;
              try {
                const {status, content} = await $.getJSON(this.versionUrl, {publicationId, formConfig: 1});
                if (request !== this.versionRequest) {
                  return;
                }
                if (!status || !content || !content.fields) {
                  throw new Error();
                }
                for (const field of content.fields) {
                  if (['thothImprintId', 'thothWorkType'].includes(field.name)) {
                    const previous = this.fields.find(({name}) => name === field.name);
                    if (previous && field.options.some(({value}) => value === previous.value)) {
                      field.value = previous.value;
                    }
                  }
                }
                this.$emit('set', this.id, content);
              } catch (error) {
                if (request === this.versionRequest) {
                  form.methods.fieldChanged.call(this, 'publicationId', 'value', null);
                  this.$emit('set', this.id, {errors: {...this.errors, publicationId: [this.__('common.unknownError')]}});
                }
              } finally {
                if (request === this.versionRequest) {
                  this.refreshingVersion = this.isSaving = false;
                }
              }
            },
            submit() {
              const selected = this.fields.find(({name}) => name === 'publicationId');
              if (this.isSaving || (selected && selected.value !== this.versionId)) {
                return;
              }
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
