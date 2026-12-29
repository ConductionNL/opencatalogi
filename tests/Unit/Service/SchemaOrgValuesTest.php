<?php

/**
 * Unit tests for SchemaOrgValues.
 *
 * Pins the three value normalisers of the schema.org JSON-LD nodes: keywords
 * reduced to non-empty strings, a register or schema list (array or JSON
 * string) reduced to integer ids, and a date written as ISO-8601 in UTC or
 * returned as given when it cannot be read.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\JsonList;
use OCA\OpenCatalogi\Service\SchemaOrgValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The schema.org value normalisers.
 */
#[CoversClass(SchemaOrgValues::class)]
#[UsesClass(JsonList::class)]
class SchemaOrgValuesTest extends TestCase {

	/**
	 * Keywords keep scalar, non-empty values as strings, in order, and drop the rest.
	 *
	 * @return void
	 */
	public function testKeywordStringsKeepsNonEmptyScalarsAsStrings(): void {
		$keywords = ['open data', '', 42, null, ['nested'], true, 'woo', 0, 1.5];

		$this->assertSame(
			expected: ['open data', '42', '1', 'woo', '0', '1.5'],
			actual: (new SchemaOrgValues())->keywordStrings(keywords: $keywords)
		);
	}//end testKeywordStringsKeepsNonEmptyScalarsAsStrings()

	/**
	 * Register and schema lists in the shapes a catalog stores them.
	 *
	 * @return array<string, array{0: array<mixed>|string|null, 1: list<int>}>
	 */
	public static function idLists(): array {
		return [
			'array of numbers and numeric strings' => [[3, '7', 'abc', '12'], [3, 7, 12]],
			'keyed array is re-indexed'            => [['a' => '5', 'b' => 'x', 'c' => 9], [5, 9]],
			'JSON string'                          => ['["1","2","three"]', [1, 2]],
			'JSON that is not a list'              => ['"4"', []],
			'malformed JSON'                       => ['[1,', []],
			'null'                                 => [null, []],
			'floats and nulls in an array'         => [[1, 3.0, null], [1, 3]],
		];
	}//end idLists()

	/**
	 * A list becomes its numeric entries as integers, indexed from zero.
	 *
	 * @param array<mixed>|string|null $raw      The stored list.
	 * @param list<int>                $expected The integer ids.
	 *
	 * @return void
	 */
	#[DataProvider('idLists')]
	public function testNormaliseIdListKeepsTheNumericEntriesAsIntegers(array|string|null $raw, array $expected): void {
		$this->assertSame(expected: $expected, actual: (new SchemaOrgValues())->normaliseIdList(raw: $raw));
	}//end testNormaliseIdListKeepsTheNumericEntriesAsIntegers()

	/**
	 * A readable date is written as ISO-8601 in UTC.
	 *
	 * @return void
	 */
	public function testIsoDateWritesAReadableDateAsUtcIso8601(): void {
		$this->assertSame(
			expected: '2026-03-01T09:30:00+00:00',
			actual: (new SchemaOrgValues())->isoDate(value: '2026-03-01 10:30:00 +01:00')
		);
	}//end testIsoDateWritesAReadableDateAsUtcIso8601()

	/**
	 * A date that cannot be read is returned as given.
	 *
	 * @return void
	 */
	public function testIsoDateReturnsAnUnreadableValueAsGiven(): void {
		$this->assertSame(expected: 'not a date', actual: (new SchemaOrgValues())->isoDate(value: 'not a date'));
	}//end testIsoDateReturnsAnUnreadableValueAsGiven()
}//end class
