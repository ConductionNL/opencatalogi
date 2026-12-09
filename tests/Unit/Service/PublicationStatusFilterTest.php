<?php

declare(strict_types=1);

namespace Unit\Service;

use ArrayObject;
use OCA\OpenCatalogi\Service\PublicationStatusFilter;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The status filter of the catalogue search: each status becomes the filters
 * the status table describes, with the depublished objects taken out.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
class PublicationStatusFilterTest extends TestCase {

	private const NOW = '2026-12-09T12:00:00Z';

	/**
	 * Every search the fake ObjectService was asked.
	 *
	 * @var ArrayObject<int, array>
	 */
	private ArrayObject $searches;

	public function testRequestedStatusesReadsOneValueAListOrACommaSeparatedString(): void {
		$this->assertSame(['published'], PublicationStatusFilter::requestedStatuses(raw: 'Published'));
		$this->assertSame(['concept', 'scheduled'], PublicationStatusFilter::requestedStatuses(raw: 'concept, scheduled'));
		$this->assertSame(['depublished'], PublicationStatusFilter::requestedStatuses(raw: ['depublished', 'DEPUBLISHED']));
		$this->assertSame([], PublicationStatusFilter::requestedStatuses(raw: 'nonsense'));
		$this->assertSame([], PublicationStatusFilter::requestedStatuses(raw: null));
	}

	public function testNoStatusLeavesTheSearchAlone(): void {
		$query = ['_schemas' => [86]];

		$this->assertSame($query, $this->filter()->apply(searchQuery: $query, statuses: [], objectService: $this->objectService(), now: self::NOW));
	}

	public function testPublishedIsAPublicationDateUpToNowWithoutTheDepublishedObjects(): void {
		$query = $this->filter()->apply(
			searchQuery: ['_schemas' => [86, 88]],
			statuses: ['published'],
			objectService: $this->objectService(depublished: ['d-1', 'd-2']),
			now: self::NOW
		);

		$this->assertSame(['lte' => self::NOW], $query['publicatiedatum']);
		$this->assertSame(['notIn' => ['d-1', 'd-2']], $query['@self']['uuid']);
		$this->assertSame(['lte' => self::NOW], $this->searches[0]['depublicatiedatum']);
	}

