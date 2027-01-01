/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the redaction of a partly public document did, in words: whether OCR
 * read it, OpenRegister's verdict, and whether its text can be searched
 * (REQ-WRT-003). Shared by the redaction page and the old batch view.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */

import { translate as t } from '@nextcloud/l10n'
import { redactionFacts } from './wooHelpers.js'

/**
 * The facts of one assessment's redaction, in words.
 *
 * @param {object} item The assessment.
 * @return {Array<string>} The facts, empty when there are none.
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 */
export function redactionFactLabels(item) {
	const facts = redactionFacts(item)
	if (facts === null) {
		return []
	}
	return [ocrLabel(facts), verdictLabel(facts), textLabel(facts)].filter(Boolean)
}

/**
 * @param {object} facts The redaction facts.
 * @return {string} Whether OCR ran, or ''.
 */
function ocrLabel(facts) {
	if (facts.ocr === 'read') {
		return t('opencatalogi', 'OCR ran ({confidence}% confidence)', {
			confidence: Math.round(facts.confidence),
		})
	}
	return facts.ocr === 'none' ? t('opencatalogi', 'OCR not needed') : ''
}

/**
 * @param {object} facts The redaction facts.
 * @return {string} OpenRegister's verdict, or ''.
 */
function verdictLabel(facts) {
	const verdicts = {
		clean: t('opencatalogi', 'Verdict: clean'),
		leaking: t('opencatalogi', 'Verdict: values still recoverable'),
		unverifiable: t('opencatalogi', 'Verdict: could not be verified'),
	}
	return verdicts[facts.verdict] || ''
}

/**
 * @param {object} facts The redaction facts.
 * @return {string} Whether the text can be searched.
 */
function textLabel(facts) {
	if (facts.text === 'searchable') {
		return t('opencatalogi', 'Text can be searched')
	}
	if (facts.missingPages.length > 0) {
		return t('opencatalogi', 'Text cannot be searched on pages {pages}', {
			pages: facts.missingPages.join(', '),
		})
	}
	if (facts.text === 'missing') {
		return t('opencatalogi', 'Text cannot be searched')
	}
	return t('opencatalogi', 'Text not checked yet')
}
