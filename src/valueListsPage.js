/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The public value-lists page (templates/value-lists.php): the list picker
 * submits on change, and each Copy button puts its resource URI on the
 * clipboard. The page works without this script; the picker then needs Show.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */

import { bindValueListsPage } from './services/valueListsPage.js'

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', () =>
		bindValueListsPage(document, window.navigator),
	)
} else {
	bindValueListsPage(document, window.navigator)
}
