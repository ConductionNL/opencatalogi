/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Local fix for `@conduction/nextcloud-vue` 2.129.0 `utils/objectLock.js`, swapped in at build time by
 * webpack.config.js (`libraryPatches`) so this release does not take a library update.
 *
 * The library treats a lock whose `expiresAt` has passed as no lock, but OpenRegister stores the lock's end as
 * `expiration` (with `created` and `duration`), so an expired lock kept its padlock in every table. This module hands
 * the library's own helpers the record with `expiresAt` filled from `expiration`, and changes nothing else.
 *
 * Drop it, and its entry in webpack.config.js, once the library reads `expiration` itself.
 *
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */

import * as library from '@conduction/nextcloud-vue/dist/esm/utils/objectLock.js'

/**
 * The record with its lock's `expiresAt` taken from OpenRegister's `expiration` when only that is set. A record
 * without a lock, or whose lock already has `expiresAt`, comes back as it is.
 *
 * @param {object|null} object The record, with its metadata under `@self` or at the top level.
 * @return {object|null} The record the library can read the expiry from.
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */
export function withLockExpiry(object) {
	const lock = library.readLockPayload(object)
	if (!lock || lock.expiresAt || !lock.expiration) {
		return object
	}
	const locked = { ...lock, expiresAt: lock.expiration }
	if (object['@self']) {
		return { ...object, '@self': { ...object['@self'], locked } }
	}
	return { ...object, locked }
}

/**
 * The library's readLockPayload, with `expiresAt` filled in.
 *
 * @param {object|null} object The record.
 * @return {object|null} The lock payload, or null when there is none.
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */
export function readLockPayload(object) {
	return library.readLockPayload(withLockExpiry(object))
}

/**
 * The library's isObjectLocked, which now sees an expired OpenRegister lock as no lock.
 *
 * @param {object|null} object The record.
 * @return {boolean} True when an unexpired lock is held.
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */
export function isObjectLocked(object) {
	return library.isObjectLocked(withLockExpiry(object))
}

/**
 * The library's lockHolder, unchanged: the holder does not depend on the expiry.
 *
 * @param {object|null} object The record.
 * @return {string|null} The holder's display name or uid, or null.
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */
export function lockHolder(object) {
	return library.lockHolder(object)
}

/**
 * The library's isLockedByCurrentUser, which now sees an expired OpenRegister lock as no lock.
 *
 * @param {object|null} object The record.
 * @return {boolean} True when the current user holds an unexpired lock.
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */
export function isLockedByCurrentUser(object) {
	return (
		library.isObjectLocked(withLockExpiry(object))
		&& library.isLockedByCurrentUser(object)
	)
}

/**
 * The library's resolveObjectLock, which now resolves an expired OpenRegister lock as unlocked.
 *
 * @param {object|null} object The record.
 * @return {{locked: boolean, byMe: boolean, holder: string|null, expiresAt: Date|null}} The state.
 * @spec openspec/changes/library-patches-for-the-release/specs/library-patches/spec.md#requirement-an-expired-object-lock-shows-no-padlock-lpr-001
 */
export function resolveObjectLock(object) {
	return library.resolveObjectLock(withLockExpiry(object))
}
