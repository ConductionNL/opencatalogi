/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import { getCurrentUser } from '@nextcloud/auth'
import { ref } from 'vue'
import { getCurrentUserGroups } from '../services/nextcloudGroups.js'

const isAdmin = ref(false)
const loaded = ref(false)
let pending = null

/**
 * Settle whether the current user is an admin: from the page when Nextcloud
 * printed a user into it, else from the user's groups.
 *
 * @return {Promise<void>}
 * @spec openspec/specs/admin-settings/spec.md
 */
function load() {
	if (pending) return pending
	// Nextcloud prints the user and its admin flag (member of `admin`) into every
	// page, so a logged-in page needs no cloud/user request for it.
	const user = getCurrentUser()
	if (user) {
		isAdmin.value = user.isAdmin === true
		loaded.value = true
		pending = Promise.resolve()
		return pending
	}
	pending = getCurrentUserGroups()
		.then((groups) => {
			isAdmin.value = Array.isArray(groups) && groups.includes('admin')
		})
		.catch(() => {
			isAdmin.value = false
		})
		.finally(() => {
			loaded.value = true
		})
	return pending
}

/** @spec openspec/specs/admin-settings/spec.md */
export function useIsAdmin() {
	if (!loaded.value) load()
	return { isAdmin, loaded }
}
