/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/**
 * Jest mock for `@conduction/nextcloud-vue`.
 *
 * The real barrel pulls in `@nextcloud/vue` (CSS + ESM modules) which Jest
 * cannot evaluate without a cross-cutting babel/transformIgnorePatterns
 * rewrite. Opencatalogi's store-only spec doesn't need the real lib — it
 * mocks `fetch` and tests the outer wrapper's bookkeeping. So this mock
 * provides minimal stubs:
 *
 *   - `createObjectStore(id, options)` returns a Pinia store factory whose
 *     instance exposes the methods the outer wrapper calls
 *     (`registerObjectType`, `unregisterObjectType`, `fetchObject`,
 *     `fetchSchema`, plus a couple of getters). The fetch URL building
 *     mirrors the lib enough that mocked `fetch` calls receive the
 *     expected URL shape.
 *   - The 6 plugin functions return empty plugin descriptors.
 *
 * If new tests start exercising lib methods that aren't stubbed here,
 * extend the file rather than reaching for transformIgnorePatterns.
 */
const { defineStore } = require('pinia')
const { h } = require('vue')

const baseUrl = '/index.php/apps/openregister/api/objects'

function createObjectStore(id, options = {}) {
	const _options = options || {}
	void _options
	return defineStore(id, {
		state: () => ({
			objectTypeRegistry: {},
			collections: {},
			pagination: {},
			schemas: {},
			registers: {},
			facets: {},
			objects: {},
			loading: {},
			errors: {},
		}),
		actions: {
			registerObjectType(slug, schemaId, registerId) {
				this.objectTypeRegistry = {
					...this.objectTypeRegistry,
					[slug]: { schema: schemaId, register: registerId },
				}
			},
			unregisterObjectType(slug) {
				const { [slug]: _, ...rest } = this.objectTypeRegistry
				this.objectTypeRegistry = rest
			},
			async fetchObject(type, id) {
				const config = this.objectTypeRegistry[type]
				if (!config) return null
				const url = `${baseUrl}/${config.register}/${config.schema}/${id}`
				const response = await fetch(url, { method: 'GET' })
				if (!response.ok) return null
				const data = await response.json()
				if (!this.objects[type]) this.objects[type] = {}
				this.objects[type][id] = data
				return data
			},
			async fetchSchema(type) {
				const config = this.objectTypeRegistry[type]
				if (!config) return null
				if (this.schemas[type]) return this.schemas[type]
				const response = await fetch(
					`/apps/openregister/api/schemas/${config.schema}`,
					{ method: 'GET' },
				)
				if (!response.ok) return null
				const data = await response.json()
				this.schemas = { ...this.schemas, [type]: data }
				return data
			},
			getError(type) {
				return this.errors[type] || null
			},
		},
	})
}

function noopPlugin() {
	return {
		name: 'noop',
		state: () => ({}),
		getters: {},
		actions: {},
	}
}

// Faithful-enough stub of the real CnThemePreview (mirrors its `pickers`
// required-prop + `buildInitialModel`/`previewStyle` logic) so component
// tests that mount it exercise the same crash surface the real library
// component has — a required, non-defaulted `pickers` array iterated in
// `buildInitialModel()`, feeding a `previewStyle` computed that runs
// `Object.entries()` over the resulting model.
const CnThemePreview = {
	name: 'CnThemePreview',
	props: {
		pickers: {
			type: Array,
			required: true,
			validator: (v) =>
				Array.isArray(v)
				&& v.length > 0
				&& v.every(
					(p) =>
						p
						&& typeof p.key === 'string'
						&& typeof p.label === 'string',
				),
		},
		value: { type: Object, default: () => ({}) },
		defaults: { type: Object, default: null },
		sampleTitle: { type: String, default: 'My app' },
		sampleBodyText: { type: String, default: '' },
	},
	data() {
		return { model: this.buildInitialModel() }
	},
	computed: {
		previewStyle() {
			const out = {}
			for (const [k, v] of Object.entries(this.model)) {
				out[`--${k}`] = v
			}
			return out
		},
	},
	methods: {
		buildInitialModel() {
			const out = {}
			for (const p of this.pickers) {
				if (this.value && this.value[p.key] !== undefined) {
					out[p.key] = this.value[p.key]
				} else if (p.default !== undefined) {
					out[p.key] = p.default
				} else {
					out[p.key] = '#000000'
				}
			}
			return out
		},
	},
	// ⚠️ Vue 3 calls `render()` with NO `h` argument — `h` is imported from
	// 'vue' instead. The Vue 2 spelling `render(h)` leaves `h` undefined and
	// throws `h is not a function` on first paint.
	render() {
		return h(
			'div',
			{ class: 'cn-theme-preview-stub', style: this.previewStyle },
			[this.sampleTitle],
		)
	},
}

