/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The conflict modal's logic (harvest-conflict-policies 2.2): only differing
 * fields are offered, never a protected or provenance field, a merge sends a
 * side for every offered field, and a 403 keeps the conflict with its message.
 * Offline: axios is a stub whose methods are spied on.
 */
import axios from '@nextcloud/axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
	ACTIONS,
	differingFields,
	hiddenFields,
	mergeFields,
	refusalMessage,
	resolveConflict,
	valueText,
} from '../../src/services/harvestReview.js'

const t = (app, text) => text
const source = {
	id: 7,
	protectedFields: ['organisation'],
	provenance: { externalIdProperty: 'sourceId', sourceProperty: 'harvestSource' },
}

afterEach(() => {
	vi.restoreAllMocks()
})

describe('harvest conflict fields', () => {
	const local = {
		id: 'u1',
		title: 'Local title',
		summary: 'Local summary',
		keywords: ['a'],
		organisation: 'org-1',
		sourceId: 'ext-1',
		'@self': { id: 'u1' },
	}
	const record = {
		mappedData: {
			title: 'Harvested title',
			summary: 'Local summary',
			keywords: ['a', 'b'],
			sourceId: 'ext-1-new',
			harvestSource: 'feed-uuid',
			'@self': { id: 'x' },
			description: '',
		},
	}

	it('offers only the properties that differ', () => {
		expect(
			differingFields(record, local, source).map((field) => field.name),
		).toEqual(['title', 'keywords'])
	})

	it('never offers a protected or provenance property', () => {
		const names = differingFields(
			record,
			{ ...local, organisation: 'other' },
			source,
		).map((field) => field.name)
		expect(names).not.toContain('organisation')
		expect(names).not.toContain('sourceId')
		expect(names).not.toContain('harvestSource')
		expect([...hiddenFields(source)]).toEqual(
			expect.arrayContaining([
				'organisation',
				'sourceId',
				'harvestSource',
				'id',
				'uuid',
			]),
		)
	})

	it('offers nothing when OpenRegister could not map the item', () => {
		expect(
			differingFields(
				{ mappedData: null, mappingError: 'boom' },
				local,
				source,
			),
		).toEqual([])
	})

	it('shows both sides with ours and theirs', () => {
		expect(differingFields(record, local, source)[0]).toEqual({
			name: 'title',
			ours: 'Local title',
			theirs: 'Harvested title',
		})
		expect(valueText(['a', 'b'])).toBe('a, b')
		expect(valueText({ a: 1 })).toBe('{"a":1}')
		expect(valueText(null)).toBe('')
	})
})

describe('harvest conflict decisions', () => {
	it('sends a side for every offered field, ours unless harvested was picked', () => {
		expect(
			mergeFields([{ name: 'title' }, { name: 'summary' }], {
				title: 'harvested',
			}),
		).toEqual({ title: 'harvested', summary: 'local' })
	})

	it('posts a merge with its fields and other actions without', async () => {
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { status: 'imported' } })
		await resolveConflict(7, 3, ACTIONS.merge, { title: 'harvested' })
		await resolveConflict(7, 3, ACTIONS.keep)
		expect(post.mock.calls[0][0]).toContain('/sync-records/{recordId}/resolve')
		expect(post.mock.calls[0][1]).toEqual({
			action: 'merge',
			fields: { title: 'harvested' },
		})
		expect(post.mock.calls[1][1]).toEqual({ action: 'keep-local' })
	})

	it('a 403 says the publication may not be changed, so the conflict stays', async () => {
		const refused = new Error('refused')
		refused.response = { status: 403, data: { error: 'Forbidden' } }
		vi.spyOn(axios, 'post').mockRejectedValue(refused)
		await expect(resolveConflict(7, 3, ACTIONS.harvested)).rejects.toBe(refused)
		expect(refusalMessage(refused, t)).toBe(
			'You may not change this publication',
		)
	})

	it('names an already decided conflict and passes other reasons on', () => {
		expect(refusalMessage({ response: { status: 409 } }, t)).toBe(
			'This conflict was already decided',
		)
		expect(
			refusalMessage(
				{
					response: {
						status: 422,
						data: { error: 'A merge needs fields' },
					},
				},
				t,
			),
		).toBe('A merge needs fields')
		expect(refusalMessage(new Error('network'), t)).toBe(
			'The decision could not be saved',
		)
	})
})
