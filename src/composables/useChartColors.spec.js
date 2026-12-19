/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dashboard chart palettes follow the active theme: an override of the
 * Nextcloud colour variables (as the nldesign app sets) reaches the donut
 * and traffic chart colours, and the dashboard holds no hex palette itself.
 */

import { readFileSync } from 'fs'
import { join } from 'path'
import { useAccentChartColor, useCategoricalChartColors } from './useChartColors.js'

afterEach(() => {
	document.documentElement.removeAttribute('style')
})

describe('chart colours follow the active theme', () => {
	it('takes the overridden theme variables for the donut and traffic charts', () => {
		document.documentElement.style.setProperty(
			'--color-primary-element',
			'rgb(1, 2, 3)',
		)
		document.documentElement.style.setProperty('--color-success', 'rgb(4, 5, 6)')

		expect(useCategoricalChartColors().slice(0, 2)).toEqual([
			'rgb(1, 2, 3)',
			'rgb(4, 5, 6)',
		])
		expect(useAccentChartColor()).toEqual(['rgb(1, 2, 3)'])
	})

	it('keeps no hex literal palette in the dashboard component', () => {
		const source = readFileSync(
			join(__dirname, '../views/dashboard/Dashboard.vue'),
			'utf8',
		)
		const script = source.slice(
			source.indexOf('<script'),
			source.indexOf('</script>'),
		)

		expect(script).not.toMatch(/['"]#[0-9a-fA-F]{3,8}['"]/)
		expect(script).toMatch(/useCategoricalChartColors\(\)/)
	})
})
