/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dashboard's charts and status icons stay readable: five checked colours, the rest folded into "Other", and the
 * graphics-strength status colours for the icons.
 *
 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
 */

import Dashboard from './Dashboard.vue'
import { useCategoricalChartColors } from '../../composables/useChartColors.js'

jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => fallback,
}))

jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => [],
}))

jest.mock('../../store/store.js', () => ({
	navigationStore: {},
	objectStore: {
		availableSchemas: [],
		getCollection: () => ({ results: [] }),
		fetchCollection: jest.fn(async () => {}),
	},
}))

// Nextcloud provides `t` globally; here it returns the source text.
global.t = (app, text) => text

/**
 * Publications of the given schemas, as many of each as its count.
 *
 * @param {object} perSchema Schema title → number of publications.
 * @return {object[]} The publications.
 */
function publications(perSchema) {
	return Object.entries(perSchema).flatMap(([title, count]) =>
		Array.from({ length: count }, () => ({ '@self': { schema: { title } } })),
	)
}

/**
 * The donut's slices for these publications.
 *
 * @param {object} perSchema Schema title → number of publications.
 * @return {object} The labels, series and colours.
 */
function slices(perSchema) {
	return slicesOf(publications(perSchema))
}

/**
 * The donut's slices for these rows.
 *
 * @param {object[]} rows The publications.
 * @return {object} The labels, series and colours.
 */
function slicesOf(rows) {
	return Dashboard.computed.publicationsByCategoryData.call({
		allPublications: rows,
		categoricalChartColors: useCategoricalChartColors(),
		schemaLabel: Dashboard.methods.schemaLabel,
	})
}

describe('the dashboard charts and icons meet WCAG contrast', () => {
	it('keeps two schemas with one title apart, and a schema titled Other apart from the folded slice', () => {
		const rows = (id, title, count) =>
			Array.from({ length: count }, () => ({
				'@self': { schema: { id, title } },
			}))
		const data = slicesOf([
			...rows(1, 'Other', 9),
			...rows(2, 'Besluit', 8),
			...rows(3, 'Besluit', 7),
			...rows(4, 'Advies', 6),
			...rows(5, 'Verzoek', 2),
			...rows(6, 'Rapport', 1),
		])

		expect(data.labels).toEqual([
			'Other (1)',
			'Besluit (2)',
			'Besluit (3)',
			'Advies',
			'Other',
		])
		expect(data.series).toEqual([9, 8, 7, 6, 3])
	})

	it('colours up to five schemas from the palette, largest first', () => {
		const data = slices({ Besluit: 2, Verzoek: 5, Advies: 1 })

		expect(data.labels).toEqual(['Verzoek', 'Besluit', 'Advies'])
		expect(data.series).toEqual([5, 2, 1])
		expect(data.colors).toEqual(useCategoricalChartColors().slice(0, 3))
	})

	it('folds the schemas past the fourth into one muted Other slice', () => {
		const data = slices({ A: 7, B: 6, C: 5, D: 4, E: 3, F: 2, G: 1 })

		expect(data.labels).toEqual(['A', 'B', 'C', 'D', 'Other'])
		expect(data.series).toEqual([7, 6, 5, 4, 6])
		expect(data.colors).toEqual([
			...useCategoricalChartColors().slice(0, 4),
			'#6b6b6b',
		])
	})

	it('keeps five schemas as five slices', () => {
		expect(slices({ A: 5, B: 4, C: 3, D: 2, E: 1 }).labels).not.toContain(
			'Other',
		)
	})

	it('gives the status lists graphics-strength icon colours, not the pale tints', () => {
		const colors = Dashboard.computed.widgetDefs
			.call({})
			.filter((def) => def.titleIconColor)
			.map((def) => def.titleIconColor)

		expect(colors).toEqual([
			'var(--color-element-warning)',
			'var(--color-primary-element)',
			'var(--color-element-success)',
			'var(--color-element-error)',
		])
	})
})
