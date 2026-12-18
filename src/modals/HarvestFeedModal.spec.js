/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest feed form as rendered: it offers this app's source types, the
 * catalogues and their schemas, the mappings and the administrator as Run
 * as; it posts a new feed and puts an edited one; a refusal that names a
 * field is shown on that field. Only HTTP and the Nextcloud globals are
 * mocked; the @nextcloud/vue components are stubbed.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
 */

import axios from '@nextcloud/axios'
import { NcCheckboxRadioSwitch } from '@nextcloud/vue'
import { flushPromises, mount } from '@vue/test-utils'
import HarvestFeedModal from './HarvestFeedModal.vue'
import {
	conflictPayload,
	extraConfigOf,
	feedForm,
	feedPayload,
	refusedField,
	schemaOptions,
	typeConfig,
	typeConfigFields,
	typeTakesSlug,
} from '../services/harvestFeedForm.js'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn(), post: jest.fn(), put: jest.fn() },
}))
jest.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'admin', displayName: 'Ada Admin' }),
}))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, vars = {}) =>
		path.replace(/\{(\w+)\}/g, (m, key) => vars[key]),
	generateOcsUrl: (path) => '/ocs/v2.php/' + path,
}))
jest.mock('@nextcloud/vue', () => {
	const { h: render } = require('vue')
	return {
		NcModal: {
			props: ['name'],
			emits: ['close'],
			render() {
				return render('div', { role: 'dialog' }, this.$slots.default?.())
			},
		},
		NcNoteCard: {
			render() {
				return render(
					'div',
					{ class: 'nc-note-card' },
					this.$slots.default?.(),
				)
			},
		},
		NcButton: {
			inheritAttrs: false,
			props: ['type', 'variant', 'disabled'],
			emits: ['click'],
			render() {
				return render(
					'button',
					{
						type: this.type ?? 'button',
						'data-testid': this.$attrs['data-testid'],
						onClick: () => this.$emit('click'),
					},
					this.$slots.default?.(),
				)
			},
		},
		NcTextField: {
			inheritAttrs: false,
			props: ['modelValue', 'label', 'error', 'helperText'],
			emits: ['update:modelValue'],
			render() {
				return render(
					'label',
					{
						'data-testid': this.$attrs['data-testid'],
						'data-error': this.error ? 'true' : 'false',
					},
					[
						this.label,
						render('input', {
							value: this.modelValue,
							onInput: (e) =>
								this.$emit('update:modelValue', e.target.value),
						}),
						render('span', { class: 'helper' }, this.helperText),
					],
				)
			},
		},
		NcCheckboxRadioSwitch: {
			inheritAttrs: false,
			props: ['modelValue', 'value', 'type', 'name'],
			emits: ['update:modelValue'],
			render() {
				return render('label', {}, [
					render('input', {
						type: 'radio',
						name: this.name,
						value: this.value,
						checked: this.modelValue === this.value,
						'data-testid': this.$attrs['data-testid'],
						onChange: () => this.$emit('update:modelValue', this.value),
					}),
					this.$slots.default?.(),
				])
			},
		},
		NcSelect: {
			inheritAttrs: false,
			props: ['modelValue', 'options', 'inputLabel', 'disabled'],
			emits: ['update:modelValue', 'search'],
			render() {
				return render(
					'select',
					{
						'data-testid': this.$attrs['data-testid'],
						'aria-label': this.inputLabel,
						'data-value': this.modelValue?.id ?? '',
						onChange: (e) =>
							this.$emit(
								'update:modelValue',
								this.options[Number(e.target.value)],
							),
					},
					(this.options ?? []).map((option, index) =>
						render('option', { value: index }, option.label),
					),
				)
			},
		},
	}
})

function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, key) => String(vars[key]))
}
const options = (props = {}) => ({ props, global: { mocks: { t } } })

