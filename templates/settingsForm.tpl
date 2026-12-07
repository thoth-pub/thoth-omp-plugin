{**
 * plugins/generic/thoth/settingsForm.tpl
 *
 * Copyright (c) 2014-2020 Simon Fraser University
 * Copyright (c) 2003-2020 John Willinsky
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Thoth plugin settings
 *
 *}

<script>
	$(function() {ldelim}
		$('#thothSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form
    class="pkp_form"
    id="thothSettingsForm"
    method="post"
    action="{url router=$smarty.const.ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}"
>
	{csrf}

	{include file="common/formErrors.tpl"}

	{fbvFormArea id="thothSettings"}
		{fbvFormSection title="plugins.generic.thoth.settings.token"}
			{fbvElement type="text" password="true" autocomplete="new-password" id="token" label="plugins.generic.thoth.settings.token" required=!$hasSavedThothToken size=$fbvStyles.size.MEDIUM}
			{if $hasSavedThothToken}
				<p>{translate key="plugins.generic.thoth.settings.savedToken"}</p>
			{/if}
		{/fbvFormSection}

		{fbvFormSection list="true" title="plugins.generic.thoth.settings.customThothApi"}
			{fbvElement type="checkbox" id="customThothApi" label="plugins.generic.thoth.settings.customThothApi.description" checked=$customThothApi}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.thoth.settings.customThothApiUrl"}
			{fbvElement type="text" id="customThothApiUrl" label="plugins.generic.thoth.settings.customThothApiUrl" value=$customThothApiUrl size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons}

	<p><span class="formRequired">{translate key="common.requiredField"}</span></p>
</form>
