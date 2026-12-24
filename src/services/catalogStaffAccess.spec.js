/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The catalogue page's staff access line: all staff while unrestricted, the
 * picked groups once restricted, administrators only without a group.
 */

import { staffAccessLine } from './catalogStaffAccess.js'

describe('staffAccessLine', () => {
	it('names the edit group of a restricted catalogue', () => {
		expect(
			staffAccessLine({
				restricted: true,
				editGroups: ['Griffie'],
				readGroups: [],
			}),
		).toBe('Restricted to Griffie')
	})

	it('lists edit and read groups once each, edit groups first', () => {
		expect(
			staffAccessLine({
				restricted: true,
				editGroups: ['Griffie'],
				readGroups: ['Raad', 'Griffie'],
			}),
		).toBe('Restricted to Griffie, Raad')
	})

	it('says administrators only for a restricted catalogue without groups', () => {
		expect(staffAccessLine({ restricted: true })).toBe(
			'Restricted to administrators',
		)
	})

	it('says all staff while unrestricted or unknown', () => {
		expect(staffAccessLine({ restricted: false, editGroups: ['Griffie'] })).toBe(
			'All staff',
		)
		expect(staffAccessLine(null)).toBe('All staff')
		expect(staffAccessLine(undefined)).toBe('All staff')
	})
})
