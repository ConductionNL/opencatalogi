<?php
/**
 * Builds the search conditions of the publication status filter.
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
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */

namespace OCA\OpenCatalogi\Service;

/**
 * The conditions of each status, and the changes {@see PublicationStatusFilter}
 * makes to a search. A condition is added on top of the caller's own filters on
 * the same property: of two lower bounds the later wins, of two upper bounds the
 * earlier, two `in` lists keep what they share and two `notIn` lists add up, so
 * the status never widens what the caller asked for.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
final class PublicationStatusQuery {

	/**
	 * The statuses a date range narrows, by the date each is about: 0 the
	 * publication date, 1 the depublication date.
	 *
	 * @var array<string, int>
	 */
	private const RANGED = ['scheduled' => 0, 'published' => 0, 'depublished' => 1];

	/**
	 * A uuid no object has: the narrowing for a filter that matches nothing.
	 *
	 * @var string
	 */
	public const NO_MATCH = '00000000-0000-0000-0000-000000000000';

	/**
	 * The plain condition of a status, with the date range on the date the status
	 * is about, or null when the status cannot occur: Depublished on schemas
	 * without a depublication date.
	 *
	 * @param StatusSearch $search The dates, the moment and the range.
	 * @param string       $status The status.
	 *
	 * @return array<string, array<string, mixed>>|null The filters, by property.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	public function condition(StatusSearch $search, string $status): ?array {
		[$publication, $depublication] = $search->fields;
		if ($status === 'depublished' && $depublication === null) {
			return null;
		}

		$now       = $search->now;
		$condition = match ($status) {
			'depublished' => [$depublication => ['lte' => $now]],
			'concept' => [$publication => ['isnull' => 'true']],
			'scheduled' => [$publication => ['gt' => $now]],
			default => [$publication => ['lte' => $now]],
		};

		if (isset(self::RANGED[$status]) === true && $search->range !== []) {
			$field = $search->fields[self::RANGED[$status]];
			$condition[$field] = $this->mergeOperators(existing: $condition[$field], operators: $search->range);
		}

		return $condition;

	}//end condition()

	/**
	 * A search with extra property filters, added on top of any the caller set.
	 *
	 * @param array $searchQuery The search.
	 * @param array $condition   The filters, by property.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function withCondition(array $searchQuery, array $condition): array {
		foreach ($condition as $property => $operators) {
			$searchQuery[$property] = $this->mergeOperators(
				existing: $this->asOperators(filter: ($searchQuery[$property] ?? [])),
				operators: $operators
			);
		}

		return $searchQuery;

	}//end withCondition()

	/**
	 * A caller's filter on a property as operators. A plain value (`publicatiedatum=2024-05-01`) is that value as
	 * both bounds, which OpenRegister reads as equal to it, so a status's bounds can come on top of it.
	 *
	 * @param mixed $filter The caller's filter.
	 *
	 * @return array The operators, none for no filter.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function asOperators(mixed $filter): array {
		if (is_array($filter) === true) {
			return $filter;
		}

		if (is_scalar($filter) === false || $filter === '') {
			return [];
		}

		return ['gte' => (string) $filter, 'lte' => (string) $filter];

	}//end asOperators()

	/**
	 * A search narrowed to these uuids, within any the caller named; an empty list matches nothing.
	 *
	 * @param array    $searchQuery The search.
	 * @param string[] $uuids       The uuids.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function withUuidIn(array $searchQuery, array $uuids): array {
		if ($uuids === []) {
			$uuids = [self::NO_MATCH];
		}

		return $this->withUuidOperator(searchQuery: $searchQuery, operator: 'in', uuids: $uuids);

	}//end withUuidIn()

	/**
	 * A search that leaves these uuids out, as well as any the caller left out.
	 *
	 * @param array    $searchQuery The search.
	 * @param string[] $uuids       The uuids, none to leave the search as it is.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function withUuidNotIn(array $searchQuery, array $uuids): array {
		if ($uuids === []) {
			return $searchQuery;
		}

		return $this->withUuidOperator(searchQuery: $searchQuery, operator: 'notIn', uuids: $uuids);

	}//end withUuidNotIn()

	/**
	 * A search scoped to some of its schemas.
	 *
	 * @param array $searchQuery The search.
	 * @param int[] $schemaIds   The schemas to keep.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function forSchemas(array $searchQuery, array $schemaIds): array {
		unset($searchQuery['_schema']);
		$searchQuery['_schemas'] = array_values($schemaIds);

		return $searchQuery;

	}//end forSchemas()

	/**
	 * The schema ids a catalogue search covers.
	 *
	 * @param array $searchQuery The search.
	 *
	 * @return int[] The schema ids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function scopeSchemas(array $searchQuery): array {
		$schemas = ($searchQuery['_schemas'] ?? []);
		if ($schemas === [] && isset($searchQuery['_schema']) === true) {
			$schemas = [$searchQuery['_schema']];
		}

		return array_values(array_unique(array_map('intval', (array) $schemas)));

	}//end scopeSchemas()

	/**
	 * The uuid of a search result, an ObjectEntity or its array.
	 *
	 * @param mixed $object The result.
	 *
	 * @return string|null The uuid, or null when it has none.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function uuidOf(mixed $object): ?string {
		$uuid = null;
		if (is_object($object) === true && method_exists($object, 'getUuid') === true) {
			$uuid = $object->getUuid();
		}

		if (is_array($object) === true) {
			$uuid = ($object['@self']['id'] ?? $object['id'] ?? null);
		}

		if (is_string($uuid) === false || $uuid === '') {
			return null;
		}

		return $uuid;

	}//end uuidOf()

	/**
	 * The properties of a search result, an ObjectEntity or its array.
	 *
	 * @param mixed $object The result.
	 *
	 * @return array The properties.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-finds-publications-that-never-go-live-phf-005
	 */
	public function dataOf(mixed $object): array {
		if (is_object($object) === true && method_exists($object, 'getObject') === true) {
			return (array) $object->getObject();
		}

		if (is_array($object) === true) {
			return $object;
		}

		return [];

	}//end dataOf()

	/**
	 * Operators on one property, with others added on top: see the class comment.
	 *
	 * @param array $existing  The operators already set.
	 * @param array $operators The operators to add.
	 *
	 * @return array The operators.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function mergeOperators(array $existing, array $operators): array {
		foreach ($operators as $operator => $value) {
			$existing[$operator] = $this->mergedOperand(
				operator: (string) $operator,
				current: ($existing[$operator] ?? null),
				value: $value
			);
		}

		return $existing;

	}//end mergeOperators()

	/**
	 * A search with the caller's `@self[uuid]` operators and one more.
	 *
	 * @param array    $searchQuery The search.
	 * @param string   $operator    `in` or `notIn`.
	 * @param string[] $uuids       The uuids.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function withUuidOperator(array $searchQuery, string $operator, array $uuids): array {
		$self         = (array) ($searchQuery['@self'] ?? []);
		$self['uuid'] = $this->mergeOperators(existing: (array) ($self['uuid'] ?? []), operators: [$operator => $uuids]);
		$searchQuery['@self'] = $self;

		return $searchQuery;

	}//end withUuidOperator()

	/**
	 * One operator's value with another added on top.
	 *
	 * @param string $operator The operator.
	 * @param mixed  $current  The value already set, null for none.
	 * @param mixed  $value    The value to add.
	 *
	 * @return mixed The value.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function mergedOperand(string $operator, mixed $current, mixed $value): mixed {
		if ($current === null) {
			return $value;
		}

		return match ($operator) {
			'gt', 'gte' => $this->later(first: (string) $current, second: (string) $value),
			'lt', 'lte' => $this->earlier(first: (string) $current, second: (string) $value),
			'in' => $this->shared(first: (array) $current, second: (array) $value),
			'notIn' => array_values(array_unique(array_merge((array) $current, (array) $value))),
			default => $value,
		};

	}//end mergedOperand()

	/**
	 * The later of two moments.
	 *
	 * @param string $first  A moment.
	 * @param string $second Another.
	 *
	 * @return string The later one.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private function later(string $first, string $second): string {
		if ($this->isAfter(first: $second, second: $first) === true) {
			return $second;
		}

		return $first;

	}//end later()

	/**
	 * The earlier of two moments.
	 *
	 * @param string $first  A moment.
	 * @param string $second Another.
	 *
	 * @return string The earlier one.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private function earlier(string $first, string $second): string {
		if ($this->isAfter(first: $first, second: $second) === true) {
			return $second;
		}

		return $first;

	}//end earlier()

	/**
	 * Whether one moment lies after another; two values that are no dates compare as text.
	 *
	 * @param string $first  A moment.
	 * @param string $second Another.
	 *
	 * @return bool True when the first lies after the second.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private function isAfter(string $first, string $second): bool {
		$firstTime  = strtotime($first);
		$secondTime = strtotime($second);
		if ($firstTime === false || $secondTime === false) {
			return strcmp($first, $second) > 0;
		}

		return $firstTime > $secondTime;

	}//end isAfter()

	/**
	 * The values two lists share; none shared matches nothing.
	 *
	 * @param array $first  A list.
	 * @param array $second Another.
	 *
	 * @return array The shared values.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function shared(array $first, array $second): array {
		$shared = array_values(array_intersect($first, $second));
		if ($shared === []) {
			return [self::NO_MATCH];
		}

		return $shared;

	}//end shared()
}//end class
