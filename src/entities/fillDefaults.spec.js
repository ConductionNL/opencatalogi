/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Reading an entity's fields from raw data with their defaults.
 */

import { fillDefaults, objectOr } from './fillDefaults.js'

describe('fillDefaults', () => {
	it('keeps the data value of every field that has one', () => {
		const filled = fillDefaults({ title: 'Report', count: 3 }, { title: '', count: 0 })

		expect(filled).toEqual({ title: 'Report', count: 3 })
	})

	it('uses the default wherever the data value is falsy', () => {
		const filled = fillDefaults(
			{ title: '', count: 0, flag: false, note: null, other: undefined },
			{ title: 'Untitled', count: 5, flag: true, note: 'none', other: 'x' },
		)

		expect(filled).toEqual({ title: 'Untitled', count: 5, flag: true, note: 'none', other: 'x' })
	})

	it('uses every default when the data is missing', () => {
		expect(fillDefaults(null, { a: 1, b: 'two' })).toEqual({ a: 1, b: 'two' })
		expect(fillDefaults(undefined, { a: 1 })).toEqual({ a: 1 })
	})

	it('reads only the fields of the table, in its order', () => {
		const filled = fillDefaults({ b: 2, a: 1, extra: 'x' }, { a: 0, b: 0 })

		expect(Object.keys(filled)).toEqual(['a', 'b'])
	})

	it('hands each entity its own copy of a list or object default', () => {
		const defaults = { tags: ['a'], meta: { k: 1 } }

		const first = fillDefaults({}, defaults)
		const second = fillDefaults({}, defaults)
		first.tags.push('b')
		first.meta.k = 2

		expect(second.tags).toEqual(['a'])
		expect(second.meta).toEqual({ k: 1 })
		expect(defaults.tags).toEqual(['a'])
		expect(defaults.meta).toEqual({ k: 1 })
	})

	it('keeps the data value itself, not a copy, of a truthy list', () => {
		const tags = ['x']

		expect(fillDefaults({ tags }, { tags: [] }).tags).toBe(tags)
	})
})

describe('objectOr', () => {
	it('answers a truthy non-array value', () => {
		const value = { a: 1 }

		expect(objectOr(value, {})).toBe(value)
		expect(objectOr('text', 'fallback')).toBe('text')
	})

	it('answers the fallback for an array, which is how the backend sends an empty object', () => {
		const fallback = { empty: true }

		expect(objectOr([], fallback)).toBe(fallback)
		expect(objectOr(['x'], fallback)).toBe(fallback)
	})

	it('answers the fallback for a falsy value', () => {
		expect(objectOr(null, 'f')).toBe('f')
		expect(objectOr(undefined, 'f')).toBe('f')
		expect(objectOr(0, 'f')).toBe('f')
		expect(objectOr('', 'f')).toBe('f')
	})
})
