/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The setup wizard and walkthrough steps are authored as English literal
 * source strings (ONB-004): the string is the i18n key, never a dotted key and
 * never Dutch.
 *
 * @spec openspec/specs/first-time-onboarding/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const FIELDS = ['title', 'body', 'task']
const DUTCH_WORDS = /\b(het|een|voor|niet|wordt|deze|jouw|uw|bij|ook|maar|naar)\b/i
const DOTTED_KEY = /^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/i

/**
 * Every title, body and task string of the setup steps and walkthrough steps.
 *
 * @return {Array<{where: string, text: string}>} The strings with their place.
 */
function stepStrings() {
	const found = []
	const take = (where, step) => {
		for (const field of FIELDS) {
			if (typeof step[field] === 'string') {
				found.push({ where: `${where}.${field}`, text: step[field] })
			}
		}
	}
	for (const step of manifest.setup.steps) {
		take(`setup.${step.id}`, step)
	}
	for (const tour of manifest.walkthrough.tours) {
		take(`tour.${tour.id}`, tour)
		for (const step of tour.steps) {
			take(`tour.${tour.id}.${step.id}`, step)
		}
	}
	return found
}

describe('onboarding step strings', () => {
	it('finds the strings of both blocks', () => {
		const places = stepStrings().map((entry) => entry.where)
		expect(places.some((where) => where.startsWith('setup.'))).toBe(true)
		expect(places.some((where) => where.startsWith('tour.'))).toBe(true)
	})

	it('writes every title, body and task as an English literal, never a key or Dutch', () => {
		for (const { where, text } of stepStrings()) {
			expect(text.trim(), where).not.toBe('')
			expect(DOTTED_KEY.test(text), `${where} is a dotted key`).toBe(false)
			expect(DUTCH_WORDS.test(text), `${where} reads as Dutch`).toBe(false)
		}
	})
})
