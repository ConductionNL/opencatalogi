/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The zod schema of an entity's language: an ISO 639-1 code and a CEFR level.
 */

import { languageSchema } from './languageSchema.js'

describe('languageSchema', () => {
	it.each(['en', 'nld', 'en-us', 'nl-nld'])('accepts the code %p', (code) => {
		expect(languageSchema().safeParse({ code, level: '' }).success).toBe(true)
	})

	it.each(['EN', 'e', 'english', 'en-', 'en_us', 'en-u', 'en-us-x', ' en'])('refuses the code %p', (code) => {
		expect(languageSchema().safeParse({ code, level: '' }).success).toBe(false)
	})

	it.each(['A1', 'A2', 'B1', 'B2', 'C1', 'C2'])('accepts the level %p', (level) => {
		expect(languageSchema().safeParse({ code: '', level }).success).toBe(true)
	})

	it.each(['A3', 'D1', 'a1', 'A', 'A11', '1A'])('refuses the level %p', (level) => {
		expect(languageSchema().safeParse({ code: '', level }).success).toBe(false)
	})

	it('accepts an empty code and an empty level', () => {
		expect(languageSchema().safeParse({ code: '', level: '' }).success).toBe(true)
	})

	it('names the failing field and gives the message of its rule', () => {
		const result = languageSchema().safeParse({ code: 'xx_yy', level: 'Z9' })

		expect(result.success).toBe(false)
		const messages = Object.fromEntries(result.error.issues.map((issue) => [issue.path[0], issue.message]))
		expect(messages.code).toBe('is niet een geldige ISO 639-1 code (e.g. en-us)')
		expect(messages.level).toBe('is niet een geldige CEFRL level (e.g. A1)')
	})

	it('refuses a missing field', () => {
		expect(languageSchema().safeParse({ code: 'en' }).success).toBe(false)
	})

	it('gives the same answer for the same value on every call, whatever was matched before', () => {
		for (let i = 0; i < 3; i++) {
			expect(languageSchema().safeParse({ code: 'en-us', level: 'B2' }).success).toBe(true)
		}
		const schema = languageSchema()
		expect(schema.safeParse({ code: 'en', level: 'A1' }).success).toBe(true)
		expect(schema.safeParse({ code: 'en', level: 'A1' }).success).toBe(true)
	})
})
