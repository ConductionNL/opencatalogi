/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The publication dates as the status reads them, and as they are stored.
 *
 * @spec openspec/specs/publications/spec.md
 */

import {
	getPublicationStatus,
	readDate,
	withEmptyDatesAsNull,
} from './publicationStatus.js'

describe('readDate', () => {
	it('reads a date-only value as the start of that day in UTC, as OpenRegister compares it', () => {
		expect(readDate('2024-01-01').toISOString()).toBe('2024-01-01T00:00:00.000Z')
	})

	it('reads no date, an empty one or one that is no date as none', () => {
		expect(readDate(null)).toBeNull()
		expect(readDate('')).toBeNull()
		expect(readDate('soon')).toBeNull()
	})
})

describe('the status of a date-only publication date', () => {
	afterEach(() => {
		jest.useRealTimers()
	})

	it('turns Published at the start of the day in UTC, where the Status filter does', () => {
		jest.useFakeTimers().setSystemTime(new Date('2024-01-01T01:00:00Z'))
		expect(getPublicationStatus({ publicationDate: '2024-01-01' })).toBe(
			'published',
		)

		jest.setSystemTime(new Date('2023-12-31T23:30:00Z'))
		expect(getPublicationStatus({ publicationDate: '2024-01-01' })).toBe(
			'scheduled',
		)
	})
})

describe('withEmptyDatesAsNull', () => {
	it('stores an emptied publication or depublication date as null, under either name', () => {
		expect(
			withEmptyDatesAsNull({
				title: 'Besluit',
				publicatiedatum: '',
				depublicationDate: '',
				summary: '',
			}),
		).toEqual({
			title: 'Besluit',
			publicatiedatum: null,
			depublicationDate: null,
			summary: '',
		})
	})

	it('leaves an object without an emptied date as it is', () => {
		const data = { publicationDate: '2024-01-01', depublicationDate: null }

		expect(withEmptyDatesAsNull(data)).toBe(data)
		expect(withEmptyDatesAsNull(null)).toBeNull()
	})
})
