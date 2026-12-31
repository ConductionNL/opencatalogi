/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The walkthrough signal: announcing a created object and reading a slug from
 * a register or schema reference.
 */

import { announceObjectCreated, OBJECT_CREATED_EVENT, slugOf } from './walkthroughSignals.js'

describe('announceObjectCreated', () => {
	let received

	const listener = (event) => received.push(event)

	beforeEach(() => {
		received = []
		window.addEventListener(OBJECT_CREATED_EVENT, listener)
	})

	afterEach(() => {
		window.removeEventListener(OBJECT_CREATED_EVENT, listener)
	})

	it('sends the walkthrough event with the register, schema and object', () => {
		const object = { id: 7 }

		const sent = announceObjectCreated({ register: 'publications', schema: 'publication', object })

		expect(sent).toBe(true)
		expect(received).toHaveLength(1)
		expect(received[0].type).toBe('cn-walkthrough:object-created')
		expect(received[0].detail).toEqual({ register: 'publications', schema: 'publication', object })
	})

	it('sends empty slugs when the register or schema is missing', () => {
		announceObjectCreated({ object: { id: 1 } })

		expect(received[0].detail.register).toBe('')
		expect(received[0].detail.schema).toBe('')
	})

	it.each([[null], [undefined], ['text'], [0]])('sends nothing for the created thing %p', (object) => {
		const sent = announceObjectCreated({ register: 'r', schema: 's', object })

		expect(sent).toBe(false)
		expect(received).toHaveLength(0)
	})
})

describe('slugOf', () => {
	const list = [
		{ id: 3, uuid: 'uuid-3', slug: 'publications' },
		{ id: 4, uuid: 'uuid-4' },
	]

	it('answers the slug of a reference that is an object, before its id or uuid', () => {
		expect(slugOf({ slug: 'a', id: 1, uuid: 'u' }, [])).toBe('a')
		expect(slugOf({ id: 1, uuid: 'u' }, [])).toBe('1')
		expect(slugOf({ uuid: 'u' }, [])).toBe('u')
		expect(slugOf({}, [])).toBe('')
	})

	it('answers an empty string for a missing reference', () => {
		expect(slugOf(null, list)).toBe('')
		expect(slugOf(undefined, list)).toBe('')
		expect(slugOf('', list)).toBe('')
	})

	it('looks an id or uuid up in the loaded list and answers its slug', () => {
		expect(slugOf(3, list)).toBe('publications')
		expect(slugOf('3', list)).toBe('publications')
		expect(slugOf('uuid-3', list)).toBe('publications')
	})

	it('answers the reference itself when the item is not loaded or has no slug', () => {
		expect(slugOf('unknown', list)).toBe('unknown')
		expect(slugOf(4, list)).toBe('4')
		expect(slugOf('x', null)).toBe('x')
	})

	it('keeps a reference of zero rather than treating it as missing', () => {
		expect(slugOf(0, [])).toBe('0')
	})
})
