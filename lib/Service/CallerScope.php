<?php

/**
 * The register/schema scope keys a caller may never set on a public search.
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

use InvalidArgumentException;

/**
 * Strips caller-supplied register/schema scope from a request-derived search query
 * and writes the server's scope in a shape OpenRegister routes correctly
 * (SCH-PFTS-CAT-002, WOO-581). See {@see CallerScope::strip()} and
 * {@see CallerScope::writeScope()}.
 *
 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
 */
final class CallerScope {

	/**
	 * Query keys OpenRegister reads to pick the register/schema a search runs on.
	 *
	 * `MagicMapper::searchObjectsPaginated()` resolves its scope as
	 * `@self.schema ?? _schema ?? schema` (and the same chain for register),
	 * plus `@self.schemas ?? _schemas` and `@self.registers ?? _registers` for a
	 * multi-schema search. A scalar `@self.schema` wins over a guarded
	 * `_schemas` list. OR's `buildSearchQuery()` turns a caller's `schema=` /
	 * `register=` into exactly that `@self` entry. See
	 * {@see strip()}.
	 *
	 * @var array<string>
	 */
	private const CALLER_SCOPE_KEYS = ['register', 'schema', '_register', '_registers', '_schema', '_schemas'];

	/**
	 * The `@self` sub-keys that carry scope (see CALLER_SCOPE_KEYS).
	 *
	 * @var array<string>
	 */
	private const CALLER_SELF_SCOPE_KEYS = ['register', 'registers', 'schema', 'schemas'];

	/**
	 * Remove every register/schema scope key a CALLER put in a search query.
	 *
	 * A guarded scope is only a guard if it is the scope OpenRegister searches.
	 * It was not (WOO-581 review): on `/api/search`, `/api/{catalogSlug}` and
	 * `/api/catalogi/{id}` an anonymous `?schema=<S>&register=<R>` (or
	 * `?@self[schema]=<S>`) reached OR as `@self.schema`, which wins the
	 * precedence chain over the guarded `_schemas` list — so a schema without
	 * an `authorization` block was read in full, even one in no catalog at
	 * all. The public list routes below therefore strip these keys from the
	 * request-derived query and then write their own scope: the three above, the
	 * federation list (both paths in PublicationService), the glossary, themes
	 * and catalog-list controllers and the service catalogue. A new public route
	 * that searches with request parameters has to call this too — nothing
	 * enforces it. Round 2 of the review showed why "the server's
	 * `@self.schema` wins" is not enough on its own: that holds for the rows, but
	 * OR's facet path reads `@self.schemas ?? _schemas` first. Non-scope `@self`
	 * filters (`owner`, `created`, `uuid`, …) are kept. Static on purpose: a pure
	 * function over the query array, with no state and no collaborators, so every
	 * reader calls the same code without a constructor change.
	 *
	 * With a collector, the names of the keys it removed are recorded as
	 * `callerScopeIgnored` (REQ-ASF-002); their values are never echoed. Nothing is
	 * recorded when no key was removed.
	 *
	 * @param array $query A search query built from request parameters.
	 * @param AppliedFilters|null $appliedFilters The request's collector, to report the removed keys.
	 *
	 * @return array The query without any caller-supplied register/schema scope.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public static function strip(array $query, ?AppliedFilters $appliedFilters = null): array {
		$removed = self::removedKeys(query: $query);
		foreach (self::CALLER_SCOPE_KEYS as $key) {
			unset($query[$key]);
		}

		if ($appliedFilters !== null && $removed !== []) {
			$appliedFilters->record(
				name: AppliedFilters::CALLER_SCOPE_IGNORED,
				value: $removed,
				reason: 'A public list sets its own register and schema scope; these query keys were ignored.'
			);
		}

		return self::withoutSelfScope(query: $query);
	}//end strip()

	/**
	 * The names of the scope keys {@see strip()} removes from a query, `@self`
	 * sub-keys as `@self.<key>` and a non-array `@self` as `@self`.
	 *
	 * @param array $query A search query built from request parameters.
	 *
	 * @return array<int, string> The key names, in the order strip() checks them.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public static function removedKeys(array $query): array {
		$removed = array_values(array_filter(self::CALLER_SCOPE_KEYS, static fn (string $key): bool => array_key_exists($key, $query)));
		if (array_key_exists('@self', $query) === false) {
			return $removed;
		}

		if (is_array($query['@self']) === false) {
			$removed[] = '@self';
			return $removed;
		}

		return array_merge($removed, self::removedSelfKeys(block: $query['@self']));
	}//end removedKeys()

	/**
	 * The caller-scope keys a `@self` block carries, as `@self.<key>`.
	 *
	 * @param array<string, mixed> $block The `@self` block.
	 *
	 * @return array<int, string> The keys.
	 */
	private static function removedSelfKeys(array $block): array {
		$removed = [];
		foreach (self::CALLER_SELF_SCOPE_KEYS as $key) {
			if (array_key_exists($key, $block) === true) {
				$removed[] = '@self.' . $key;
			}
		}

		return $removed;
	}//end removedSelfKeys()

