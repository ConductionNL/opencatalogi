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

use OverflowException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns the statuses of a catalogue request ({@see PublicationStatusRequest})
 * into OpenRegister filters, after the status table the publications table shows
 * (P is the publication date, D the depublication date):
 *
 *   Depublished      D set and D <= now, whatever P is
 *   Concept          P not set and not depublished
 *   Never goes live  P > now and D set with D <= P: the window closes before it opens
 *   Scheduled        P > now, not depublished and not never going live
 *   Published        P <= now and not depublished
 *
 * OpenRegister's search has no OR, and "not depublished" is "D not set or D > now".
 * So a status other than Depublished is one plain condition minus the depublished
 * objects, which this class looks up by id first, once per group of schemas. Nor
 * can it compare two fields, so "never goes live" is read off the objects whose P
 * and D both lie ahead. Every lookup applies the caller's read rights, as the
 * search itself does, and reads every page of its answer.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
final class PublicationStatusFilter {

	/**
	 * The objects one page of a lookup reads: OpenRegister's own cap on a page
	 * (QueryHandler::MAX_PAGE_SIZE), which it applies to any larger `_limit`.
	 *
	 * @var int
	 */
	private const PAGE_SIZE = 1000;

	/**
	 * The most pages a lookup reads before it refuses to answer with part of the objects.
	 *
	 * @var int
	 */
	private const MAX_PAGES = 1000;

	/**
	 * The search conditions.
	 *
	 * @var PublicationStatusQuery
	 */
	private readonly PublicationStatusQuery $query;

	/**
	 * The schemas' date properties.
	 *
	 * @var PublicationStatusSchemas
	 */
	private readonly PublicationStatusSchemas $schemas;

