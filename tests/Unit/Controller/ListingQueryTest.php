<?php

/**
 * Unit tests for ListingQuery.
 *
 * Pins the listing search: always scoped to the configured listing register
 * and schema, the caller's other filters kept, every attempt to replace the
 * scope through `schema`, `register` or `@self` dropped, and `limit` and
 * `offset` turned into integer pagination.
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

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\ListingQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The listing search and its fixed scope.
 */
#[CoversClass(ListingQuery::class)]
class ListingQueryTest extends TestCase {

	/**
	 * The configured listing register and schema.
	 */
	private const CONFIG = ['register' => '3', 'schema' => '9'];

	/**
	 * The scope every query must carry.
	 */
	private const SCOPE = ['@self' => ['schema' => '9', 'register' => '3']];

	/**
	 * Without filters or pagination the query is the scope alone.
	 *
	 * @return void
	 */
	public function testAQueryWithoutParametersIsTheScopeAlone(): void {
		$query = (new ListingQuery())->build(listingConfig: self::CONFIG, requestParams: []);

		$this->assertSame(expected: self::SCOPE, actual: $query);
	}//end testAQueryWithoutParametersIsTheScopeAlone()

	/**
	 * Other filters are kept beside the scope.
	 *
	 * @return void
	 */
	public function testOtherFiltersAreKeptBesideTheScope(): void {
		$params = ['filters' => ['status' => 'active', 'organization' => 'org-1']];

		$query = (new ListingQuery())->build(listingConfig: self::CONFIG, requestParams: $params);

		$this->assertSame(expected: self::SCOPE + ['status' => 'active', 'organization' => 'org-1'], actual: $query);
	}//end testOtherFiltersAreKeptBesideTheScope()

	/**
	 * Filters that try to move the search to another register or schema.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function scopeOverrides(): array {
		return [
			'top-level schema'   => [['schema' => '12']],
			'top-level register' => [['register' => '7']],
			'the @self block'    => [['@self' => ['register' => '7', 'schema' => '12']]],
			'all three at once'  => [['schema' => '12', 'register' => '7', '@self' => ['register' => '7']]],
		];
	}//end scopeOverrides()

	/**
	 * A filter on schema, register or `@self` never replaces the configured scope.
	 *
	 * @param array<string, mixed> $filters The caller's filters.
	 *
	 * @return void
	 */
	#[DataProvider('scopeOverrides')]
	public function testAFilterCannotReplaceTheScope(array $filters): void {
		$query = (new ListingQuery())->build(
			listingConfig: self::CONFIG,
			requestParams: ['filters' => $filters + ['status' => 'active']]
		);

		$this->assertSame(expected: self::SCOPE + ['status' => 'active'], actual: $query);
	}//end testAFilterCannotReplaceTheScope()

	/**
	 * Limit and offset become integer `_limit` and `_offset`.
	 *
	 * @return void
	 */
	public function testLimitAndOffsetBecomeIntegerPagination(): void {
		$query = (new ListingQuery())->build(listingConfig: self::CONFIG, requestParams: ['limit' => '20', 'offset' => '40']);

		$this->assertSame(expected: self::SCOPE + ['_limit' => 20, '_offset' => 40], actual: $query);
	}//end testLimitAndOffsetBecomeIntegerPagination()

	/**
	 * Only the pagination the caller gave is added.
	 *
	 * @return void
	 */
	public function testOnlyTheGivenPaginationIsAdded(): void {
		$query = (new ListingQuery())->build(listingConfig: self::CONFIG, requestParams: ['offset' => '5']);

		$this->assertSame(expected: self::SCOPE + ['_offset' => 5], actual: $query);
	}//end testOnlyTheGivenPaginationIsAdded()
}//end class
