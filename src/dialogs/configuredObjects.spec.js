/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The OpenRegister object endpoints of the register and schema a dialog is
 * configured with.
 */

import { loadState } from '@nextcloud/initial-state'
import { configuredObjectsUrl, configuredObjectUrl } from './configuredObjects.js'

jest.mock('@nextcloud/initial-state', () => ({ loadState: jest.fn() }))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, params) => path.replace(/\{(\w+)\}/g, (_, key) => params[key]),
}))

const STATE_KEYS = { register: 'reg_key', schema: 'schema_key' }

describe('configuredObjects', () => {
	beforeEach(() => {
		loadState.mockImplementation((app, key, fallback) => ({
			reg_key: 'publications',
			schema_key: 'publication',
		}[key] ?? fallback))
	})

	it('builds the list endpoint of the configured register and schema', () => {
		expect(configuredObjectsUrl(STATE_KEYS)).toBe('/apps/openregister/api/objects/publications/publication')
	})

	it('builds the endpoint of one object in the configured register and schema', () => {
		expect(configuredObjectUrl(STATE_KEYS, 'abc-1')).toBe('/apps/openregister/api/objects/publications/publication/abc-1')
	})

	it('reads both keys from the opencatalogi initial state with an empty fallback', () => {
		configuredObjectsUrl(STATE_KEYS)

		expect(loadState).toHaveBeenCalledWith('opencatalogi', 'reg_key', '')
		expect(loadState).toHaveBeenCalledWith('opencatalogi', 'schema_key', '')
	})

	it('leaves the register and schema empty when the state does not hold them', () => {
		loadState.mockImplementation((app, key, fallback) => fallback)

		expect(configuredObjectsUrl(STATE_KEYS)).toBe('/apps/openregister/api/objects//')
	})
})