	/**
	 * The uuids a lookup found, by the lookup, so a set several statuses share is read once.
	 *
	 * @var array<string, string[]>
	 */
	private array $lookups = [];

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
		ContainerInterface $container,
		private readonly ?LoggerInterface $logger=null
	) {
		$this->query   = new PublicationStatusQuery();
		$this->schemas = new PublicationStatusSchemas(container: $container, logger: $logger);

	}//end __construct()

	/**
	 * Narrow a catalogue search to the objects in one of the given statuses.
	 *
	 * Every status without a date range keeps every object of a schema with a
	 * publication date. One status over schemas that share their date names
	 * becomes the status's condition on the search itself, minus the depublished
	 * objects. Several statuses, schemas that name their dates differently, or
	 * "never goes live", become the ids of the objects that match, since
	 * OpenRegister can neither OR the conditions nor compare two dates.
	 *
	 * @param array    $searchQuery   The catalogue search, as buildSearchQuery() made it.
	 * @param string[] $statuses      The statuses to keep, from PublicationStatusRequest::statuses().
	 * @param object   $objectService OpenRegister's ObjectService.
	 * @param string   $now           The current moment, ISO 8601 in UTC.
	 * @param array    $range         The date range, from PublicationStatusRequest::range().
	 *
	 * @return array The narrowed search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public function apply(array $searchQuery, array $statuses, object $objectService, string $now, array $range=[]): array {
		if ($statuses === []) {
			return $searchQuery;
		}

		$scope  = $this->query->scopeSchemas(searchQuery: $searchQuery);
		$groups = $this->schemas->groups(schemaIds: $scope);
		if ($groups === []) {
			return $this->query->withUuidIn(searchQuery: $searchQuery, uuids: []);
		}

		if ($range === [] && count($statuses) === count(PublicationStatusRequest::STATUSES)) {
			return $this->withDatedSchemas(searchQuery: $searchQuery, scope: $scope, groups: $groups);
		}

		if (count($groups) === 1 && count($statuses) === 1 && $statuses[0] !== 'invalid') {
			return $this->narrowInPlace(
				searchQuery: $searchQuery,
				search: new StatusSearch(fields: $groups[0]['fields'], objectService: $objectService, now: $now, range: $range),
				status: $statuses[0]
			);
		}

		return $this->query->withUuidIn(
			searchQuery: $searchQuery,
			uuids: $this->uuidsInStatuses(
				searchQuery: $searchQuery,
				groups: $groups,
				statuses: $statuses,
				search: new StatusSearch(fields: $groups[0]['fields'], objectService: $objectService, now: $now, range: $range)
			)
		);

	}//end apply()

	/**
	 * The uuids of the objects in any of the statuses, each group of schemas looked up on its own date names.
	 *
	 * @param array        $searchQuery The search.
	 * @param array        $groups      The schemas with a publication date, grouped by their date names.
	 * @param string[]     $statuses    The statuses.
	 * @param StatusSearch $search      The services, the moment and the range; its dates are each group's.
	 *
	 * @return string[] The uuids, each once.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function uuidsInStatuses(array $searchQuery, array $groups, array $statuses, StatusSearch $search): array {
		$uuids = [];
		foreach ($groups as $group) {
			$groupQuery  = $this->query->forSchemas(searchQuery: $searchQuery, schemaIds: $group['schemas']);
			$groupSearch = new StatusSearch(fields: $group['fields'], objectService: $search->objectService, now: $search->now, range: $search->range);
			foreach ($statuses as $status) {
				$uuids = array_merge($uuids, $this->matchingUuids(searchQuery: $groupQuery, search: $groupSearch, status: $status));
			}
		}

		return array_values(array_unique($uuids));

	}//end uuidsInStatuses()

	/**
	 * A search kept to the schemas with a publication date, which every status covers.
	 *
	 * @param array $searchQuery The search.
	 * @param int[] $scope       The schemas it covers.
	 * @param array $groups      The schemas with a publication date, grouped.
	 *
	 * @return array The search.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function withDatedSchemas(array $searchQuery, array $scope, array $groups): array {
		$dated = array_merge(...array_column($groups, 'schemas'));
		if (count($dated) === count($scope)) {
			return $searchQuery;
		}

		return $this->query->forSchemas(searchQuery: $searchQuery, schemaIds: $dated);

	}//end withDatedSchemas()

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
		$condition = $this->query->condition(search: $search, status: $status);
		if ($condition === null) {
			return $this->query->withUuidIn(searchQuery: $searchQuery, uuids: []);
		}

		// The objects to leave out are looked up among those that meet the condition, so the lookup reads no more than it must.
		$narrowed = $this->query->withCondition(searchQuery: $searchQuery, condition: $condition);

		return $this->query->withUuidNotIn(
			searchQuery: $narrowed,
			uuids: $this->excludedUuids(searchQuery: $narrowed, search: $search, status: $status)
		);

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

		$condition = $this->query->condition(search: $search, status: $status);
		if ($condition === null) {
			return [];
		}

		$matching = $this->uuids(
			searchQuery: $this->query->withCondition(searchQuery: $searchQuery, condition: $condition),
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

		$excluded = $this->depublishedUuids(searchQuery: $searchQuery, search: $search);
		if ($status === 'scheduled') {
			$excluded = array_merge($excluded, $this->neverLiveUuids(searchQuery: $searchQuery, search: $search));
		}

		return $excluded;

	}//end excludedUuids()

	/**
	 * The uuids of the depublished objects, whatever the date range: the set every
	 * other status leaves out. None on schemas without a depublication date.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function depublishedUuids(array $searchQuery, StatusSearch $search): array {
		$depublication = $search->fields[1];
		if ($depublication === null) {
			return [];
		}

		return $this->remembered(
			name: 'depublished',
			searchQuery: $searchQuery,
			search: $search,
			lookup: fn (): array => $this->uuids(
				searchQuery: $this->query->withCondition(
					searchQuery: $searchQuery,
					condition: [$depublication => ['lte' => $search->now]]
				),
				search: $search
			)
		);

	}//end depublishedUuids()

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
		if ($search->fields[1] === null) {
			return [];
		}

		return $this->remembered(
			name: 'invalid',
			searchQuery: $searchQuery,
			search: $search,
			lookup: fn (): array => $this->closedWindowUuids(searchQuery: $searchQuery, search: $search)
		);

	}//end neverLiveUuids()

	/**
	 * Read the objects whose two dates lie ahead, and keep the ones whose window closes before it opens.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-finds-publications-that-never-go-live-phf-005
	 */
	private function closedWindowUuids(array $searchQuery, StatusSearch $search): array {
		[$publication, $depublication] = $search->fields;
		$candidates = $this->objects(
			searchQuery: $this->query->withCondition(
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
			$data  = $this->query->dataOf(object: $object);
			$opens = strtotime((string) ($data[$publication] ?? ''));
			$ends  = strtotime((string) ($data[$depublication] ?? ''));
			$uuid  = $this->query->uuidOf(object: $object);
			if ($opens !== false && $ends !== false && $ends <= $opens && $uuid !== null) {
				$uuids[] = $uuid;
			}
		}

		return $uuids;

	}//end closedWindowUuids()

	/**
	 * A lookup's uuids, read once per search and dates.
	 *
	 * @param string       $name        The lookup.
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The dates, the services and the moment.
	 * @param callable     $lookup      Reads the uuids.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function remembered(string $name, array $searchQuery, StatusSearch $search, callable $lookup): array {
		$key = md5(serialize([$name, $searchQuery, $search->fields, $search->now]));
		if (isset($this->lookups[$key]) === false) {
			$this->lookups[$key] = $lookup();
		}

		return $this->lookups[$key];

	}//end remembered()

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
				array_map(fn (mixed $object): ?string => $this->query->uuidOf(object: $object), $this->objects(searchQuery: $searchQuery, search: $search))
			)
		);

	}//end uuids()

	/**
	 * Every object a search finds, page by page, whatever page the caller asked for.
	 *
	 * The paginated search, as the catalogue index itself runs it: the plain
	 * searchObjects() does not take the multi-schema `_schemas` scope. It returns
	 * the objects unrendered, which is all a lookup needs.
	 *
	 * @param array        $searchQuery The search.
	 * @param StatusSearch $search      The services.
	 *
	 * @return array The objects, as ObjectEntity or array.
	 *
	 * @throws OverflowException When the objects take more than MAX_PAGES pages: a part of them would give a wrong answer.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	private function objects(array $searchQuery, StatusSearch $search): array {
		unset($searchQuery['_offset'], $searchQuery['_order'], $searchQuery['_facets'], $searchQuery['_extend']);
		$searchQuery['_limit'] = self::PAGE_SIZE;

		$objects = [];
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$searchQuery['_page'] = $page;
			$result = $search->objectService->searchObjectsPaginated(query: $searchQuery, _rbac: true, _multitenancy: false);
			$found  = ($result['results'] ?? []);
			if (is_array($found) === false) {
				return $objects;
			}

			array_push($objects, ...array_values($found));
			if ($found === [] || $page >= (int) ($result['pages'] ?? 1)) {
				return $objects;
			}
		}

		$this->logger?->error(
			'[PublicationStatusFilter] A status lookup found more objects than it reads; refusing a partial answer',
			['pageSize' => self::PAGE_SIZE, 'maxPages' => self::MAX_PAGES]
		);
		throw new OverflowException('A publication status lookup found more than '.(self::PAGE_SIZE * self::MAX_PAGES).' objects.');

	}//end objects()
}//end class
