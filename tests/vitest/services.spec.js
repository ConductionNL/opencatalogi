/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the pure helper services in src/services/. These are the
 * date-validation, publication-status-derivation and publication-type-id
 * extraction utilities the publication UI relies on. They take no DOM and
 * import no Nextcloud runtime, so they are exact-output assertable.
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { getPublicationTypeId } from '../../src/services/getPublicationTypeId.js'
import getValidISOstring from '../../src/services/getValidISOstring.js'
import {
	deriveStatusCounts,
	getPublicationStatus,
	hasInvalidWindow,
	isConcept,
	isDepublished,
	isPublished,
	isScheduled,
	statusCountFilters,
} from '../../src/services/publicationStatus.js'

describe('getValidISOstring', () => {
	it('accepts well-formed ISO 8601 datetimes (with/without ms + tz)', () => {
		expect(getValidISOstring('2026-06-11T10:30:00Z')).toBe(true)
		expect(getValidISOstring('2026-06-11T10:30:00.123Z')).toBe(true)
		expect(getValidISOstring('2026-06-11T10:30:00+02:00')).toBe(true)
		expect(getValidISOstring('2026-06-11T10:30:00')).toBe(true)
	})

	it('rejects empty, non-string, date-only, and malformed input', () => {
		expect(getValidISOstring('')).toBe(false)
		expect(getValidISOstring(null)).toBe(false)
		expect(getValidISOstring(undefined)).toBe(false)
		expect(getValidISOstring(20260611)).toBe(false)
		expect(getValidISOstring('2026-06-11')).toBe(false) // date only, no time
		expect(getValidISOstring('not-a-date')).toBe(false)
	})

	it('rejects a structurally-valid-but-impossible date', () => {
		// matches the regex but Date() yields NaN
		expect(getValidISOstring('2026-13-40T99:99:99Z')).toBe(false)
	})
})

describe('getPublicationTypeId', () => {
	it('extracts the trailing path segment from a URL', () => {
		expect(
			getPublicationTypeId('https://example.org/api/publication_types/42'),
		).toBe('42')
		expect(getPublicationTypeId('/local/path/abc-123')).toBe('abc-123')
	})

	it('returns the whole string when there is no slash', () => {
		expect(getPublicationTypeId('99')).toBe('99')
	})

	it('returns empty string for a trailing slash', () => {
		expect(getPublicationTypeId('https://example.org/types/')).toBe('')
	})
})

describe('publicationStatus', () => {
	// Freeze "now" so the date comparisons are deterministic.
	const NOW = new Date('2026-06-11T12:00:00Z')

	afterEach(() => {
		vi.useRealTimers()
	})

	function freezeNow() {
		vi.useFakeTimers()
		vi.setSystemTime(NOW)
	}

	const past = '2026-01-01T00:00:00Z'
	const future = '2026-12-31T00:00:00Z'

	// P = publicationDate, D = depublicationDate; `later` is after `future`.
	const later = '2027-06-30T00:00:00Z'
	const matrix = [
		{ row: 1, p: undefined, d: undefined, status: 'concept' },
		{ row: 2, p: undefined, d: future, status: 'concept' },
		{ row: 3, p: undefined, d: past, status: 'depublished' },
		{ row: 4, p: future, d: undefined, status: 'scheduled' },
		{ row: 5, p: future, d: later, status: 'scheduled' },
		{ row: 6, p: later, d: future, status: 'invalid' },
		{ row: '6, same day', p: future, d: future, status: 'invalid' },
		{ row: 7, p: past, d: undefined, status: 'published' },
		{ row: 8, p: past, d: future, status: 'published' },
		{ row: 9, p: past, d: '2026-02-01T00:00:00Z', status: 'depublished' },
	]

	it.each(matrix)('row $row: P $p, D $d is $status', ({ p, d, status }) => {
		freezeNow()
		const obj = { publicationDate: p, depublicationDate: d }
		expect(getPublicationStatus(obj)).toBe(status)
		expect(isConcept(obj)).toBe(status === 'concept')
		expect(isScheduled(obj)).toBe(status === 'scheduled')
		expect(isPublished(obj)).toBe(status === 'published')
		expect(isDepublished(obj)).toBe(status === 'depublished')
		expect(hasInvalidWindow(obj)).toBe(status === 'invalid')
	})

	it('a scheduled publication whose depublication date has passed is depublished, not invalid', () => {
		freezeNow()
		const takenDown = { publicationDate: future, depublicationDate: past }
		expect(getPublicationStatus(takenDown)).toBe('depublished')
		expect(hasInvalidWindow(takenDown)).toBe(false)
	})

	it('isConcept: no publicationDate', () => {
		freezeNow()
		expect(isConcept({})).toBe(true)
		expect(isConcept({ publicationDate: future })).toBe(false)
		expect(isConcept({ publicationDate: past })).toBe(false)
	})

	it('isPublished: past publish date, no/future depublish', () => {
		freezeNow()
		expect(isPublished({ publicationDate: past })).toBe(true)
		expect(
			isPublished({ publicationDate: past, depublicationDate: future }),
		).toBe(true)
		expect(isPublished({ publicationDate: past, depublicationDate: past })).toBe(
			false,
		)
		expect(isPublished({ publicationDate: future })).toBe(false)
		expect(isPublished({})).toBe(false)
	})

	it('isDepublished: a past depublication date, whatever the publication date', () => {
		freezeNow()
		expect(
			isDepublished({ publicationDate: past, depublicationDate: past }),
		).toBe(true)
		expect(isDepublished({ publicationDate: past })).toBe(false)
		expect(
			isDepublished({ publicationDate: future, depublicationDate: past }),
		).toBe(true)
		expect(isDepublished({ depublicationDate: past })).toBe(true)
	})

	it('treats an unparseable date as absent (concept, fail-safe)', () => {
		freezeNow()
		expect(getPublicationStatus({ publicationDate: 'garbage' })).toBe('concept')
	})

	it('reads a schema that keeps its dates under the Dutch names', () => {
		freezeNow()
		expect(getPublicationStatus({ publicatiedatum: past })).toBe('published')
		expect(
			getPublicationStatus({ publicatiedatum: past, depublicatiedatum: past }),
		).toBe('depublished')
		expect(getPublicationStatus({ publicatiedatum: future })).toBe('scheduled')
		expect(getPublicationStatus({ publicatiedatum: null })).toBe('concept')
	})

	it('reads the English name first when an object carries both', () => {
		freezeNow()
		expect(
			getPublicationStatus({ publicationDate: future, publicatiedatum: past }),
		).toBe('scheduled')
	})
})

