/**
 * Test suite for Catalogi entity
 * @module Entities
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 1.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 */

import { Catalogi } from './catalogi'
import { mockCatalogi, mockCatalogiList } from './catalogi.mock'

describe('Catalogi Store', () => {
	it('create Catalogi entity with full data', () => {
		const catalogi = new Catalogi(mockCatalogi)

		expect(catalogi).toBeInstanceOf(Catalogi)
		expect(catalogi).toEqual(mockCatalogi)

		expect(catalogi.validate().success).toBe(true)
	})

	it('create Catalogi entity with partial data', () => {
		const catalogi = new Catalogi(mockCatalogiList[1])

		expect(catalogi).toBeInstanceOf(Catalogi)
		expect(catalogi).toEqual(mockCatalogiList[1])

		expect(catalogi.validate().success).toBe(true)
	})

	it('create Catalogi entity with falsy data', () => {
		const catalogi = new Catalogi({
			id: '',
			title: '',
			summary: '',
			description: '',
			image: '',
			listed: false,
			organization: '',
			registers: [],
			schemas: [],
			filters: {},
			status: 'development',
			slug: '',
			hasWooSitemap: false,
			hasOoapi: false,
			showWithheld: false,
		})

		expect(catalogi).toBeInstanceOf(Catalogi)
		expect(catalogi.validate().success).toBe(false)
	})

	it('keeps the publication date, and leaves it out when there is none', () => {
		const published = new Catalogi({
			...mockCatalogi,
			published: '2026-01-01T00:00:00.000Z',
		})
		expect(published.published).toBe('2026-01-01T00:00:00.000Z')
		expect(published.validate().success).toBe(true)

		for (const value of [null, '', undefined]) {
			const unpublished = new Catalogi({ ...mockCatalogi, published: value })
			expect(unpublished).not.toHaveProperty('published')
		}
	})

	it('keeps the PLOOI delivery and the view, so a save does not clear them', () => {
		const catalogi = new Catalogi({
			...mockCatalogi,
			plooiDelivery: true,
			view: 7,
		})
		expect(catalogi.plooiDelivery).toBe(true)
		expect(catalogi.view).toBe(7)
		expect(catalogi.validate().success).toBe(true)

		const off = new Catalogi({ ...mockCatalogi, plooiDelivery: false })
		expect(off.plooiDelivery).toBe(false)

		const unset = new Catalogi({ ...mockCatalogi, view: null })
		expect(unset).not.toHaveProperty('plooiDelivery')
		expect(unset).not.toHaveProperty('view')
	})
})
