/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component tests for the mass publish and depublish dialogs: which selected
 * publications they skip (already done, a concept, or a schema without the
 * date they write), the dates they save under each schema's own property
 * names, and how a scheduled publication is depublished. The clock is fixed
 * at 2026-06-15 12:00 UTC.
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import MassDepublishObjects from './MassDepublishObjects.vue'
import MassPublishObjects from './MassPublishObjects.vue'

jest.mock('../../store/store.js', () => ({
	catalogStore: { fetchPublications: jest.fn() },
	navigationStore: { setDialog: jest.fn() },
	objectStore: {
		selectedObjects: [],
		availableSchemas: [],
		saveObject: jest.fn(),
	},
}))

const { catalogStore, navigationStore, objectStore } = jest.requireMock(
	'../../store/store.js',
)

/**
 * Substitutes `{name}` placeholders, as the Nextcloud l10n does.
 *
 * @param {string} app The app id.
 * @param {string} text The source string.
 * @param {object} [vars] The placeholder values.
 * @return {string} The text.
 */
function translate(app, text, vars = {}) {
	return text.replace(/{(\w+)}/g, (match, key) => String(vars[key] ?? match))
}

const DATED = { properties: { publicationDate: {}, depublicationDate: {} } }
const DUTCH = { properties: { publicatiedatum: {}, depublicatiedatum: {} } }
const PUBLICATION_ONLY = { properties: { publicatiedatum: {} } }
const UNDATED = { properties: { title: {} } }

/**
 * A selected publication.
 *
 * @param {string} id Its id.
 * @param {object} [dates] Its publication and depublication dates.
 * @param {object} [schema] Its schema; one with both English date fields by default.
 * @return {object} The publication.
 */
function publication(id, dates = {}, schema = DATED) {
	return { id, title: id, ...dates, '@self': { register: 'r1', schema } }
}

/**
 * Mount a dialog with its Nextcloud parts stubbed.
 *
 * @param {object} component The dialog.
 * @return {object} The wrapper.
 */
function open(component) {
	return shallowMount(component, {
		global: {
			mocks: { t: translate },
			stubs: {
				NcDialog: {
					props: ['name'],
					template:
						'<div><h2>{{ name }}</h2><slot /><slot name="actions" /></div>',
				},
				NcNoteCard: {
					props: ['type'],
					template: '<div :class="\'note-\' + type"><slot /></div>',
				},
			},
		},
	})
}

/**
 * The publications saved, as `[id, publicationDate, depublicationDate]`.
 *
 * @return {Array<Array>} One row per save.
 */
function saved() {
	return objectStore.saveObject.mock.calls.map(([clone]) => [
		clone.id,
		clone.publicationDate ?? null,
		clone.depublicationDate ?? null,
	])
}

beforeAll(() => {
	global.t = translate
})

beforeEach(() => {
	jest.useFakeTimers()
	jest.setSystemTime(new Date('2026-06-15T12:00:00Z'))
	catalogStore.fetchPublications.mockClear()
	navigationStore.setDialog.mockClear()
	objectStore.saveObject.mockReset().mockResolvedValue({})
	jest.spyOn(console, 'error').mockImplementation(() => {})
})

afterEach(() => {
	jest.useRealTimers()
	console.error.mockRestore()
})

describe('MassPublishObjects', () => {
	it('publishes today, clearing the depublication date, and skips the published and the unsupported', async () => {
		objectStore.selectedObjects = [
			publication('draft'),
			publication('published', { publicationDate: '2026-01-01' }),
			publication('scheduled', { publicationDate: '2026-12-01' }),
			publication('noDates', {}, UNDATED),
		]
		const wrapper = open(MassPublishObjects)
		expect(wrapper.vm.alreadyPublishedCount).toBe(1)
		expect(wrapper.vm.unsupportedCount).toBe(1)

		await wrapper.vm.publishObjects()
		await flushPromises()

		expect(saved()).toEqual([
			['draft', '2026-06-15', null],
			['scheduled', '2026-06-15', null],
		])
		expect(wrapper.vm.success).toBe(true)
		expect(catalogStore.fetchPublications).toHaveBeenCalledTimes(1)
	})

	it('skips a published row whose depublication date is still ahead', async () => {
		objectStore.selectedObjects = [
			publication('ending', {
				publicationDate: '2026-01-01',
				depublicationDate: '2026-12-01',
			}),
		]
		const wrapper = open(MassPublishObjects)
		expect(wrapper.vm.alreadyPublishedCount).toBe(1)
		expect(wrapper.vm.submitDisabled).toBe(true)

		await wrapper.vm.publishObjects()
		expect(objectStore.saveObject).not.toHaveBeenCalled()
	})

	it('counts a publication date after a passed depublication date as depublished', () => {
		objectStore.selectedObjects = [
			publication('gone', {
				publicationDate: '2026-03-01',
				depublicationDate: '2026-02-01',
			}),
		]
		const wrapper = open(MassPublishObjects)
		expect(wrapper.vm.alreadyPublishedCount).toBe(0)
		expect(wrapper.vm.modeOptions[2]).toMatchObject({
			id: 'retroactive',
			disabled: false,
		})
	})

	it('publishes retroactively by clearing only the depublication date', async () => {
		objectStore.selectedObjects = [
			publication('gone', {
				publicationDate: '2026-01-01',
				depublicationDate: '2026-02-01',
			}),
		]
		const wrapper = open(MassPublishObjects)
		wrapper.vm.$data.selectedMode = wrapper.vm.modeOptions[2]

		await wrapper.vm.publishObjects()
		expect(saved()).toEqual([['gone', '2026-01-01', null]])
	})

	it('publishes a Dutch schema through its own properties, also one without a depublication date', async () => {
		objectStore.selectedObjects = [
			publication(
				'woo',
				{ publicatiedatum: null, depublicatiedatum: '2026-02-01' },
				DUTCH,
			),
			publication('wooNoEnd', {}, PUBLICATION_ONLY),
		]
		const wrapper = open(MassPublishObjects)
		expect(wrapper.vm.unsupportedCount).toBe(0)

		await wrapper.vm.publishObjects()

		const clones = objectStore.saveObject.mock.calls.map(([clone]) => clone)
		expect(clones[0]).toMatchObject({
			publicatiedatum: '2026-06-15',
			depublicatiedatum: null,
		})
		expect(clones[0]).not.toHaveProperty('publicationDate')
		expect(clones[1].publicatiedatum).toBe('2026-06-15')
		expect(clones[1]).not.toHaveProperty('depublicatiedatum')
	})
})