// Stub of CnAppNav with its real props, so a wrapper's pass-through can be
// asserted on the props it receives.
const CnAppNav = {
	name: 'CnAppNav',
	props: {
		manifest: { type: Object, default: null },
		translate: { type: Function, default: null },
		permissions: { type: Array, default: () => [] },
		isOwner: { type: Boolean, default: false },
		isAdmin: { type: Boolean, default: false },
		appId: { type: String, default: null },
	},
	render() {
		return h('nav', { class: 'cn-app-nav-stub' })
	},
}

// Stub of CnIndexPage with the props a wrapper sets; everything else lands in
// `$attrs`. Renders the `#below-header` slot so a wrapper's header content
// can be asserted. `selectedObjects`, `onSelect` and `onRefreshEvent` stand in
// for the selection and reload a wrapper drives.
const CnIndexPage = {
	name: 'CnIndexPage',
	props: {
		title: { type: String, required: true },
		description: { type: String, default: '' },
		register: { type: String, default: '' },
		schema: { type: [Object, String], default: null },
		rowClickToView: { type: Boolean, default: false },
		viewTo: { type: Function, default: null },
		showTitle: { type: Boolean, default: false },
		collectionUrl: { type: String, default: '' },
	},
	emits: ['row-click', 'row-aux-click', 'view', 'edit-open', 'select'],
	data() {
		return {
			formDialogItem: null,
			// The row the single-delete dialog is for, set by the Delete row action.
			actionTargetItem: null,
			selectedObjects: [],
			refreshCount: 0,
		}
	},
	methods: {
		openFormDialog(item) {
			this.formDialogItem = item
		},
		onSelect(ids) {
			this.selectedObjects = this.selectedObjects.filter((row) =>
				ids.includes(row.id),
			)
			this.$emit('select', ids)
		},
		onRefreshEvent() {
			this.refreshCount += 1
		},
	},
	render() {
		return h('div', { class: 'cn-index-page-stub' }, [
			this.$slots['below-header']?.(),
		])
	},
}

// The library's objects-changed signal, reduced to a no-op.
function dispatchObjectsChanged() {
	return true
}

// The library's row-opening helpers, reduced to a plain router push.
const newTabHandled = new WeakSet()

function isNewTabHandled(event) {
	return Boolean(event && newTabHandled.has(event))
}

function openRowTarget(event, target, router) {
	if (!target || !router) return false
	router.push(target)
	return true
}

/**
 * A presentational stand-in that renders its default slot.
 *
 * @param {string} name The component name.
 * @return {object} The stub component.
 */
function slotStub(name) {
	return {
		name,
		inheritAttrs: false,
		render() {
			return h('div', { class: `${name}-stub` }, this.$slots.default?.())
		},
	}
}

/**
 * A status badge stand-in that renders its label, so a spec can read it.
 */
const CnStatusBadge = {
	name: 'CnStatusBadge',
	props: {
		label: { type: String, default: '' },
		variant: { type: String, default: 'default' },
	},
	render() {
		return h(
			'span',
			{ class: 'CnStatusBadge-stub', 'data-variant': this.variant },
			this.label,
		)
	},
}

/**
 * A stand-in for CnFormDialog with its host contract: the `#form` slot while no
 * result is shown, the result as a note, Cancel/Close and the confirm button,
 * `setResult()` (a success emits `close` after two seconds, as the library does)
 * and `setValidationErrors()` (keeps the form, shows the message).
 */
