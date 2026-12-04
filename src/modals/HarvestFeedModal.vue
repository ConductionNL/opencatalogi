<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<NcModal
		:name="heading"
		labelId="harvest-feed-modal"
		data-testid="harvest-feed-modal"
		@close="$emit('close')">
		<form class="harvest-feed-modal" @submit.prevent="save">
			<h2 id="harvest-feed-modal" class="harvest-feed-modal__heading">
				{{ heading }}
			</h2>

			<NcNoteCard
				v-if="error"
				type="error"
				data-testid="harvest-feed-modal-error">
				{{ error }}
			</NcNoteCard>

			<NcSelect
				:modelValue="typeOption"
				:options="typeOptions"
				label="label"
				:clearable="false"
				:inputLabel="t('opencatalogi', 'Type')"
				data-testid="harvest-feed-type"
				@update:modelValue="form.type = $event ? $event.id : null" />
			<p
				v-if="fieldErrors.type"
				class="harvest-feed-modal__field-error"
				data-testid="harvest-feed-type-error">
				{{ fieldErrors.type }}
			</p>

			<NcTextField
				:modelValue="form.title"
				:label="t('opencatalogi', 'Name')"
				:error="Boolean(fieldErrors.title)"
				:helperText="fieldErrors.title || ''"
				data-testid="harvest-feed-title"
				@update:modelValue="form.title = $event" />

			<NcTextField
				:modelValue="form.sourceUrl"
				type="url"
				:label="t('opencatalogi', 'Source URL')"
				:error="Boolean(fieldErrors.sourceUrl)"
				:helperText="
					fieldErrors.sourceUrl
					|| t(
						'opencatalogi',
						'The address of the catalogue the feed reads.',
					)
				"
				data-testid="harvest-feed-source-url"
				@update:modelValue="form.sourceUrl = $event" />

			<NcTextField
				v-if="takesSlug"
				:modelValue="form.sourceSlug"
				:label="t('opencatalogi', 'Or an integriq source')"
				:error="Boolean(fieldErrors.sourceSlug)"
				:helperText="
					fieldErrors.sourceSlug
					|| t(
						'opencatalogi',
						'The slug of an integriq source that answers with the catalogue. Used only when the source URL is empty.',
					)
				"
				data-testid="harvest-feed-source-slug"
				@update:modelValue="form.sourceSlug = $event" />

			<template v-for="field in typeFields" :key="field.key">
				<NcSelect
					v-if="field.kind === 'enum'"
					:modelValue="form.extraConfig[field.key] || null"
					:options="field.options"
					:inputLabel="t('opencatalogi', field.title)"
					:data-testid="'harvest-feed-config-' + field.key"
					@update:modelValue="setExtra(field.key, $event)" />
				<div
					v-else-if="field.kind === 'boolean'"
					:data-testid="'harvest-feed-config-' + field.key">
					<NcCheckboxRadioSwitch
						type="switch"
						:modelValue="switchValue(field)"
						@update:modelValue="setExtra(field.key, $event)">
						{{ t('opencatalogi', field.title) }}
					</NcCheckboxRadioSwitch>
					<p v-if="configHelp(field)" class="helper">
						{{ configHelp(field) }}
					</p>
				</div>
				<NcTextField
					v-else
					:type="field.kind === 'integer' ? 'number' : 'text'"
					:modelValue="form.extraConfig[field.key] || ''"
					:label="t('opencatalogi', field.title)"
					:error="Boolean(fieldErrors[field.key])"
					:helperText="fieldErrors[field.key] || configHelp(field)"
					:data-testid="'harvest-feed-config-' + field.key"
					@update:modelValue="setExtra(field.key, $event)" />
			</template>

			<NcSelect
				:modelValue="catalogOption"
				:options="catalogOptions"
				label="label"
				:inputLabel="t('opencatalogi', 'Catalogue')"
				data-testid="harvest-feed-catalogue"
				@update:modelValue="pickCatalog" />
			<p
				v-if="fieldErrors.targetCatalog"
				class="harvest-feed-modal__field-error"
				data-testid="harvest-feed-catalogue-error">
				{{ fieldErrors.targetCatalog }}
			</p>

			<NcSelect
				:modelValue="schemaOption"
				:options="schemaChoices"
				label="label"
				:disabled="!form.targetCatalog"
				:inputLabel="t('opencatalogi', 'Schema')"
				data-testid="harvest-feed-schema"
				@update:modelValue="form.targetSchema = $event ? $event.id : null" />
			<p
				v-if="fieldErrors.targetSchema"
				class="harvest-feed-modal__field-error"
				data-testid="harvest-feed-schema-error">
				{{ fieldErrors.targetSchema }}
			</p>

			<NcSelect
				:modelValue="mappingOption"
				:options="mappingOptions"
				label="label"
				:inputLabel="t('opencatalogi', 'Mapping')"
				data-testid="harvest-feed-mapping"
				@update:modelValue="form.mappingId = $event ? $event.id : null" />
			<p
				v-if="fieldErrors.mappingId"
				class="harvest-feed-modal__field-error"
				data-testid="harvest-feed-mapping-error">
				{{ fieldErrors.mappingId }}
			</p>

			<NcTextField
				:modelValue="form.schedule"
				:label="t('opencatalogi', 'Schedule')"
				:error="Boolean(fieldErrors.schedule)"
				:helperText="
					fieldErrors.schedule
					|| t(
						'opencatalogi',
						'A cron expression, such as 15 3 * * * for every night at 03:15. Leave it empty to run the feed only by hand.',
					)
				"
				data-testid="harvest-feed-schedule"
				@update:modelValue="form.schedule = $event" />

			<NcSelect
				:modelValue="runAsOption"
				:options="runAsOptions"
				label="label"
				:clearable="false"
				:filterable="false"
				:inputLabel="t('opencatalogi', 'Run as')"
				data-testid="harvest-feed-run-as"
				@search="searchUsers"
				@update:modelValue="form.runAs = $event ? $event.id : null" />
			<p class="harvest-feed-modal__hint">
				{{
					fieldErrors.runAs
					|| t(
						'opencatalogi',
						'The account the harvest writes as. It is you unless you pick another.',
					)
				}}
			</p>

			<HarvestConflictPolicy
				:policy="form.conflictPolicy"
				:overrides="form.conflictOverrides"
				:foreign="form.conflictRulesForeign"
				:policyError="fieldErrors.conflictPolicy || ''"
				:overridesError="fieldErrors.conflictOverrides || ''"
				@update:policy="form.conflictPolicy = $event"
				@update:overrides="form.conflictOverrides = $event" />

			<div class="harvest-feed-modal__actions">
				<NcButton
					variant="tertiary"
					data-testid="harvest-feed-cancel"
					@click="$emit('close')">
					{{ t('opencatalogi', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					type="submit"
					:disabled="saving"
					data-testid="harvest-feed-save">
					{{ t('opencatalogi', 'Save') }}
				</NcButton>
			</div>
		</form>
	</NcModal>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcModal,
	NcNoteCard,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
import HarvestConflictPolicy from '../components/harvest/HarvestConflictPolicy.vue'
import {
	DEFAULT_TYPE,
	feedForm,
	feedPayload,
	refusedField,
	schemaOptions,
	typeConfigFields,
	typeTakesSlug,
} from '../services/harvestFeedForm.js'

const FEEDS = '/apps/opencatalogi/api/harvest/feeds'

/**
 * The harvest feed form: type, name, source URL or integriq slug, catalogue,
 * schema, mapping, schedule and the account the run writes as. A refusal of
 * the service or of OpenRegister is shown on the field it names. The conflict
 * policy and its per-reason overrides are HarvestConflictPolicy.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
 */
export default {
	name: 'HarvestFeedModal',
	components: {
		HarvestConflictPolicy,
		NcButton,
		NcCheckboxRadioSwitch,
		NcModal,
		NcNoteCard,
		NcSelect,
		NcTextField,
	},

	props: {
		/** The feed to edit; null for a new one. */
		feed: {
			type: Object,
			default: null,
		},
	},

	emits: ['close', 'saved'],

	data() {
		const user = getCurrentUser()
		return {
			me: user ? { id: user.uid, name: user.displayName || user.uid } : null,
			form: feedForm(this.feed, user?.uid ?? null),
			types: [],
			catalogs: [],
			schemas: [],
			mappings: [],
			users: [],
			fieldErrors: {},
			error: '',
			saving: false,
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		heading() {
			return this.feed
				? this.t('opencatalogi', 'Edit harvest feed')
				: this.t('opencatalogi', 'New harvest feed')
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		typeOptions() {
			const offered = this.types.map((type) => ({
				id: type.type,
				label: type.displayName || type.type,
			}))
			if (!offered.some((option) => option.id === this.form.type)) {
				offered.unshift({
					id: this.form.type || DEFAULT_TYPE,
					label: this.form.type || DEFAULT_TYPE,
				})
			}
			return offered
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		typeOption() {
			return (
				this.typeOptions.find((option) => option.id === this.form.type)
				?? null
			)
		},

		/**
		 * The selected type as OpenRegister lists it.
		 *
		 * @return {object|null} The type.
		 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
		 */
		selectedType() {
			return this.types.find((type) => type.type === this.form.type) ?? null
		},

		/** @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3 */
		typeFields() {
			return typeConfigFields(this.selectedType)
		},

		/**
		 * Whether the selected type also reads from an integriq source. Before
		 * the types are read, the field is shown when the feed already has a slug.
		 *
		 * @return {boolean} True to show the field.
		 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
		 */
		takesSlug() {
			return this.selectedType
				? typeTakesSlug(this.selectedType)
				: this.form.type === DEFAULT_TYPE || this.form.sourceSlug !== ''
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		catalogOptions() {
			return this.catalogs.map((catalog) => ({
				id: String(catalog.id),
				label: catalog.title || catalog.slug || String(catalog.id),
			}))
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		catalogOption() {
			return (
				this.catalogOptions.find(
					(option) => option.id === String(this.form.targetCatalog),
				) ?? null
			)
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		schemaChoices() {
			const catalog =
				this.catalogs.find(
					(candidate) =>
						String(candidate.id) === String(this.form.targetCatalog),
				) ?? null
			return schemaOptions(catalog, this.schemas)
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		schemaOption() {
			return (
				this.schemaChoices.find(
					(option) => option.id === this.form.targetSchema,
				) ?? null
			)
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		mappingOptions() {
			return this.mappings.map((mapping) => ({
				id: String(mapping.id),
				label: mapping.name || mapping.slug || String(mapping.id),
			}))
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		mappingOption() {
			return (
				this.mappingOptions.find(
					(option) => option.id === this.form.mappingId,
				) ?? null
			)
		},

		/**
		 * The accounts Run as offers: the administrator first, visibly
		 * marked, then the accounts a search found.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
		 */
		runAsOptions() {
			const options = []
			if (this.me) {
				options.push({
					id: this.me.id,
					label: this.t('opencatalogi', '{name} (you)', {
						name: this.me.name,
					}),
				})
			}
			for (const user of this.users) {
				if (!options.some((option) => option.id === user.id)) {
					options.push({ id: user.id, label: user.name })
				}
			}
			if (
				this.form.runAs
				&& !options.some((option) => option.id === this.form.runAs)
			) {
				options.push({ id: this.form.runAs, label: this.form.runAs })
			}
			return options
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2 */
		runAsOption() {
			return (
				this.runAsOptions.find((option) => option.id === this.form.runAs)
				?? null
			)
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * Read what the pickers offer: this app's source types, the
		 * catalogues, OpenRegister's schemas and mappings.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
		 */
		async load() {
			const read = (url, params = {}) =>
				axios
					.get(url, { params })
					.then(({ data }) =>
						Array.isArray(data?.results)
							? data.results
							: Array.isArray(data)
								? data
								: [],
					)
					.catch(() => null)
			const [types, catalogs, schemas, mappings] = await Promise.all([
				read(generateUrl('/apps/openregister/api/sources/types')),
				read(generateUrl('/apps/opencatalogi/api/catalogi'), {
					_limit: 100,
				}),
				read(generateUrl('/apps/openregister/api/schemas'), { _limit: 500 }),
				read(generateUrl('/apps/openregister/api/mappings'), {
					_limit: 500,
				}),
			])
			this.types = (types ?? []).filter(
				(type) => type?.application === 'opencatalogi',
			)
			this.catalogs = catalogs ?? []
			this.schemas = schemas ?? []
			this.mappings = mappings ?? []
			if (catalogs === null || mappings === null) {
				this.error = this.t(
					'opencatalogi',
					'Not every list could be loaded. Close the form and try again.',
				)
			}
		},

		/**
		 * Pick a catalogue; a schema of another catalogue is cleared.
		 *
		 * @param {{id: string}|null} option The catalogue picked.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
		 */
		pickCatalog(option) {
			this.form.targetCatalog = option ? option.id : null
			if (
				!this.schemaChoices.some(
					(schema) => schema.id === this.form.targetSchema,
				)
			) {
				this.form.targetSchema =
					this.schemaChoices.length === 1 ? this.schemaChoices[0].id : null
			}
		},

		/**
		 * Change one of the type's own config fields.
		 *
		 * @param {string} key The config key.
		 * @param {string|null} value The text or the option picked.
		 * @return {void}
		 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
		 */
		setExtra(key, value) {
			this.form.extraConfig = { ...this.form.extraConfig, [key]: value ?? '' }
		},

		/**
		 * A switch field's state: as stored, else the schema's default.
		 *
		 * @param {object} field The type's config field.
		 * @return {boolean} Whether it is on.
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
		 */
		switchValue(field) {
			const value = this.form.extraConfig[field.key]
			return typeof value === 'boolean' ? value : field.default === true
		},

		/**
		 * The type's own config field a refusal names, bare or under `config`.
		 *
		 * @param {string|null|undefined} name The field the refusal names.
		 * @return {string|null} The config key, or null.
		 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
		 */
		typeFieldNamed(name) {
			const bare = String(name ?? '').replace(/^config[./]/, '')
			return this.typeFields.some((field) => field.key === bare) ? bare : null
		},

		/**
		 * The help under a type's config field: its refusal, else the schema's description.
		 *
		 * @param {object} field The field.
		 * @return {string} The help.
		 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
		 */
		configHelp(field) {
			const list =
				field.kind === 'list'
					? this.t('opencatalogi', 'Separate several with commas.')
					: ''
			return [field.description, list].filter(Boolean).join(' ')
		},

		/**
		 * Search the accounts Run as can pick.
		 *
		 * @param {string} search What the administrator typed.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
		 */
		async searchUsers(search) {
			const term = String(search ?? '').trim()
			if (term === '') {
				return
			}
			try {
				const { data } = await axios.get(
					generateOcsUrl('cloud/users/details'),
					{ params: { search: term, limit: 20 } },
				)
				const found = data?.ocs?.data?.users ?? {}
				this.users = Object.values(found).map((user) => ({
					id: user.id,
					name: user.displayname || user.id,
				}))
			} catch {
				this.users = []
			}
		},

		/**
		 * Save the feed, and show a refusal on the field it names.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
		 */
		async save() {
			if (this.saving) {
				return
			}
			this.saving = true
			this.fieldErrors = {}
			this.error = ''
			const body = feedPayload(this.form, this.feed, this.typeFields)
			try {
				const { data } = this.feed
					? await axios.put(
							generateUrl(FEEDS + '/{id}', { id: this.feed.id }),
							body,
						)
					: await axios.post(generateUrl(FEEDS), body)
				this.$emit('saved', data)
			} catch (e) {
				const refusal = e?.response?.data ?? {}
				const message =
					refusal.error
					|| refusal.message
					|| this.t(
						'opencatalogi',
						'The feed could not be saved. Try again.',
					)
				const field =
					refusedField(refusal.field) || this.typeFieldNamed(refusal.field)
				if (field) {
					this.fieldErrors = { [field]: message }
				} else {
					this.error = message
				}
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.harvest-feed-modal {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 16px 20px;
}

.harvest-feed-modal__heading {
	margin: 0;
}

.harvest-feed-modal__hint {
	color: var(--color-text-maxcontrast);
	margin: -4px 0 0;
}

.harvest-feed-modal__field-error {
	color: var(--color-error-text);
	margin: -4px 0 0;
}

.harvest-feed-modal__actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
}
</style>
