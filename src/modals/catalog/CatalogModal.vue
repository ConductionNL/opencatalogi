<script setup>
import { useIsAdmin } from '../../composables/useIsAdmin.js'
import { navigationStore, objectStore } from '../../store/store.js'

const { isAdmin } = useIsAdmin()
</script>

<!-- @dialog-shell exclude: still renders NcDialog/NcModal itself; moves to CnDialog after the release freeze (openspec dialogs-move-to-cndialog). -->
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
		:noClose="isSaving"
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
			<NcNoteCard
				v-if="publishError"
				type="error"
				data-testid="catalog-publish-error">
				<p>{{ publishError }}</p>
			</NcNoteCard>
			<!-- While a save runs the form stays in view, with every field disabled; after a failed save it stays, with the
				edits, so they can be saved again. -->
			<div
				v-if="objectStore.getState('catalog').success !== true"
				class="form-group">
				<NcTextField
					v-model="catalogi.title"
					:disabled="isSaving"
					:label="t('opencatalogi', 'Title*')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['title']"
					:helperText="inputValidation.fieldErrors?.['title']?.[0]" />
				<NcTextField
					v-model="catalogi.summary"
					:disabled="isSaving"
					:label="t('opencatalogi', 'Summary')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['summary']"
					:helperText="inputValidation.fieldErrors?.['summary']?.[0]" />
				<NcTextField
					v-model="catalogi.description"
					:disabled="isSaving"
					:label="t('opencatalogi', 'Description')"
					maxlength="255"
					:error="!!inputValidation.fieldErrors?.['description']"
					:helperText="
						inputValidation.fieldErrors?.['description']?.[0]
					" />
				<NcTextField
					v-model="catalogi.slug"
					:disabled="isSaving"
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
					:disabled="isSaving"
					:label="t('opencatalogi', 'Publicly available')">
					{{ t('opencatalogi', 'Publicly available') }}
				</NcCheckboxRadioSwitch>
				<NcSelect
					v-model="selectedOrganization"
					:options="organizationOptions"
					:inputLabel="t('opencatalogi', 'Organization')"
					:disabled="isSaving" />
				<NcSelect
					v-model="selectedRegisters"
					:options="registerOptions"
					:inputLabel="t('opencatalogi', 'Registers*')"
					:disabled="isSaving"
					multiple />
				<NcSelect
					v-model="selectedSchemas"
					:options="schemaOptions"
					:inputLabel="t('opencatalogi', 'Schemas*')"
					:disabled="isSaving"
					:keepOpen="true"
					multiple />
				<NcSelect
					v-model="catalogi.status"
					:options="statusOptions"
					labelAttribute="label"
					:inputLabel="t('opencatalogi', 'Status*')"
					:disabled="isSaving" />
				<NcSelect
					v-model="selectedTableLayout"
					:options="tableLayoutOptions"
					labelAttribute="label"
					:clearable="false"
					:inputLabel="t('opencatalogi', 'Table layout')"
					:disabled="isSaving"
					data-testid="catalog-table-layout" />
				<NcCheckboxRadioSwitch
					v-model="catalogi.hasWooSitemap"
					:disabled="isSaving"
					:label="t('opencatalogi', 'Has Woo Sitemap')">
					{{ t('opencatalogi', 'Requires Woo sitemap') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-model="catalogi.hasOoapi"
					:disabled="isSaving"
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
					:disabled="isSaving"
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
					:disabled="isSaving" />
			</div>
			<div class="modalActions">
				<!-- Closing cannot stop a running save, and its close timer would close whatever dialog is open by then. -->
				<NcButton
					class="modalCloseButton"
					:disabled="isSaving"
					@click="closeModal">
					<template #icon>
						<Cancel :size="20" />
					</template>
					{{
						isEdit
							? t('opencatalogi', 'Close')
							: t('opencatalogi', 'Cancel')
					}}
				</NcButton>
				<!-- Publishing sets only the publication date, so it leaves the form and the dialog open. -->
				<NcButton
					v-if="isEdit && objectStore.getState('catalog').success !== true"
					:disabled="isSaving || isPublishing"
					data-testid="catalog-publish"
					@click="togglePublished">
					<template #icon>
						<NcLoadingIcon v-if="isPublishing" :size="20" />
						<PublishOff v-else-if="isPublished" :size="20" />
						<Publish v-else :size="20" />
					</template>
					{{
						isPublished
							? t('opencatalogi', 'Depublish')
							: t('opencatalogi', 'Publish')
					}}
				</NcButton>
				<NcButton
					v-if="objectStore.getState('catalog').success !== true"
					:title="inputValidation.errorMessages?.[0]"
					:disabled="!inputValidation.success || isSaving || isPublishing"
					variant="primary"
					data-testid="catalog-save"
					@click="saveCatalog">
					<template #icon>
						<NcLoadingIcon v-if="isSaving" :size="20" />
						<ContentSaveOutline v-else :size="20" />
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
import Publish from 'vue-material-design-icons/Publish.vue'
import PublishOff from 'vue-material-design-icons/PublishOff.vue'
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
		Publish,
		PublishOff,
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
			// The store keeps its loading flag under `catalog_<id>` or `catalog_create`, so the dialog tracks its own save.
			isSaving: false,
			// A publish or depublish sends only the date, so it locks Save and its own button, not the form.
			isPublishing: false,
			publishError: '',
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

		/**
		 * Whether the catalog is published: its publication date is set and not in the future. Only then can the public, and so a Woo site, read it.
		 *
		 * @return {boolean} True when published.
		 * @spec openspec/changes/catalog-modal-publish-and-saving/specs/catalogs/spec.md#requirement-the-catalog-dialog-publishes-and-depublishes-the-catalog-cmp-001
		 */
		isPublished() {
			const published = Date.parse(this.catalogi.published || '')
			return !Number.isNaN(published) && published <= Date.now()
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
					// A schema shared by several registers is named after a selected one, not the first register
					// that happens to carry it.
					.filter(
						(schema) =>
							availableSchemaIds.includes(schema.id)
							&& selectedRegisterIds.includes(schema.registerId)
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
			this.publishError = ''
			// Reset the object store state
			objectStore.setState('catalog', { success: null, error: null })
		},

		/**
		 * Publish the catalog from now, or depublish it, by changing only its publication date. The form stays open and editable, so its unsaved changes are kept; the button turns into the other one as soon as the date is stored.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/catalog-modal-publish-and-saving/specs/catalogs/spec.md#requirement-the-catalog-dialog-publishes-and-depublishes-the-catalog-cmp-001
		 */
		async togglePublished() {
			const id = this.catalogi.id
			const depublish = this.isPublished
			this.isPublishing = true
			this.publishError = ''
			try {
				const stored = await objectStore.patchObject('catalog', id, {
					published: depublish ? null : new Date().toISOString(),
				})
				// The dialog may have closed, or moved to another catalog, while the request ran.
				if (this.catalogi.id === id) {
					this.catalogi = {
						...this.catalogi,
						published: stored?.published,
					}
				}
			} catch {
				// Only for the catalog still open: a dialog closed or moved on meanwhile gets no error of another one.
				if (this.catalogi.id === id) {
					this.publishError = depublish
						? t('opencatalogi', 'The catalog could not be depublished.')
						: t('opencatalogi', 'The catalog could not be published.')
				}
			} finally {
				this.isPublishing = false
			}
		},

		/**
		 * Create or update the catalog via the object store, keeping its publication date. While the request runs every field and button is disabled and Save shows a loading icon; a failed save unlocks the dialog, and the store's error shows.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/catalogs/spec.md
		 * @spec openspec/changes/catalog-modal-publish-and-saving/specs/catalogs/spec.md#requirement-the-catalog-dialog-locks-while-it-saves-cmp-002
		 */
		async saveCatalog() {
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

			this.isSaving = true
			try {
				if (this.isEdit) {
					await objectStore.updateObject(
						'catalog',
						catalogiItem.id,
						catalogiItem,
					)
				} else {
					delete catalogiItem.id
					await objectStore.createObject('catalog', catalogiItem)
				}
				// Wait for the user to read the feedback then close the modal
				setTimeout(() => this.closeModal(), 2000)
			} catch {
				// The store has set the error the dialog shows.
			} finally {
				this.isSaving = false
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
