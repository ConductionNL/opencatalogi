<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\SchemaOrgValues;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the schema.org value normalisers.
 *
 * @covers \OCA\OpenCatalogi\Service\SchemaOrgValues
 */
class SchemaOrgValuesTest extends TestCase {

	/**
	 * Keywords keep only non-empty scalars, as strings and in order.
	 *
	 * @return void
	 */
	public function testKeywordStringsKeepsNonEmptyScalarsOnly(): void {
		$values = new SchemaOrgValues();

		$this->assertSame(
			['open', '42', '1.5', '1'],
			$values->keywordStrings(keywords: ['open', '', 42, ['nested'], null, 1.5, true, false])
		);
		$this->assertSame([], $values->keywordStrings(keywords: []));
	}//end testKeywordStringsKeepsNonEmptyScalarsOnly()

	/**
	 * An ID list given as an array or a JSON string becomes integers, dropping what is not numeric.
	 *
	 * @return void
	 */
	public function testNormaliseIdListReadsArraysAndJsonStrings(): void {
		$values = new SchemaOrgValues();

		$this->assertSame([1, 2, 3], $values->normaliseIdList(raw: [1, '2', 'x', 3.0]));
		$this->assertSame([4, 5], $values->normaliseIdList(raw: '["4", 5, "nope"]'));
	}//end testNormaliseIdListReadsArraysAndJsonStrings()

	/**
	 * Nothing usable gives an empty list.
	 *
	 * @return void
	 */
	public function testNormaliseIdListGivesNothingForUnusableInput(): void {
		$values = new SchemaOrgValues();

		$this->assertSame([], $values->normaliseIdList(raw: null));
		$this->assertSame([], $values->normaliseIdList(raw: 'not json'));
		$this->assertSame([], $values->normaliseIdList(raw: '7'));
	}//end testNormaliseIdListGivesNothingForUnusableInput()

	/**
	 * A parseable date is written as ISO-8601 in UTC, and an unparseable one is returned as it was.
	 *
	 * @return void
	 */
	public function testIsoDateFormatsDatesAndKeepsUnparseableValues(): void {
		$values = new SchemaOrgValues();

		$this->assertSame('2026-03-04T05:06:07+00:00', $values->isoDate(value: '2026-03-04 05:06:07 UTC'));
		$this->assertSame('2026-03-04T00:00:00+00:00', $values->isoDate(value: '2026-03-04T00:00:00+00:00'));
		$this->assertSame('not a date', $values->isoDate(value: 'not a date'));
	}//end testIsoDateFormatsDatesAndKeepsUnparseableValues()
}//end class