const CnFormDialog = {
	name: 'CnFormDialog',
	props: {
		item: { type: Object, default: null },
		schema: { type: Object, default: () => ({}) },
		dialogTitle: { type: String, default: '' },
		successText: { type: String, default: '' },
		confirmLabel: { type: String, default: '' },
		cancelLabel: { type: String, default: 'Cancel' },
		closeLabel: { type: String, default: 'Close' },
		confirmDisabled: { type: Boolean, default: false },
		feedback: { type: Boolean, default: true },
		cancelIcon: { type: String, default: '' },
	},
	emits: ['confirm', 'close'],
	data() {
		return { result: null, loading: false, formError: null }
	},
	methods: {
		setResult(result) {
			this.loading = false
			this.result = result
			if (result && result.success) {
				setTimeout(() => this.$emit('close'), 2000)
			}
		},
		setValidationErrors(fieldErrors = {}, message = null) {
			void fieldErrors
			this.loading = false
			this.formError = message
		},
		confirm() {
			this.loading = true
			this.$emit('confirm', {})
		},
	},
	render() {
		const body = []
		if (this.result !== null) {
			if (this.result.success) {
				body.push(
					h(
						'div',
						{ class: 'cn-form-dialog-result', 'data-type': 'success' },
						this.successText,
					),
				)
			}
			if (this.result.error) {
				body.push(
					h(
						'div',
						{ class: 'cn-form-dialog-result', 'data-type': 'error' },
						this.result.error,
					),
				)
			}
		} else {
			if (this.formError) {
				body.push(
					h('div', { class: 'cn-form-dialog-error' }, this.formError),
				)
			}
			body.push(this.$slots.form?.())
		}
		const actions = [
			h(
				'button',
				{
					class: 'cn-form-dialog-dismiss',
					onClick: () => this.$emit('close'),
				},
				this.result !== null ? this.closeLabel : this.cancelLabel,
			),
		]
		if (this.result === null) {
			actions.push(
				h(
					'button',
					{
						class: 'cn-form-dialog-confirm',
						disabled: this.loading || this.confirmDisabled,
						onClick: () => this.confirm(),
					},
					this.confirmLabel,
				),
			)
		}
		return h(
			'div',
			{ class: 'cn-form-dialog-stub', 'data-name': this.dialogTitle },
			[...body, h('div', { class: 'cn-form-dialog-actions' }, actions)],
		)
	},
}

const CnDialogStub = {
	name: 'CnDialog',
	inheritAttrs: false,
	props: ['name', 'kicker', 'subtitle'],
	emits: ['closing'],
	// The shell draws the title (and kicker/subtitle) in its own header.
	render() {
		return h('div', { class: 'NcDialog-stub' }, [
			this.kicker ? h('p', { class: 'cn-dialog-kicker' }, this.kicker) : null,
			this.name ? h('h2', this.name) : null,
			this.subtitle
				? h('p', { class: 'cn-dialog-subtitle' }, this.subtitle)
				: null,
			this.$slots.default?.(),
			this.$slots.actions?.(),
		])
	},
}

module.exports = {
	// The real barrel ends in `export * from '@nextcloud/vue'`, so an Nc* component
	// imported from '@conduction/nextcloud-vue' resolves to the same stub here.
	...require('./nextcloud-vue.js'),
	// CnDialog wraps NcDialog: same NcDialog-stub frame, body then #actions.
	// A spec that jest.mocks '@nextcloud/vue' with its own CnDialog stub gets that one.
	get CnDialog() {
		return require('@nextcloud/vue').CnDialog || CnDialogStub
	},
	CnDetailCard: slotStub('CnDetailCard'),
	CnDetailGrid: slotStub('CnDetailGrid'),
	CnStatusBadge,
	createObjectStore,
	useObjectStore: createObjectStore('conduction-objects'),
	CnAppNav,
	CnIndexPage,
	CnFormDialog,
	dispatchObjectsChanged,
	isNewTabHandled,
	openRowTarget,
	CnThemePreview,
	auditTrailsPlugin: noopPlugin,
	filesPlugin: noopPlugin,
	lifecyclePlugin: noopPlugin,
	liveUpdatesPlugin: noopPlugin,
	relationsPlugin: noopPlugin,
	selectionPlugin: noopPlugin,
	logsPlugin: noopPlugin,
	registerMappingPlugin: noopPlugin,
	searchPlugin: noopPlugin,
	buildHeaders: () => ({ 'Content-Type': 'application/json' }),
	buildQueryString: (params) => {
		const u = new URLSearchParams(params || {})
		return u.toString() ? `?${u.toString()}` : ''
	},
}
