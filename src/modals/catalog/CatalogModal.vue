<script setup>
import { useIsAdmin } from '../../composables/useIsAdmin.js'
import { navigationStore, objectStore } from '../../store/store.js'

const { isAdmin } = useIsAdmin()
</script>

<template>
	<NcModal
		v-if="navigationStore.modal === 'catalog'"
		ref="modalRef"
		:name="
			isEdit
				? t('opencatalogi', 'Catalog edit')
				: t('opencatalogi', 'Add Catalog')
		"
		:labelId="isEdit ? 'editCatalogModal' : 'addCatalogModal'"
		@close="closeModal">
		<div class="modal__content">
			<div
				v-if="
					objectStore.getState('catalog').success !== null
					|| objectStore.getState('catalog').error
				">
				<NcNoteCard
					v-if="objectStore.getState('catalog').success"
					type="success">
					<p>
						{{
							isEdit
								? t('opencatalogi', 'Catalog successfully edited')
								: t('opencatalogi', 'Catalog successfully added')
						}}
					</p>
				</NcNoteCard>
				<NcNoteCard
					v-if="!objectStore.getState('catalog').success"
					type="error">
					<p>
						{{
							isEdit
								? t(
										'opencatalogi',
										'Something went wrong while editing the catalog',
									)
								: t(
										'opencatalogi',
										'Something went wrong while adding the catalog',
									)
						}}
					</p>
				</NcNoteCard>
				<NcNoteCard
					v-if="objectStore.getState('catalog').error"
					type="error">
					<p>{{ objectStore.getState('catalog').error }}</p>
				</NcNoteCard>
			</div>
			<div
				v-if="
					objectStore.getState('catalog').success === null
					&& !objectStore.isLoading('catalog')
				"
				class="form-group">
				<NcTextField
					v-model="catalogi.title"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Title*')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['title']"
					:helperText="inputValidation.fieldErrors?.['title']?.[0]" />
				<NcTextField
					v-model="catalogi.summary"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Summary')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['summary']"
					:helperText="inputValidation.fieldErrors?.['summary']?.[0]" />
				<NcTextField
					v-model="catalogi.description"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Description')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['description']"
					:helperText="
						inputValidation.fieldErrors?.['description']?.[0]
					" />
				<NcTextField
					v-model="catalogi.slug"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Slug*')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['slug']"
					:helperText="
						inputValidation.fieldErrors?.['slug']?.[0]
						|| t(
							'opencatalogi',
							'URL-friendly identifier (e.g., publications, datasets)',
						)
					"
					:placeholder="t('opencatalogi', 'publications')" />
				<NcCheckboxRadioSwitch
					v-model="catalogi.listed"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Publicly available')">
					{{ t('opencatalogi', 'Publicly available') }}
				</NcCheckboxRadioSwitch>
				<NcSelect
					v-model="selectedOrganization"
					:options="organizationOptions"
					:inputLabel="t('opencatalogi', 'Organization')"
					:disabled="objectStore.isLoading('catalog')" />
				<NcSelect
					v-model="selectedRegisters"
					:options="registerOptions"
					:inputLabel="t('opencatalogi', 'Registers*')"
					:disabled="objectStore.isLoading('catalog')"
					multiple />
				<NcSelect
					v-model="selectedSchemas"
					:options="schemaOptions"
					:inputLabel="t('opencatalogi', 'Schemas*')"
					:disabled="objectStore.isLoading('catalog')"
					:keepOpen="true"
					multiple />
				<NcSelect
					v-model="catalogi.status"
					:options="statusOptions"
					labelAttribute="label"
					:inputLabel="t('opencatalogi', 'Status*')"
					:disabled="objectStore.isLoading('catalog')" />
				<NcSelect
					v-model="selectedTableLayout"
					:options="tableLayoutOptions"
					labelAttribute="label"
					:clearable="false"
					:inputLabel="t('opencatalogi', 'Table layout')"
					:disabled="objectStore.isLoading('catalog')"
					data-testid="catalog-table-layout" />
				<NcCheckboxRadioSwitch
					v-model="catalogi.hasWooSitemap"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Has Woo Sitemap')">
					{{ t('opencatalogi', 'Requires Woo sitemap') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-model="catalogi.hasOoapi"
					:disabled="objectStore.isLoading('catalog')"
					:label="t('opencatalogi', 'Has OOAPI 5.0 publication')">
					{{
						t(
							'opencatalogi',
							"Publish this catalog's course/program/offering data via the Open Onderwijs API (OOAPI 5.0)",
						)
					}}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-model="catalogi.showWithheld"
					:disabled="objectStore.isLoading('catalog')"
					data-testid="catalog-show-withheld">
					{{
						t(
							'opencatalogi',
							'Show which documents of a publication were withheld, and on which grounds',
						)
					}}
				</NcCheckboxRadioSwitch>
				<CatalogStaffAccessFields
					v-if="isAdmin"
					v-model="catalogi.staffAccess"
					:disabled="objectStore.isLoading('catalog')" />
			</div>
			<div v-if="objectStore.isLoading('catalog')" class="loading-status">
				<NcLoadingIcon :size="20" />
				<span>{{
					isEdit
						? t('opencatalogi', 'Catalog is being edited...')
						: t('opencatalogi', 'Catalog is being added...')
				}}</span>
			</div>
			<div class="modalActions">
				<NcButton class="modalCloseButton" @click="closeModal">
					<template #icon>
						<Cancel :size="20" />
					</template>
					{{
						isEdit
							? t('opencatalogi', 'Close')
							: t('opencatalogi', 'Cancel')
					}}
				</NcButton>
				<NcButton
					v-if="
						objectStore.getState('catalog').success === null
						&& !objectStore.isLoading('catalog')
					"
					:title="inputValidation.errorMessages?.[0]"
					:disabled="
						!inputValidation.success || objectStore.isLoading('catalog')
					"
					variant="primary"
					@click="saveCatalog">
					<template #icon>
						<ContentSaveOutline :size="20" />
					</template>
					{{
						isEdit ? t('opencatalogi', 'Save') : t('opencatalogi', 'Add')
					}}
				</NcButton>
			</div>
		</div>
	</NcModal>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcModal,
	NcNoteCard,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import ContentSaveOutline from 'vue-material-design-icons/ContentSaveOutline.vue'
import CatalogStaffAccessFields from '../../components/CatalogStaffAccessFields.vue'
import { Catalogi } from '../../entities/index.js'
import { sortOptionsByLabel } from '../../services/sortOptionsByLabel.js'

export default {
	name: 'CatalogModal',
	components: {
		CatalogStaffAccessFields,
		NcModal,
		NcTextField,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		NcCheckboxRadioSwitch,
		NcSelect,
		// Icons
		ContentSaveOutline,
		Cancel,
	},

	data() {
		return {
			catalogi: {
				title: '',
				summary: '',
				description: '',
				slug: '',
				listed: false,
				registers: [],
				schemas: [],
				filters: {},
				status: { id: 'development', label: 'Development' },
				hasWooSitemap: false,
				hasOoapi: false,
				showWithheld: false,
				staffAccess: null,
				tableLayout: null,
			},

			selectedOrganization: null,
			selectedRegisters: [],
			selectedSchemas: [],
			hasUpdated: false,
			statusOptions: [
				{ id: 'development', label: 'Development' },
				{ id: 'beta', label: 'Beta' },
				{ id: 'stable', label: 'Stable' },
				{ id: 'obsolete', label: 'Obsolete' },
			],
		}
	},

	computed: {
		isEdit() {
			return !!objectStore.getActiveObject('catalog')
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-1 */
		organizationOptions() {
			return objectStore
				.getCollection('organization')
				.results.map((organization) => ({
					id: organization.id,
					label: organization.name,
				}))
		},

		/**
		 * The table layouts a catalogue can choose. Automatic leaves the layout unset, so it follows the catalogue's schemas.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-catalog-sets-the-layout-of-its-publications-table-req-psi-002
		 */
		tableLayoutOptions() {
			return [
				{
					id: 'automatic',
					label: t('opencatalogi', 'Automatic (from the schemas)'),
				},
				{
					id: 'publications',
					label: t(
						'opencatalogi',
						'Publications: name, status, files, updated',
					),
				},
				{
					id: 'simple',
					label: t('opencatalogi', 'Simple: name, summary, updated'),
				},
			]
		},

		/**
		 * The chosen table layout option; choosing Automatic clears the catalogue's layout.
		 *
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-catalog-sets-the-layout-of-its-publications-table-req-psi-002
		 */
		selectedTableLayout: {
			/** @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-catalog-sets-the-layout-of-its-publications-table-req-psi-002 */
			get() {
				const id = this.catalogi.tableLayout || 'automatic'
				return (
					this.tableLayoutOptions.find((option) => option.id === id)
					?? this.tableLayoutOptions[0]
				)
			},

			/** @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-catalog-sets-the-layout-of-its-publications-table-req-psi-002 */
			set(option) {
				this.catalogi.tableLayout =
					option && option.id !== 'automatic' ? option.id : null
			},
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-1 */
		registerOptions() {
			return objectStore.availableRegisters.map((register) => ({
				id: register.id,
				label: register.title,
			}))
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-1 */
		schemaOptions() {
			// Get the selected register IDs
			const selectedRegisterIds = this.selectedRegisters.map(
				(register) => register.id,
			)

			// Filter available registers to only those that are selected
			const selectedAvailableRegisters = objectStore.availableRegisters.filter(
				(register) => selectedRegisterIds.includes(register.id),
			)

			// Get all unique schema IDs from the selected registers
			const availableSchemaIds = [
				...new Set(
					selectedAvailableRegisters.flatMap((register) =>
						register.schemas.map((schema) => schema.id),
					),
				),
			]

			// Exclude schemas that are already selected
			const selectedSchemaIds = this.selectedSchemas.map((schema) => schema.id)

			// Dedupe by schema id — availableSchemas contains one entry per (register, schema) pair,
			// so a schema exposed by multiple selected registers would otherwise appear multiple times
			// and trigger Vue duplicate-key warnings in NcSelect.
			const seen = new Set()
			return sortOptionsByLabel(
				objectStore.availableSchemas
					.filter(
						(schema) =>
							availableSchemaIds.includes(schema.id)
							&& !selectedSchemaIds.includes(schema.id),
					)
					.filter((schema) => {
						if (seen.has(schema.id)) return false
						seen.add(schema.id)
						return true
					})
					.map((schema) => ({
						id: schema.id,
						label: `${schema.title} (${schema.registerTitle})`,
					})),
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-1 */
		inputValidation() {
			// Map selected objects to their IDs for validation
			const registers = this.selectedRegisters.map((register) => register.id)
			const schemas = this.selectedSchemas.map((schema) => schema.id)

			const status =
				typeof this.catalogi.status === 'object'
					? this.catalogi.status.id
					: this.catalogi.status.toLowerCase()
			const catalogiItem = new Catalogi({
				...this.catalogi,
				status,
				organization: this.selectedOrganization?.id,
				registers,
				schemas,
				filters: this.catalogi.filters || {},
			})

			const result = catalogiItem.validate()

			return {
				success: result.success,
				errorMessages:
					result?.error?.issues.map(
						(issue) => `${issue.path.join('.')}: ${issue.message}`,
					) || [],

				fieldErrors: result?.error?.formErrors?.fieldErrors || {},
			}
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-1 */
	updated() {
		if (navigationStore.modal === 'catalog' && !this.hasUpdated) {
			this.hasUpdated = true

			if (this.isEdit) {
				const activeCatalog = objectStore.getActiveObject('catalog')

				this.catalogi = {
					...activeCatalog,
					// Extract id from @self if not present at top level
					id: activeCatalog.id || activeCatalog['@self']?.id || '',
					filters: Array.isArray(activeCatalog.filters)
						? {}
						: activeCatalog.filters || {},

					status:
						this.statusOptions.find(
							(opt) =>
								opt.id
								=== (activeCatalog.status || '').toLowerCase(),
						) || this.statusOptions[0],
				}

				// Find and set the selected organization
				const org = objectStore
					.getCollection('organization')
					.results.find(
						(org) =>
							org.id
							&& activeCatalog.organization
							&& org.id.toString()
								=== activeCatalog.organization.toString(),
					)

				this.selectedOrganization = org
					? { id: org.id, label: org.title }
					: null

				// Map existing registers and schemas to the format expected by NcSelect
				this.selectedRegisters = activeCatalog.registers.map((id) => ({
					id,
					label:
						objectStore.availableRegisters.find((r) => r.id === id)
							?.title || id,
				}))

				this.selectedSchemas = activeCatalog.schemas.map((id) => ({
					id,
					label:
						objectStore.availableSchemas.find((s) => s.id === id)?.title
						|| id,
				}))
			}
		}
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-1 */
		closeModal() {
			navigationStore.setModal(false)
			this.hasUpdated = false
			this.catalogi = {
				title: '',
				summary: '',
				description: '',
				slug: '',
				listed: false,
				registers: [],
				schemas: [],
				filters: {},
				status: { id: 'development', label: 'Development' },
				hasWooSitemap: false,
				hasOoapi: false,
				showWithheld: false,
				staffAccess: null,
				tableLayout: null,
			}
			this.selectedOrganization = null
			this.selectedRegisters = []
			this.selectedSchemas = []
			// Reset the object store state
			objectStore.setState('catalog', { success: null, error: null })
		},

		/**
		 * Create or update the catalog via the object store.
		 *
		 * @spec openspec/specs/catalogs/spec.md
		 */
		saveCatalog() {
			// Map selected objects to their IDs for saving
			const registers = this.selectedRegisters.map((register) => register.id)
			const schemas = this.selectedSchemas.map((schema) => schema.id)

			const status =
				typeof this.catalogi.status === 'object'
					? this.catalogi.status.id
					: this.catalogi.status.toLowerCase()
			const catalogiItem = new Catalogi({
				...this.catalogi,
				status,
				organization: this.selectedOrganization?.id,
				registers,
				schemas,
				filters: this.catalogi.filters || {},
			})

			if (this.isEdit) {
				objectStore
					.updateObject('catalog', catalogiItem.id, catalogiItem)
					.then(() => {
						// Wait for the user to read the feedback then close the model
						const self = this
						setTimeout(function () {
							self.closeModal()
						}, 2000)
					})
			} else {
				delete catalogiItem.id

				objectStore.createObject('catalog', catalogiItem).then(() => {
					// Wait for the user to read the feedback then close the model
					const self = this
					setTimeout(function () {
						self.closeModal()
					}, 2000)
				})
			}
		},
	},
}
</script>

<style>
.zaakDetailsContainer {
	margin-block-start: var(--OC-margin-20);
	margin-inline-start: var(--OC-margin-20);
	margin-inline-end: var(--OC-margin-20);
}

.success {
	color: green;
}

.loading-status {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 0.5rem;
	margin: 1rem 0;
	color: var(--color-text-lighter);
}
</style>

<style scoped>
/* The gap gives each field's raised label room below the field above it. */
.form-group {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
}

/* A multiple select is capped at 100px, so the chips of a catalogue with many registers or schemas ran out under the next field; it grows with them instead. */
.form-group :deep(.v-select.vs--multiple .vs__dropdown-toggle) {
	max-height: none;
}
</style>
