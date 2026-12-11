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

// Stub of CnObjectCard: the title from `schema.configuration.objectNameField`,
// else the object's title, name or id, and the `#metadata` and `#actions`
// slots. As the library's card, it leaves the facts block out while the schema
// has no properties.
const CnObjectCard = {
	name: 'CnObjectCard',
	props: {
		object: { type: Object, required: true },
		schema: { type: Object, required: true },
		selectable: { type: Boolean, default: false },
		clickToView: { type: Boolean, default: false },
		selected: { type: Boolean, default: false },
		accent: { type: Object, default: null },
	},
	emits: ['click', 'select', 'aux-click'],
	render() {
		const field = this.schema.configuration?.objectNameField
		const title =
			(field && this.object[field])
			|| this.object.title
			|| this.object.name
			|| this.object.id
		const facts = Object.keys(this.schema.properties || {}).length > 0
		return h('div', { class: 'cn-object-card' }, [
			h('h3', { class: 'cn-object-card__title' }, String(title)),
			facts
				? h('div', { class: 'cn-object-card__metadata' }, [
						this.$slots.metadata?.(),
					])
				: null,
			this.$slots.actions?.(),
		])
	},
}

// Stub of CnCellRenderer: the value as text, a dash for none.
const CnCellRenderer = {
	name: 'CnCellRenderer',
	props: {
		value: { default: undefined },
		property: { type: Object, default: () => ({}) },
	},
	render() {
		const empty =
			this.value === undefined || this.value === null || this.value === ''
		return h('span', empty ? '—' : String(this.value))
	},
}

// Stub of CnRowActions: a button per action.
const CnRowActions = {
	name: 'CnRowActions',
	props: {
		actions: { type: Array, default: () => [] },
		row: { type: Object, default: null },
		rowLabel: { type: String, default: '' },
	},
	emits: ['action'],
	render() {
		return h('div', { class: 'cn-row-actions-stub' }, [])
	},
}

// Stub of CnIndexPage with the props a wrapper sets; everything else lands in
// `$attrs`. Renders the `#below-header` slot so a wrapper's header content
// can be asserted. `selectedObjects`, `onSelect` and `onRefreshEvent` stand in
// for the selection and reload a wrapper drives; `selectable`,
// `internalSelectedIds`, `rowKey` and `toggleIdInArray` for what a custom card
// selects through.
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
			selectedObjects: [],
			internalSelectedIds: [],
			rowKey: 'id',
			refreshCount: 0,
		}
	},
	computed: {
		selectable() {
			return this.$attrs.selectable === true
		},
		rowClickOpens() {
			return this.rowClickToView
		},
	},
	methods: {
		openFormDialog(item) {
			this.formDialogItem = item
		},
		onSelect(ids) {
			this.internalSelectedIds = ids
			this.selectedObjects = this.selectedObjects.filter((row) =>
				ids.includes(row.id),
			)
			this.$emit('select', ids)
		},
		toggleIdInArray(ids, id) {
			return ids.includes(id)
				? ids.filter((existing) => existing !== id)
				: [...ids, id]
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

// The library's icon registry, which CnIcon reads before falling back to a question mark.
const ICON_MAP = {}

function registerIcons(icons) {
	Object.assign(ICON_MAP, icons)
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

// The library's columnsFromSchema, without its translation and overrides: visible, non-object properties, by `order` and then name.
function columnsFromSchema(schema) {
	if (!schema || !schema.properties) {
		return []
	}
	return Object.entries(schema.properties)
		.filter(([, prop]) => prop.visible !== false && prop.type !== 'object')
		.sort(([keyA, propA], [keyB, propB]) => {
			const orderA = typeof propA.order === 'number' ? propA.order : Infinity
			const orderB = typeof propB.order === 'number' ? propB.order : Infinity
			return orderA !== orderB ? orderA - orderB : keyA.localeCompare(keyB)
		})
		.map(([key, prop]) => ({ key, label: prop.title || key }))
}

module.exports = {
	createObjectStore,
	columnsFromSchema,
	useObjectStore: createObjectStore('conduction-objects'),
	CnAppNav,
	CnCellRenderer,
	CnIndexPage,
	CnObjectCard,
	CnRowActions,
	ICON_MAP,
	registerIcons,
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
