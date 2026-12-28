/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the metadata suggestions widget shows and asks: the pending
 * suggestions, the endpoints, the words for a refusal, and the fields a rule
 * filled when the publication was created (woo-metadata-suggestions).
 */

/**
 * The publication fields a suggestion can fill, with the label an editor reads.
 *
 * @param {function(string, string): string} t The translate function.
 * @return {Object<string, string>} Field to label.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-nothing-is-written-until-a-person-accepts-req-wms-003
 */
export function fieldLabels(t) {
	return {
		wooCategory: t('opencatalogi', 'Woo information category'),
		soortHandeling: t('opencatalogi', 'Document handling'),
		organization: t('opencatalogi', 'Organisation'),
		title: t('opencatalogi', 'Title'),
		summary: t('opencatalogi', 'Summary'),
	}
}

/**
 * The suggestions still waiting for a person, in the order the server gave them.
 *
 * @param {Array<object>} suggestions Every suggestion on the publication.
 * @return {Array<object>} The pending ones.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-nothing-is-written-until-a-person-accepts-req-wms-003
 */
export function pendingSuggestions(suggestions) {
	return (Array.isArray(suggestions) ? suggestions : []).filter(
		(suggestion) => suggestion && suggestion.status === 'pending',
	)
}

/**
 * The path of a publication's suggestions, relative to the app.
 *
 * @param {string} publicationId The publication id.
 * @return {string} The path with the id encoded.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-hermiq-may-add-suggestions-never-replace-them-req-wms-002
 */
export function suggestionsPath(publicationId) {
	return (
		'/apps/opencatalogi/api/publications/'
		+ encodeURIComponent(publicationId)
		+ '/metadata-suggestions'
	)
}

/**
 * The path of a decision on one suggestion, relative to the app.
 *
 * @param {string} suggestionId The suggestion id.
 * @param {'accept'|'reject'} decision The decision.
 * @return {string} The path with the id encoded.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-nothing-is-written-until-a-person-accepts-req-wms-003
 */
export function decisionPath(suggestionId, decision) {
	if (decision !== 'accept' && decision !== 'reject') {
		throw new Error('A suggestion is accepted or rejected, not ' + decision)
	}
	return (
		'/apps/opencatalogi/api/metadata-suggestions/'
		+ encodeURIComponent(suggestionId)
		+ '/'
		+ decision
	)
}

/**
 * Who made a suggestion, as an editor reads it.
 *
 * A summary Hermiq wrote is named as written with AI (REQ-WMS-006).
 *
 * @param {string} source `rules` or `hermiq`.
 * @param {function(string, string): string} t The translate function.
 * @param {string} [field] The field the suggestion fills.
 * @return {string} The label.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-hermiq-may-add-suggestions-never-replace-them-req-wms-002
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-citizen-summary-is-suggested-in-plain-language-labelled-as-ai-made-req-wms-006
 */
export function sourceLabel(source, t, field = '') {
	if (source === 'hermiq' && field === 'summary') {
		return t('opencatalogi', 'Written with AI by Hermiq')
	}
	if (source === 'hermiq') {
		return t('opencatalogi', 'Suggested by Hermiq')
	}
	return t('opencatalogi', 'Suggested by the rules')
}

/**
 * Why a request failed, in the server's words when it gave any.
 *
 * @param {object} error The axios error.
 * @param {function(string, string): string} t The translate function.
 * @return {string} The message.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-nothing-is-written-until-a-person-accepts-req-wms-003
 */
export function refusalMessage(error, t) {
	const data = error && error.response && error.response.data
	if (data && typeof data.message === 'string' && data.message !== '') {
		return data.message
	}
	return t('opencatalogi', 'That did not work. Try again.')
}

/**
 * The fields a rule filled when the publication was created, each with its label
 * and value, for the "filled automatically" note (REQ-WMS-004).
 *
 * @param {object} publication The publication as the page holds it.
 * @param {function(string, string): string} t The translate function.
 * @return {Array<{field: string, label: string, value: string}>} The filled fields.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-field-with-one-lawful-value-for-this-officer-fills-itself-req-wms-004
 */
export function filledByRule(publication, t) {
	const records =
		publication && Array.isArray(publication.filledByRule)
			? publication.filledByRule
			: []
	const labels = fieldLabels(t)
	return records
		.filter((record) => record && labels[record.field])
		.map((record) => ({
			field: record.field,
			label: labels[record.field],
			value: String(record.value ?? ''),
		}))
}

/**
 * The label of a summary Hermiq wrote and an editor accepted, while the
 * publication still carries that text: "Written with AI, checked by <editor>"
 * (REQ-WMS-006). Empty when the summary was written by a person or changed
 * since it was accepted.
 *
 * @param {Array<object>} suggestions Every suggestion on the publication.
 * @param {object} publication The publication as the page holds it.
 * @param {function(string, string, object): string} t The translate function.
 * @return {string} The label, or an empty string.
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-citizen-summary-is-suggested-in-plain-language-labelled-as-ai-made-req-wms-006
 */
export function aiSummaryLabel(suggestions, publication, t) {
	const accepted = acceptedSummarySuggestion(suggestions, publication)
	if (!accepted) {
		return ''
	}
	return t('opencatalogi', 'Written with AI, checked by {editor}', {
		editor: accepted.decidedBy || '?',
	})
}

/**
 * The accepted Hermiq suggestion behind the publication's current summary.
 *
 * @param {Array<object>} suggestions Every suggestion on the publication.
 * @param {object} publication The publication as the page holds it.
 * @return {object|undefined} The suggestion, or undefined when none matches.
 */
function acceptedSummarySuggestion(suggestions, publication) {
	const summary = trimmedSummary(publication)
	if (summary === '') {
		return undefined
	}
	const list = Array.isArray(suggestions) ? suggestions : []
	return list.find((suggestion) => isAcceptedHermiqSummary(suggestion, summary))
}

/**
 * The publication's summary, trimmed; empty when it has none.
 *
 * @param {object} publication The publication as the page holds it.
 * @return {string} The trimmed summary.
 */
function trimmedSummary(publication) {
	if (publication && typeof publication.summary === 'string') {
		return publication.summary.trim()
	}
	return ''
}

/**
 * Whether a suggestion is the summary Hermiq wrote, an editor accepted, and the
 * publication still carries.
 *
 * @param {object} suggestion One suggestion on the publication.
 * @param {string} summary The publication's trimmed summary.
 * @return {boolean} True when it matches.
 */
function isAcceptedHermiqSummary(suggestion, summary) {
	if (!suggestion) {
		return false
	}
	return (
		isHermiqSummary(suggestion)
		&& suggestion.status === 'accepted'
		&& String(suggestion.value ?? '').trim() === summary
	)
}

/**
 * Whether the suggestion is a summary written by Hermiq.
 *
 * @param {object} suggestion The suggestion.
 * @return {boolean} True for a Hermiq summary.
 */
function isHermiqSummary(suggestion) {
	return suggestion.field === 'summary' && suggestion.source === 'hermiq'
}
