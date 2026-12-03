<template>
	<p v-if="error" class="text-negative" role="alert">{{ error }}</p>
	<fieldset :disabled="isBusy">
		<PkpForm v-bind="form" :can-submit="canSubmit" @set="updateForm" />
	</fieldset>
</template>

<script setup>
import {computed, ref} from 'vue';

const props = defineProps({
	initialForm: {type: Object, required: true},
	versionUrl: {type: String, required: true},
});

const {useLocalize} = pkp.modules.useLocalize;
const {t} = useLocalize();
const {useForm} = pkp.modules.useForm;
const {form, set, setValue} = useForm(props.initialForm, {customSubmit: submit});
const isBusy = ref(false);
const error = ref('');
const versionField = computed(() => form.value.fields.find(({name}) => name === 'publicationId'));
const validatedVersion = ref(versionField.value?.value);
const canSubmit = computed(() => !isBusy.value && (
	!versionField.value || versionField.value.value === validatedVersion.value
));

async function updateForm(id, data) {
	set(id, data);
	const publicationId = versionField.value?.value;
	if (!publicationId || isBusy.value) {
		return;
	}
	error.value = '';
	if (publicationId === validatedVersion.value) {
		return;
	}

	isBusy.value = true;
	try {
		const {status, content} = await $.getJSON(props.versionUrl, {publicationId, formConfig: 1});
		if (!status || !content?.fields) {
			throw new Error();
		}
		for (const field of content.fields) {
			if (['thothImprintId', 'thothWorkType'].includes(field.name)) {
				const previousValue = form.value.fields.find(({name}) => name === field.name)?.value;
				if (field.options.some(({value}) => value === previousValue)) {
					field.value = previousValue;
				}
			}
		}
		validatedVersion.value = publicationId;
		set(id, content);
	} catch {
		setValue('publicationId', null);
		set(id, {errors: {...form.value.errors, publicationId: [t('common.unknownError')]}});
	} finally {
		isBusy.value = false;
	}
}

async function submit(values) {
	const isLink = Boolean(form.value.hiddenFields.workId);
	isBusy.value = true;
	error.value = '';
	try {
		const data = await $.ajax({
			method: 'POST',
			url: form.value.action,
			headers: {
				'X-Csrf-Token': pkp.currentUser.csrfToken,
				'X-Http-Method-Override': form.value.method,
			},
			data: {...values, disableErrorNotification: 1},
		});
		if (isLink && data.warning) {
			pkp.eventBus.$emit('notify', data.warning, 'warning');
		}
		return {data};
	} catch (response) {
		const body = response.responseJSON;
		const unknownError = t('common.unknownError');
		if (isLink) {
			error.value = body?.error || unknownError;
			return {};
		}
		if ([400, 422].includes(response.status) && body && !Array.isArray(body.errors)) {
			return {validationError: body};
		}
		const message = Array.isArray(body?.errors) ? body.errors.join('\n') : '';
		pkp.eventBus.$emit('notify', message || body?.errorMessage || body?.error || unknownError, 'warning');
		return {};
	} finally {
		isBusy.value = false;
	}
}
</script>