	public function testConceptIsNoPublicationDateAndScheduledIsOneAfterNow(): void {
		$concept = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['concept'], objectService: $this->objectService(), now: self::NOW);
		$scheduled = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['scheduled'], objectService: $this->objectService(), now: self::NOW);

		$this->assertSame(['isnull' => 'true'], $concept['publicatiedatum']);
		$this->assertSame(['gt' => self::NOW], $scheduled['publicatiedatum']);
		// Nothing is depublished, so nothing is taken out.
		$this->assertArrayNotHasKey('@self', $concept);
	}

	public function testDepublishedIsADepublicationDateUpToNowWithoutALookup(): void {
		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['depublished'], objectService: $this->objectService(), now: self::NOW);

		$this->assertSame(['lte' => self::NOW], $query['depublicatiedatum']);
		$this->assertArrayNotHasKey('publicatiedatum', $query);
		$this->assertCount(0, $this->searches);
	}

	public function testTheEnglishDateNamesAreUsedForASchemaThatHasThem(): void {
		$query = $this->filter()->apply(searchQuery: ['_schemas' => [24]], statuses: ['scheduled'], objectService: $this->objectService(), now: self::NOW);

		$this->assertSame(['gt' => self::NOW], $query['publicationDate']);
	}

	public function testSeveralStatusesBecomeTheUuidsOfTheObjectsInAnyOfThem(): void {
		$objectService = $this->objectService(
			depublished: ['d-1'],
			byFilter: [
				'publicatiedatum:isnull' => ['c-1', 'd-1'],
				'publicatiedatum:gt'     => ['s-1'],
			]
		);

		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['concept', 'scheduled'], objectService: $objectService, now: self::NOW);

		$this->assertSame(['in' => ['c-1', 's-1']], $query['@self']['uuid']);
	}

	public function testSchemasThatNameTheirDatesDifferentlyAreEachFilteredOnTheirOwnNames(): void {
		$objectService = $this->objectService(
			byFilter: [
				'publicatiedatum:lte' => ['woo-1'],
				'publicationDate:lte' => ['pub-1'],
			]
		);

		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86, 24]], statuses: ['published'], objectService: $objectService, now: self::NOW);

		$this->assertSame(['in' => ['woo-1', 'pub-1']], $query['@self']['uuid']);
		$this->assertSame([86], $this->searches[0]['_schemas']);
		$this->assertSame([24], $this->searches[2]['_schemas']);
	}

	public function testNeverGoesLiveIsAWindowThatClosesBeforeItOpens(): void {
		$objectService = $this->objectService(
			candidates: [
				['id' => 'never', 'publicatiedatum' => '2031-01-01T00:00:00+00:00', 'depublicatiedatum' => '2029-06-01T00:00:00+00:00'],
				['id' => 'later', 'publicatiedatum' => '2030-03-01T00:00:00+00:00', 'depublicatiedatum' => '2035-03-01T00:00:00+00:00'],
			]
		);

		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['invalid'], objectService: $objectService, now: self::NOW);

		$this->assertSame(['in' => ['never']], $query['@self']['uuid']);
		$this->assertSame(['gt' => self::NOW], $this->searches[0]['publicatiedatum']);
		$this->assertSame(['gt' => self::NOW], $this->searches[0]['depublicatiedatum']);
	}

	public function testScheduledLeavesOutWhatNeverGoesLive(): void {
		$objectService = $this->objectService(
			depublished: ['d-1'],
			candidates: [
				['id' => 'never', 'publicatiedatum' => '2031-01-01T00:00:00+00:00', 'depublicatiedatum' => '2029-06-01T00:00:00+00:00'],
			]
		);

		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['scheduled'], objectService: $objectService, now: self::NOW);

		$this->assertSame(['gt' => self::NOW], $query['publicatiedatum']);
		$this->assertSame(['notIn' => ['d-1', 'never']], $query['@self']['uuid']);
	}

	public function testRequestedRangeReadsDatesAsTheStartAndEndOfTheDay(): void {
		$this->assertSame(
			['gte' => '2025-01-01T00:00:00Z', 'lte' => '2025-12-31T23:59:59Z'],
			PublicationStatusFilter::requestedRange(raw: ['gte' => '2025-01-01', 'lte' => '2025-12-31'])
		);
		$this->assertSame(['lte' => '2025-12-31T23:59:59Z'], PublicationStatusFilter::requestedRange(raw: ['gte' => 'soon', 'lte' => '2025-12-31']));
		$this->assertSame([], PublicationStatusFilter::requestedRange(raw: null));
	}

	public function testARangeNarrowsTheDateTheStatusIsAbout(): void {
		$range = ['gte' => '2024-01-01T00:00:00Z', 'lte' => '2027-12-31T23:59:59Z'];

		$published = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['published'], objectService: $this->objectService(), now: self::NOW, range: $range);
		$depublished = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['depublished'], objectService: $this->objectService(), now: self::NOW, range: $range);
		$concept = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['concept'], objectService: $this->objectService(), now: self::NOW, range: $range);

		// Published: on the publication date, up to now, as now comes before the range's end.
		$this->assertSame(['lte' => self::NOW, 'gte' => '2024-01-01T00:00:00Z'], $published['publicatiedatum']);
		// Depublished: on the depublication date.
		$this->assertSame(['lte' => self::NOW, 'gte' => '2024-01-01T00:00:00Z'], $depublished['depublicatiedatum']);
		$this->assertArrayNotHasKey('publicatiedatum', $depublished);
		// Concept has no date, so the range does not touch it.
		$this->assertSame(['isnull' => 'true'], $concept['publicatiedatum']);
	}

	public function testACatalogueWithoutDatedSchemasMatchesNothing(): void {
		$query = $this->filter()->apply(searchQuery: ['_schemas' => [35]], statuses: ['published'], objectService: $this->objectService(), now: self::NOW);

		$this->assertSame(['in' => ['00000000-0000-0000-0000-000000000000']], $query['@self']['uuid']);
	}

	/**
	 * The filter over three schemas: 86 and 88 with the Dutch date names, 24 with the English, 35 with no dates.
	 *
	 * @return PublicationStatusFilter The filter.
	 */
	private function filter(): PublicationStatusFilter {
		$schemaMapper = new class {
			public function find(int $id): object {
				$properties = match ($id) {
					86, 88 => ['titel' => [], 'publicatiedatum' => [], 'depublicatiedatum' => []],
					24 => ['title' => [], 'publicationDate' => [], 'depublicationDate' => []],
					default => ['name' => []],
				};

				return new class($properties) {
					public function __construct(private readonly array $properties) {
					}

					public function getProperties(): array {
						return $this->properties;
					}
				};
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($schemaMapper);

		return new PublicationStatusFilter(container: $container);
	}

	/**
	 * A fake ObjectService that answers a depublished lookup with $depublished and any other search by the first
	 * `<property>:<operator>` filter it carries.
	 *
	 * @param string[]                $depublished The uuids a depublication date up to now finds.
	 * @param array<string, string[]> $byFilter    The uuids per `<property>:<operator>`.
	 *
	 * @return object The ObjectService.
	 */
	private function objectService(array $depublished=[], array $byFilter=[], array $candidates=[]): object {
		$this->searches = new ArrayObject();

		return new class($depublished, $byFilter, $candidates, $this->searches) {
			public function __construct(
				private readonly array $depublished,
				private readonly array $byFilter,
				private readonly array $candidates,
				private readonly ArrayObject $searches
			) {
			}

			public function searchObjectsPaginated(array $query, bool $_rbac=true, bool $_multitenancy=true): array {
				$this->searches[] = $query;
				// Both dates ahead: the lookup of the objects that may never go live.
				if (isset($query['depublicatiedatum']['gt']) === true) {
					return ['results' => $this->candidates];
				}

				$uuids = [];
				if (isset($query['depublicatiedatum']['lte']) === true || isset($query['depublicationDate']['lte']) === true) {
					$uuids = $this->depublished;
				} else {
					foreach (['publicatiedatum', 'publicationDate'] as $property) {
						foreach (array_keys((array) ($query[$property] ?? [])) as $operator) {
							$uuids = ($this->byFilter[$property.':'.$operator] ?? []);
						}
					}
				}

				return ['results' => array_map(static fn (string $uuid): array => ['id' => $uuid], $uuids)];
			}
		};
	}
}