const lists = {
	'/apps/openregister/api/sources/types': {
		results: [
			{
				type: 'opencatalogi.dcat-jsonld',
				displayName: 'DCAT catalogue (JSON-LD)',
				application: 'opencatalogi',
			},
			{
				type: 'opencatalogi.wordpress-rest',
				displayName: 'WordPress site',
				application: 'opencatalogi',
			},
			{ type: 'other.thing', displayName: 'Not ours', application: 'other' },
		],
	},
	'/apps/opencatalogi/api/catalogi': {
		results: [
			{ id: 'c-1', title: 'Open data', schemas: [12, 13] },
			{ id: 'c-2', title: 'Woo', schemas: [20] },
		],
	},
	'/apps/openregister/api/schemas': {
		results: [
			{ id: 12, title: 'publication' },
			{ id: 13, title: 'dataset' },
			{ id: 20, title: 'woo' },
		],
	},
	'/apps/openregister/api/mappings': {
		results: [{ id: 5, name: 'dcat-dataset-to-publication' }],
	},
}

/**
 * Pick the option with this label in a stubbed select.
 *
 * @param {object} wrapper The mounted modal.
 * @param {string} testid The select.
 * @param {string} label The option's label.
 * @return {Promise<void>}
 */
async function pick(wrapper, testid, label) {
	const select = wrapper.find(`[data-testid="${testid}"]`)
	const index = select
		.findAll('option')
		.findIndex((option) => option.text() === label)
	expect(index).toBeGreaterThan(-1)
	await select.setValue(String(index))
}

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
	axios.put.mockReset()
	axios.get.mockImplementation((url) =>
		Promise.resolve({ data: lists[url] ?? { results: [] } }),
	)
})

