<?php

/**
 * Unit tests for the listing search query.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters -- PHPUnit assertion and mock helpers take positional arguments.

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\ListingQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The listing search is always scoped to the configured register and schema:
 * the caller's own filters join the query but can never replace that scope.
 *
 * @spec openspec/specs/dashboard/spec.md
 */
#[CoversClass(ListingQuery::class)]
class ListingQueryTest extends TestCase {

	/**
	 * The configured listing register and schema.
	 *
	 * @var array{register: mixed, schema: mixed}
	 */
	private array $config = ['register' => 4, 'schema' => 9];

	/**
	 * Without request parameters the query is only the scope.
	 *
	 * @return void
	 */
	public function testTheQueryIsTheConfiguredScope(): void {
		$query = (new ListingQuery())->build(listingConfig: $this->config, requestParams: []);

		$this->assertSame(['@self' => ['schema' => 9, 'register' => 4]], $query);
	}//end testTheQueryIsTheConfiguredScope()

	/**
	 * The caller's filters join the query beside the scope.
	 *
	 * @return void
	 */
	public function testRequestFiltersJoinTheScope(): void {
		$query = (new ListingQuery())->build(
			listingConfig: $this->config,
			requestParams: ['filters' => ['title' => 'Rapport', 'status' => 'published']]
		);

		$this->assertSame(['schema' => 9, 'register' => 4], $query['@self']);
		$this->assertSame('Rapport', $query['title']);
		$this->assertSame('published', $query['status']);
	}//end testRequestFiltersJoinTheScope()

	/**
	 * A filter cannot replace the scope, not even through `@self`.
	 *
	 * @return void
	 */
	public function testAFilterCannotReplaceTheScope(): void {
		$query = (new ListingQuery())->build(
			listingConfig: $this->config,
			requestParams: [
				'filters' => [
					'@self'    => ['register' => 7, 'schema' => 12],
					'register' => 7,
					'schema'   => 12,
					'title'    => 'kept',
				],
			]
		);

		$this->assertSame(['schema' => 9, 'register' => 4], $query['@self']);
		$this->assertArrayNotHasKey('register', $query);
		$this->assertArrayNotHasKey('schema', $query);
		$this->assertSame('kept', $query['title']);
	}//end testAFilterCannotReplaceTheScope()

	/**
	 * Limit and offset become integer `_limit` and `_offset`; absent ones are left out.
	 *
	 * @return void
	 */
	public function testPaginationBecomesIntegerQueryKeys(): void {
		$query = (new ListingQuery())->build(
			listingConfig: $this->config,
			requestParams: ['limit' => '25', 'offset' => '50']
		);

		$this->assertSame(25, $query['_limit']);
		$this->assertSame(50, $query['_offset']);

		$onlyLimit = (new ListingQuery())->build(listingConfig: $this->config, requestParams: ['limit' => '5']);
		$this->assertSame(5, $onlyLimit['_limit']);
		$this->assertArrayNotHasKey('_offset', $onlyLimit);
	}//end testPaginationBecomesIntegerQueryKeys()

	/**
	 * An offset without a limit adds only `_offset`.
	 *
	 * @return void
	 */
	public function testAnOffsetAloneAddsOnlyTheOffset(): void {
		$query = (new ListingQuery())->build(listingConfig: $this->config, requestParams: ['offset' => '5']);

		$this->assertSame(['@self' => ['schema' => 9, 'register' => 4], '_offset' => 5], $query);
	}//end testAnOffsetAloneAddsOnlyTheOffset()

	/**
	 * A zero limit or offset is kept, since the parameter is present.
	 *
	 * @return void
	 */
	public function testAZeroLimitAndOffsetAreKept(): void {
		$query = (new ListingQuery())->build(
			listingConfig: $this->config,
			requestParams: ['limit' => 0, 'offset' => '0']
		);

		$this->assertSame(0, $query['_limit']);
		$this->assertSame(0, $query['_offset']);
	}//end testAZeroLimitAndOffsetAreKept()
}//end class
