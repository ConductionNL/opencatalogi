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
 * Whether there is a window to send to and the created thing is an object.
 *
 * @param {*} object - The created object
 * @return {boolean} True when the event can be sent
 */
function isObjectInBrowser(object) {
	return (
		typeof window !== 'undefined'
		&& Boolean(object)
		&& typeof object === 'object'
	)
}

/**
 * Tell the walkthrough an object was created, so a step that waits on
 * `object-created` for this register and schema moves on.
 *
 * @param {{register: string, schema: string, object: object}} created - The register and schema slugs and the created object
 * @return {boolean} True when the event was sent
 * @spec openspec/specs/first-time-onboarding/spec.md#requirement-walkthrough-auto-starts-on-a-users-first-visit-and-teaches-the-publishing-journey-onb-003
 */
export function announceObjectCreated({ register, schema, object }) {
	if (!isObjectInBrowser(object)) {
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
 * @spec openspec/specs/first-time-onboarding/spec.md#requirement-walkthrough-auto-starts-on-a-users-first-visit-and-teaches-the-publishing-journey-onb-003
 */
export function slugOf(ref, list) {
	if (ref && typeof ref === 'object') {
		return objectSlug(ref)
	}
	if ((ref ?? '') === '') {
		return ''
	}
	return String(findBySlugRef(ref, list)?.slug || ref)
}

/**
 * The slug of a reference that is an object: its slug, id or uuid.
 *
 * @param {object} ref - The reference
 * @return {string} The slug, or ''
 */
function objectSlug(ref) {
	return String([ref.slug, ref.id, ref.uuid].find(Boolean) ?? '')
}

/**
 * The loaded item whose id or uuid is the reference.
 *
 * @param {string|number} ref - The reference
 * @param {Array<object>} list - The loaded registers or schemas
 * @return {object|undefined} The item, if loaded
 */
function findBySlugRef(ref, list) {
	return (list || []).find(
		(item) => String(item.id) === String(ref) || item.uuid === ref,
	)
}
