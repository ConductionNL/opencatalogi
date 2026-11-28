<?php

/**
 * What a harvest feed does with a collision: the policy and its per-reason overrides.
 *
 * The feed form sends a policy choice (`conflictPolicy`, one of the four of
 * ConflictPolicy) and, per collision reason, an override or "same as the
 * default" (`conflictOverrides`). This class turns them into the source fields
 * OpenRegister evaluates, `conflictStrategy` and the `conflictRules` decision
 * table, and reads a stored feed back into the choices the form shows.
 * OpenRegister validates the table on save; its refusal reaches the form on
 * the field it names.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Harvest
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
 * @spec openspec/changes/harvest-conflict-policies/specs/harvest-conflict-policies/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Harvest;

use InvalidArgumentException;

/**
 * Policy and overrides to source fields, and back.
 *
 * @spec openspec/changes/harvest-conflict-policies/tasks.md#task-1.1
 */
final class HarvestFeedConflicts {

	/**
	 * The source fields a save writes for the request's policy and overrides.
	 *
	 * A new feed always gets a strategy, "Ask a person" when the request names
	 * no policy. A change writes the strategy only when it names a policy, and
	 * the table only when it sends overrides; a table someone set in
	 * OpenRegister is kept as it is.
	 *
	 * @param array<string, mixed> $data           The request.
	 * @param mixed                $storedRules    The feed's stored `conflictRules`, or null for a new feed.
	 * @param bool                 $alwaysStrategy Whether to write the strategy when the request names no policy.
	 *
	 * @return array<string, mixed> `conflictStrategy` and/or `conflictRules`.
	 *
	 * @throws HarvestFeedRefused When the policy or an override is not one of the four choices.
	 *
	 * @spec openspec/changes/harvest-conflict-policies/tasks.md#task-1.1
	 * @spec openspec/changes/harvest-conflict-policies/tasks.md#task-1.2
	 */
	public function fields(array $data, mixed $storedRules, bool $alwaysStrategy): array {
		$fields = [];
		if ($alwaysStrategy === true || array_key_exists('conflictPolicy', $data) === true) {
			$fields['conflictStrategy'] = $this->strategy(choice: ($data['conflictPolicy'] ?? null));
		}

		if (array_key_exists('conflictOverrides', $data) === true) {
			$fields['conflictRules'] = $this->rules(overrides: $data['conflictOverrides'], storedRules: $storedRules);
		}

		return $fields;
	}//end fields()

	/**
	 * A stored feed with the choices the form shows for it.
	 *
	 * @param array<string, mixed> $feed The feed as OpenRegister serialises it.
	 *
	 * @return array<string, mixed> The feed, with `conflictPolicy`, `conflictOverrides` and `conflictRulesForeign`.
	 *
	 * @spec openspec/changes/harvest-conflict-policies/tasks.md#task-1.2
	 */
	public function describe(array $feed): array {
		$strategy = $feed['conflictStrategy'] ?? null;
		$table    = ConflictRulesCompiler::read(table: ($feed['conflictRules'] ?? null));

		$feed['conflictPolicy']       = ConflictPolicy::choiceFor(strategy: is_string($strategy) === true ? $strategy : null);
		$feed['conflictOverrides']    = $table['overrides'];
		$feed['conflictRulesForeign'] = $table['foreign'];

		return $feed;
	}//end describe()

	/**
	 * The strategy a policy choice stores.
	 *
	 * @param mixed $choice The choice; null or empty is "Ask a person".
	 *
	 * @return string The strategy.
	 *
	 * @throws HarvestFeedRefused When it is not one of the four choices.
	 */
	private function strategy(mixed $choice): string {
		if ($choice !== null && is_string($choice) === false) {
			throw self::refusal(field: 'conflictPolicy');
		}

		try {
			return ConflictPolicy::strategyFor(choice: $choice);
		} catch (InvalidArgumentException) {
			throw self::refusal(field: 'conflictPolicy');
		}
	}//end strategy()

	/**
	 * The decision table the overrides compile to, or null for none.
	 *
	 * @param mixed $overrides   Reason => choice, or "default".
	 * @param mixed $storedRules The feed's stored table.
	 *
	 * @return array<string, mixed>|null The table.
	 *
	 * @throws HarvestFeedRefused When the overrides are not a map of reasons to choices.
	 */
	private function rules(mixed $overrides, mixed $storedRules): ?array {
		if (is_array($overrides) === false) {
			throw self::refusal(field: 'conflictOverrides');
		}

		foreach ($overrides as $reason => $choice) {
			if (in_array($reason, ConflictPolicy::OVERRIDABLE_REASONS, true) === false || is_string($choice) === false) {
				throw self::refusal(field: 'conflictOverrides');
			}
		}

		try {
			return ConflictRulesCompiler::compile(overrides: $overrides, existing: $storedRules);
		} catch (InvalidArgumentException) {
			throw self::refusal(field: 'conflictOverrides');
		}
	}//end rules()

	/**
	 * The refusal of a choice the form does not offer.
	 *
	 * @param string $field The field.
	 *
	 * @return HarvestFeedRefused The refusal.
	 */
	private static function refusal(string $field): HarvestFeedRefused {
		$choices = implode(', ', array_keys(ConflictPolicy::STRATEGIES));
		if ($field === 'conflictOverrides') {
			$message = 'Each override names one of ' . implode(', ', ConflictPolicy::OVERRIDABLE_REASONS)
				. ' and one of ' . $choices . ', or ' . ConflictRulesCompiler::SAME_AS_DEFAULT . '.';
			return new HarvestFeedRefused(status: 422, field: $field, message: $message);
		}

		return new HarvestFeedRefused(status: 422, field: $field, message: 'A conflict policy is one of ' . $choices . '.');
	}//end refusal()
}//end class
