/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the publication merge and migration handlers (Vitest offline suite).
 */
import { describe, expect, it, vi } from 'vitest'
import { createPublicationActionHandlers } from '../../src/services/publicationActions.js'

function stores() {
	return {
		objectStore: { setSelectedObjects: vi.fn(), setActiveObject: vi.fn() },
		navigationStore: {
			setModal: vi.fn(),
			setDialog: vi.fn(),
			setTransferData: vi.fn(),
		},
	}
}

describe('publication merge', () => {
	it('opens the merge modal at step 2 with the first as source and the second as target', () => {
		const s = stores()
		const a = { id: 'a' }
		const b = { id: 'b' }

		expect(
			createPublicationActionHandlers(s).openPublicationMerge({
				objects: [a, b],
			}),
		).toBe(true)
		expect(s.navigationStore.setTransferData).toHaveBeenCalledWith({
			mergeSource: a,
			mergeTarget: b,
			startStep: 2,
		})
		expect(s.navigationStore.setModal).toHaveBeenCalledWith('mergeObject')
	})

	it('refuses any other number of publications with a translated error', () => {
		const s = stores()
		const showError = vi.fn()
		const t = vi.fn((app, text) => `[${app}] ${text}`)
		const handlers = createPublicationActionHandlers({ ...s, showError, t })

		expect(handlers.openPublicationMerge({ objects: [{ id: 'a' }] })).toBe(false)
		expect(handlers.openPublicationMerge({})).toBe(false)
		expect(showError).toHaveBeenCalledWith(
			'[opencatalogi] Select exactly two publications to merge',
		)
		expect(showError).toHaveBeenCalledTimes(2)
		expect(s.navigationStore.setModal).not.toHaveBeenCalled()
	})

	it('works with the default error reporter', () => {
		const s = stores()
		expect(
			createPublicationActionHandlers(s).openPublicationMerge({ objects: [] }),
		).toBe(false)
	})
})

describe('publication migration', () => {
	it('selects a copy of the publications and opens the migration modal', () => {
		const s = stores()
		const objects = [{ id: 1 }, { id: 2 }, { id: 3 }]

		expect(
			createPublicationActionHandlers(s).openPublicationMigration({ objects }),
		).toBe(true)
		expect(s.objectStore.setSelectedObjects).toHaveBeenCalledWith(objects)
		expect(s.objectStore.setSelectedObjects.mock.calls[0][0]).not.toBe(objects)
		expect(s.navigationStore.setModal).toHaveBeenCalledWith('migrationObject')
	})

	it('opens nothing without a selection', () => {
		const s = stores()

		expect(createPublicationActionHandlers(s).openPublicationMigration({})).toBe(
			false,
		)
		expect(s.objectStore.setSelectedObjects).not.toHaveBeenCalled()
		expect(s.navigationStore.setModal).not.toHaveBeenCalled()
	})
})
