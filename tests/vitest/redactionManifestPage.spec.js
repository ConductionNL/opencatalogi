/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The redaction page is a manifest `type: "detail"` page on the assessment
 * record, not the hand-written WooRedactionView (opencatalogi#4124). Every
 * function the old view offered is declared here: the redacted version and
 * the original, the findings of the redacted file with their counts and their
 * link to OpenRegister, Mark redaction verified, and the way back to the batch.
 *
 * @spec openspec/changes/declarative-pages-own-gap/specs/woo-transparency/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = manifest.pages.find((entry) => entry.id === 'WooRedaction')
const pair = page.config.widgets.find((widget) => widget.type === 'file-pair')

describe('the WooRedaction page', () => {
	it('is a detail page on the assessment the route names, not a custom page', () => {
		expect(page.route).toBe('/woo/:id/documents/:docId')
		expect(page.type).toBe('detail')
		expect(page.component).toBeUndefined()
		expect(page.config.register).toBe('@resolve:woo_register')
		expect(page.config.schema).toBe('@resolve:woo_assessment_schema')
		expect(page.config.idParam).toBe('@route.docId')
	})

	it('shows the redacted version first and the original on request', () => {
		expect(pair.content.files).toEqual([
			{ key: 'redacted', label: 'Redacted version', path: 'anonymizedDocument' },
			{ key: 'original', label: 'Original', path: 'documentReference' },
		])
	})

	it('reads the assessment the page loaded, not a URL of its own', () => {
		// A route sentinel inside a URL is not resolved; CnFilePair reads the page's objectData.
		expect(pair.content.load).toBeUndefined()
		expect(pair.content.record).toBeUndefined()
	})

	it('lists the findings of the redacted file, counted the way the old page counted them (the widget compares statuses as text)', () => {
		const { findings } = pair.content
		expect(findings.url).toBe('/apps/openregister/api/entity-relations')
		expect(findings.file).toBe('redacted')
		expect(findings.param).toBe('fileId')
		expect(findings.statusField).toBe('skipAnonymization')
		expect(findings.keptValues).toEqual(['false'])
		expect(findings.rejectedValues).toEqual(['true'])
		expect(findings.link).toBe('/apps/openregister/entities/{entityId}')
	})

	it('offers Mark redaction verified on the document route, only for a verified redaction', () => {
		const action = page.config.headerActions.find((entry) => entry.id === 'verify-redaction')
		expect(action.type).toBe('api-call')
		expect(action.method).toBe('POST')
		expect(action.url).toBe('/apps/opencatalogi/api/woo/documents/{objectId}/verify-redaction')
		expect(action.visibleWhen).toEqual({ field: 'redactionStatus', op: 'eq', value: 'verified' })
	})

	it('says when the redaction failed, waits for review, or is not verified yet, and who verified it', () => {
		const notices = Object.fromEntries(page.config.widgets.filter((widget) => widget.type === 'notice').map((widget) => [widget.id, widget]))
		expect(notices['redaction-failed'].visibleWhen).toEqual({ field: 'redactionStatus', op: 'eq', value: 'failed' })
		expect(notices['redaction-failed'].content.text).toBe('{redactionMessage}')
		expect(notices['redaction-review'].visibleWhen).toEqual({ field: 'redactionStatus', op: 'eq', value: 'awaiting-review' })
		expect(notices['redaction-unverified'].visibleWhen).toEqual({ field: 'redactionVerifiedBy', op: 'empty' })
		expect(notices['redaction-verified'].visibleWhen).toEqual({ field: 'redactionVerifiedBy', op: 'notEmpty' })
		expect(notices['redaction-verified'].content.text).toBe('by {redactionVerifiedBy} on {redactionVerifiedAt}')
	})

	it('sends a reader without the record back to the batch', () => {
		expect(page.config.notFoundRoute).toEqual({ name: 'WooBatchDetail', params: { id: '@route.id' } })
		const routes = Object.fromEntries(manifest.pages.map((entry) => [entry.id, entry.route]))
		expect(routes.WooBatchDetail).toBe('/woo/:id')
	})
})
