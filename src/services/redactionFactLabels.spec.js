/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit test for `redactionFactLabels` (REQ-WRT-003).
 *
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */

import { redactionFactLabels } from './redactionFactLabels.js'

describe('redactionFactLabels', () => {
	it('says whether OCR ran, the verdict and whether the text can be searched', () => {
		expect(
			redactionFactLabels({
				assessment: 'deels_openbaar',
				redactionStatus: 'verified',
				redactionOcr: { ran: true, confidence: 88.4, words: 12, pages: [1] },
				redactionVerification: { verdict: 'clean' },
				redactionText: { searchable: true, missingPages: [], layerRequired: true, layerVerdict: 'clean' },
			}),
		).toEqual(['OCR ran (88% confidence)', 'Verdict: clean', 'Text can be searched'])
		expect(
			redactionFactLabels({
				assessment: 'deels_openbaar',
				redactionStatus: 'failed',
				redactionOcr: { ran: false },
				redactionVerification: { verdict: 'unverifiable' },
				redactionText: { searchable: false, missingPages: [2, 3] },
			}),
		).toEqual(['OCR not needed', 'Verdict: could not be verified', 'Text cannot be searched on pages 2, 3'])
	})

	it('falls back to what is known', () => {
		expect(
			redactionFactLabels({ assessment: 'deels_openbaar', redactionVerification: { verdict: 'leaking' } }),
		).toEqual(['Verdict: values still recoverable', 'Text not checked yet'])
		expect(
			redactionFactLabels({ assessment: 'deels_openbaar', redactionText: { searchable: false, missingPages: [] } }),
		).toEqual(['Text cannot be searched'])
		expect(redactionFactLabels({ assessment: 'openbaar' })).toEqual([])
	})
})