describe('MassDepublishObjects', () => {
	it('depublishes today, keeping the publication date, and skips the depublished and the unsupported', async () => {
		objectStore.selectedObjects = [
			publication('live', { publicationDate: '2026-01-01' }),
			publication('gone', {
				publicationDate: '2026-01-01',
				depublicationDate: '2026-02-01',
			}),
			publication('ending', {
				publicationDate: '2026-01-01',
				depublicationDate: '2026-12-01',
			}),
			publication('noDates', {}, UNDATED),
		]
		const wrapper = open(MassDepublishObjects)
		expect(wrapper.vm.alreadyDepublishedCount).toBe(1)
		expect(wrapper.vm.unsupportedCount).toBe(1)

		await wrapper.vm.depublishObjects()
		await flushPromises()

		expect(saved()).toEqual([
			['live', '2026-01-01', '2026-06-15'],
			['ending', '2026-01-01', '2026-06-15'],
		])
		expect(wrapper.vm.success).toBe(true)
	})

	it('depublishes a Dutch schema through its own properties, and skips one without a depublication date', async () => {
		objectStore.selectedObjects = [
			publication('woo', { publicatiedatum: '2026-01-10' }, DUTCH),
			publication(
				'wooNoEnd',
				{ publicatiedatum: '2026-01-10' },
				PUBLICATION_ONLY,
			),
		]
		const wrapper = open(MassDepublishObjects)
		expect(wrapper.vm.unsupportedCount).toBe(1)

		await wrapper.vm.depublishObjects()

		expect(objectStore.saveObject).toHaveBeenCalledTimes(1)
		expect(objectStore.saveObject.mock.calls[0][0]).toMatchObject({
			id: 'woo',
			publicatiedatum: '2026-01-10',
			depublicatiedatum: '2026-06-15',
		})
	})

	it('takes a scheduled publication back to concept, and skips a concept', async () => {
		objectStore.selectedObjects = [
			publication('scheduled', {
				publicationDate: '2026-12-01',
				depublicationDate: '2027-01-01',
			}),
			publication('draft'),
		]
		const wrapper = open(MassDepublishObjects)
		expect(wrapper.vm.conceptWarning).toBe(
			'1 of the selected publications is a concept and will be skipped.',
		)
		expect(wrapper.vm.unscheduledWarning).toBe(
			'1 of the selected publications is scheduled and goes back to concept: its publication date is cleared.',
		)
		expect(wrapper.text()).toContain('is a concept and will be skipped')
		expect(wrapper.text()).toContain('goes back to concept')

		await wrapper.vm.depublishObjects()

		expect(saved()).toEqual([['scheduled', null, null]])
	})

	it('gives a scheduled publication a later depublication date when it falls after its publication date', async () => {
		objectStore.selectedObjects = [
			publication('s1', { publicationDate: '2026-07-01' }),
			publication('s2', { publicationDate: '2026-12-01' }),
			publication('d1'),
			publication('d2'),
		]
		const wrapper = open(MassDepublishObjects)
		wrapper.vm.$data.selectedMode = wrapper.vm.modeOptions[1]
		wrapper.vm.handleDateInput(new Date(2026, 8, 30))
		expect(wrapper.vm.unscheduledCount).toBe(1)
		expect(wrapper.vm.conceptWarning).toBe(
			'2 of the selected publications are concepts and will be skipped.',
		)

		await wrapper.vm.depublishObjects()

		expect(saved()).toEqual([
			['s1', '2026-07-01', '2026-09-30'],
			['s2', null, null],
		])
	})

	it('counts several scheduled publications going back to concept', () => {
		objectStore.selectedObjects = [
			publication('s1', { publicationDate: '2026-07-01' }),
			publication('s2', { publicationDate: '2026-12-01' }),
		]
		expect(open(MassDepublishObjects).vm.unscheduledWarning).toBe(
			'2 of the selected publications are scheduled and go back to concept: their publication dates are cleared.',
		)
	})

	it('is disabled when every item would be skipped', () => {
		objectStore.selectedObjects = [
			publication('draft'),
			publication('gone', { depublicationDate: '2026-02-01' }),
			publication('noDates', {}, UNDATED),
		]
		expect(open(MassDepublishObjects).vm.submitDisabled).toBe(true)
	})
})