	/**
	 * Remove the scope sub-keys of `@self`, and an `@self` that is not an array.
	 *
	 * @param array $query The search query.
	 *
	 * @return array The query without caller-supplied `@self` scope.
	 */
	private static function withoutSelfScope(array $query): array {
		if (array_key_exists('@self', $query) === true && is_array($query['@self']) === false) {
			unset($query['@self']);
		}

		if (isset($query['@self']) === true) {
			foreach (self::CALLER_SELF_SCOPE_KEYS as $key) {
				unset($query['@self'][$key]);
			}
		}

		return $query;
	}//end withoutSelfScope()

	/**
	 * Write the server's register/schema scope into a search query.
	 *
	 * OpenRegister picks its search route from the SHAPE of this scope
	 * (`MagicMapper::searchObjectsPaginated()` for the rows, `getSimpleFacets()`
	 * for the facets), and three shapes pick the wrong one:
	 *
	 * - A scalar `@self.schema` next to anything but a scalar register. The
	 *   single-schema route runs `find((int) $register)`, and `(int) [R1, R2]` is 1:
	 *   it searches register 1, or — when register 1 does not exist — falls through
	 *   to the all-tables `_ids` lookup outside the scope. The read-rule guard
	 *   produces this shape itself: [S_ok, S_open] × [R1, R2] becomes
	 *   [S_ok] × [R1, R2] (WOO-581 review round 3).
	 * - A register list under `@self.register` alone. Both routers read their
	 *   register list from `@self.registers ?? _registers` and otherwise take
	 *   `(int) @self.register` — register 1 again.
	 * - A schema list under `@self.schema` alone. The facet router reads its schema
	 *   list from `@self.schemas ?? _schemas` only, so it fell back to
	 *   `find((int) [S1, S2])`.
	 *
	 * One wrong shape is out of this method's reach: OR's
	 * `FacetHandler::calculateFacetsWithFallback()` re-scopes every NON-aggregated
	 * facet to one schema and unsets only the schema lists, so a multi-register
	 * scope still reaches `find((int) [R1, R2])` there — register 1. The
	 * `_register IN (...)` filter keeps that table's buckets inside the scope (no
	 * leak), but those facets come back empty or partial. That needs a fix in
	 * OpenRegister (WOO-581 review round 5).
	 *
	 * So the schema is scalar only when the scope is exactly one schema in exactly
	 * one register (OR's single-table fast path). Otherwise the lists also go into
	 * the top-level `_schemas` / `_registers`, which both routers read. Top-level,
	 * not `@self.schemas` / `@self.registers`: every `@self` key is also applied
	 * as a column filter on each table, and OR rejects a column it does not know
	 * (`UnknownMetadataFieldException`, round 4). `@self.register` / `@self.schema`
	 * name real columns, and a list there is an `IN (...)`. Call it after
	 * {@see strip()}.
	 *
	 * An empty scope is the caller's to refuse, and every caller does: it returns an
	 * empty result, without searching, on an empty schema or register list. This
	 * method throws rather than write one, because neither empty list is safe to
	 * hand to OR. An empty register list only finds nothing by accident (OR reads
	 * `[]` as register 0). An empty schema list is not null, so it skips the
	 * multi-schema route and can reach the all-tables `_ids` lookup outside any
	 * scope (WOO-581 review round 6). A caller that forgets its check fails loud
	 * and closed.
	 *
	 * @param array $query The search query (already stripped of caller scope).
	 * @param array<int|string> $registers The register ids of the scope (non-empty).
	 * @param array<int|string> $schemas The schema ids of the scope (non-empty).
	 *
	 * @return array The query with the scope written.
	 *
	 * @throws InvalidArgumentException When the register or the schema list is empty.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	public static function writeScope(array $query, array $registers, array $schemas): array {
		$registers = array_values($registers);
		$schemas = array_values($schemas);
		if ($registers === [] || $schemas === []) {
			throw new InvalidArgumentException('Refusing to write an empty register or schema scope; the caller must fail closed first.');
		}

		$query['@self'] = self::selfBlock(query: $query);
		$query = self::withRegisters(query: $query, registers: $registers);

		return self::withSchemas(query: $query, schemas: $schemas);
	}//end writeScope()

	/**
	 * The query with the scope written, for callers that hold an instance.
	 *
	 * Instance form of writeScope().
	 *
	 * @param array $query The search query (already stripped of caller scope).
	 * @param array<int|string> $registers The register ids of the scope (non-empty).
	 * @param array<int|string> $schemas The schema ids of the scope (non-empty).
	 *
	 * @return array The query with the scope written.
	 *
	 * @throws InvalidArgumentException When the register or the schema list is empty.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	public function scoped(array $query, array $registers, array $schemas): array {
		return self::writeScope(query: $query, registers: $registers, schemas: $schemas);
	}//end scoped()

	/**
	 * The query without any caller-supplied register or schema scope, for callers that hold an instance.
	 *
	 * Instance form of strip(), without the applied-filters record.
	 *
	 * @param array $query The search query.
	 *
	 * @return array The query without any caller-supplied register/schema scope.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	public function stripped(array $query): array {
		return self::strip(query: $query);
	}//end stripped()

	/**
	 * The query with its schema scope: one schema in one register is a plain `@self.schema`,
	 * anything wider is a list in `@self.schema` and `_schemas`.
	 *
	 * @param array<string, mixed> $query   The query, `@self` already a block and its register scope written: one
	 *                                      register is a plain `@self.register`, more are a list.
	 * @param array<int, mixed>    $schemas The schemas, not empty.
	 *
	 * @return array<string, mixed> The query.
	 */
	private static function withSchemas(array $query, array $schemas): array {
		if (count($schemas) === 1 && is_array($query['@self']['register']) === false) {
			$query['@self']['schema'] = $schemas[0];
			unset($query['_schemas']);
			return $query;
		}

		$query['@self']['schema'] = $schemas;
		$query['_schemas'] = $schemas;
		return $query;
	}//end withSchemas()

	/**
	 * The query's `@self` block, or an empty one when it has none or it is not an array.
	 *
	 * @param array $query The search query.
	 *
	 * @return array The `@self` block.
	 */
	private static function selfBlock(array $query): array {
		if (isset($query['@self']) === true && is_array($query['@self']) === true) {
			return $query['@self'];
		}

		return [];
	}//end selfBlock()

	/**
	 * Write the register scope: a scalar `@self.register` for one register, else
	 * the list there and in the top-level `_registers` both routers read.
	 *
	 * @param array $query The search query with its `@self` block.
	 * @param array<int, int|string> $registers The register ids of the scope (non-empty).
	 *
	 * @return array The query with the register scope written.
	 */
	private static function withRegisters(array $query, array $registers): array {
		$query['@self']['register'] = $registers;
		if (count($registers) === 1) {
			$query['@self']['register'] = $registers[0];
		}

		if (count($registers) > 1) {
			$query['_registers'] = $registers;
		}

		return $query;
	}//end withRegisters()

}//end class
