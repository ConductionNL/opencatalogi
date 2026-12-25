<?php

/**
 * The list options a catalogue request asks for: paging, filters, sort and field options.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 */

namespace OCA\OpenCatalogi\Service;

/**
 * Reads the list options from the parameters of one catalogue request. Each
 * option is read under its plain name or its underscored alias.
 *
 * @spec openspec/specs/catalogs/spec.md
 */
final class CatalogRequestOptions {

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $params The request parameters, without `id` and `_route`.
	 */
	public function __construct(
		private readonly array $params,
	) {
	}//end __construct()

	/**
	 * The list options: limit, offset, page, filters, sort, search, extend, fields, unset, queries and ids.
	 *
	 * @return array<string, mixed> The options; ids is always null.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function options(): array {
		return array_merge($this->paging(), $this->listOptions());
	}//end options()

	/**
	 * The paging part: limit, offset and page.
	 *
	 * @return array{limit: int, offset: int|null, page: int|null} The paging options.
	 */
	private function paging(): array {
		$limit = (int)($this->params['limit'] ?? $this->params['_limit'] ?? 20);
		$offset = $this->intParam(name: 'offset');
		$page = $this->intParam(name: 'page');

		// If we have a page but no offset, calculate the offset.
		if ($page !== null && $offset === null) {
			$offset = (($page - 1) * $limit);
		}

		return [
			'limit' => $limit,
			'offset' => $offset,
			'page' => $page,
		];
	}//end paging()

	/**
	 * The non-paging part: filters, sort, search and the field options.
	 *
	 * @return array<string, mixed> The options.
	 */
	private function listOptions(): array {
		$params = $this->params;

		return [
			'filters' => $params,
			'sort' => ($params['order'] ?? $params['_order'] ?? []),
			'search' => ($params['_search'] ?? null),
			'extend' => ($params['extend'] ?? $params['_extend'] ?? null),
			'fields' => ($params['fields'] ?? $params['_fields'] ?? null),
			'unset' => ($params['unset'] ?? $params['_unset'] ?? null),
			'queries' => $this->queries(),
			'ids' => null,
		];
	}//end listOptions()

	/**
	 * The `queries` parameter, a single query text turned into a list.
	 *
	 * @return mixed The queries; an empty list when none are given.
	 */
	private function queries(): mixed {
		$queries = ($this->params['queries'] ?? $this->params['_queries'] ?? []);
		if (is_string($queries) === true) {
			return [$queries];
		}

		return $queries;
	}//end queries()

	/**
	 * An integer parameter under its plain name or its underscored alias.
	 *
	 * @param string $name The plain name, such as `offset`.
	 *
	 * @return int|null The value of the plain name when set, else of `_<name>`, else null.
	 */
	private function intParam(string $name): ?int {
		foreach ([$name, '_' . $name] as $key) {
			if (isset($this->params[$key]) === true) {
				return (int)$this->params[$key];
			}
		}

		return null;
	}//end intParam()
}//end class
