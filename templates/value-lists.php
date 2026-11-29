<?php

// phpcs:disable Squiz.NamingConventions.ValidVariableName.NotCamelCaps -- `$_` is the parameter array Nextcloud's template engine hands every template.

/**
 * The public value-lists page: every controlled-list entry OpenCatalogi uses,
 * grouped per scheme, with a copy button per resource URI.
 *
 * Rendered by ValueListsController::page(); the JSON twin is GET /api/value-lists.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 *
 * @var array{groups: array<int, array<string, mixed>>, schemes: array<int, string>, selected: string} $_
 * @var \OCP\IL10N $l
 */

// The page's stylesheet and its picker and copy script (no framework, no shared chunks).
\OCP\Util::addStyle('opencatalogi', 'value-lists');
\OCP\Util::addScript('opencatalogi', 'opencatalogi-valueListsPage');

$statusLabels = [
	'active' => $l->t('Active'),
	'deprecated' => $l->t('Deprecated'),
];
?>

<div id="opencatalogi-value-lists" class="oc-value-lists">
	<h2><?php p($l->t('Value lists')); ?></h2>

	<form class="oc-value-lists__filter" method="get" action="">
		<label for="oc-value-lists-scheme"><?php p($l->t('List')); ?></label>
		<select id="oc-value-lists-scheme" name="scheme" data-autosubmit="true">
			<option value=""><?php p($l->t('All lists')); ?></option>
			<?php foreach ($_['schemes'] as $scheme) { ?>
				<option value="<?php p($scheme); ?>"<?php if ($scheme === $_['selected']) { ?> selected<?php } ?>><?php p($scheme); ?></option>
			<?php } ?>
		</select>
		<button type="submit"><?php p($l->t('Show')); ?></button>
		<a class="oc-value-lists__json" href="api/value-lists<?php if ($_['selected'] !== '') { ?>?scheme=<?php p($_['selected']); ?><?php } ?>">JSON</a>
	</form>

	<?php foreach ($_['groups'] as $group) { ?>
		<section class="oc-value-lists__scheme" data-scheme="<?php p($group['scheme']); ?>">
			<h3><?php p($group['scheme']); ?></h3>
			<?php if ($group['schemeUri'] !== '') { ?>
				<p class="oc-value-lists__scheme-uri"><code><?php p($group['schemeUri']); ?></code></p>
			<?php } ?>
			<?php if ($group['lastRefreshAt'] !== null) { ?>
				<p class="oc-value-lists__refreshed"><?php p($l->t('Last refreshed {moment}', ['moment' => $group['lastRefreshAt']])); ?></p>
			<?php } ?>

			<?php if ($group['unavailable'] === true) { ?>
				<p class="oc-value-lists__unavailable"><?php p($l->t('This list cannot be read right now.')); ?></p>
			<?php } else { ?>
				<table class="oc-value-lists__table">
					<thead>
						<tr>
							<th scope="col"><?php p($l->t('Code')); ?></th>
							<th scope="col"><?php p($l->t('Label')); ?></th>
							<th scope="col">URI</th>
							<th scope="col"><?php p($l->t('Status')); ?></th>
							<th scope="col"><span class="hidden-visually"><?php p($l->t('Copy')); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($group['entries'] as $entry) { ?>
							<tr>
								<td><code><?php p($entry['code']); ?></code></td>
								<td><?php p($entry['label']); ?></td>
								<td><code class="oc-value-lists__uri"><?php p($entry['uri']); ?></code></td>
								<td><?php p($statusLabels[$entry['status']] ?? $entry['status']); ?></td>
								<td>
									<button type="button"
										class="oc-value-lists__copy"
										data-uri="<?php p($entry['uri']); ?>"
										data-copied="<?php p($l->t('Copied')); ?>"><?php p($l->t('Copy')); ?></button>
								</td>
							</tr>
						<?php } ?>
					</tbody>
				</table>
			<?php } ?>
		</section>
	<?php } ?>
</div>
