<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\ListingQuery;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the listing search builder.
 *
 * @covers \OCA\OpenCatalogi\Controller\ListingQuery
 */
class ListingQueryTest extends TestCase {

	/**
	 * The query is scoped to the configured register and schema, with the caller's filters and paging.
	 *
	 * @return void
	 */
	public function testTheQueryIsScopedAndCarriesFiltersAndPaging(): void {
		$query = (new ListingQuery())->build(
			listingConfig: ['register' => 3, 'schema' => 9],
			requestParams: ['filters' => ['status' => 'published'], 'limit' => '20', 'offset' => '40', 'ignored' => 'x']
		);

		$this->assertSame(
			['@self' => ['schema' => 9, 'register' => 3], 'status' => 'published', '_limit' => 20, '_offset' => 40],
			$query
		);
	}//end testTheQueryIsScopedAndCarriesFiltersAndPaging()

	/**
	 * A caller cannot replace the scope with a `schema`, `register` or `@self` filter.
	 *
	 * @return void
	 */
	public function testACallerCannotReplaceTheScope(): void {
		$query = (new ListingQuery())->build(
			listingConfig: ['register' => 3, 'schema' => 9],
			requestParams: [
				'filters' => [
					'@self' => ['register' => 7, 'schema' => 12],
					'register' => 7,
					'schema' => 12,
					'title' => 'kept',
				],
			]
		);

		$this->assertSame(['@self' => ['schema' => 9, 'register' => 3], 'title' => 'kept'], $query);
	}//end testACallerCannotReplaceTheScope()

	/**
	 * Without filters or paging the query is only the scope.
	 *
	 * @return void
	 */
	public function testWithoutParametersTheQueryIsOnlyTheScope(): void {
		$query = (new ListingQuery())->build(listingConfig: ['register' => 3, 'schema' => 9], requestParams: []);

		$this->assertSame(['@self' => ['schema' => 9, 'register' => 3]], $query);
	}//end testWithoutParametersTheQueryIsOnlyTheScope()

	/**
	 * A zero limit or offset is kept, since the parameter is present.
	 *
	 * @return void
	 */
	public function testAZeroLimitAndOffsetAreKept(): void {
		$query = (new ListingQuery())->build(
			listingConfig: ['register' => 3, 'schema' => 9],
			requestParams: ['limit' => 0, 'offset' => '0']
		);

		$this->assertSame(0, $query['_limit']);
		$this->assertSame(0, $query['_offset']);
	}//end testAZeroLimitAndOffsetAreKept()
}//end class
