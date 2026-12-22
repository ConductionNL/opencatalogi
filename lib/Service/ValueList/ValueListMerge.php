<?php

/**
 * OpenCatalogi Value List Merge.
 *
 * Applies the organisation's choices to the entries of a national value list,
 * and orders the result: entries the administrator ordered first, lowest
 * first, then the rest in the list's own order. The normative fields (code,
 * URI, the source's label) always come from the list; a choice only adds the
 * organisation's own label, explanation, order and the hidden and active flags.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\ValueList
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\ValueList;

/**
 * Merges list entries with choices and orders them.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-organisations-own-text-sits-beside-the-normative-entry-req-wvl-001
 */
class ValueListMerge {

	/**
	 * The entries of a list with their choices applied, in the organisation's order.
	 *
	 * @param array<int|string, mixed>             $source  The list's entries, in source order.
	 * @param array<string, array<string, mixed>> $choices The choices by entry URI.
	 *
	 * @return list<array<string, mixed>> Each `{code, uri, sourceLabel, label, explanation, order, hidden, active, status}`.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-organisations-own-text-sits-beside-the-normative-entry-req-wvl-001
	 */
	public function merge(array $source, array $choices): array {
		$entries = [];
		foreach (array_values($source) as $row) {
			$uri = (string)($row['uri'] ?? '');
			$entries[] = self::merged(row: (array)$row, choice: ($choices[$uri] ?? null));
		}

		return self::ordered(entries: $entries);

	}//end merge()

	/**
	 * The members an officer is offered: the organisation's order and own labels, without the hidden members.
	 *
	 * When the choices cannot be read the members answer in the list's own
	 * order, so a picker never empties.
	 *
	 * @param list<array{code: string, label: string, uri: string}> $members The list's members, in source order.
	 * @param ValueListChoiceStore                                  $store   The organisation's choices.
	 * @param string                                                $scheme  The list's name in the choices.
	 *
	 * @return list<array{code: string, label: string, uri: string}> The visible members, first first.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function visible(array $members, ValueListChoiceStore $store, string $scheme): array {
		try {
			$choices = $store->forScheme(scheme: $scheme);
		} catch (\Throwable) {
			return $members;
		}

		$visible = [];
		foreach ($this->merge(source: $members, choices: $choices) as $entry) {
			if ($entry['hidden'] !== true) {
				$visible[] = ['code' => $entry['code'], 'label' => $entry['label'], 'uri' => $entry['uri']];
			}
		}

		return $visible;

	}//end visible()

	/**
	 * One source entry with its choice applied.
	 *
	 * @param array<string, mixed>      $row    The source entry.
	 * @param array<string, mixed>|null $choice The choice (`order`, `localLabel`, `explanation`, `hidden`, `active`), or null.
	 *
	 * @return array<string, mixed> The entry: `{code, uri, sourceLabel, label, explanation, order, hidden, active, status}`.
	 */
	private static function merged(array $row, ?array $choice): array {
		return [
			'code' => (string)($row['code'] ?? ''),
			'uri' => (string)($row['uri'] ?? ''),
			'sourceLabel' => (string)($row['label'] ?? ''),
			'label' => self::labelOf(row: $row, choice: $choice),
			'explanation' => ($choice['explanation'] ?? ''),
			'order' => ($choice['order'] ?? null),
			'hidden' => ($choice['hidden'] ?? false),
			'active' => ($choice['active'] ?? false),
			'status' => (string)($row['status'] ?? 'active'),
		];

	}//end merged()

	/**
	 * The label shown: the local label when one is chosen, else the source's.
	 *
	 * @param array<string, mixed>      $row    The source row.
	 * @param array<string, mixed>|null $choice The stored choice, or null.
	 *
	 * @return string The label.
	 */
	private static function labelOf(array $row, ?array $choice): string {
		if ($choice !== null && $choice['localLabel'] !== '') {
			return $choice['localLabel'];
		}

		return (string)($row['label'] ?? '');
	}//end labelOf()

	/**
	 * The entries by order, then by source order; an entry without an order follows the ordered ones.
	 *
	 * @param list<array<string, mixed>> $entries The merged entries, in source order.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function ordered(array $entries): array {
		$keyed = [];
		foreach ($entries as $position => $entry) {
			$keyed[] = ['entry' => $entry, 'position' => $position];
		}

		usort($keyed, self::byOrderThenPosition(...));

		return array_column($keyed, 'entry');

	}//end ordered()

	/**
	 * Compare two keyed entries: by order, an entry without one last, then by source position.
	 *
	 * @param array<string, mixed> $left  The first entry with its source position.
	 * @param array<string, mixed> $right The second entry with its source position.
	 *
	 * @return int
	 */
	private static function byOrderThenPosition(array $left, array $right): int {
		$a = $left['entry']['order'];
		$b = $right['entry']['order'];
		if ($a !== $b) {
			if ($a === null) {
				return 1;
			}

			if ($b === null) {
				return -1;
			}

			return $a <=> $b;
		}

		return $left['position'] <=> $right['position'];
	}//end byOrderThenPosition()
}//end class