describe('HarvestFeedModal rendered', () => {
	it("offers only this app's types, the catalogue's schemas, the mappings and the administrator", async () => {
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		expect(
			wrapper
				.find('[data-testid="harvest-feed-type"]')
				.findAll('option')
				.map((o) => o.text()),
		).toEqual(['DCAT catalogue (JSON-LD)', 'WordPress site'])
		expect(
			wrapper
				.find('[data-testid="harvest-feed-type"]')
				.attributes('data-value'),
		).toBe('opencatalogi.dcat-jsonld')
		expect(
			wrapper
				.find('[data-testid="harvest-feed-mapping"]')
				.findAll('option')
				.map((o) => o.text()),
		).toEqual(['dcat-dataset-to-publication'])
		expect(
			wrapper
				.find('[data-testid="harvest-feed-run-as"]')
				.findAll('option')
				.map((o) => o.text()),
		).toEqual(['Ada Admin (you)'])
		expect(
			wrapper
				.find('[data-testid="harvest-feed-run-as"]')
				.attributes('data-value'),
		).toBe('admin')
		expect(
			wrapper.find('[data-testid="harvest-feed-schema"]').findAll('option'),
		).toHaveLength(0)

		await pick(wrapper, 'harvest-feed-catalogue', 'Open data')
		expect(
			wrapper
				.find('[data-testid="harvest-feed-schema"]')
				.findAll('option')
				.map((o) => o.text()),
		).toEqual(['publication', 'dataset'])
		await pick(wrapper, 'harvest-feed-catalogue', 'Woo')
		expect(
			wrapper
				.find('[data-testid="harvest-feed-schema"]')
				.attributes('data-value'),
		).toBe('20')
	})

	it('posts a new feed with the fields the form holds', async () => {
		axios.post.mockResolvedValue({ data: { id: 9 } })
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		await wrapper
			.find('[data-testid="harvest-feed-title"] input')
			.setValue('Open data Zuiddrecht')
		await wrapper
			.find('[data-testid="harvest-feed-source-url"] input')
			.setValue(' https://data.example.nl/catalog.jsonld ')
		await pick(wrapper, 'harvest-feed-catalogue', 'Open data')
		await pick(wrapper, 'harvest-feed-schema', 'publication')
		await pick(wrapper, 'harvest-feed-mapping', 'dcat-dataset-to-publication')
		await wrapper
			.find('[data-testid="harvest-feed-schedule"] input')
			.setValue('15 3 * * *')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds',
			{
				type: 'opencatalogi.dcat-jsonld',
				title: 'Open data Zuiddrecht',
				config: {
					sourceUrl: 'https://data.example.nl/catalog.jsonld',
					targetCatalog: 'c-1',
				},
				targetSchema: '12',
				mappingId: '5',
				schedule: '15 3 * * *',
				runAs: 'admin',
				conflictPolicy: 'manual-review',
				conflictOverrides: {
					'local-edited': 'default',
					'pre-existing-claim': 'default',
				},
			},
		)
		expect(wrapper.emitted('saved')).toEqual([[{ id: 9 }]])
	})

	it('shows a refusal on the field it names, and one without a field above the form', async () => {
		axios.post.mockRejectedValueOnce({
			response: {
				status: 422,
				data: {
					error: 'A harvest feed needs a catalogue.',
					field: 'targetCatalog',
				},
			},
		})
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(
			wrapper.find('[data-testid="harvest-feed-catalogue-error"]').text(),
		).toBe('A harvest feed needs a catalogue.')
		expect(wrapper.emitted('saved')).toBeUndefined()

		axios.post.mockRejectedValueOnce({
			response: {
				status: 422,
				data: {
					error: 'The address is not allowed.',
					field: 'config.sourceUrl',
				},
			},
		})
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(
			wrapper.find('[data-testid="harvest-feed-catalogue-error"]').exists(),
		).toBe(false)
		expect(
			wrapper
				.find('[data-testid="harvest-feed-source-url"]')
				.attributes('data-error'),
		).toBe('true')
		expect(
			wrapper.find('[data-testid="harvest-feed-source-url"] .helper').text(),
		).toBe('The address is not allowed.')

		axios.post.mockRejectedValueOnce({
			response: {
				status: 503,
				data: { error: 'OpenRegister is not installed.' },
			},
		})
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(wrapper.find('[data-testid="harvest-feed-modal-error"]').text()).toBe(
			'OpenRegister is not installed.',
		)
	})

	it('puts an edited feed and keeps its other config keys', async () => {
		axios.put.mockResolvedValue({ data: { id: 7 } })
		const feed = {
			id: 7,
			type: 'opencatalogi.wordpress-rest',
			title: 'Site',
			config: {
				sourceUrl: 'https://site.example.nl',
				targetCatalog: 'c-1',
				postTypes: ['posts'],
			},
			targetSchema: 12,
			mappingId: 5,
			schedule: '',
			runAs: 'harvest-bot',
		}
		const wrapper = mount(HarvestFeedModal, options({ feed }))
		await flushPromises()

		expect(
			wrapper
				.find('[data-testid="harvest-feed-run-as"]')
				.findAll('option')
				.map((o) => o.text()),
		).toEqual(['Ada Admin (you)', 'harvest-bot'])
		await wrapper
			.find('[data-testid="harvest-feed-title"] input')
			.setValue('Site renamed')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.put).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/7',
			expect.objectContaining({
				type: 'opencatalogi.wordpress-rest',
				title: 'Site renamed',
				config: {
					sourceUrl: 'https://site.example.nl',
					targetCatalog: 'c-1',
					postTypes: ['posts'],
				},
				targetSchema: '12',
				mappingId: '5',
				runAs: 'harvest-bot',
			}),
		)
	})

	it('searches accounts for Run as', async () => {
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()
		axios.get.mockResolvedValueOnce({
			data: {
				ocs: {
					data: {
						users: {
							'harvest-bot': {
								id: 'harvest-bot',
								displayname: 'Harvest bot',
							},
						},
					},
				},
			},
		})

		wrapper
			.findComponent('[data-testid="harvest-feed-run-as"]')
			.vm.$emit('search', 'harvest')
		await flushPromises()

		expect(axios.get).toHaveBeenLastCalledWith(
			'/ocs/v2.php/cloud/users/details',
			{ params: { search: 'harvest', limit: 20 } },
		)
		expect(
			wrapper
				.find('[data-testid="harvest-feed-run-as"]')
				.findAll('option')
				.map((o) => o.text()),
		).toEqual(['Ada Admin (you)', 'Harvest bot'])
		await pick(wrapper, 'harvest-feed-run-as', 'Harvest bot')
		expect(wrapper.vm.form.runAs).toBe('harvest-bot')
	})
})

