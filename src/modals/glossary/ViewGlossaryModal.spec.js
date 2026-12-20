/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `ViewGlossaryModal.vue`: selecting a related term makes it the active
 * glossary term, which the modal then displays.
 */

import ViewGlossaryModal from './ViewGlossaryModal.vue'

jest.mock('../../store/store.js', () => ({
	navigationStore: { modal: 'viewGlossary', setModal: jest.fn() },
	objectStore: {
		getActiveObject: jest.fn(),
		setActiveObject: jest.fn(),
	},
}))

const { objectStore } = jest.requireMock('../../store/store.js')

describe('ViewGlossaryModal selectTerm', () => {
	beforeEach(() => {
		objectStore.setActiveObject.mockReset()
	})

	it('makes the selected term the active glossary term', () => {
		const term = { id: 't2', title: 'Woo-verzoek' }

		ViewGlossaryModal.methods.selectTerm.call({}, term)

		expect(objectStore.setActiveObject).toHaveBeenCalledTimes(1)
		expect(objectStore.setActiveObject).toHaveBeenCalledWith('glossary', term)
	})
})
