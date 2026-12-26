<?php

/**
 * The fields a save writes for a feed's type and for what it does with a collision.
 *
 * A feed runs one of the types this app registers as a fetcher; a new feed
 * without one runs the DCAT catalogue fetcher. For collisions, the feed form sends a policy choice (`conflictPolicy`, one of the four of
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
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/specs/harvest-conflict-policies/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Harvest;

use InvalidArgumentException;
use OCA\OpenCatalogi\Harvest\RegisterSourceFetchersListener;

/**
 * Type, policy and overrides to source fields, and back.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
 */
final class HarvestFeedFields {

	/**
	 * The fetcher types a feed may run: one per fetcher this app registers.
	 *
	 * @return array<int, string> The types.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public static function types(): array {
		return array_map(static fn (string $fetcher): string => $fetcher::TYPE, RegisterSourceFetchersListener::FETCHERS);
	}//end types()

	/**
	 * The type field a save writes: the request's type, or on a new feed the default.
	 *
	 * @param array<string, mixed> $data    The request.
	 * @param string|null          $default The type of a new feed that names none, or null on a change.
	 *
	 * @return array<string, string> `type`, or nothing on a change that names none.
	 *
	 * @throws HarvestFeedRefused When the type is not one of this app's.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function typeFields(array $data, ?string $default): array {
		if (array_key_exists('type', $data) === false) {
			return self::defaultTypeFields(default: $default);
		}

		$type = $data['type'];
		if (is_string($type) === false || in_array($type, self::types(), true) === false) {
			throw new HarvestFeedRefused(status: 422, field: 'type', message: 'A harvest feed runs one of these types: ' . implode(', ', self::types()) . '.');
		}

		return ['type' => $type];
	}//end typeFields()

	/**
	 * The type fields of a request that names no type.
	 *
	 * @param string|null $default The type of a new feed, or null on a change.
	 *
	 * @return array<string, string> `type`, or nothing on a change.
	 */
	private static function defaultTypeFields(?string $default): array {
		if ($default === null) {
			return [];
		}

		return ['type' => $default];
	}//end defaultTypeFields()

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
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
	 */
	public function conflictFields(array $data, mixed $storedRules, bool $alwaysStrategy): array {
		$fields = [];
		if ($alwaysStrategy === true || array_key_exists('conflictPolicy', $data) === true) {
			$fields['conflictStrategy'] = $this->strategy(choice: ($data['conflictPolicy'] ?? null));
		}

		if (array_key_exists('conflictOverrides', $data) === true) {
			$fields['conflictRules'] = $this->rules(overrides: $data['conflictOverrides'], storedRules: $storedRules);
		}

		return $fields;
	}//end conflictFields()

	/**
	 * A stored feed with the choices the form shows for it.
	 *
	 * @param array<string, mixed> $feed The feed as OpenRegister serialises it.
	 *
	 * @return array<string, mixed> The feed, with `conflictPolicy`, `conflictOverrides` and `conflictRulesForeign`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ConflictPolicy and ConflictRulesCompiler are pure static mappings.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
	 */
	public function describe(array $feed): array {
		$strategy = $feed['conflictStrategy'] ?? null;
		$table    = ConflictRulesCompiler::read(table: ($feed['conflictRules'] ?? null));

		if (is_string($strategy) === false) {
			$strategy = null;
		}

		$feed['conflictPolicy']       = ConflictPolicy::choiceFor(strategy: $strategy);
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
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ConflictPolicy::strategyFor() is a pure static mapping.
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
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ConflictRulesCompiler::compile() is a pure static mapping.
	 */
	private function rules(mixed $overrides, mixed $storedRules): ?array {
		if (self::isOverrideMap(overrides: $overrides) === false) {
			throw self::refusal(field: 'conflictOverrides');
		}

		try {
			return ConflictRulesCompiler::compile(overrides: $overrides, existing: $storedRules);
		} catch (InvalidArgumentException) {
			throw self::refusal(field: 'conflictOverrides');
		}
	}//end rules()

	/**
	 * Whether the overrides map overridable reasons to string choices.
	 *
	 * @param mixed $overrides Reason => choice.
	 *
	 * @return bool True for a valid map.
	 */
	private static function isOverrideMap(mixed $overrides): bool {
		if (is_array($overrides) === false) {
			return false;
		}

		foreach ($overrides as $reason => $choice) {
			if (in_array($reason, ConflictPolicy::OVERRIDABLE_REASONS, true) === false || is_string($choice) === false) {
				return false;
			}
		}

		return true;
	}//end isOverrideMap()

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
