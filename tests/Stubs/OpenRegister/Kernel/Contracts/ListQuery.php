<?php

/**
 * Stub for OCA\OpenRegister\Kernel\Contracts\ListQuery.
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

/**
 * Mirrors the real value object: a page size, an offset, filters, a sort and a search.
 */
final class ListQuery {

	public const DEFAULT_LIMIT = 20;

	public const UNBOUNDED = PHP_INT_MAX;

	/**
	 * Constructor.
	 *
	 * @param int                  $limit   The page size.
	 * @param int|null             $offset  The rows to skip.
	 * @param array<string, mixed> $filters The filters.
	 * @param array<string, mixed> $sort    The sort.
	 * @param string|null          $search  The free-text search.
	 */
	public function __construct(
		public readonly int $limit = self::DEFAULT_LIMIT,
		public readonly ?int $offset = null,
		public readonly array $filters = [],
		public readonly array $sort = [],
		public readonly ?string $search = null,
	) {
	}//end __construct()

	/**
	 * A listing without a page size.
	 *
	 * @param array<string, mixed> $filters The filters.
	 * @param array<string, mixed> $sort    The sort.
	 *
	 * @return self The listing.
	 */
	public static function unbounded(array $filters = [], array $sort = []): self {
		return new self(limit: self::UNBOUNDED, filters: $filters, sort: $sort);
	}//end unbounded()

	/**
	 * Whether the listing has no page size.
	 *
	 * @return bool True when unbounded.
	 */
	public function isUnbounded(): bool {
		return $this->limit === self::UNBOUNDED;
	}//end isUnbounded()
}//end class
