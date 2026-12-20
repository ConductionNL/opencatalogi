/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest review page's logic (harvest-conflict-policies 2.1 and 2.3):
 * the page lists exactly the conflict records OpenRegister's route returns,
 * over every OpenCatalogi source, and a bulk action reports per item.
 * Offline: axios is a stub whose methods are spied on.
 */
import axios from '@nextcloud/axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
	ACTIONS,
	bulkOutcome,
	bulkResolutions,
	datasetTitleOf,
	fetchConflicts,
	fetchReviewSources,
	publicationRoute,
	resolveSelection,
	reviewRows,
	reviewSources,
} from '../../src/services/harvestReview.js'

const feed = {
	id: 7,
	title: 'Regio open data',
	application: 'opencatalogi',
	targetRegister: '3',
	targetSchema: '9',
	config: { targetCatalog: 'c1' },
}
const other = { id: 8, title: 'Someone else', application: 'openregister' }

afterEach(() => {
	vi.restoreAllMocks()
})

describe('harvest review sources', () => {
	it("keeps only this app's sources", () => {
		expect(reviewSources([feed, other, null])).toEqual([feed])
	})

	it("asks OpenRegister for this app's sources and filters the answer again", async () => {
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({ data: { results: [feed, other] } })
		await expect(fetchReviewSources()).resolves.toEqual([feed])
		expect(get.mock.calls[0][1]).toEqual({
			params: { application: 'opencatalogi', _limit: 500 },
		})
	})

	it("reads a source's records with status conflict", async () => {
		const records = [{ id: 1 }, { id: 2 }]
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({ data: { results: records } })
		await expect(fetchConflicts(7)).resolves.toEqual(records)
		expect(get.mock.calls[0][0]).toContain(
			'/apps/openregister/api/sources/{id}/sync-records',
		)
		expect(get.mock.calls[0][1]).toEqual({ params: { status: 'conflict' } })
	})
})

describe('harvest review rows', () => {
	const record = (id, extra = {}) => ({
		id,
		externalId: 'ext-' + id,
		status: 'conflict',
		objectUuid: 'u' + id,
		conflictReason: 'local-edited',
		updated: '2026-11-28T09:12:00Z',
		mappedData: { title: 'Harvested ' + id },
		...extra,
	})

	it('renders exactly the records the route returns, with the local title first', () => {
		const conflicts = new Map([['7', [record(1), record(2)]]])
		const locals = new Map([
			['u1', { title: 'Local title 1' }],
			['u2', null],
		])
		const rows = reviewRows([feed], conflicts, locals, new Map([['c1', 'woo']]))
		expect(rows.map((row) => row.key)).toEqual(['7:1', '7:2'])
		expect(rows[0]).toMatchObject({
			title: 'Local title 1',
			dataset: 'Harvested 1',
			feed: 'Regio open data',
			reason: 'local-edited',
			since: '2026-11-28T09:12:00Z',
		})
		expect(rows[0].route).toEqual({
			name: 'PublicationDetail',
			params: { catalogSlug: 'woo', id: 'u1' },
		})
		// A publication that could not be read shows the harvested title.
		expect(rows[1].title).toBe('Harvested 2')
	})

	it('has no rows when no source has a conflict (the empty state)', () => {
		expect(
			reviewRows([feed], new Map([['7', []]]), new Map(), new Map()),
		).toEqual([])
		expect(reviewRows([], new Map(), new Map(), new Map())).toEqual([])
	})

	it('links a publication only when its catalogue slug is known', () => {
		expect(publicationRoute(feed, 'u1', new Map())).toBeNull()
		expect(
			publicationRoute(
				{ ...feed, config: {} },
				'u1',
				new Map([['c1', 'woo']]),
			),
		).toBeNull()
	})

	it('takes the dataset title from the mapped item, the raw item or the external id', () => {
		expect(datasetTitleOf({ mappedData: { title: 'Mapped' } })).toBe('Mapped')
		expect(
			datasetTitleOf({
				mappedData: null,
				rawData: { 'dct:title': { '@value': 'Raw' } },
			}),
		).toBe('Raw')
		expect(datasetTitleOf({ externalId: 'ext-9' })).toBe('ext-9')
	})
})

describe('harvest review bulk actions', () => {
	const rows = [
		{ key: '7:1', sourceId: '7', recordId: 1 },
		{ key: '7:2', sourceId: '7', recordId: 2 },
		{ key: '8:3', sourceId: '8', recordId: 3 },
	]

	it('groups a selection into one request per source', () => {
		const requests = bulkResolutions(rows, ACTIONS.keep)
		expect([...requests.keys()]).toEqual(['7', '8'])
		expect(requests.get('7')).toEqual([
			{ recordId: 1, action: 'keep-local' },
			{ recordId: 2, action: 'keep-local' },
		])
	})

	it('never merges in bulk', () => {
		expect(() => bulkResolutions(rows, ACTIONS.merge)).toThrow()
	})

	it('splits a mixed answer into settled and failed items with their reason', () => {
		expect(
			bulkOutcome('7', [
				{ recordId: 1, status: 200, record: {} },
				{
					recordId: 2,
					status: 403,
					error: 'You may not update this object',
				},
			]),
		).toEqual({
			settled: ['7:1'],
			failed: [{ key: '7:2', error: 'You may not update this object' }],
		})
	})

	it('lets two of three selected conflicts leave the queue and names the third with its reason', () => {
		expect(
			bulkOutcome('7', [
				{ recordId: 1, status: 200, record: {} },
				{
					recordId: 2,
					status: 403,
					error: 'You may not update this object',
				},
				{ recordId: 3, status: 200, record: {} },
			]),
		).toEqual({
			settled: ['7:1', '7:3'],
			failed: [{ key: '7:2', error: 'You may not update this object' }],
		})
	})

	it("posts each source's resolutions and keeps a failing source's items with its reason", async () => {
		const post = vi
			.spyOn(axios, 'post')
			.mockImplementation(async (url, body) => {
				if (body.resolutions[0].recordId === 3) {
					const error = new Error('refused')
					error.response = {
						status: 422,
						data: {
							error: 'resolutions must be a list of {recordId, action}',
						},
					}
					throw error
				}
				return {
					data: {
						results: [
							{ recordId: 1, status: 200 },
							{ recordId: 2, status: 403, error: 'Not allowed' },
						],
					},
				}
			})
		const outcome = await resolveSelection(rows, ACTIONS.harvested)
		expect(post).toHaveBeenCalledTimes(2)
		expect(post.mock.calls[0][0]).toContain('/sync-records/resolve')
		expect(post.mock.calls[0][1]).toEqual({
			resolutions: [
				{ recordId: 1, action: 'use-harvested' },
				{ recordId: 2, action: 'use-harvested' },
			],
		})
		expect(outcome).toEqual({
			settled: ['7:1'],
			failed: [
				{ key: '7:2', error: 'Not allowed' },
				{
					key: '8:3',
					error: 'resolutions must be a list of {recordId, action}',
				},
			],
		})
	})
})
