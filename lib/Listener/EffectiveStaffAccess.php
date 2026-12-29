<?php

/**
 * A catalogue's staff access in one comparable shape.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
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
 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

/**
 * Reduces the stored staff access to what is effective, so two stored values compare equal when they grant the same.
 */
final class EffectiveStaffAccess {
	/**
	 * Effective staff access in one comparable shape; absent and every unrestricted value are equal.
	 *
	 * @param mixed $access The stored staff access.
	 *
	 * @return array<string, mixed> The shape.
	 *
	 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	public function normalise(mixed $access): array {
		if (is_array($access) === false) {
			$access = [];
		}

		// Only effective access counts: the edit page keeps the groups when
		// "restricted" is switched off, and unrestricted groups grant nothing.
		if (($access['restricted'] ?? false) !== true) {
			return ['restricted' => false, 'readGroups' => [], 'editGroups' => []];
		}

		return [
			'restricted' => true,
			'readGroups' => $this->sortedGroups(value: $access['readGroups'] ?? []),
			'editGroups' => $this->sortedGroups(value: $access['editGroups'] ?? []),
		];
	}//end normalise()

	/**
	 * A group list as sorted strings; anything that is not a list is empty.
	 *
	 * @param mixed $value The stored group list.
	 *
	 * @return array<int, string> The sorted group ids.
	 */
	private function sortedGroups(mixed $value): array {
		if (is_array($value) === false) {
			return [];
		}

		$list = array_map('strval', $value);
		sort($list);
		return $list;
	}//end sortedGroups()
}//end class
