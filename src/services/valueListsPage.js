/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Behaviour of the public value-lists page, kept apart from the entry point
 * so it can be tested on a plain DOM.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */

/**
 * Wire the picker and the copy buttons of the page.
 *
 * @param {Document} root The page.
 * @param {Navigator} navigator Where the clipboard is.
 * @return {number} The number of copy buttons wired.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */
export function bindValueListsPage(root, navigator) {
	const picker = root.querySelector('select[data-autosubmit="true"]')
	if (picker !== null && picker.form !== null) {
		picker.addEventListener('change', () => picker.form.submit())
	}

	const buttons = root.querySelectorAll('.oc-value-lists__copy')
	buttons.forEach((button) => {
		button.addEventListener('click', () => copyUri(button, navigator))
	})

	return buttons.length
}

/**
 * Put one button's URI on the clipboard and say so on the button.
 *
 * @param {HTMLButtonElement} button The button, carrying `data-uri` and `data-copied`.
 * @param {Navigator} navigator Where the clipboard is.
 * @return {Promise<boolean>} Whether the URI was copied.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */
export function copyUri(button, navigator) {
	const uri = button.dataset.uri ?? ''
	if (uri === '' || navigator.clipboard === undefined) {
		return Promise.resolve(false)
	}

	const label = button.textContent
	return navigator.clipboard.writeText(uri).then(
		() => {
			button.textContent = button.dataset.copied ?? label
			setTimeout(() => {
				button.textContent = label
			}, 2000)
			return true
		},
		() => false,
	)
}
