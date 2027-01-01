/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Pure client-side helpers for the WOO transparency surfaces (woo-transparency).
 * Extracted from the Vue components so the redaction state and facts are
 * unit-testable offline without a DOM. The queue itself is the manifest board
 * page WooBatchQueue (declarative-pages-woo-batch-detail).
 */

/**
 * The redaction state of a partly public card, as a key the page labels:
 * `failed`, `review` (OpenRegister's review gate wants a person to check the
 * findings first), `unchecked`, `checked` or `pending`. Null for any other card.
 *
 * @param {object} item The assessment.
 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
 * @return {string|null} The state key.
 */
export function redactionState(item) {
	if (item?.assessment !== 'deels_openbaar') {
		return null
	}
	if (item.redactionStatus === 'failed') {
		return 'failed'
	}
	if (item.redactionStatus === 'awaiting-review') {
		return 'review'
	}
	if (item.redactionStatus !== 'verified') {
		return 'pending'
	}
	return item.redactionVerifiedBy ? 'checked' : 'unchecked'
}

/**
 * What the redaction of a partly public card did, per document: whether OCR
 * read it (a scan) and how sure it was, OpenRegister's verdict, and whether
 * the redacted file's text can be searched. Null for any other card, or one
 * that was never redacted.
 *
 * @param {object} item The assessment.
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
 * @return {{ocr: string|null, confidence: number|null, verdict: string, text: string|null, missingPages: Array<number>}|null} The facts.
 */
export function redactionFacts(item) {
	if (item?.assessment !== 'deels_openbaar') {
		return null
	}
	const ocr = ocrFact(item.redactionOcr)
	const text = textFact(item.redactionText)
	const verdict = verdictOf(item)
	if (ocr.ocr === null && text.text === 'unchecked' && verdict === '') {
		return null
	}
	return { ...ocr, verdict, ...text }
}

/**
 * Whether a record holds anything: a stored empty record is an array or an empty object.
 *
 * @param {object|Array|null|undefined} record The record.
 * @return {boolean}
 */
function isFilled(record) {
	return Boolean(record) && Object.keys(record).length > 0
}

/**
 * What OCR did before detection: `read` with its confidence, `none`, or null when unknown.
 *
 * @param {object|null|undefined} record The assessment's `redactionOcr`.
 * @return {{ocr: string|null, confidence: number|null}}
 */
function ocrFact(record) {
	if (!isFilled(record)) {
		return { ocr: null, confidence: null }
	}
	if (!record.ran) {
		return { ocr: 'none', confidence: null }
	}
	return { ocr: 'read', confidence: Number(record.confidence) || 0 }
}

/**
 * Whether the redacted file's text can be searched: `searchable`, `missing` with the pages, or `unchecked`.
 *
 * @param {object|null|undefined} record The assessment's `redactionText`.
 * @return {{text: string, missingPages: Array<number>}}
 */
function textFact(record) {
	if (!isFilled(record)) {
		return { text: 'unchecked', missingPages: [] }
	}
	const missingPages = (record.missingPages || []).map(Number)
	return {
		text: record.searchable === true ? 'searchable' : 'missing',
		missingPages,
	}
}

/**
 * The verdict to show: the second one on a scan with its text layer, else the first.
 *
 * @param {object} item The assessment.
 * @return {string}
 */
function verdictOf(item) {
	return String(
		item.redactionText?.layerVerdict
			|| item.redactionVerification?.verdict
			|| '',
	)
}

/**
 * Format a byte count for a card's meta line.
 *
 * @param {number|string|null|undefined} bytes The size in bytes.
 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-the-batch-page-shows-the-document-queue-and-saves-an-assessment-req-wda-002
 * @return {string} The size, or an empty string when unknown.
 */
export function formatSize(bytes) {
	const size = Number(bytes)
	if (!Number.isFinite(size) || size <= 0) {
		return ''
	}
	const units = ['B', 'KB', 'MB', 'GB']
	let value = size
	let unit = 0
	while (value >= 1024 && unit < units.length - 1) {
		value /= 1024
		unit++
	}
	return `${unit === 0 ? value : value.toFixed(1)} ${units[unit]}`
}

/**
 * The findings of a redacted file as rows for the redaction page, in the
 * order they appear, with the counts of kept and rejected findings.
 *
 * Kept is a finding that is redacted, rejected one a person chose to skip. A
 * finding whose decision the caller may not see (OpenRegister masks it to
 * `null`) is listed but counted as neither.
 *
 * @param {Array<object>} relations The entity relations OpenRegister answers for the file.
 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-partly-public-document-has-a-redaction-page-req-wda-003
 * @return {{rows: Array<object>, kept: number, rejected: number}} The rows and counts.
 */
export function redactionRows(relations) {
	const sorted = [...(relations || [])].sort(
		(a, b) =>
			(Number(a?.page) || 0) - (Number(b?.page) || 0)
			|| (Number(a?.positionStart) || 0) - (Number(b?.positionStart) || 0),
	)
	const rows = sorted.map((relation, index) => ({
		number: index + 1,
		id: relation?.id ?? null,
		entityId: relation?.entityId ?? null,
		what: String(relation?.anonymizedValue || relation?.role || ''),
		page: relation?.page ?? null,
		grounds: Array.isArray(relation?.bases) ? relation.bases : [],
		state:
			relation?.skipAnonymization === true
				? 'rejected'
				: relation?.skipAnonymization === false
					? 'kept'
					: 'hidden',
	}))
	return {
		rows,
		kept: rows.filter((row) => row.state === 'kept').length,
		rejected: rows.filter((row) => row.state === 'rejected').length,
	}
}

/**
 * The three steps of a partly public document's redaction, each done or not:
 * the original kept, the redacted version generated, and verified by a person.
 *
 * @param {object} item The assessment.
 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-partly-public-document-has-a-redaction-page-req-wda-003
 * @return {Array<{key: string, done: boolean, by: string, at: string}>} The steps, in order.
 */
export function redactionSteps(item) {
	return [
		{
			key: 'original',
			done: Boolean(item?.documentReference),
			by: '',
			at: '',
		},
		generatedStep(item),
		verifiedStep(item),
	]
}

/**
 * The middle redaction step: whether the redacted version was generated.
 *
 * @param {object} item The assessment.
 * @return {{key: string, done: boolean, by: string, at: string}} The step.
 */
function generatedStep(item) {
	const done =
		item?.redactionStatus === 'verified' && Boolean(item?.anonymizedDocument)
	return {
		key: 'generated',
		done,
		by: '',
		at: done ? String(item?.assessedAt || '') : '',
	}
}

/**
 * The last redaction step: whether a person verified, who and when.
 *
 * @param {object} item The assessment.
 * @return {{key: string, done: boolean, by: string, at: string}} The step.
 */
function verifiedStep(item) {
	return {
		key: 'verified',
		done: Boolean(item?.redactionVerifiedBy),
		by: String(item?.redactionVerifiedBy || ''),
		at: String(item?.redactionVerifiedAt || ''),
	}
}
