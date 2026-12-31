<?php

/**
 * CumulativeOrdering: a merged dataset re-sorted by the caller's `_order`.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\CumulativeOrdering;
use PHPUnit\Framework\TestCase;

/**
 * The public `order()` of the ordering moved out of PublicationService.
 */
final class CumulativeOrderingTest extends TestCase {

	/**
	 * Without `_order` (or `order`) the results keep the order they came in.
	 *
	 * @return void
	 */
	public function testWithoutAnOrderTheResultsStayAsTheyCame(): void {
		$results = [['title' => 'Banana'], ['title' => 'Apple']];

		$this->assertSame(expected: $results, actual: (new CumulativeOrdering())->order(results: $results, queryParams: []));
	}

	/**
	 * Dates order as dates, descending on request, with ties broken by the next field.
	 *
	 * @return void
	 */
	public function testDatesOrderDescendingWithTheNextFieldBreakingTies(): void {
		$results = [
			['title' => 'Cherry', '@self' => ['published' => '2024-01-01']],
			['title' => 'Banana', '@self' => ['published' => '2024-06-01']],
			['title' => 'Apple', '@self' => ['published' => '2024-06-01']],
		];

		$ordered = (new CumulativeOrdering())->order(
			results: $results,
			queryParams: ['_order' => [0 => ['@self.published' => 'desc'], 1 => ['title' => 'asc']]]
		);

		$this->assertSame(expected: ['Apple', 'Banana', 'Cherry'], actual: array_column(array: $ordered, column_key: 'title'));
	}

	/**
	 * Date strings are compared as moments, not as text: `9 March` comes before `10 March`.
	 *
	 * @return void
	 */
	public function testDateStringsCompareAsMomentsNotAsText(): void {
		$results = [
			['title' => 'Later', 'date' => '10 March 2024'],
			['title' => 'Earlier', 'date' => '9 March 2024'],
		];

		$ordered = (new CumulativeOrdering())->order(results: $results, queryParams: ['_order' => ['date' => 'asc']]);

		$this->assertSame(expected: ['Earlier', 'Later'], actual: array_column(array: $ordered, column_key: 'title'));
	}

	/**
	 * The `order` spelling is read when `_order` is absent, and a result without the field comes first.
	 *
	 * @return void
	 */
	public function testTheOrderSpellingIsReadAndAMissingValueComesFirst(): void {
		$results = [['title' => 'Banana', 'n' => 2], ['title' => 'Apple'], ['title' => 'Cherry', 'n' => 1]];

		$ordered = (new CumulativeOrdering())->order(results: $results, queryParams: ['order' => ['n' => 'ASC']]);

		$this->assertSame(expected: ['Apple', 'Cherry', 'Banana'], actual: array_column(array: $ordered, column_key: 'title'));
	}

	/**
	 * Each id once, the first occurrence kept, uuid read when there is no id.
	 *
	 * @return void
	 */
	public function testEachIdIsKeptOnceInOrder(): void {
		$results = [['id' => 'a', 'n' => 1], ['uuid' => 'b'], ['id' => 'a', 'n' => 2], ['uuid' => 'b'], ['title' => 'zonder id']];

		$unique = (new CumulativeOrdering())->uniqueById(results: $results);

		$this->assertSame(expected: [['id' => 'a', 'n' => 1], ['uuid' => 'b'], ['title' => 'zonder id']], actual: $unique);
	}
}//end class
