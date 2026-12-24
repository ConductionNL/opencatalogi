<?php

/**
 * The listing search query, for the listings controller.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/dashboard/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

/**
 * Builds the listing search, always scoped to the configured listing register and schema.
 *
 * @spec openspec/specs/dashboard/spec.md
 */
class ListingQuery {

	/**
	 * The listing search, always scoped to the configured listing register and
	 * schema, with the caller's other filters and its pagination.
	 *
	 * @param array{register: mixed, schema: mixed} $listingConfig The configured listing register and schema.
	 * @param array<string, mixed> $requestParams The request parameters.
	 *
	 * @return array<string, mixed> The query for searchObjectsPaginated.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function build(array $listingConfig, array $requestParams): array {
		// Build query for searchObjectsPaginated, always scoped.
		$query = [
			'@self' => [
				'schema' => $listingConfig['schema'],
				'register' => $listingConfig['register'],
			],
		];

		$query = array_merge($query, $this->requestedFilters(requestParams: $requestParams));

		// Add pagination and other params.
		foreach (['limit' => '_limit', 'offset' => '_offset'] as $param => $queryKey) {
			if (isset($requestParams[$param]) === true) {
				$query[$queryKey] = (int)$requestParams[$param];
			}
		}

		return $query;
	}//end build()
	/**
	 * The request's filters without the scope keys.
	 *
	 * @param array<string, mixed> $requestParams The request parameters.
	 *
	 * @return array<string, mixed> The filters that may join the query.
	 */
	private function requestedFilters(array $requestParams): array {
		$filters = [];
		// Add any additional filters from request params.
		//
		// `@self` IS ON THE DENYLIST, and leaving it off re-opened the exact scope
		// loss the comment above says was closed. The denylist used to name only
		// the top-level `schema` and `register` keys — but the scope built four
		// lines up lives under `@self`, and `$query[$key] = $value` ASSIGNS rather
		// than merges. So `?filters[@self][register]=7&filters[@self][schema]=12`
		// replaced the whole scope block, and /api/listings became an
		// arbitrary-register reader for any authenticated user. OpenRegister's own
		// RBAC still applies underneath, but it grants read by default on any
		// schema that declares no `authorization` block, so on a default instance
		// that is not a meaningful backstop.
		if (isset($requestParams['filters']) === true) {
			foreach ($requestParams['filters'] as $key => $value) {
				if (in_array($key, ['schema', 'register', '@self']) === false) {
					$filters[$key] = $value;
				}
			}
		}

		return $filters;
	}//end requestedFilters()
}//end class
