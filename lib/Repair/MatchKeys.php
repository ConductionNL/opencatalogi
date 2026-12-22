<?php

/**
 * OpenCatalogi renaming of the match keys in a schema's authorization rules.
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/search/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

/**
 * Renames match keys inside every action's conditional rules:
 * the Dutch 1.x date names to the English ones used since #850 / RenameDutchPublicationColumns (WOO-573),
 * or back for a schema that declares only the Dutch names (PSA-006).
 *
 * @spec openspec/specs/search/spec.md
 */
final class MatchKeys {
	/**
	 * Rename the keys the map names inside every action's conditional rules.
	 *
	 * Applies to `read`, `create`, `update` and `delete` alike (any action whose value is a rule list;
	 * non-list siblings such as `inheritFromPublic` are left untouched).
	 * Only the top-level keys of each rule's `match` that the map names are renamed, in place;
	 * their conditions, all other keys, operators and rules are returned untouched,
	 * so the caller can compare the result with the input to learn whether anything changed.
	 * When the target key already exists in the same match, the source key is dropped and reported through `$dropped`,
	 * so the operator can verify the two conditions agreed. Pure function apart from that by-ref report.
	 *
	 * @param array $authorization The schema's authorization block.
	 * @param array<string, string> $map Source key => target key.
	 * @param string[] $dropped By-ref: "action[index].key" of every dropped duplicate.
	 *
	 * @return array The authorization block with the keys renamed.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	public function rename(array $authorization, array $map, array &$dropped): array {
		foreach ($authorization as $action => $rules) {
			if (is_array($rules) === false) {
				continue;
			}

			foreach ($rules as $index => $rule) {
				if ($this->hasMatchList(rule: $rule) === false) {
					continue;
				}

				$authorization[$action][$index]['match'] = $this->renamedMatch(conditions: $rule['match'], map: $map);
				array_push($dropped, ...$this->droppedKeys(conditions: $rule['match'], map: $map, location: "{$action}[{$index}]"));
			}
		}

		return $authorization;
	}//end rename()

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
	 * The match list with the keys the map names renamed, in place; a source key whose target is already there is left out.
	 *
	 * @param array $conditions The rule's match list.
	 * @param array<string, string> $map Source key => target key.
	 *
	 * @return array The match list with the keys renamed.
	 */
	private function renamedMatch(array $conditions, array $map): array {
		$renamed = [];
		foreach ($conditions as $key => $condition) {
			$newKey = $this->targetKeyFor(conditions: $conditions, key: $key, map: $map);
			if ($newKey === null) {
				continue;
			}

			$renamed[$newKey] = $condition;
		}

		return $renamed;
	}//end renamedMatch()

	/**
	 * Where each duplicate left out of a match list sat, as "action[index].key".
	 *
	 * @param array $conditions The rule's match list.
	 * @param array<string, string> $map Source key => target key.
	 * @param string $location The rule's "action[index]".
	 *
	 * @return string[] One entry per dropped key, in match order.
	 */
	private function droppedKeys(array $conditions, array $map, string $location): array {
		$dropped = [];
		foreach (array_keys($conditions) as $key) {
			if ($this->targetKeyFor(conditions: $conditions, key: $key, map: $map) === null) {
				$dropped[] = "{$location}.{$key}";
			}
		}

		return $dropped;
	}//end droppedKeys()

	/**
	 * The key a match condition goes under: the target of a key the map names, any other key as it is.
	 * A target key that already exists wins over the source duplicate — never clobber a rule the admin already fixed.
	 *
	 * @param array $conditions The rule's match list.
	 * @param int|string $key One key of that list.
	 * @param array<string, string> $map Source key => target key.
	 *
	 * @return int|string|null The key to use, or null when the condition is dropped.
	 */
	private function targetKeyFor(array $conditions, int|string $key, array $map): int|string|null {
		$newKey = ($map[$key] ?? $key);
		if ($newKey !== $key && array_key_exists($newKey, $conditions) === true) {
			return null;
		}

		return $newKey;
	}//end targetKeyFor()
}//end class
