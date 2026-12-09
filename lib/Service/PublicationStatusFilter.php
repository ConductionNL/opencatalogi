<?php
/**
 * Narrows a catalogue search to the publications in a given publication status.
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

use DateTimeImmutable;
use DateTimeZone;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns the `_status` request parameter of a catalogue search into OpenRegister
 * filters, after the status table the publications table shows (P is the
 * publication date, D the depublication date):
 *
 *   Depublished      D set and D <= now, whatever P is
 *   Concept          P not set and not depublished
 *   Never goes live  P > now and D set with D <= P: the window closes before it opens
 *   Scheduled        P > now, not depublished and not never going live
 *   Published        P <= now and not depublished
 *
 * OpenRegister's search has no OR, and "not depublished" is "D not set or D > now".
 * So a status other than Depublished is one plain condition minus the depublished
 * objects, which this class looks up by id first. Nor can it compare two fields,
 * so "never goes live" is read off the objects whose P and D both lie ahead. A
 * schema names its dates `publicationDate`/`depublicationDate` or
 * `publicatiedatum`/`depublicatiedatum`; a schema with neither has no status, so
 * a status filter leaves it out.
 *
 * `_statusDate[gte]` and `_statusDate[lte]` narrow Scheduled and Published to a
 * publication date in that range, and Depublished to a depublication date in it.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
final class PublicationStatusFilter {

	/**
	 * The request parameter that names the statuses to keep.
	 *
	 * @var string
	 */
	public const PARAM = '_status';

	/**
	 * The request parameter that holds the date range, as `[gte]` and `[lte]`.
	 *
	 * @var string
	 */
	public const DATE_PARAM = '_statusDate';

	/**
	 * The statuses a request may ask for.
	 *
	 * @var string[]
	 */
	private const STATUSES = ['concept', 'scheduled', 'published', 'depublished', 'invalid'];

	/**
	 * The statuses a date range narrows, by the date each is about.
	 *
	 * @var array<string, int>
	 */
	private const RANGED = ['scheduled' => 0, 'published' => 0, 'depublished' => 1];

	/**
	 * The publication and depublication date property of a schema, the English pair first.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private const DATE_FIELDS = [
		['publicationDate', 'depublicationDate'],
		['publicatiedatum', 'depublicatiedatum'],
	];

	/**
	 * A uuid no object has: the narrowing for a filter that matches nothing.
	 *
	 * @var string
	 */
	private const NO_MATCH = '00000000-0000-0000-0000-000000000000';

	/**
	 * The most ids one lookup reads.
	 *
	 * @var int
	 */
	private const ID_LIMIT = 10000;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container The container, to reach OpenRegister's SchemaMapper.
	 * @param LoggerInterface|null $logger    The logger.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?LoggerInterface $logger=null
	) {

	}//end __construct()

	/**
	 * The statuses a request asks for: one value, a list, or a comma-separated
	 * string, in any case. Unknown values are left out.
	 *
	 * @param mixed $raw The `_status` request value.
	 *
	 * @return string[] The statuses, each once.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public static function requestedStatuses(mixed $raw): array {
		$values = $raw;
		if (is_string($raw) === true) {
			$values = explode(',', $raw);
		}

		if (is_array($values) === false) {
			return [];
		}

		$statuses = [];
		foreach ($values as $value) {
			$status = strtolower(trim((string) $value));
			if (in_array($status, self::STATUSES, true) === true && in_array($status, $statuses, true) === false) {
				$statuses[] = $status;
			}
		}

		return $statuses;

	}//end requestedStatuses()

	/**
	 * The date range a request asks for, from its `_statusDate[gte]` and
	 * `[lte]`, as moments in UTC. A bare date starts at the beginning of the day
	 * for `gte` and ends at its end for `lte`; a value that is no date is left out.
	 *
	 * @param mixed $raw The `_statusDate` request value.
	 *
	 * @return array{gte?: string, lte?: string} The bounds.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	public static function requestedRange(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$range = [];
		foreach (['gte' => 'T00:00:00', 'lte' => 'T23:59:59'] as $bound => $dayTime) {
			$value = $raw[$bound] ?? null;
			if (is_array($value) === true) {
				$value = reset($value);
			}

			$moment = self::moment(value: is_string($value) === true ? trim($value) : '', dayTime: $dayTime);
			if ($moment !== null) {
				$range[$bound] = $moment;
			}
		}

		return $range;

	}//end requestedRange()

	/**
	 * Narrow a catalogue search to the objects in one of the given statuses.
	 *
	 * One status over schemas that share their date names becomes the status's
	 * condition on the search itself, minus the depublished objects. Several
	 * statuses, schemas that name their dates differently, or "never goes live",
	 * become the ids of the objects that match, since OpenRegister can neither
	 * OR the conditions nor compare two dates.
	 *
	 * @param array    $searchQuery   The catalogue search, as buildSearchQuery() made it.
	 * @param string[] $statuses      The statuses to keep, from requestedStatuses().
	 * @param object   $objectService OpenRegister's ObjectService.
	 * @param string   $now           The current moment, ISO 8601 in UTC.
	 * @param array    $range         The date range, from requestedRange().
	 *
	 * @return array The narrowed search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function apply(array $searchQuery, array $statuses, object $objectService, string $now, array $range=[]): array {
		if ($statuses === []) {
			return $searchQuery;
		}

		$groups = $this->schemaGroups(schemaIds: $this->scopeSchemas(searchQuery: $searchQuery));
		if ($groups === []) {
			return $this->withUuidIn(searchQuery: $searchQuery, uuids: []);
		}

		if (count($groups) === 1 && count($statuses) === 1 && $statuses[0] !== 'invalid') {
			return $this->narrowInPlace(
				searchQuery: $searchQuery,
				search: new StatusSearch(fields: $groups[0]['fields'], objectService: $objectService, now: $now, range: $range),
				status: $statuses[0]
			);
		}

		$uuids = [];
		foreach ($groups as $group) {
			$groupQuery = $this->forSchemas(searchQuery: $searchQuery, schemaIds: $group['schemas']);
			$search     = new StatusSearch(fields: $group['fields'], objectService: $objectService, now: $now, range: $range);
			foreach ($statuses as $status) {
				$uuids = array_merge($uuids, $this->matchingUuids(searchQuery: $groupQuery, search: $search, status: $status));
			}
		}

		return $this->withUuidIn(searchQuery: $searchQuery, uuids: array_values(array_unique($uuids)));

	}//end apply()

	/**
	 * Put one status's condition on the search itself, and leave out by id the
	 * objects that meet it but are in another status.
	 *
	 * @param array        $searchQuery The catalogue search.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 * @param string       $status      The status.
	 *
	 * @return array The narrowed search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function narrowInPlace(array $searchQuery, StatusSearch $search, string $status): array {
		$narrowed = $this->withCondition(
			searchQuery: $searchQuery,
			condition: $this->statusCondition(search: $search, status: $status)
		);

		$excluded = $this->excludedUuids(searchQuery: $searchQuery, search: $search, status: $status);
		if ($excluded === []) {
			return $narrowed;
		}

		$self = (array) ($narrowed['@self'] ?? []);
		$self['uuid'] = array_merge((array) ($self['uuid'] ?? []), ['notIn' => $excluded]);
		$narrowed['@self'] = $self;

		return $narrowed;

	}//end narrowInPlace()

	/**
	 * The uuids of the objects of a search that are in a status.
	 *
	 * @param array        $searchQuery The search, scoped to schemas that share their date names.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 * @param string       $status      The status.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function matchingUuids(array $searchQuery, StatusSearch $search, string $status): array {
		if ($status === 'invalid') {
			return $this->neverLiveUuids(searchQuery: $searchQuery, search: $search);
		}

		$matching = $this->uuids(
			searchQuery: $this->withCondition(
				searchQuery: $searchQuery,
				condition: $this->statusCondition(search: $search, status: $status)
			),
			search: $search
		);
		if ($matching === []) {
			return [];
		}

		return array_values(array_diff($matching, $this->excludedUuids(searchQuery: $searchQuery, search: $search, status: $status)));

	}//end matchingUuids()

	/**
	 * The objects that meet a status's plain condition but are in another status:
	 * the depublished ones, and for Scheduled also the ones that never go live.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 * @param string       $status      The status.
	 *
	 * @return string[] The uuids to leave out.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-finds-publications-that-never-go-live-phf-005
	 */
	private function excludedUuids(array $searchQuery, StatusSearch $search, string $status): array {
		if ($status === 'depublished') {
			return [];
		}

		$excluded = $this->uuids(
			searchQuery: $this->withCondition(
				searchQuery: $searchQuery,
				condition: [$search->fields[1] => ['lte' => $search->now]]
			),
			search: $search
		);
		if ($status === 'scheduled') {
			$excluded = array_merge($excluded, $this->neverLiveUuids(searchQuery: $searchQuery, search: $search));
		}

		return $excluded;

	}//end excludedUuids()

	/**
	 * The uuids of the objects that never go live: their publication and
	 * depublication date both lie ahead, and the window closes before it opens.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-finds-publications-that-never-go-live-phf-005
	 */
	private function neverLiveUuids(array $searchQuery, StatusSearch $search): array {
		[$publication, $depublication] = $search->fields;
		$candidates = $this->objects(
			searchQuery: $this->withCondition(
				searchQuery: $searchQuery,
				condition: [
					$publication   => ['gt' => $search->now],
					$depublication => ['gt' => $search->now],
				]
			),
			search: $search
		);

		$uuids = [];
		foreach ($candidates as $object) {
			$data  = $this->dataOf(object: $object);
			$opens = strtotime((string) ($data[$publication] ?? ''));
			$ends  = strtotime((string) ($data[$depublication] ?? ''));
			$uuid  = $this->uuidOf(object: $object);
			if ($opens !== false && $ends !== false && $ends <= $opens && $uuid !== null) {
				$uuids[] = $uuid;
			}
		}

		return $uuids;

	}//end neverLiveUuids()

	/**
	 * The plain condition of a status, with the date range on the date the status is about.
	 *
	 * @param StatusSearch $search The dates, the moment and the range.
	 * @param string       $status The status.
	 *
	 * @return array<string, array<string, mixed>> The filters, by property.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private function statusCondition(StatusSearch $search, string $status): array {
		[$publication, $depublication] = $search->fields;
		$now = $search->now;

		$condition = match ($status) {
			'depublished' => [$depublication => ['lte' => $now]],
			'concept' => [$publication => ['isnull' => 'true']],
			'scheduled' => [$publication => ['gt' => $now]],
			default => [$publication => ['lte' => $now]],
		};

		if (isset(self::RANGED[$status]) === true && $search->range !== []) {
			$field = $search->fields[self::RANGED[$status]];
			$condition[$field] = $this->withinRange(operators: $condition[$field], range: $search->range);
		}

		return $condition;

	}//end statusCondition()

	/**
	 * Operators on a date, narrowed to a range: the later lower bound and the earlier upper bound win.
	 *
	 * @param array<string, string> $operators The operators the status sets.
	 * @param array<string, string> $range     The range, `gte` and `lte`.
	 *
	 * @return array<string, string> The operators.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private function withinRange(array $operators, array $range): array {
		if (isset($range['gte']) === true) {
			$operators['gte'] = max((string) ($operators['gte'] ?? ''), $range['gte']);
		}

		if (isset($range['lte']) === true) {
			$operators['lte'] = isset($operators['lte']) === true ? min($operators['lte'], $range['lte']) : $range['lte'];
		}

		return $operators;

	}//end withinRange()

	/**
	 * A search with extra property filters, merged into any the caller already set.
	 *
	 * @param array $searchQuery The search.
	 * @param array $condition   The filters, by property.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function withCondition(array $searchQuery, array $condition): array {
		foreach ($condition as $property => $operators) {
			$existing = $searchQuery[$property] ?? [];
			if (is_array($existing) === false) {
				$existing = [];
			}

			$searchQuery[$property] = array_merge($existing, $operators);
		}

		return $searchQuery;

	}//end withCondition()

	/**
	 * A search narrowed to these uuids; an empty list matches nothing.
	 *
	 * @param array    $searchQuery The search.
	 * @param string[] $uuids       The uuids.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function withUuidIn(array $searchQuery, array $uuids): array {
		if ($uuids === []) {
			$uuids = [self::NO_MATCH];
		}

		$self = (array) ($searchQuery['@self'] ?? []);
		$self['uuid'] = array_merge((array) ($self['uuid'] ?? []), ['in' => $uuids]);
		$searchQuery['@self'] = $self;

		return $searchQuery;

	}//end withUuidIn()

	/**
	 * The uuids of every object a search finds.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The services.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function uuids(array $searchQuery, StatusSearch $search): array {
		return array_values(
			array_filter(
				array_map(fn (mixed $object): ?string => $this->uuidOf(object: $object), $this->objects(searchQuery: $searchQuery, search: $search))
			)
		);

	}//end uuids()

	/**
	 * Every object a search finds, whatever page the caller asked for.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The services.
	 *
	 * @return array The objects, as ObjectEntity or array.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function objects(array $searchQuery, StatusSearch $search): array {
		unset($searchQuery['_offset'], $searchQuery['_order'], $searchQuery['_facets'], $searchQuery['_extend']);
		$searchQuery['_limit'] = self::ID_LIMIT;
		$searchQuery['_page']  = 1;

		// The paginated search, as the catalogue index itself runs it: the plain
		// searchObjects() does not take the multi-schema `_schemas` scope and finds nothing.
		$result  = $search->objectService->searchObjectsPaginated(query: $searchQuery, _rbac: true, _multitenancy: false);
		$objects = ($result['results'] ?? []);
		if (is_array($objects) === false) {
			return [];
		}

		if (count($objects) >= self::ID_LIMIT) {
			$this->logger?->warning(
				'[PublicationStatusFilter] A status lookup reached its id limit; the filter may miss objects',
				['limit' => self::ID_LIMIT]
			);
		}

		return $objects;

	}//end objects()

	/**
	 * The uuid of a search result, an ObjectEntity or its array.
	 *
	 * @param mixed $object The result.
	 *
	 * @return string|null The uuid, or null when it has none.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function uuidOf(mixed $object): ?string {
		$uuid = null;
		if (is_object($object) === true && method_exists($object, 'getUuid') === true) {
			$uuid = $object->getUuid();
		} else if (is_array($object) === true) {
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
	private function dataOf(mixed $object): array {
		if (is_object($object) === true && method_exists($object, 'getObject') === true) {
			return (array) $object->getObject();
		}

		return is_array($object) === true ? $object : [];

	}//end dataOf()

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
	private function forSchemas(array $searchQuery, array $schemaIds): array {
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
	private function scopeSchemas(array $searchQuery): array {
		$schemas = ($searchQuery['_schemas'] ?? []);
		if ($schemas === [] && isset($searchQuery['_schema']) === true) {
			$schemas = [$searchQuery['_schema']];
		}

		return array_values(array_unique(array_map('intval', (array) $schemas)));

	}//end scopeSchemas()

	/**
	 * The schemas grouped by the names of their date properties. A schema without
	 * a publication date, or that cannot be read, is left out: it has no status.
	 *
	 * @param int[] $schemaIds The schema ids.
	 *
	 * @return array<int, array{fields: array{0: string, 1: string}, schemas: int[]}> The groups.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function schemaGroups(array $schemaIds): array {
		try {
			$schemaMapper = $this->container->get('OCA\\OpenRegister\\Db\\SchemaMapper');
		} catch (\Throwable $e) {
			$this->logger?->warning(
				'[PublicationStatusFilter] SchemaMapper unavailable — the status filter matches nothing',
				['error' => $e->getMessage()]
			);
			return [];
		}

		$groups = [];
		foreach ($schemaIds as $schemaId) {
			$fields = $this->dateFields(schemaMapper: $schemaMapper, schemaId: $schemaId);
			if ($fields === null) {
				continue;
			}

			$key = implode('|', $fields);
			$groups[$key] ??= ['fields' => $fields, 'schemas' => []];
			$groups[$key]['schemas'][] = $schemaId;
		}

		return array_values($groups);

	}//end schemaGroups()

	/**
	 * The publication and depublication date property a schema declares, or null
	 * when it declares no publication date.
	 *
	 * @param object $schemaMapper OpenRegister's SchemaMapper.
	 * @param int    $schemaId     The schema id.
	 *
	 * @return array{0: string, 1: string}|null The two property names.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function dateFields(object $schemaMapper, int $schemaId): ?array {
		try {
			$properties = (array) ($schemaMapper->find($schemaId)->getProperties() ?? []);
		} catch (\Throwable $e) {
			$this->logger?->warning(
				'[PublicationStatusFilter] Schema lookup failed — the schema is left out of the status filter',
				['schemaId' => $schemaId, 'error' => $e->getMessage()]
			);
			return null;
		}

		foreach (self::DATE_FIELDS as $fields) {
			if (isset($properties[$fields[0]]) === true) {
				return $fields;
			}
		}

		return null;

	}//end dateFields()

	/**
	 * A date or date-time as a moment in UTC, ISO 8601; a bare date at `dayTime`.
	 *
	 * @param string $value   The value.
	 * @param string $dayTime The time of day for a bare date, `T00:00:00` or `T23:59:59`.
	 *
	 * @return string|null The moment, or null when the value is no date.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private static function moment(string $value, string $dayTime): ?string {
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
			$value .= $dayTime.'Z';
		}

		if ($value === '') {
			return null;
		}

		try {
			$moment = new DateTimeImmutable($value, new DateTimeZone('UTC'));
		} catch (\Throwable $e) {
			return null;
		}

		return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

	}//end moment()
}//end class
