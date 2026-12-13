/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A move made outside the status card (the page's Actions menu) that makes the
 * publication public or scheduled is announced by the card (REQ-OFA-003).
 *
 * @spec openspec/changes/officer-flow-accessibility/tasks.md#task-3.2
 */
import { outsideMoveOutcome } from './publicationVisibility.js'

describe('outsideMoveOutcome', () => {
	it('names a move into public', () => {
		expect(outsideMoveOutcome('approved', 'public')).toBe('public')
	})

	it('names a move into scheduled', () => {
		expect(outsideMoveOutcome('approved', 'scheduled')).toBe('scheduled')
	})

	it('says nothing when the state did not change', () => {
		expect(outsideMoveOutcome('public', 'public')).toBe('')
	})

	it('says nothing before the card knew a state', () => {
		expect(outsideMoveOutcome('', 'public')).toBe('')
	})

	it('says nothing for other moves', () => {
		expect(outsideMoveOutcome('draft', 'in_review')).toBe('')
		expect(outsideMoveOutcome('public', 'withdrawn')).toBe('')
	})
})
