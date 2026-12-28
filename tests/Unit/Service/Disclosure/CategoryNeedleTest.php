<?php

/**
 * Unit tests for CategoryNeedle: matching a stored category value to a local category.
 *
 * @category Test
 * @package  Unit\Service\Disclosure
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
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\CategoryNeedle;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A value matches a local category by its code or label, ignoring case and surrounding space.
 */
class CategoryNeedleTest extends TestCase {
	/**
	 * An absent or blank value has no needle; any other is trimmed and lower case.
	 *
	 * @return void
	 */
	public function testABlankValueHasNoNeedle(): void {
		$needle = new CategoryNeedle();

		$this->assertNull(actual: $needle->normalised(value: null));
		$this->assertNull(actual: $needle->normalised(value: "  \t"));
		$this->assertSame(expected: 'infocat012', actual: $needle->normalised(value: '  InfoCat012 '));
	}//end testABlankValueHasNoNeedle()

	/**
	 * Only a local category answers, by code or by label, with its waardelijst member.
	 *
	 * @return void
	 */
	public function testOnlyALocalCategoryMatchesByCodeOrLabel(): void {
		$records = [
			['origin' => WooCategoryRegistry::ORIGIN_VALUE_LIST, 'code' => 'abc', 'label' => 'Abc', 'tooiUri' => 'u0', 'tooiLabel' => 'l0'],
			['origin' => WooCategoryRegistry::ORIGIN_LOCAL, 'code' => 'Eigen', 'label' => 'Eigen categorie', 'tooiUri' => 'u1', 'tooiLabel' => 'l1'],
		];
		$needle = new CategoryNeedle();

		$this->assertSame(expected: ['uri' => 'u1', 'label' => 'l1'], actual: $needle->localMember(records: $records, needle: 'eigen'));
		$this->assertSame(expected: ['uri' => 'u1', 'label' => 'l1'], actual: $needle->localMember(records: $records, needle: 'eigen categorie'));
		$this->assertNull(actual: $needle->localMember(records: $records, needle: 'abc'));
		$this->assertNull(actual: $needle->localMember(records: [], needle: 'eigen'));
	}//end testOnlyALocalCategoryMatchesByCodeOrLabel()
}//end class
