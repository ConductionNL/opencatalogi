<?php

/**
 * Stub for OCA\OpenRegister\Kernel\Contracts\ListQuery: the limit, offset and filters a mapper's findList reads.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Stubs
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts;

if (class_exists(ListQuery::class, false) === false) {
	/**
	 * Stub of OpenRegister's list query.
	 */
	final class ListQuery {

		public const DEFAULT_LIMIT = 20;

		public const UNBOUNDED = PHP_INT_MAX;

		/**
		 * @param int                  $limit   The most rows.
		 * @param int|null             $offset  The first row.
		 * @param array<string, mixed> $filters Column filters.
		 * @param array<string, mixed> $sort    Sort order.
		 */
		public function __construct(
			public readonly int $limit=self::DEFAULT_LIMIT,
			public readonly ?int $offset=null,
			public readonly array $filters=[],
			public readonly array $sort=[],
		) {
		}//end __construct()

		/**
		 * Every row that matches the filters.
		 *
		 * @param array<string, mixed> $filters Column filters.
		 * @param array<string, mixed> $sort    Sort order.
		 *
		 * @return self The query.
		 */
		public static function unbounded(array $filters=[], array $sort=[]): self {
			return new self(limit: self::UNBOUNDED, filters: $filters, sort: $sort);
		}//end unbounded()
	}//end class
}
