<?php

declare(strict_types=1);

namespace Unit\Service;

use ArrayObject;
use OCA\OpenCatalogi\Exception\MalformedSearchParameterException;
use OCA\OpenCatalogi\Service\PublicationStatusFilter;
use OCA\OpenCatalogi\Service\PublicationStatusRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The status filter of the catalogue search: each status becomes the filters
 * the status table describes, with the depublished objects taken out.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
class PublicationStatusFilterTest extends TestCase {

	private const NOW = '2026-12-09T12:00:00Z';

	private const NO_MATCH = ['in' => ['00000000-0000-0000-0000-000000000000']];

	/**
	 * Every search the fake ObjectService was asked.
	 *
	 * @var ArrayObject<int, array>
	 */
	private ArrayObject $searches;

	/**
	 * The `_rbac` flag of every search the fake ObjectService was asked.
	 *
	 * @var ArrayObject<int, bool>
	 */
	private ArrayObject $rbac;

	public function testRequestedStatusesReadsOneValueAListOrACommaSeparatedString(): void {
		$this->assertSame(['published'], PublicationStatusRequest::statuses(raw: 'Published'));
		$this->assertSame(['concept', 'scheduled'], PublicationStatusRequest::statuses(raw: 'concept, scheduled'));
		$this->assertSame(['depublished'], PublicationStatusRequest::statuses(raw: ['depublished', 'DEPUBLISHED']));
		$this->assertSame([], PublicationStatusRequest::statuses(raw: 'nonsense'));
		$this->assertSame([], PublicationStatusRequest::statuses(raw: null));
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

	public function testEachDateNameIsResolvedOnItsOwn(): void {
		// Schema 30 names its publication date in English and its depublication date in Dutch.
		$depublished = $this->filter()->apply(searchQuery: ['_schemas' => [30]], statuses: ['depublished'], objectService: $this->objectService(), now: self::NOW);
		$this->filter()->apply(searchQuery: ['_schemas' => [30]], statuses: ['published'], objectService: $this->objectService(depublished: ['d-1']), now: self::NOW);

		$this->assertSame(['lte' => self::NOW], $depublished['depublicatiedatum']);
		$this->assertArrayNotHasKey('depublicationDate', $depublished);
		$this->assertSame(['lte' => self::NOW], $this->searches[0]['depublicatiedatum']);
	}

	public function testASchemaWithoutADepublicationDateHasNothingDepublished(): void {
		// Schema 31 has a publication date only.
		$published = $this->filter()->apply(searchQuery: ['_schemas' => [31]], statuses: ['published'], objectService: $this->objectService(), now: self::NOW);
		$this->assertSame(['lte' => self::NOW], $published['publicationDate']);
		$this->assertArrayNotHasKey('@self', $published);
		$this->assertCount(0, $this->searches);

		$depublished = $this->filter()->apply(searchQuery: ['_schemas' => [31]], statuses: ['depublished'], objectService: $this->objectService(), now: self::NOW);
		$this->assertSame(self::NO_MATCH, $depublished['@self']['uuid']);

		$several = $this->filter()->apply(searchQuery: ['_schemas' => [31]], statuses: ['depublished', 'invalid'], objectService: $this->objectService(), now: self::NOW);
		$this->assertSame(self::NO_MATCH, $several['@self']['uuid']);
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

	public function testTheDepublishedObjectsAreLookedUpOncePerGroup(): void {
		$this->filter()->apply(
			searchQuery: ['_schemas' => [86]],
			statuses: ['concept', 'scheduled', 'published'],
			objectService: $this->objectService(depublished: ['d-1'], byFilter: ['publicatiedatum:isnull' => ['c-1'], 'publicatiedatum:lte' => ['p-1']]),
			now: self::NOW
		);

		$depublishedLookups = array_filter(
			$this->searches->getArrayCopy(),
			static fn (array $search): bool => isset($search['depublicatiedatum']['lte']) === true
		);
		$this->assertCount(1, $depublishedLookups);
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

	public function testAnObjectEntityResultIsReadThroughItsGetters(): void {
		$entity = new class {
			public function getUuid(): string {
				return 'entity-never';
			}

			public function getObject(): array {
				return ['publicatiedatum' => '2031-01-01T00:00:00+00:00', 'depublicatiedatum' => '2029-06-01T00:00:00+00:00'];
			}
		};

		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86]], statuses: ['invalid'], objectService: $this->objectService(candidates: [$entity]), now: self::NOW);

		$this->assertSame(['in' => ['entity-never']], $query['@self']['uuid']);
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

	public function testTheStatusComesOnTopOfTheCallersOwnFilters(): void {
		$query = $this->filter()->apply(
			searchQuery: [
				'_schemas'        => [86],
				'publicatiedatum' => ['lte' => '2020-01-01', 'gte' => '2019-01-01'],
				'@self'           => ['uuid' => ['notIn' => ['own-1']]],
			],
			statuses: ['published'],
			objectService: $this->objectService(depublished: ['d-1']),
			now: self::NOW
		);

		// The caller's earlier upper bound stays; its lower bound is kept.
		$this->assertSame(['lte' => '2020-01-01', 'gte' => '2019-01-01'], $query['publicatiedatum']);
		// The caller's left-out uuids stay left out, with the depublished ones.
		$this->assertSame(['notIn' => ['own-1', 'd-1']], $query['@self']['uuid']);
	}

	public function testSeveralStatusesKeepToTheUuidsTheCallerNamed(): void {
		$query = $this->filter()->apply(
			searchQuery: ['_schemas' => [86], '@self' => ['uuid' => ['in' => ['c-1', 'x-1']]]],
			statuses: ['concept', 'scheduled'],
			objectService: $this->objectService(byFilter: ['publicatiedatum:isnull' => ['c-1'], 'publicatiedatum:gt' => ['s-1']]),
			now: self::NOW
		);

		$this->assertSame(['in' => ['c-1']], $query['@self']['uuid']);
	}

	public function testEveryStatusWithoutARangeKeepsTheDatedSchemasWithoutALookup(): void {
		$all = PublicationStatusRequest::STATUSES;

		$dated = $this->filter()->apply(searchQuery: ['_schemas' => [86, 88]], statuses: $all, objectService: $this->objectService(), now: self::NOW);
		$this->assertSame(['_schemas' => [86, 88]], $dated);

		$mixed = $this->filter()->apply(searchQuery: ['_schemas' => [86, 35]], statuses: $all, objectService: $this->objectService(), now: self::NOW);
		$this->assertSame(['_schemas' => [86]], $mixed);
		$this->assertCount(0, $this->searches);
	}

	public function testRequestedRangeReadsDatesAsTheStartAndEndOfTheDay(): void {
		$this->assertSame(
			['gte' => '2025-01-01T00:00:00Z', 'lte' => '2025-12-31T23:59:59Z'],
			PublicationStatusRequest::range(raw: ['gte' => '2025-01-01', 'lte' => '2025-12-31'])
		);
		$this->assertSame(['lte' => '2025-12-31T23:59:59Z'], PublicationStatusRequest::range(raw: ['gte' => ' ', 'lte' => ['2025-12-31']]));
		$this->assertSame(['gte' => '2025-06-01T08:00:00Z'], PublicationStatusRequest::range(raw: ['gte' => '2025-06-01T10:00:00+02:00']));
		$this->assertSame([], PublicationStatusRequest::range(raw: null));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function notADate(): array {
		return [
			'a word'            => ['soon'],
			'a relative date'   => ['+1 week'],
			'a timestamp'       => ['@0'],
			'a day that rolls'  => ['2025-02-30'],
			'a day-month order' => ['01-02-2025'],
		];
	}

	/**
	 * @dataProvider notADate
	 */
	public function testABoundThatIsNoDateIsRefused(string $bound): void {
		try {
			PublicationStatusRequest::range(raw: ['lte' => $bound]);
			$this->fail('A bound that is no date was accepted: '.$bound);
		} catch (MalformedSearchParameterException $e) {
			$this->assertSame('_statusDate[lte]', $e->getParameter());
		}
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

		$this->assertSame(self::NO_MATCH, $query['@self']['uuid']);
	}

	public function testWithoutTheSchemaMapperNothingMatches(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('OpenRegister is not installed'));
		$filter = new PublicationStatusFilter(container: $container);

		$query = $filter->apply(searchQuery: ['_schemas' => [86]], statuses: ['published'], objectService: $this->objectService(), now: self::NOW);

		$this->assertSame(self::NO_MATCH, $query['@self']['uuid']);
	}

	public function testASchemaThatCannotBeReadIsLeftOut(): void {
		// Schema 99 cannot be read, so only the objects of 86 are looked up.
		$query = $this->filter()->apply(searchQuery: ['_schemas' => [86, 99]], statuses: ['concept', 'invalid'], objectService: $this->objectService(byFilter: ['publicatiedatum:isnull' => ['c-1']]), now: self::NOW);

		$this->assertSame(['in' => ['c-1']], $query['@self']['uuid']);
		$this->assertSame([86], $this->searches[0]['_schemas']);
	}

	public function testALookupReadsEveryPage(): void {
		$firstPage = array_map(static fn (int $index): array => ['id' => 'c-'.$index], range(1, 10000));

		$query = $this->filter()->apply(
			searchQuery: ['_schemas' => [86]],
			statuses: ['concept', 'scheduled'],
			objectService: $this->objectService(pages: [$firstPage, [['id' => 'c-last']]]),
			now: self::NOW
		);

		$this->assertContains('c-last', $query['@self']['uuid']['in']);
		$this->assertCount(10001, $query['@self']['uuid']['in']);
		$this->assertSame(2, $this->searches[1]['_page']);
	}

	public function testEveryLookupAppliesTheCallersReadRights(): void {
		$this->filter()->apply(
			searchQuery: ['_schemas' => [86, 24]],
			statuses: ['concept', 'scheduled', 'published', 'invalid'],
			objectService: $this->objectService(depublished: ['d-1']),
			now: self::NOW
		);

		$this->assertNotCount(0, $this->rbac);
		$this->assertSame(array_fill(0, count($this->rbac), true), $this->rbac->getArrayCopy());
	}

	/**
	 * The filter over these schemas: 86 and 88 with the Dutch date names, 24 with the English, 30 with an English
	 * publication and a Dutch depublication date, 31 with a publication date only, 35 with no dates, and 99 that
	 * cannot be read.
	 *
	 * @return PublicationStatusFilter The filter.
	 */
	private function filter(): PublicationStatusFilter {
		$schemaMapper = new class {
			public function find(int $id): object {
				if ($id === 99) {
					throw new RuntimeException('Schema 99 cannot be read');
				}

				$properties = match ($id) {
					86, 88 => ['titel' => [], 'publicatiedatum' => [], 'depublicatiedatum' => []],
					24 => ['title' => [], 'publicationDate' => [], 'depublicationDate' => []],
					30 => ['title' => [], 'publicationDate' => [], 'depublicatiedatum' => []],
					31 => ['title' => [], 'publicationDate' => []],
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
	 * A fake ObjectService that answers a depublished lookup with $depublished, a lookup of both dates ahead with
	 * $candidates, and any other search by the first `<property>:<operator>` filter it carries, or with $pages by
	 * the page it asks for.
	 *
	 * @param string[]                $depublished The uuids a depublication date up to now finds.
	 * @param array<string, string[]> $byFilter    The uuids per `<property>:<operator>`.
	 * @param array                   $candidates  The objects whose two dates lie ahead.
	 * @param array<int, array>       $pages       The results per page of every other search, from the first.
	 *
	 * @return object The ObjectService.
	 */
	private function objectService(array $depublished=[], array $byFilter=[], array $candidates=[], array $pages=[]): object {
		$this->searches = new ArrayObject();
		$this->rbac     = new ArrayObject();

		return new class($depublished, $byFilter, $candidates, $pages, $this->searches, $this->rbac) {
			public function __construct(
				private readonly array $depublished,
				private readonly array $byFilter,
				private readonly array $candidates,
				private readonly array $pages,
				private readonly ArrayObject $searches,
				private readonly ArrayObject $rbac
			) {
			}

			public function searchObjectsPaginated(array $query, bool $_rbac=true, bool $_multitenancy=true): array {
				$this->searches[] = $query;
				$this->rbac[]     = $_rbac;
				// Both dates ahead: the lookup of the objects that may never go live.
				if (isset($query['depublicatiedatum']['gt']) === true || isset($query['depublicationDate']['gt']) === true) {
					return ['results' => $this->candidates, 'pages' => 1];
				}

				if (isset($query['depublicatiedatum']['lte']) === true || isset($query['depublicationDate']['lte']) === true) {
					return ['results' => $this->ids($this->depublished), 'pages' => 1];
				}

				if ($this->pages !== []) {
					return ['results' => ($this->pages[$query['_page'] - 1] ?? []), 'pages' => count($this->pages)];
				}

				$uuids = [];
				foreach (['publicatiedatum', 'publicationDate'] as $property) {
					foreach (array_keys((array) ($query[$property] ?? [])) as $operator) {
						$uuids = ($this->byFilter[$property.':'.$operator] ?? []);
					}
				}

				return ['results' => $this->ids($uuids), 'pages' => 1];
			}

			private function ids(array $uuids): array {
				return array_map(static fn (string $uuid): array => ['id' => $uuid], $uuids);
			}
		};
	}
}
