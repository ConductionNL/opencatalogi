/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The chart colours: a theme's `--color-chart-<n>` when it sets one, else a palette checked for contrast.
 *
 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
 */

import {
	CATEGORICAL_CHART_SLOTS,
	useCategoricalChartColors,
	useChartInk,
	useOtherChartColor,
} from './useChartColors.js'

/**
 * The WCAG contrast ratio of two #rrggbb colours.
 *
 * @param {string} a A colour.
 * @param {string} b Another colour.
 * @return {number} The ratio, 1 to 21.
 */
function contrast(a, b) {
	const luminance = (hex) => {
		const [r, g, b] = [1, 3, 5].map((i) => {
			const c = parseInt(hex.slice(i, i + 2), 16) / 255
			return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
		})
		return 0.2126 * r + 0.7152 * g + 0.0722 * b
	}
	const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x)
	return (light + 0.05) / (dark + 0.05)
}

afterEach(() => {
	document.documentElement.removeAttribute('style')
})

describe('the chart colours', () => {
	it('fall back to five colours of 3:1 or more on the light and the dark page', () => {
		const colors = useCategoricalChartColors()

		expect(colors).toHaveLength(CATEGORICAL_CHART_SLOTS)
		for (const color of [...colors, useOtherChartColor()]) {
			expect(contrast(color, '#ffffff')).toBeGreaterThanOrEqual(3)
		}
		for (const color of colors) {
			expect(contrast(color, '#171717')).toBeGreaterThanOrEqual(3)
		}
	})

	it('take a colour the theme sets', () => {
		document.documentElement.style.setProperty('--color-chart-2', '#123456')

		expect(useCategoricalChartColors()[1]).toBe('#123456')
	})

	it('write chart text in the main text colour, on the page colour', () => {
		document.documentElement.style.setProperty('--color-main-text', '#000000')

		expect(useChartInk()).toEqual({ text: '#000000', surface: '#ffffff' })
	})
})
