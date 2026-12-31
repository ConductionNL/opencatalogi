/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The injection key shared by AppTabs and AppTab.
 */

import { TABS_CONTEXT } from './tabsContext.js'

describe('TABS_CONTEXT', () => {
	it('is a symbol named for the app tabs', () => {
		expect(typeof TABS_CONTEXT).toBe('symbol')
		expect(TABS_CONTEXT.description).toBe('opencatalogi:tabs')
	})

	it('is one value however often the module is imported', async () => {
		const again = await import('./tabsContext.js')

		expect(again.TABS_CONTEXT).toBe(TABS_CONTEXT)
	})

	it('is not the global symbol of the same name, so no other module can collide with it', () => {
		expect(TABS_CONTEXT).not.toBe(Symbol.for('opencatalogi:tabs'))
	})
})
