/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * useIsAdmin: a logged-in page answers from the user Nextcloud printed into it
 * (no cloud/user request); without one it asks for the user's groups.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({
	getCurrentUser: vi.fn(),
	getCurrentUserGroups: vi.fn(),
}))

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: mocks.getCurrentUser }))
vi.mock('../../src/services/nextcloudGroups.js', () => ({
	getCurrentUserGroups: mocks.getCurrentUserGroups,
}))

/**
 * A fresh copy of the composable, so its module-level state starts empty.
 *
 * @return {Promise<Function>} useIsAdmin
 */
async function freshUseIsAdmin() {
	vi.resetModules()
	return (await import('../../src/composables/useIsAdmin.js')).useIsAdmin
}

describe('useIsAdmin', () => {
	beforeEach(() => {
		mocks.getCurrentUser.mockReset()
		mocks.getCurrentUserGroups.mockReset()
	})

	it('takes an admin from the page without asking for the groups', async () => {
		mocks.getCurrentUser.mockReturnValue({
			uid: 'admin',
			displayName: 'Admin',
			isAdmin: true,
		})
		const { isAdmin, loaded } = (await freshUseIsAdmin())()
		expect(isAdmin.value).toBe(true)
		expect(loaded.value).toBe(true)
		expect(mocks.getCurrentUserGroups).not.toHaveBeenCalled()
	})

	it('takes a non-admin from the page without asking for the groups', async () => {
		mocks.getCurrentUser.mockReturnValue({
			uid: 'pieter',
			displayName: 'Pieter',
			isAdmin: false,
		})
		const { isAdmin, loaded } = (await freshUseIsAdmin())()
		expect(isAdmin.value).toBe(false)
		expect(loaded.value).toBe(true)
		expect(mocks.getCurrentUserGroups).not.toHaveBeenCalled()
	})

	it('asks for the groups once when the page carries no user', async () => {
		mocks.getCurrentUser.mockReturnValue(null)
		mocks.getCurrentUserGroups.mockResolvedValue(['admin', 'staff'])
		const useIsAdmin = await freshUseIsAdmin()
		const { isAdmin, loaded } = useIsAdmin()
		useIsAdmin()
		await vi.waitFor(() => expect(loaded.value).toBe(true))
		expect(isAdmin.value).toBe(true)
		expect(mocks.getCurrentUserGroups).toHaveBeenCalledTimes(1)
	})
})
