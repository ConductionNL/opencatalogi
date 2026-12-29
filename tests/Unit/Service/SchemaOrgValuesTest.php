<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\SchemaOrgValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the schema.org value normalisers.
 *
 * @spec openspec/specs/structured-data-discoverability/spec.md
 */
#[CoversClass(SchemaOrgValues::class)]
class SchemaOrgValuesTest extends TestCase {

	/**
	 * Keywords keep only the non-empty scalars, as strings, in order.
	 *
	 * @return void
	 */
	public function testKeywordStringsKeepsNonEmptyScalars(): void {
		$values = new SchemaOrgValues();

		$result = $values->keywordStrings(['open', '', 7, ['nested'], null, 'data', 1.5]);

		$this->assertSame(['open', '7', 'data', '1.5'], $result);
	}

	/**
	 * Keywords of an empty list stay empty.
	 *
	 * @return void
	 */
	public function testKeywordStringsOfEmptyListIsEmpty(): void {
		$this->assertSame([], (new SchemaOrgValues())->keywordStrings([]));
	}

	/**
	 * An array ID list is reduced to integers and drops non-numeric entries.
	 *
	 * @return void
	 */
	public function testNormaliseIdListFromArray(): void {
		$result = (new SchemaOrgValues())->normaliseIdList([1, '2', 'x', 3.0, null]);

		$this->assertSame([1, 2, 3], $result);
	}

	/**
	 * A JSON string ID list is decoded before it is normalised.
	 *
	 * @return void
	 */
	public function testNormaliseIdListFromJsonString(): void {
		$this->assertSame([4, 5], (new SchemaOrgValues())->normaliseIdList('["4", 5, "no"]'));
	}

	/**
	 * Null and non-list text give an empty list.
	 *
	 * @return void
	 */
	public function testNormaliseIdListOfNullOrGarbageIsEmpty(): void {
		$values = new SchemaOrgValues();

		$this->assertSame([], $values->normaliseIdList(null));
		$this->assertSame([], $values->normaliseIdList('not json'));
	}

	/**
	 * A parseable date is written as UTC ISO-8601.
	 *
	 * @return void
	 */
	public function testIsoDateFormatsParseableDate(): void {
		$this->assertSame('2026-12-29T10:30:00+00:00', (new SchemaOrgValues())->isoDate('2026-12-29 10:30:00 UTC'));
	}

	/**
	 * An unparseable date comes back unchanged.
	 *
	 * @return void
	 */
	public function testIsoDateReturnsUnparseableValueUnchanged(): void {
		$this->assertSame('not a date', (new SchemaOrgValues())->isoDate('not a date'));
	}
}
