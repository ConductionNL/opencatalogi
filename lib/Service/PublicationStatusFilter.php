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

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns the `_status` request parameter of a catalogue search into OpenRegister
 * filters, after the status table the publications table shows (P is the
 * publication date, D the depublication date):
 *
 *   Depublished  D set and D <= now, whatever P is
 *   Concept      P not set and not depublished
 *   Scheduled    P > now and not depublished
 *   Published    P <= now and not depublished
 *
 * OpenRegister's search has no OR, and "not depublished" is "D not set or D > now".
 * So a status other than Depublished is one plain condition minus the depublished
 * objects, which this class looks up by id first. A schema names its dates
 * `publicationDate`/`depublicationDate` or `publicatiedatum`/`depublicatiedatum`;
 * a schema with neither has no status, so a status filter leaves it out.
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
	 * The statuses a request may ask for.
	 *
	 * @var string[]
	 */
	private const STATUSES = ['concept', 'scheduled', 'published', 'depublished'];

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
	 * Narrow a catalogue search to the objects in one of the given statuses.
	 *
	 * One status over schemas that share their date names becomes the status's
	 * condition on the search itself, minus the depublished objects. Several
	 * statuses, or schemas that name their dates differently, become the ids of
	 * the objects that match, since OpenRegister cannot OR the conditions.
	 *
	 * @param array    $searchQuery   The catalogue search, as buildSearchQuery() made it.
	 * @param string[] $statuses      The statuses to keep, from requestedStatuses().
	 * @param object   $objectService OpenRegister's ObjectService.
	 * @param string   $now           The current moment, ISO 8601 in UTC.
	 *
	 * @return array The narrowed search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function apply(array $searchQuery, array $statuses, object $objectService, string $now): array {
		if ($statuses === []) {
			return $searchQuery;
		}

		$groups = $this->schemaGroups(schemaIds: $this->scopeSchemas(searchQuery: $searchQuery));
		if ($groups === []) {
			return $this->withUuidIn(searchQuery: $searchQuery, uuids: []);
		}

		if (count($groups) === 1 && count($statuses) === 1) {
			return $this->narrowInPlace(
				searchQuery: $searchQuery,
				fields: $groups[0]['fields'],
				status: $statuses[0],
				objectService: $objectService,
				now: $now
			);
		}

		$uuids = [];
		foreach ($groups as $group) {
			$groupQuery = $this->forSchemas(searchQuery: $searchQuery, schemaIds: $group['schemas']);
			foreach ($statuses as $status) {
				$uuids = array_merge(
					$uuids,
					$this->matchingUuids(
						searchQuery: $groupQuery,
						fields: $group['fields'],
						status: $status,
						objectService: $objectService,
						now: $now
					)
				);
			}
		}

		return $this->withUuidIn(searchQuery: $searchQuery, uuids: array_values(array_unique($uuids)));

	}//end apply()

	/**
	 * Put one status's condition on the search itself.
	 *
	 * @param array                        $searchQuery   The catalogue search.
	 * @param array{0: string, 1: string}  $fields        The publication and depublication date property.
	 * @param string                       $status        The status.
	 * @param object                       $objectService OpenRegister's ObjectService.
	 * @param string                       $now           The current moment.
	 *
	 * @return array The narrowed search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function narrowInPlace(array $searchQuery, array $fields, string $status, object $objectService, string $now): array {
		$narrowed = $this->withCondition(
			searchQuery: $searchQuery,
			condition: $this->statusCondition(fields: $fields, status: $status, now: $now)
		);
		if ($status === 'depublished') {
			return $narrowed;
		}

		$depublished = $this->uuids(
			searchQuery: $this->withCondition(
				searchQuery: $searchQuery,
				condition: $this->statusCondition(fields: $fields, status: 'depublished', now: $now)
			),
			objectService: $objectService
		);
		if ($depublished === []) {
			return $narrowed;
		}

		$self = (array) ($narrowed['@self'] ?? []);
		$self['uuid'] = array_merge((array) ($self['uuid'] ?? []), ['notIn' => $depublished]);
		$narrowed['@self'] = $self;

		return $narrowed;

	}//end narrowInPlace()

	/**
	 * The uuids of the objects of a search that are in a status.
	 *
	 * @param array                        $searchQuery   The search, scoped to schemas that share their date names.
	 * @param array{0: string, 1: string}  $fields        The publication and depublication date property.
	 * @param string                       $status        The status.
	 * @param object                       $objectService OpenRegister's ObjectService.
	 * @param string                       $now           The current moment.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function matchingUuids(array $searchQuery, array $fields, string $status, object $objectService, string $now): array {
		$matching = $this->uuids(
			searchQuery: $this->withCondition(
				searchQuery: $searchQuery,
				condition: $this->statusCondition(fields: $fields, status: $status, now: $now)
			),
			objectService: $objectService
		);
		if ($status === 'depublished' || $matching === []) {
			return $matching;
		}

		$depublished = $this->uuids(
			searchQuery: $this->withCondition(
				searchQuery: $searchQuery,
				condition: $this->statusCondition(fields: $fields, status: 'depublished', now: $now)
			),
			objectService: $objectService
		);

		return array_values(array_diff($matching, $depublished));

	}//end matchingUuids()

	/**
	 * The plain condition of a status, before the depublished objects are taken out.
	 *
	 * @param array{0: string, 1: string} $fields The publication and depublication date property.
	 * @param string                      $status The status.
	 * @param string                      $now    The current moment.
	 *
	 * @return array<string, array<string, mixed>> The filters, by property.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function statusCondition(array $fields, string $status, string $now): array {
		[$publication, $depublication] = $fields;

		return match ($status) {
			'depublished' => [$depublication => ['lte' => $now]],
			'concept' => [$publication => ['isnull' => 'true']],
			'scheduled' => [$publication => ['gt' => $now]],
			default => [$publication => ['lte' => $now]],
		};

	}//end statusCondition()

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
	 * The uuids of every object a search finds, whatever page the caller asked for.
	 *
	 * @param array  $searchQuery   The search.
	 * @param object $objectService OpenRegister's ObjectService.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function uuids(array $searchQuery, object $objectService): array {
		unset($searchQuery['_offset'], $searchQuery['_order'], $searchQuery['_facets'], $searchQuery['_extend']);
		$searchQuery['_limit'] = self::ID_LIMIT;
		$searchQuery['_page']  = 1;

		// The paginated search, as the catalogue index itself runs it: the plain
		// searchObjects() does not take the multi-schema `_schemas` scope and finds nothing.
		$result  = $objectService->searchObjectsPaginated(query: $searchQuery, _rbac: true, _multitenancy: false);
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

		$uuids = [];
		foreach ($objects as $object) {
			$uuid = $this->uuidOf(object: $object);
			if ($uuid !== null) {
				$uuids[] = $uuid;
			}
		}

		return $uuids;

	}//end uuids()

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
		if (is_object($object) === true && method_exists($object, 'getUuid') === true) {
			$uuid = $object->getUuid();
		} else if (is_array($object) === true) {
			$uuid = ($object['@self']['id'] ?? $object['id'] ?? null);
		} else {
			$uuid = null;
		}

		if (is_string($uuid) === false || $uuid === '') {
			return null;
		}

		return $uuid;

	}//end uuidOf()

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
}//end class
