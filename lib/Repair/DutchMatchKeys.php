<?php

/**
 * OpenCatalogi Dutch match keys.
 *
 * Renames the Dutch 1.x property names in a schema's authorization rules to
 * the English names used since #850 / RenameDutchPublicationColumns (WOO-573).
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/search/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

/**
 * Translates the Dutch match keys of authorization rules to English.
 *
 * @spec openspec/specs/search/spec.md
 */
final class DutchMatchKeys {

	/**
	 * The Dutch 1.x match keys, each with the English name used since #850.
	 */
	private const DUTCH_MATCH_KEYS = [
		'publicatiedatum' => 'publicationDate',
		'depublicatiedatum' => 'depublicationDate',
	];

	/**
	 * Rename the Dutch 1.x property names inside every action's conditional
	 * rules to the English names.
	 *
	 * Applies to `read`, `create`, `update` and `delete` alike (any action whose
	 * value is a rule list; non-list siblings such as `inheritFromPublic` are
	 * left untouched). Only `publicatiedatum` and `depublicatiedatum` are
	 * renamed; all other keys, operators and rules are returned untouched, so
	 * the caller can compare the result with the input to learn whether anything
	 * changed. When the English key already exists in the same match, the Dutch
	 * duplicate is dropped and reported through `$dropped` so the operator can
	 * verify the two conditions agreed. Pure function apart from that by-ref
	 * report.
	 *
	 * @param array $authorization The schema's authorization block.
	 * @param string[] $dropped By-ref: "action[index].key" of every dropped Dutch duplicate.
	 *
	 * @return array The authorization block with English match-keys.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	public function translate(array $authorization, array &$dropped): array {
		foreach ($authorization as $action => $rules) {
			if (is_array($rules) === false) {
				continue;
			}

			foreach ($rules as $index => $rule) {
				if ($this->hasMatchList(rule: $rule) === false) {
					continue;
				}

				$authorization[$action][$index]['match'] = $this->englishMatch(conditions: $rule['match']);
				array_push($dropped, ...$this->droppedDutchKeys(conditions: $rule['match'], location: "{$action}[{$index}]"));
			}
		}

		return $authorization;
	}//end translate()

	/**
	 * Whether an action's element is a conditional rule with a match list.
	 *
	 * @param mixed $rule One element of an action's rule list.
	 *
	 * @return bool True when the rule has a `match` array.
	 */
	private function hasMatchList(mixed $rule): bool {
		return is_array($rule) === true && isset($rule['match']) === true && is_array($rule['match']) === true;
	}//end hasMatchList()

	/**
	 * The match list with its Dutch keys renamed to English, in place; a Dutch
	 * key whose English name is already there is left out.
	 *
	 * @param array $conditions The rule's match list.
	 *
	 * @return array The match list with English keys.
	 */
	private function englishMatch(array $conditions): array {
		$english = [];
		foreach ($conditions as $key => $condition) {
			$newKey = $this->englishKeyFor(conditions: $conditions, key: $key);
			if ($newKey === null) {
				continue;
			}

			$english[$newKey] = $condition;
		}

		return $english;
	}//end englishMatch()

	/**
	 * Where each Dutch duplicate left out of a match list sat, as
	 * "action[index].key".
	 *
	 * @param array $conditions The rule's match list.
	 * @param string $location The rule's "action[index]".
	 *
	 * @return string[] One entry per dropped Dutch key, in match order.
	 */
	private function droppedDutchKeys(array $conditions, string $location): array {
		$dropped = [];
		foreach (array_keys($conditions) as $key) {
			if ($this->englishKeyFor(conditions: $conditions, key: $key) === null) {
				$dropped[] = "{$location}.{$key}";
			}
		}

		return $dropped;
	}//end droppedDutchKeys()

	/**
	 * The key a match condition goes under: the English name of a Dutch key,
	 * any other key as it is. An English key that already exists wins over the
	 * Dutch duplicate — never clobber a rule the admin already fixed.
	 *
	 * @param array $conditions The rule's match list.
	 * @param int|string $key One key of that list.
	 *
	 * @return int|string|null The key to use, or null when the condition is dropped.
	 */
	private function englishKeyFor(array $conditions, int|string $key): int|string|null {
		$newKey = (self::DUTCH_MATCH_KEYS[$key] ?? $key);
		if ($newKey !== $key && array_key_exists($newKey, $conditions) === true) {
			return null;
		}

		return $newKey;
	}//end englishKeyFor()
}//end class
