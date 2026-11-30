/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the harvest feed page reads from OpenRegister's records and runs
 * (harvest-observability, REQ-HOB-002).
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
import { describe, expect, it } from 'vitest'
import {
	errorTrend,
	recordCounts,
	runRow,
	summaryOf,
	TREND_RUNS,
} from '../../src/services/harvestFeedDetail.js'

describe('the harvest feed page', () => {
	it('counts the records per status and the tombstoned ones', () => {
		expect(
			recordCounts([
				{ status: 'imported' },
				{ status: 'conflict', tombstoned: true },
				{ status: 'imported' },
				{},
			]),
		).toEqual({
			byStatus: [
				{ status: 'conflict', count: 1 },
				{ status: 'imported', count: 2 },
				{ status: 'unknown', count: 1 },
			],
			tombstoned: 1,
			total: 4,
		})
		expect(recordCounts(null)).toEqual({ byStatus: [], tombstoned: 0, total: 0 })
	})

	it('reads a run row from the run and its summary', () => {
		const row = runRow({
			uuid: 'run-1',
			status: 'completed',
			created: '2026-11-28T03:15:00Z',
			updated: '2026-11-28T03:16:05Z',
			items: [
				{
					status: 'partial',
					created: 2,
					errors: '1',
					errorList: [{ externalId: 'x', message: 'y' }],
				},
			],
		})
		expect(row).toEqual({
			id: 'run-1',
			started: '2026-11-28T03:15:00Z',
			seconds: 65,
			status: 'partial',
			counters: {
				created: 2,
				updated: 0,
				unchanged: 0,
				conflicts: 0,
				rejected: 0,
				tombstoned: 0,
				errors: 1,
			},
			errorList: [{ externalId: 'x', message: 'y' }],
		})
		expect(
			runRow({ id: 9, status: 'running', created: '2026-11-28T03:15:00Z' }),
		).toMatchObject({ id: '9', seconds: null, status: 'running', errorList: [] })
		expect(summaryOf({ items: ['not a summary'] })).toEqual({})
	})

	it('reads the summary from an OpenRegister run item, which wraps it in json', () => {
		const summary = {
			status: 'partial',
			created: 2,
			errors: 1,
			errorList: [
				{
					externalId: 'https://data.example.nl/dataset/speelplaatsen',
					message: 'dct:title: Less than 1 values',
				},
			],
		}
		const run = {
			uuid: 'run-1',
			status: 'stopped',
			items: [{ json: summary, binary: [], pairedItem: { item: 0 } }],
		}
		expect(summaryOf(run)).toEqual(summary)
		const row = runRow(run)
		expect(row.status).toBe('partial')
		expect(row.errorList).toEqual(summary.errorList)
	})

	it('keeps at most 100 errors of a run', () => {
		const errorList = Array.from({ length: 150 }, (_, i) => ({
			externalId: String(i),
			message: 'refused',
		}))
		expect(runRow({ items: [{ errorList }] }).errorList).toHaveLength(100)
	})

	it('draws the errors of the last runs oldest first, against the highest count', () => {
		const rows = Array.from({ length: TREND_RUNS + 5 }, (_, i) =>
			runRow({ uuid: 'r' + i, items: [{ errors: i === 0 ? 4 : i % 2 }] }),
		)
		const trend = errorTrend(rows)
		expect(trend).toHaveLength(TREND_RUNS)
		expect(trend[TREND_RUNS - 1]).toMatchObject({
			id: 'r0',
			errors: 4,
			share: 1,
		})
		expect(trend[TREND_RUNS - 2]).toMatchObject({
			id: 'r1',
			errors: 1,
			share: 0.25,
		})
		expect(errorTrend([runRow({ uuid: 'a', items: [{}] })])).toEqual([
			{ id: 'a', started: null, errors: 0, share: 0 },
		])
	})
})