describe('HarvestFeedModal conflict policy', () => {
	it('reads Ask a person for a feed without a choice and stores the one picked, with its overrides', async () => {
		axios.put.mockResolvedValue({ data: { id: 7 } })
		const feed = {
			id: 7,
			title: 'Feed',
			config: { sourceUrl: 'https://x.example', targetCatalog: 'c-1' },
			targetSchema: 12,
			mappingId: 5,
		}
		const wrapper = mount(HarvestFeedModal, options({ feed }))
		await flushPromises()

		expect(
			wrapper.find('[data-testid="harvest-conflict-policy-manual-review"]')
				.element.checked,
		).toBe(true)
		expect(
			wrapper.find('[data-testid="harvest-conflict-policy"]').text(),
		).toContain('Keep ours, store theirs aside')
		expect(
			wrapper
				.find('[data-testid="harvest-conflict-policy-overlay-warning"]')
				.text(),
		).toBe(
			'This changes the public text of a publication that is already published.',
		)

		await wrapper
			.find('[data-testid="harvest-conflict-policy-shadow-local"]')
			.trigger('change')
		await pick(wrapper, 'harvest-conflict-override-local-edited', 'Ask a person')
		await pick(
			wrapper,
			'harvest-conflict-override-pre-existing-claim',
			'Drop the harvested version',
		)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.put).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/7',
			expect.objectContaining({
				conflictPolicy: 'shadow-local',
				conflictOverrides: {
					'local-edited': 'manual-review',
					'pre-existing-claim': 'reject-on-conflict',
				},
			}),
		)
	})

	it('shows the stored choice again when the feed is reopened', async () => {
		const feed = {
			id: 7,
			config: {},
			conflictPolicy: 'shadow-local',
			conflictOverrides: {
				'local-edited': 'manual-review',
				'pre-existing-claim': 'default',
			},
		}
		const wrapper = mount(HarvestFeedModal, options({ feed }))
		await flushPromises()

		expect(
			wrapper.find('[data-testid="harvest-conflict-policy-shadow-local"]')
				.element.checked,
		).toBe(true)
		expect(
			wrapper
				.find('[data-testid="harvest-conflict-override-local-edited"]')
				.attributes('data-value'),
		).toBe('manual-review')
		expect(
			wrapper
				.find('[data-testid="harvest-conflict-override-pre-existing-claim"]')
				.attributes('data-value'),
		).toBe('default')
	})

	it('leaves a table set in OpenRegister alone', async () => {
		axios.put.mockResolvedValue({ data: { id: 7 } })
		const feed = {
			id: 7,
			config: {},
			conflictPolicy: 'overlay',
			conflictRulesForeign: true,
			conflictOverrides: {
				'local-edited': 'default',
				'pre-existing-claim': 'default',
			},
		}
		const wrapper = mount(HarvestFeedModal, options({ feed }))
		await flushPromises()

		expect(
			wrapper
				.find('[data-testid="harvest-conflict-overrides-foreign"]')
				.exists(),
		).toBe(true)
		expect(
			wrapper
				.find('[data-testid="harvest-conflict-override-local-edited"]')
				.exists(),
		).toBe(false)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		const body = axios.put.mock.calls[0][1]
		expect(body.conflictPolicy).toBe('overlay')
		expect(body).not.toHaveProperty('conflictOverrides')
	})

	it("shows OpenRegister's refusal of the table on the override section, and a policy refusal on the policy", async () => {
		axios.post.mockRejectedValueOnce({
			response: {
				status: 422,
				data: {
					error: 'The decision table is not valid.',
					field: 'conflictRules',
				},
			},
		})
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(
			wrapper.find('[data-testid="harvest-conflict-overrides-error"]').text(),
		).toBe('The decision table is not valid.')

		axios.post.mockRejectedValueOnce({
			response: {
				status: 422,
				data: {
					error: 'A conflict policy is one of manual-review.',
					field: 'conflictPolicy',
				},
			},
		})
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(
			wrapper.find('[data-testid="harvest-conflict-policy-error"]').text(),
		).toBe('A conflict policy is one of manual-review.')
		expect(
			wrapper
				.find('[data-testid="harvest-conflict-overrides-error"]')
				.exists(),
		).toBe(false)
	})

	it('sends only the choices the form offers', () => {
		expect(
			conflictPayload({
				conflictPolicy: '',
				conflictOverrides: {
					'local-edited': 'newest-wins',
					other: 'overlay',
				},
			}),
		).toEqual({
			conflictPolicy: 'manual-review',
			conflictOverrides: {
				'local-edited': 'default',
				'pre-existing-claim': 'default',
			},
		})
		expect(
			feedForm({ conflictPolicy: 'newest-wins' }, 'admin').conflictPolicy,
		).toBe('manual-review')
		expect(refusedField('conflictStrategy')).toBe('conflictPolicy')
		expect(refusedField('conflictRules')).toBe('conflictOverrides')
	})
})