describe('publication status counts', () => {
	const NOW = '2026-06-11T12:00:00.000Z'

	// One publication per row of the status table: rows 1-2 concept, 3 and 9 depublished, 4-5 scheduled, 6 an invalid window, 7-8 published.
	const oneOfEachRow = {
		total: 9,
		live: 3,
		ended: 1,
		withdrawn: 2,
		undated: 3,
		undatedWithdrawn: 1,
		upcoming: 3,
		upcomingWithdrawn: 0,
		invalid: 1,
	}

	it('counts each status with date filters measured at one moment', () => {
		const filters = statusCountFilters(NOW)

		expect(filters.total).toEqual({})
		expect(filters.live).toEqual({ publicationDate: { lte: NOW } })
		expect(filters.ended).toEqual({
			publicationDate: { lte: NOW },
			depublicationDate: { lte: NOW },
		})
		expect(filters.withdrawn).toEqual({ depublicationDate: { lte: NOW } })
		expect(filters.undated).toEqual({ publicationDate: { isnull: 'true' } })
		expect(filters.undatedWithdrawn).toEqual({
			publicationDate: { isnull: 'true' },
			depublicationDate: { lte: NOW },
		})
		expect(filters.upcoming).toEqual({ publicationDate: { gt: NOW } })
		expect(filters.upcomingWithdrawn).toEqual({
			publicationDate: { gt: NOW },
			depublicationDate: { lte: NOW },
		})
	})

	it('derives one status per row of the table, the invalid window in none', () => {
		expect(deriveStatusCounts(oneOfEachRow)).toEqual({
			total: 9,
			concept: 2,
			scheduled: 2,
			published: 2,
			depublished: 2,
			invalid: 1,
		})
	})

	it('counts a taken-down scheduled publication as depublished', () => {
		const counts = {
			...oneOfEachRow,
			total: 10,
			withdrawn: 3,
			upcoming: 4,
			upcomingWithdrawn: 1,
		}

		expect(deriveStatusCounts(counts)).toMatchObject({
			scheduled: 2,
			depublished: 3,
		})
	})

	it('leaves only scheduled and invalid open without the invalid-window count', () => {
		expect(deriveStatusCounts({ ...oneOfEachRow, invalid: null })).toEqual({
			total: 9,
			concept: 2,
			scheduled: null,
			published: 2,
			depublished: 2,
			invalid: null,
		})
	})

	it('refuses counts that do not add up to the total', () => {
		expect(deriveStatusCounts({ ...oneOfEachRow, total: 10 })).toBeNull()
	})

	it('refuses a missing count or a part larger than its whole', () => {
		expect(deriveStatusCounts({ ...oneOfEachRow, live: null })).toBeNull()
		expect(deriveStatusCounts({ ...oneOfEachRow, ended: 4 })).toBeNull()
		expect(deriveStatusCounts({ ...oneOfEachRow, invalid: 4 })).toBeNull()
	})
})
