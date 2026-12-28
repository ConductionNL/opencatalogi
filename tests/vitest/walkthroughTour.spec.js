/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The first-visit tour walks the publishing journey: it starts on its own, each
 * step advances on the event the spec names, the publish step explains
 * schema-RBAC and can be advanced by hand, and the menu restarts it (ONB-003).
 *
 * @spec openspec/specs/first-time-onboarding/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const tour = manifest.walkthrough.tours[0]
const step = (id) => tour.steps.find((candidate) => candidate.id === id)

describe('the getting-started tour', () => {
	it('starts on a first visit on the welcome step, as an overlay that does not gate the app', () => {
		expect(manifest.walkthrough.enabled).toBe(true)
		expect(tour.trigger).toBe('first-visit')
		expect(tour.steps[0].id).toBe('welcome')
		expect(tour.steps[0].placement).toBe('center')
		expect(tour.steps[0].advanceOn).toEqual({ type: 'manual' })
		// Seen or dismissed is recorded under one config key and version, so it is not shown again.
		expect(manifest.walkthrough.completionConfigKey).toBe('walkthrough_seen_version')
		expect(Number.isInteger(manifest.walkthrough.version)).toBe(true)
	})

	it('walks catalogs, publications, publishing and discovery in that order', () => {
		const order = tour.steps.map((entry) => entry.id)
		const at = (id) => order.indexOf(id)
		expect(at('welcome')).toBeLessThan(at('go-catalogs'))
		expect(at('go-catalogs')).toBeLessThan(at('create-catalog'))
		expect(at('create-catalog')).toBeLessThan(at('add-publication'))
		expect(at('add-publication')).toBeLessThan(at('publish'))
		expect(at('publish')).toBeLessThan(at('discover'))
		expect(at('discover')).toBeLessThan(at('done'))
		expect(order[order.length - 1]).toBe('done')
	})

	it('advances the create-catalog step when a catalog is created, from the Add button', () => {
		const created = step('create-catalog')
		expect(created.target).toEqual({ kind: 'element', ref: 'index-add' })
		expect(created.advanceOn.type).toBe('object-created')
		expect(created.advanceOn.schema).toBe('catalog')
		expect(created.advanceOn.capture).toEqual({ catalogId: ':id' })
	})

	it('advances the add-publication step when a publication is created, from the Add button', () => {
		const added = step('add-publication')
		expect(added.target).toEqual({ kind: 'element', ref: 'index-add' })
		expect(added.advanceOn.type).toBe('object-created')
		expect(added.advanceOn.capture).toEqual({ publicationId: ':id' })
	})

	it('explains schema-RBAC publishing on the publish step and lets the user move on by hand', () => {
		const publish = step('publish')
		expect(publish.body).toContain('schema-RBAC')
		expect(publish.body).toContain('catalog')
		expect(publish.body).not.toContain('@self.published')
		expect(publish.allowManualNext).toBe(true)
		expect(publish.advanceOn).toEqual({ type: 'manual' })
	})

	it('advances the discover step on the Directory route and ends on the DCAT-AP output', () => {
		const discover = step('discover')
		expect(discover.target).toEqual({ kind: 'nav-item', ref: 'Directory' })
		expect(discover.advanceOn).toEqual({ type: 'route-match', route: 'Directory' })
		expect(step('done').body).toContain('DCAT-AP')
	})

	it('is restartable from a menu entry that replays this tour', () => {
		const restart = manifest.menu.find((entry) => entry.action === 'replay-walkthrough')
		expect(restart).toBeDefined()
		expect(restart.label).toBe('Restart tutorial')
		expect(restart.tourId).toBe(tour.id)
	})
})