describe('HarvestFeedModal type fields', () => {
	const types = {
		results: [
			{
				type: 'opencatalogi.dcat-jsonld',
				displayName: 'DCAT catalogue (JSON-LD)',
				application: 'opencatalogi',
				configSchema: {
					properties: { sourceUrl: {}, sourceSlug: {}, targetCatalog: {} },
				},
			},
			{
				type: 'opencatalogi.oai-pmh',
				displayName: 'OAI-PMH repository',
				application: 'opencatalogi',
				configSchema: {
					properties: {
						sourceUrl: {},
						targetCatalog: {},
						metadataPrefix: {
							type: 'string',
							title: 'Metadata format',
							description: 'oai_dc when left empty.',
						},
						set: { type: 'string', title: 'Set' },
					},
				},
			},
			{
				type: 'opencatalogi.dcat-rdf',
				displayName: 'DCAT catalogue (RDF)',
				application: 'opencatalogi',
				configSchema: {
					properties: {
						sourceUrl: {},
						targetCatalog: {},
						format: {
							type: 'string',
							enum: ['turtle', 'rdfxml'],
							title: 'Serialisation',
						},
					},
				},
			},
			{
				type: 'opencatalogi.website-sitemap',
				displayName: 'Website sitemap',
				application: 'opencatalogi',
				configSchema: {
					properties: {
						sourceUrl: {},
						targetCatalog: {},
						types: {
							type: 'array',
							items: { type: 'string' },
							title: 'Page types',
						},
					},
				},
			},
		],
	}

	beforeEach(() => {
		axios.get.mockImplementation((url) =>
			Promise.resolve({
				data:
					url === '/apps/openregister/api/sources/types'
						? types
						: (lists[url] ?? { results: [] }),
			}),
		)
	})

	it("shows the picked type's own config fields, and the integriq slug only for a type that reads one", async () => {
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		expect(
			wrapper.find('[data-testid="harvest-feed-source-slug"]').exists(),
		).toBe(true)
		expect(
			wrapper
				.find('[data-testid="harvest-feed-config-metadataPrefix"]')
				.exists(),
		).toBe(false)

		await pick(wrapper, 'harvest-feed-type', 'OAI-PMH repository')
		expect(
			wrapper.find('[data-testid="harvest-feed-source-slug"]').exists(),
		).toBe(false)
		expect(
			wrapper
				.find('[data-testid="harvest-feed-config-metadataPrefix"]')
				.text(),
		).toContain('Metadata format')
		expect(
			wrapper
				.find('[data-testid="harvest-feed-config-metadataPrefix"] .helper')
				.text(),
		).toBe('oai_dc when left empty.')
		expect(
			wrapper.find('[data-testid="harvest-feed-config-set"]').exists(),
		).toBe(true)

		await pick(wrapper, 'harvest-feed-type', 'DCAT catalogue (RDF)')
		const format = wrapper.findComponent(
			'[data-testid="harvest-feed-config-format"]',
		)
		expect(format.props('options')).toEqual(['turtle', 'rdfxml'])
		expect(format.props('inputLabel')).toBe('Serialisation')
		format.vm.$emit('update:modelValue', 'rdfxml')
		expect(wrapper.vm.form.extraConfig.format).toBe('rdfxml')
	})

	it("sends the type's fields in the config, a list split on commas and an empty field left out", async () => {
		axios.post.mockResolvedValue({ data: { id: 9 } })
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		await pick(wrapper, 'harvest-feed-type', 'Website sitemap')
		await wrapper
			.find('[data-testid="harvest-feed-source-url"] input')
			.setValue('https://www.example.nl/sitemap.xml')
		await wrapper
			.find('[data-testid="harvest-feed-config-types"] input')
			.setValue('Article, NewsArticle,,')
		await pick(wrapper, 'harvest-feed-catalogue', 'Open data')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		const body = axios.post.mock.calls[0][1]
		expect(body.type).toBe('opencatalogi.website-sitemap')
		expect(body.config).toEqual({
			sourceUrl: 'https://www.example.nl/sitemap.xml',
			targetCatalog: 'c-1',
			types: ['Article', 'NewsArticle'],
		})
	})

	it("reads a stored feed's fields back, clears an emptied one, and shows a refusal on the field it names", async () => {
		axios.put.mockRejectedValueOnce({
			response: {
				status: 422,
				data: { error: 'The set does not exist.', field: 'config.set' },
			},
		})
		const feed = {
			id: 4,
			type: 'opencatalogi.oai-pmh',
			config: {
				sourceUrl: 'https://repo.example.nl/oai',
				targetCatalog: 'c-1',
				metadataPrefix: 'oai_dc',
				set: 'woo',
			},
		}
		const wrapper = mount(HarvestFeedModal, options({ feed }))
		await flushPromises()

		expect(
			wrapper.find('[data-testid="harvest-feed-config-set"] input').element
				.value,
		).toBe('woo')
		await wrapper
			.find('[data-testid="harvest-feed-config-metadataPrefix"] input')
			.setValue('')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.put.mock.calls[0][1].config).toEqual({
			sourceUrl: 'https://repo.example.nl/oai',
			targetCatalog: 'c-1',
			set: 'woo',
		})
		expect(
			wrapper.find('[data-testid="harvest-feed-config-set"] .helper').text(),
		).toBe('The set does not exist.')
		expect(
			wrapper.find('[data-testid="harvest-feed-modal-error"]').exists(),
		).toBe(false)
	})

	it("reads the fields from a type's config schema", () => {
		expect(typeConfigFields(types.results[2])).toEqual([
			{
				key: 'format',
				kind: 'enum',
				title: 'Serialisation',
				description: '',
				options: ['turtle', 'rdfxml'],
			},
		])
		expect(typeConfigFields(types.results[3])[0].kind).toBe('list')
		expect(typeConfigFields(null)).toEqual([])
		expect(typeTakesSlug(types.results[0])).toBe(true)
		expect(typeTakesSlug(types.results[1])).toBe(false)
		expect(
			typeConfig({ a: ' x ', b: '' }, [
				{ key: 'a', kind: 'text' },
				{ key: 'b', kind: 'text' },
			]),
		).toEqual({ a: 'x' })
		expect(
			typeConfig({ days: ' 14 ', bad: 'soon' }, [
				{ key: 'days', kind: 'integer' },
				{ key: 'bad', kind: 'integer' },
			]),
		).toEqual({ days: 14, bad: 'soon' })
		expect(
			typeConfigFields({
				configSchema: {
					properties: {
						publishWithinDays: {
							type: 'integer',
							title: 'Publish within (days)',
						},
					},
				},
			})[0].kind,
		).toBe('integer')
		expect(
			extraConfigOf({
				sourceUrl: 'u',
				targetCatalog: 'c',
				types: ['A', 'B'],
				set: 'woo',
			}),
		).toEqual({ types: 'A, B', set: 'woo' })
	})
})

