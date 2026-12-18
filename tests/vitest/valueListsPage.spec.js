/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The public value-lists page's picker and copy buttons, on plain stand-ins
 * for the DOM (this suite runs in node).
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */
import { describe, expect, it, vi } from 'vitest'
import { bindValueListsPage, copyUri } from '../../src/services/valueListsPage.js'

/**
 * An element that records its listeners.
 *
 * @param {object} props Extra properties.
 * @return {object} The element.
 */
function element(props = {}) {
	const listeners = {}
	return {
		...props,
		listeners,
		addEventListener: (type, handler) => {
			listeners[type] = handler
		},
	}
}

/**
 * A copy button as the template renders it.
 *
 * @param {string} uri The URI it copies.
 * @return {object} The button.
 */
function button(uri) {
	return element({ textContent: 'Copy', dataset: { uri, copied: 'Copied' } })
}

describe('the value-lists page', () => {
	it('submits the picker form when another list is chosen', () => {
		const form = { submit: vi.fn() }
		const picker = element({ form })
		const root = {
			querySelector: () => picker,
			querySelectorAll: () => [],
		}

		bindValueListsPage(root, {})
		picker.listeners.change()

		expect(form.submit).toHaveBeenCalledOnce()
	})

	it('wires one copy action per URI', () => {
		const buttons = [
			button('https://identifier.overheid.nl/tooi/def/thes/kern/c_a'),
			button('https://identifier.overheid.nl/tooi/def/thes/kern/c_b'),
		]
		const root = {
			querySelector: () => null,
			querySelectorAll: () => buttons,
		}

		expect(bindValueListsPage(root, {})).toBe(2)
		expect(typeof buttons[0].listeners.click).toBe('function')
	})

	it('puts the URI on the clipboard and says so on the button', async () => {
		const writeText = vi.fn(() => Promise.resolve())
		const target = button(
			'https://identifier.overheid.nl/tooi/def/thes/kern/c_a',
		)

		await expect(copyUri(target, { clipboard: { writeText } })).resolves.toBe(
			true,
		)

		expect(writeText).toHaveBeenCalledWith(
			'https://identifier.overheid.nl/tooi/def/thes/kern/c_a',
		)
		expect(target.textContent).toBe('Copied')
	})

	it('copies nothing without a clipboard or a URI, and a refused write is no copy', async () => {
		await expect(copyUri(button('https://example.org/x'), {})).resolves.toBe(
			false,
		)
		await expect(
			copyUri(button(''), { clipboard: { writeText: vi.fn() } }),
		).resolves.toBe(false)

		const refused = button('https://example.org/x')
		await expect(
			copyUri(refused, {
				clipboard: { writeText: () => Promise.reject(new Error('denied')) },
			}),
		).resolves.toBe(false)
		expect(refused.textContent).toBe('Copy')
	})
})
