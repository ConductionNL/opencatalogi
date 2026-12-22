/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The editor side of a published table's views (dataset-views-on-the-public-page,
 * REQ-DSV-001): which columns a view may use, the record a form saves, the
 * positions a move writes, and what a preview of the data answer says.
 */

/** How a view is drawn. */
export const VIEW_KINDS = ['table', 'bar', 'line', 'map']

/** How a chart combines the rows of one group. */
export const AGGREGATES = ['count', 'sum', 'avg']

/** The dictionary types OpenRegister sums, averages and plots. */
const NUMERIC_TYPES = ['number', 'integer']

/** The fields each kind saves, beside `kind` and `title`. */
const KIND_FIELDS = {
	table: ['columns'],
	bar: ['x', 'y', 'aggregate'],
	line: ['x', 'y', 'aggregate'],
	map: ['latitude', 'longitude', 'label'],
}

/**
 * The names of a table's columns.
 *
 * @param {Array<{name: string}>} dictionary The table's dictionary.
 * @return {Array<string>} The names, in dictionary order.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function columnNames(dictionary) {
	return (dictionary || []).map((column) => String(column.name))
}

/**
 * The names of a table's numeric columns, the only ones a sum, an average or a coordinate may use.
 *
 * @param {Array<{name: string, type?: string}>} dictionary The table's dictionary.
 * @return {Array<string>} The names.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function numericColumns(dictionary) {
	return (dictionary || [])
		.filter((column) => NUMERIC_TYPES.includes(String(column.type || '')))
		.map((column) => String(column.name))
}

/**
 * The form of a view: a saved view's values, or a new table view.
 *
 * @param {object|null} view The saved view, or null for a new one.
 * @return {object} The form.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function viewForm(view) {
	const saved = view || {}
	return {
		kind: oneOf(saved.kind, VIEW_KINDS),
		title: text(saved.title),
		columns: listOf(saved.columns),
		x: text(saved.x),
		y: text(saved.y),
		aggregate: oneOf(saved.aggregate, AGGREGATES),
		latitude: text(saved.latitude),
		longitude: text(saved.longitude),
		label: text(saved.label),
	}
}

/**
 * A value when it is one of the allowed ones, else the first allowed one (the default).
 *
 * @param {unknown} value The value.
 * @param {Array<string>} allowed The allowed values, the default first.
 * @return {string} The value or the default.
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */
function oneOf(value, allowed) {
	return allowed.includes(value) ? value : allowed[0]
}

/**
 * A value as text, an absent value as the empty string.
 *
 * @param {unknown} value The value.
 * @return {string} The text.
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */
function text(value) {
	return String(value || '')
}

/**
 * A copy of a list, anything else as an empty list.
 *
 * @param {unknown} value The value.
 * @return {Array} The copied list.
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */
function listOf(value) {
	return Array.isArray(value) ? [...value] : []
}

/**
 * The record a form saves: its kind, title and only the fields of that kind,
 * an empty optional field left out, plus the view id when it changes a saved view.
 *
 * @param {object} form The form.
 * @param {{viewId?: string, position?: number|null}} [saved] The saved view's id and its place on the page.
 * @return {object} The record.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function viewPayload(form, saved = {}) {
	const kind = VIEW_KINDS.includes(form.kind) ? form.kind : 'table'
	const payload = {
		kind,
		title: String(form.title || '').trim(),
		...filledFields(form, KIND_FIELDS[kind]),
	}
	if (payload.aggregate === 'count') {
		delete payload.y
	}
	return { ...payload, ...savedIdentity(saved) }
}

/**
 * The position and id a saved view keeps when it is edited.
 *
 * @param {object} saved - The saved view, or nothing for a new one
 * @return {{position?: *, viewId?: string}} The fields the saved view already has
 */
function savedIdentity(saved) {
	const identity = {}
	if ((saved.position ?? null) !== null) {
		identity.position = saved.position
	}
	if (saved.viewId) {
		identity.viewId = saved.viewId
	}
	return identity
}