describe('harvest feed form', () => {
	it('sends the integriq slug only when no address is given', () => {
		const form = {
			...feedForm(null, 'admin'),
			sourceSlug: 'buur-dcat',
			targetCatalog: 'c-1',
		}
		expect(feedPayload(form).config).toEqual({
			sourceSlug: 'buur-dcat',
			targetCatalog: 'c-1',
		})
		expect(
			feedPayload({ ...form, sourceUrl: 'https://x.example' }).config,
		).toEqual({ sourceUrl: 'https://x.example', targetCatalog: 'c-1' })
	})

	it('maps refused fields onto the form', () => {
		expect(refusedField('config/sourceSlug')).toBe('sourceSlug')
		expect(refusedField('config')).toBe('sourceUrl')
		expect(refusedField('protectedFields')).toBeNull()
		expect(refusedField(undefined)).toBeNull()
	})

	it("labels a catalogue's schemas, keeping an unknown id readable", () => {
		expect(
			schemaOptions({ schemas: [{ id: 12 }, '99'] }, [
				{ id: 12, slug: 'publication' },
			]),
		).toEqual([
			{ id: '12', label: 'publication' },
			{ id: '99', label: '99' },
		])
		expect(schemaOptions(null, [])).toEqual([])
	})
})

describe('HarvestFeedModal validation switch', () => {
	const types = {
		results: [
			{
				type: 'opencatalogi.dcat-jsonld',
				displayName: 'DCAT catalogue (JSON-LD)',
				application: 'opencatalogi',
				configSchema: {
					properties: {
						sourceUrl: {},
						targetCatalog: {},
						shapeUrl: {
							type: 'string',
							format: 'uri',
							title: 'Extra SHACL shape',
						},
						validate: {
							type: 'boolean',
							default: true,
							title: 'Validate datasets',
							description:
								'Refuse a dataset that does not meet DCAT-AP-NL.',
						},
					},
				},
			},
		],
	}

	beforeEach(() => {
		axios.get.mockImplementation((url) =>
			Promise.resolve({
				data:
					url === '/apps/openregister/api/sources/types'
						? types
						: (lists[url] ?? { results: [] }),
			}),
		)
	})

	const toggle = (wrapper) =>
		wrapper
			.find('[data-testid="harvest-feed-config-validate"]')
			.findComponent(NcCheckboxRadioSwitch)

	it('shows a boolean config field as a switch, on by its default, and sends nothing until it is touched', async () => {
		axios.post.mockResolvedValue({ data: { id: 9 } })
		const wrapper = mount(HarvestFeedModal, options())
		await flushPromises()

		expect(toggle(wrapper).props('modelValue')).toBe(true)
		expect(
			wrapper
				.find('[data-testid="harvest-feed-config-validate"] .helper')
				.text(),
		).toBe('Refuse a dataset that does not meet DCAT-AP-NL.')
		expect(
			wrapper.find('[data-testid="harvest-feed-config-shapeUrl"]').exists(),
		).toBe(true)

		await wrapper
			.find('[data-testid="harvest-feed-source-url"] input')
			.setValue('https://data.example.nl/catalog.jsonld')
		await pick(wrapper, 'harvest-feed-catalogue', 'Open data')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.post.mock.calls[0][1].config).not.toHaveProperty('validate')
	})

	it('sends validate false once switched off, and reads a stored false back as off', async () => {
		axios.put.mockResolvedValue({ data: { id: 4 } })
		const feed = {
			id: 4,
			type: 'opencatalogi.dcat-jsonld',
			config: {
				sourceUrl: 'https://data.example.nl/catalog.jsonld',
				targetCatalog: 'c-1',
				validate: false,
			},
		}
		const wrapper = mount(HarvestFeedModal, options({ feed }))
		await flushPromises()

		expect(toggle(wrapper).props('modelValue')).toBe(false)
		toggle(wrapper).vm.$emit('update:modelValue', true)
		await flushPromises()
		expect(toggle(wrapper).props('modelValue')).toBe(true)
		toggle(wrapper).vm.$emit('update:modelValue', false)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(axios.put.mock.calls[0][1].config.validate).toBe(false)
	})

	it('keeps a switch as its boolean in the form helpers', () => {
		expect(extraConfigOf({ sourceUrl: 'u', validate: false })).toEqual({
			validate: false,
		})
		expect(
			typeConfig({ validate: false }, [{ key: 'validate', kind: 'boolean' }]),
		).toEqual({ validate: false })
		expect(typeConfig({}, [{ key: 'validate', kind: 'boolean' }])).toEqual({})
		expect(
			typeConfigFields(types.results[0]).find(
				(field) => field.key === 'validate',
			),
		).toMatchObject({ kind: 'boolean', default: true })
	})
})
