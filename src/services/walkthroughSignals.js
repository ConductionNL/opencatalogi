/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * The window event the walkthrough listens for (nextcloud-vue
 * `utils/walkthroughSignals.js`). The library's own stores and forms send it
 * on every create; OpenCatalogi's object store and publication dialog write
 * through their own fetch, so they send it themselves.
 *
 * @type {string}
 */
export const OBJECT_CREATED_EVENT = 'cn-walkthrough:object-created'

/**
 * Tell the walkthrough an object was created, so a step that waits on
 * `object-created` for this register and schema moves on.
 *
 * @param {{register: string, schema: string, object: object}} created - The register and schema slugs and the created object
 * @return {boolean} True when the event was sent
 * @spec openspec/specs/first-time-onboarding/spec.md#requirement-walkthrough-auto-starts-on-a-users-first-visit-and-teaches-the-publishing-journey-onb-003
 */
export function announceObjectCreated({ register, schema, object }) {
	if (typeof window === 'undefined' || !object || typeof object !== 'object') {
		return false
	}
	window.dispatchEvent(
		new CustomEvent(OBJECT_CREATED_EVENT, {
			detail: { register: register || '', schema: schema || '', object },
		}),
	)
	return true
}

/**
 * The slug of a register or schema reference, which a manifest's `advanceOn`
 * names, looked up in the loaded list when the reference is an id.
 *
 * @param {string|number|object|null} ref - The reference
 * @param {Array<object>} list - The loaded registers or schemas
 * @return {string} The slug, the reference itself, or ''
 */
export function slugOf(ref, list) {
	if (ref && typeof ref === 'object') {
		return String(ref.slug || ref.id || ref.uuid || '')
	}
	if (ref === null || ref === undefined || ref === '') {
		return ''
	}
	const hit = (list || []).find(
		(item) => String(item.id) === String(ref) || item.uuid === ref,
	)
	return String(hit?.slug || ref)
}
