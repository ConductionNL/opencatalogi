/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/**
 * Scenarios of openspec/specs/entity-typescript-models/spec.md that name no test of their own.
 *
 * @spec openspec/specs/entity-typescript-models/spec.md
 */
import { mockPublicationsData, Publication } from './index.js'

describe('Publication entity scenarios', () => {
	it('coerces the backend string flags of featured to a boolean', () => {
		const base = mockPublicationsData()[0]

		expect(new Publication({ ...base, featured: '1' } as never).featured).toBe(true)
		expect(new Publication({ ...base, featured: '' } as never).featured).toBe(false)
	})

	it('sets a missing anonymization object to its typed default', () => {
		const base = { ...mockPublicationsData()[0] } as Record<string, unknown>
		delete base.anonymization

		expect(new Publication(base as never).anonymization).toEqual({ anonymized: false, results: '' })
	})

	it('reports an empty title as "is verplicht"', () => {
		const publication = new Publication({ ...mockPublicationsData()[0], title: '' } as never)
		const result = publication.validate()

		expect(result.success).toBe(false)
		if (!result.success) {
			const issue = result.error.issues.find((i) => i.path[0] === 'title')
			expect(issue?.message).toBe('is verplicht')
		}
	})

	it('offers the class and the mock through the one barrel', () => {
		expect(typeof Publication).toBe('function')
		expect(typeof mockPublicationsData).toBe('function')
		expect(mockPublicationsData().length).toBeGreaterThan(0)
	})
})
