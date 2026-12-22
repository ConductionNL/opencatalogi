/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The permission set App.vue hands the navigation: Nextcloud keeps the admin
 * flag out of `permissions`, so the app adds it for administrators.
 */

import App from './App.vue'

// @nextcloud/auth and @nextcloud/axios ship ESM that Jest does not transform.
jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'tok' }))
jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn() },
}))

// App's child components are not under test; their imports pull in ESM Jest does not transform.
jest.mock('./dialogs/Dialogs.vue', () => ({
	__esModule: true,
	default: { name: 'Dialogs' },
}))
jest.mock('./modals/Modals.vue', () => ({
	__esModule: true,
	default: { name: 'Modals' },
}))
jest.mock('./components/InstanceBanners.vue', () => ({
	__esModule: true,
	default: { name: 'InstanceBanners' },
}))
jest.mock('./components/StagingBanner.vue', () => ({
	__esModule: true,
	default: { name: 'StagingBanner' },
}))
jest.mock('./navigation/CatalogNavigation.vue', () => ({
	__esModule: true,
	default: { name: 'CatalogNavigation' },
}))

/**
 * The permission set App computes for the given Nextcloud globals.
 *
 * @param {object} oc The `window.OC` stub.
 * @return {string[]} The permission set.
 */
function permissionsFor(oc) {
	window.OC = oc
	return App.computed.permissions.call({})
}

describe('App permissions', () => {
	const original = window.OC

	afterEach(() => {
		window.OC = original
	})

	it('adds admin to the permission set of an administrator', () => {
		const set = permissionsFor({
			currentUser: { permissions: ['read'] },
			isUserAdmin: () => true,
		})

		expect(set).toEqual(['read', 'admin'])
	})

	it('leaves admin out for a user who is not an administrator', () => {
		const set = permissionsFor({
			currentUser: { permissions: ['read'] },
			isUserAdmin: () => false,
		})

		expect(set).toEqual(['read'])
	})
})
