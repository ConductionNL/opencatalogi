<?php

/**
 * The OpenRegister rules a catalogue's staff access puts on the schemas it covers.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 */

namespace OCA\OpenCatalogi\Service;

/**
 * Turns the staff access of the covering catalogues into a schema's
 * authorization rules, keeping the public read rules in front.
 *
 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
 */
final class CatalogStaffRules {

	/**
	 * The actions an edit group gets.
	 */
	private const EDIT_ACTIONS = ['read', 'create', 'update', 'delete'];

	/**
	 * The rule set from the catalogues that cover a schema.
	 *
	 * @param array<string, mixed> $base The authorization before any restriction.
	 * @param array<int, array<string, mixed>> $catalogs The covering catalogues.
	 *
	 * @return array<string, mixed> The authorization.
	 *
	 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	public function authorization(array $base, array $catalogs): array {
		$public = $this->publicReadRules(base: $base);
		$next = $base;
		foreach ($this->contributedRules(catalogs: $catalogs) as $action => $rules) {
			$prefix = [];
			if ($action === 'read') {
				$prefix = $public;
			}

			$next[$action] = array_values(array_unique(array_merge($prefix, $rules), SORT_REGULAR));
		}

		return $next;
	}//end authorization()

	/**
	 * Whether a catalogue restricts its staff access.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 *
	 * @return bool True when restricted.
	 *
	 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	public function isRestricted(array $catalog): bool {
		$access = $catalog['staffAccess'] ?? null;
		return is_array($access) === true && ($access['restricted'] ?? false) === true;
	}//end isRestricted()

	/**
	 * The public-group read rules a schema already carries; they stay in front of the catalogue rules.
	 *
	 * @param array $base The schema authorization before the catalogue rules
	 *
	 * @return array The public read rules
	 *
	 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	private function publicReadRules(array $base): array {
		return array_values(
			array_filter(
				(array)($base['read'] ?? []),
				static fn (mixed $rule): bool => is_array($rule) === true && ($rule['group'] ?? null) === 'public'
			)
		);
	}//end publicReadRules()

	/**
	 * The rules every catalogue contributes, per edit action.
	 *
	 * @param array $catalogs The catalogues
	 *
	 * @return array<string, array> The rules per action
	 *
	 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	private function contributedRules(array $catalogs): array {
		$actions = array_fill_keys(self::EDIT_ACTIONS, []);
		foreach ($catalogs as $catalog) {
			foreach ($this->contributionOf(catalog: $catalog) as $action => $rules) {
				$actions[$action] = array_merge($actions[$action], $rules);
			}
		}

		return $actions;
	}//end contributedRules()

	/**
	 * The filters a catalogue narrows its schemas with.
	 *
	 * @param array $catalog The catalogue
	 *
	 * @return array The filters; empty when the catalogue carries none
	 *
	 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	private function filtersOf(array $catalog): array {
		$filters = ($catalog['filters'] ?? []);
		if (is_array($filters) === false) {
			return [];
		}

		return $filters;
	}//end filtersOf()

	/**
	 * What one catalogue adds per action.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 *
	 * @return array<string, array<int, string|array<string, mixed>>> Rules per action.
	 */
	private function contributionOf(array $catalog): array {
		$filters = $this->filtersOf(catalog: $catalog);
		$staff = $this->staffGroups(catalog: $catalog);

		$actions = array_fill_keys(self::EDIT_ACTIONS, []);
		foreach ($staff['read'] as $group) {
			$actions['read'][] = $this->rule(group: $group, filters: $filters);
		}

		foreach ($staff['edit'] as $group) {
			foreach (self::EDIT_ACTIONS as $action) {
				$actions[$action][] = $this->rule(group: $group, filters: $filters);
			}
		}

		return $actions;
	}//end contributionOf()

	/**
	 * The groups that may edit and read a catalogue: everyone signed in unless it is restricted.
	 *
	 * @param array $catalog The catalogue.
	 *
	 * @return array{edit: string[], read: string[]} The edit and read groups.
	 *
	 * @spec openspec/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	private function staffGroups(array $catalog): array {
		if ($this->isRestricted(catalog: $catalog) === false) {
			return ['edit' => ['authenticated'], 'read' => []];
		}

		return [
			'edit' => $this->groups(value: ($catalog['staffAccess']['editGroups'] ?? [])),
			'read' => $this->groups(value: ($catalog['staffAccess']['readGroups'] ?? [])),
		];
	}//end staffGroups()

	/**
	 * One rule: the bare group, or the group narrowed to the catalogue's filters.
	 *
	 * @param string $group The group.
	 * @param array<string, mixed> $filters The catalogue's filters.
	 *
	 * @return string|array<string, mixed> The rule.
	 */
	private function rule(string $group, array $filters): string|array {
		if ($filters === []) {
			return $group;
		}

		return ['group' => $group, 'match' => $filters];
	}//end rule()

	/**
	 * Group ids, as non-empty strings.
	 *
	 * @param mixed $value The stored list.
	 *
	 * @return array<int, string> The groups.
	 */
	private function groups(mixed $value): array {
		if (is_array($value) === false) {
			return [];
		}

		return array_values(array_filter(array_map('strval', $value), static fn (string $group): bool => $group !== ''));
	}//end groups()
}//end class
