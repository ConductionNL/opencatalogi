/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Retention review page's handlers: a row or a selection opens the
 * decision dialog with the decision its action names.
 */

import manifestFragment from '../manifest.d/retention-review-queue.json'
import { createRetentionActionHandlers } from './retentionActions.js'

/**
 * @param {object} [headers] The response headers of the report render.
 * @return {{handlers: object, navigationStore: object, axios: object, save: Function}} Handlers over doubles.
 */
function setup(headers = {}) {
	const navigationStore = { setDialog: jest.fn() }
	const axios = { post: jest.fn().mockResolvedValue({ data: 'csv-bytes', headers }) }
	const save = jest.fn()
	const handlers = createRetentionActionHandlers({
		navigationStore,
		generateUrl: (path) => `/index.php${path}`,
		axios,
		save,
		now: () => new Date('2026-12-30T10:00:00Z'),
	})
	return { handlers, navigationStore, axios, save }
}

describe('Retention review handlers', () => {
	it('opens the decision dialog on the clicked row', () => {
		const { handlers, navigationStore } = setup()
		const item = { id: 'p1', title: 'Convenant leerlingenvervoer' }

		handlers.openRetentionDecision({ actionId: 'extend', item })

		expect(navigationStore.setDialog).toHaveBeenCalledWith('retentionDecision', {
			decision: 'extend',
			ids: ['p1'],
			publications: [item],
		})
	})

	it('opens it on the selection, by id', () => {
		const { handlers, navigationStore } = setup()

		handlers.openRetentionDecision({
			actionId: 'archive',
			selectedIds: ['p1', 'p2'],
			count: 2,
		})

		expect(navigationStore.setDialog).toHaveBeenCalledWith('retentionDecision', {
			decision: 'archive',
			ids: ['p1', 'p2'],
			publications: [],
		})
	})

	it('downloads the retention report from the report engine', async () => {
		const { handlers, axios, save } = setup({
			'content-disposition': 'attachment; filename="retention-2026.csv"',
		})

		const filename = await handlers.downloadRetentionReport()

		expect(axios.post).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/reports/generate',
			{ templateId: 'retention', from: '1900-01-01', to: '2026-12-30', format: 'csv' },
			{ responseType: 'blob' },
		)
		expect(save).toHaveBeenCalledWith('csv-bytes', 'retention-2026.csv')
		expect(filename).toBe('retention-2026.csv')
	})

	it('names the file itself when the engine sends no name', async () => {
		const { handlers, save } = setup()

		await handlers.downloadRetentionReport()

		expect(save).toHaveBeenCalledWith('csv-bytes', 'retention-report.csv')
	})

	it('names only these handlers and only the three decisions on the page', () => {
		const { handlers } = setup()
		const page = manifestFragment.pages.find((p) => p.id === 'RetentionReview')
		const declared = [
			...page.config.actions,
			...page.config.bulkActions,
			...page.config.headerActions,
		]

		for (const action of declared) {
			expect(Object.keys(handlers)).toContain(action.handler)
		}
		expect(
			[...page.config.actions, ...page.config.bulkActions].map((a) => a.id),
		).toEqual([
			'extend',
			'depublish',
			'archive',
			'extend',
			'depublish',
			'archive',
		])
	})
})