/**
 * The fields of a form that hold a value, an array copied.
 *
 * @param {object} form The form.
 * @param {Array<string>} fields The fields the view's kind uses.
 * @return {object} The filled fields.
 */
function filledFields(form, fields) {
	const filled = {}
	for (const field of fields) {
		const value = form[field]
		if (Array.isArray(value) ? value.length : value) {
			filled[field] = Array.isArray(value) ? [...value] : value
		}
	}
	return filled
}

/**
 * What a bar or line chart still lacks: its x column, and its y column unless it counts.
 *
 * @param {object} form The form.
 * @return {string|null} `x`, `y`, or null.
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */
function chartLacks(form) {
	if (!form.x) {
		return 'x'
	}
	return form.aggregate !== 'count' && !form.y ? 'y' : null
}

/**
 * What a table still lacks: at least one column.
 *
 * @param {object} form The form.
 * @return {string|null} `columns`, or null.
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */
function tableLacks(form) {
	return (form.columns || []).length ? null : 'columns'
}

/**
 * What a map still lacks: both coordinate columns.
 *
 * @param {object} form The form.
 * @return {string|null} `coordinates`, or null.
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */
function mapLacks(form) {
	return form.latitude && form.longitude ? null : 'coordinates'
}

/** Per kind, what a form of that kind still lacks beside its title. */
const KIND_LACKS = new Map([
	['table', tableLacks],
	['bar', chartLacks],
	['line', chartLacks],
	['map', mapLacks],
])

/**
 * What a form still lacks before it can be saved, as a code, or null when it is complete.
 *
 * @param {object} form The form.
 * @return {string|null} `title`, `columns`, `x`, `y` or `coordinates`.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function missingField(form) {
	if (!text(form.title).trim()) {
		return 'title'
	}
	const lacks = KIND_LACKS.get(form.kind)
	return lacks ? lacks(form) : null
}

/**
 * The views in their new order after moving one up or down, each with the
 * position it gets, or null when the move leaves the list.
 *
 * @param {Array<object>} views The views in page order.
 * @param {{index: number, delta: number}} move The view to move, and -1 for up or 1 for down.
 * @return {Array<{view: object, position: number}>|null} The two views that change place.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function movedViews(views, { index, delta }) {
	const other = index + delta
	if (index < 0 || other < 0 || index >= views.length || other >= views.length) {
		return null
	}
	return [
		{ view: views[index], position: other },
		{ view: views[other], position: index },
	]
}

/**
 * What a view's data answer holds, for the preview under the form.
 *
 * @param {string} kind The view's kind.
 * @param {object} data The data endpoint's answer.
 * @return {{count: number, total: number, truncated: boolean, skipped: number}} The figures.
 * @spec openspec/changes/archive/2026-11-29-dataset-views-on-the-public-page/specs/open-data-tables/spec.md#requirement-an-editor-adds-a-table-chart-or-map-view-to-a-published-table-req-dsv-001
 */
export function previewFigures(kind, data) {
	const answer = data || {}
	const truncated = answer.truncated === true
	if (kind === 'map') {
		const count = (answer.features || []).length
		return figures(count, { truncated, skipped: Number(answer.skipped || 0) })
	}
	if (kind === 'bar' || kind === 'line') {
		return figures((answer.points || []).length, { truncated })
	}
	const count = (answer.results || []).length
	return figures(count, { total: Number(answer.total ?? count) })
}

/**
 * The figures of a preview: every figure defaults to the plain count, nothing truncated, nothing skipped.
 *
 * @param {number} count - How many rows or points came back
 * @param {object} [overrides] - The figures that differ from the defaults
 * @return {{count: number, total: number, truncated: boolean, skipped: number}} The figures
 */
function figures(count, overrides = {}) {
	return { count, total: count, truncated: false, skipped: 0, ...overrides }
}
