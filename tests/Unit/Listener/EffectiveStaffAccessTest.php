<?php

/**
 * Unit tests for EffectiveStaffAccess: a catalogue's staff access in one comparable shape.
 *
 * @category Test
 * @package  Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\EffectiveStaffAccess;
use PHPUnit\Framework\TestCase;

/**
 * Absent and every unrestricted value are equal; restricted access compares by its sorted groups.
 */
class EffectiveStaffAccessTest extends TestCase {
	/**
	 * Absent, malformed and unrestricted access all read as unrestricted without groups.
	 *
	 * @return void
	 */
	public function testEveryUnrestrictedValueIsTheSame(): void {
		$none = ['restricted' => false, 'readGroups' => [], 'editGroups' => []];
		$access = new EffectiveStaffAccess();

		$this->assertSame(expected: $none, actual: $access->normalise(access: null));
		$this->assertSame(expected: $none, actual: $access->normalise(access: 'text'));
		$this->assertSame(expected: $none, actual: $access->normalise(access: ['restricted' => 'yes', 'readGroups' => ['a']]));
		$this->assertSame(expected: $none, actual: $access->normalise(access: ['restricted' => false, 'readGroups' => ['a'], 'editGroups' => ['b']]));
	}//end testEveryUnrestrictedValueIsTheSame()

	/**
	 * Restricted access keeps its groups sorted as strings, and a group list that is no list is empty.
	 *
	 * @return void
	 */
	public function testRestrictedAccessComparesBySortedGroups(): void {
		$access = new EffectiveStaffAccess();

		$this->assertSame(
			expected: ['restricted' => true, 'readGroups' => ['a', 'b'], 'editGroups' => ['1', '2']],
			actual: $access->normalise(access: ['restricted' => true, 'readGroups' => ['b', 'a'], 'editGroups' => [2, 1]])
		);
		$this->assertSame(
			expected: ['restricted' => true, 'readGroups' => [], 'editGroups' => []],
			actual: $access->normalise(access: ['restricted' => true, 'readGroups' => 'a'])
		);
	}//end testRestrictedAccessComparesBySortedGroups()
}//end class
