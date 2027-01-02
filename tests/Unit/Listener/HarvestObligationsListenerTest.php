<?php

/**
 * The harvest source of the obligation overview (woo-obligation-overview, REQ-WOO-002).
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Listener;

use DateTimeImmutable;
use OCA\OpenCatalogi\Event\ObligationsRequestedEvent;
use OCA\OpenCatalogi\Harvest\HarvestObligationsListener;
use OCA\OpenCatalogi\Harvest\HarvestObligations;
use OCA\OpenCatalogi\Service\Publication\ObligationOverviewService;
use OCA\OpenCatalogi\Service\Publication\PublicationStateService;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Harvested items whose publication is not public are obligations of the
 * `harvest` source, read from OpenRegister's sync records on the real event.
 *
 * @covers \OCA\OpenCatalogi\Harvest\HarvestObligationsListener
 * @covers \OCA\OpenCatalogi\Harvest\HarvestObligations
 * @uses   \OCA\OpenCatalogi\Service\Publication\PublicationStateService
 * @uses   \OCA\OpenCatalogi\Service\Harvest\SourceLister
 * @uses   \OCA\OpenCatalogi\Service\Publication\ObligationOverviewService
 * @uses   \OCA\OpenCatalogi\Event\ObligationsRequestedEvent
 */
class HarvestObligationsListenerTest extends TestCase {

	/**
	 * The moment the overview is read at.
	 */
	private const NOW = '2026-11-28T12:00:00+00:00';

	/**
	 * The sources OpenRegister holds.
	 *
	 * @var array<int, object>
	 */
	private array $sources = [];

	/**
	 * The latest sync records per source id.
	 *
	 * @var array<int, array<int, object>>
	 */
	private array $records = [];

	/**
	 * The publications by uuid.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $publications = [];

	/**
	 * Whether reading the records fails.
	 *
	 * @var bool
	 */
	private bool $recordsFail = false;

	/**
	 * The publication uuids whose read throws.
	 *
	 * @var array<int, string>
	 */
	private array $unreadable = [];

	/**
	 * A source of this app, or of another one.
	 *
	 * @param int                  $id          The source id.
	 * @param array<string, mixed> $config      Its config.
	 * @param string               $application Its owner.
	 *
	 * @return object The source.
	 */
	private static function source(int $id, array $config, string $application='opencatalogi'): object {
		return new class($id, $config, $application) {
			/**
			 * Constructor.
			 *
			 * @param int                  $id          The id.
			 * @param array<string, mixed> $config      The config.
			 * @param string               $application The owner.
			 */
			public function __construct(private int $id, private array $config, private string $application) {
			}//end __construct()

			/**
			 * The id.
			 *
			 * @return int
			 */
			public function getId(): int {
				return $this->id;
			}//end getId()

			/**
			 * The title.
			 *
			 * @return string
			 */
			public function getTitle(): string {
				return 'Feed ' . $this->id;
			}//end getTitle()

			/**
			 * The config.
			 *
			 * @return array<string, mixed>
			 */
			public function getConfig(): array {
				return $this->config;
			}//end getConfig()

			/**
			 * The owner.
			 *
			 * @return string
			 */
			public function getApplication(): string {
				return $this->application;
			}//end getApplication()
		};
	}//end source()

	/**
	 * A latest sync record.
	 *
	 * @param string    $status     Its status.
	 * @param string    $objectUuid The publication it names.
	 * @param bool|null $tombstoned Whether the item left its source.
	 *
	 * @return object The record.
	 */
	private static function record(string $status, string $objectUuid, ?bool $tombstoned=null): object {
		return new class($status, $objectUuid, $tombstoned) {
			/**
			 * Constructor.
			 *
			 * @param string    $status     The status.
			 * @param string    $objectUuid The publication.
			 * @param bool|null $tombstoned Whether tombstoned.
			 */
			public function __construct(private string $status, private string $objectUuid, private ?bool $tombstoned) {
			}//end __construct()

			/**
			 * The status.
			 *
			 * @return string
			 */
			public function getStatus(): string {
				return $this->status;
			}//end getStatus()

			/**
			 * The publication.
			 *
			 * @return string
			 */
			public function getObjectUuid(): string {
				return $this->objectUuid;
			}//end getObjectUuid()

			/**
			 * Whether tombstoned.
			 *
			 * @return bool|null
			 */
			public function getTombstoned(): ?bool {
				return $this->tombstoned;
			}//end getTombstoned()
		};
	}//end record()

	/**
	 * A harvested publication, created at the item's first import.
	 *
	 * @param string               $uuid    The publication.
	 * @param string               $created When it was created.
	 * @param array<string, mixed> $extra   Its other properties.
	 *
	 * @return void
	 */
	private function publication(string $uuid, string $created, array $extra=[]): void {
		$this->publications[$uuid] = array_merge(
			['title' => 'Dataset ' . $uuid, 'status' => 'draft', '@self' => ['id' => $uuid, 'created' => $created]],
			$extra
		);
	}//end publication()

	/**
	 * The reader over OpenRegister doubles of the source table, the record table and the object service.
	 *
	 * @return HarvestObligations The reader.
	 */
	private function reader(): HarvestObligations {
		$test       = $this;
		$sourceMap  = new class($test) {
			/**
			 * Constructor.
			 *
			 * @param HarvestObligationsListenerTest $test The test holding the sources.
			 */
			public function __construct(private HarvestObligationsListenerTest $test) {
			}//end __construct()

			/**
			 * The sources.
			 *
			 * @param int|null                  $limit   Unused.
			 * @param int|null                  $offset  Unused.
			 * @param array<string, mixed>|null $filters The filter on application.
			 *
			 * @return array<int, object>
			 */
			public function findAll(?int $limit=null, ?int $offset=null, ?array $filters=[]): array {
				return $this->test->sourcesFor(filters: (array) $filters);
			}//end findAll()
		};
		$recordMap  = new class($test) {
			/**
			 * Constructor.
			 *
			 * @param HarvestObligationsListenerTest $test The test holding the records.
			 */
			public function __construct(private HarvestObligationsListenerTest $test) {
			}//end __construct()

			/**
			 * The latest records of a source.
			 *
			 * @param int         $sourceId The source.
			 * @param string|null $status   Unused.
			 *
			 * @return array<int, object>
			 */
			public function findLatestBySource(int $sourceId, ?string $status=null): array {
				return $this->test->recordsOf(sourceId: $sourceId);
			}//end findLatestBySource()
		};
		$objects    = new class($test) {
			/**
			 * Constructor.
			 *
			 * @param HarvestObligationsListenerTest $test The test holding the publications.
			 */
			public function __construct(private HarvestObligationsListenerTest $test) {
			}//end __construct()

			/**
			 * One publication.
			 *
			 * @param int|string $id            The uuid.
			 * @param mixed      $options       Unused.
			 * @param bool       $_rbac         Unused.
			 * @param bool       $_multitenancy Unused.
			 *
			 * @return object|null
			 */
			public function find(int|string $id, mixed $options=null, bool $_rbac=true, bool $_multitenancy=true): ?object {
				return $this->test->objectOf(uuid: (string) $id);
			}//end find()
		};
		$services   = [
			'OCA\OpenRegister\Db\SourceMapper' => $sourceMap,
			'OCA\OpenRegister\Db\SyncRecordMapper' => $recordMap,
			'OCA\OpenRegister\Service\ObjectService' => $objects,
		];
		$container  = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(['openregister']);

		return new HarvestObligations(container: $container, appManager: $apps, states: new PublicationStateService());
	}//end reader()

	/**
	 * The sources matching the filter, as OpenRegister's mapper answers.
	 *
	 * @param array<string, mixed> $filters The filters.
	 *
	 * @return array<int, object>
	 */
	public function sourcesFor(array $filters): array {
		$this->assertSame(expected: ['application' => 'opencatalogi'], actual: $filters);
		return $this->sources;
	}//end sourcesFor()

	/**
	 * A source's latest records.
	 *
	 * @param int $sourceId The source.
	 *
	 * @return array<int, object>
	 *
	 * @throws RuntimeException When the test makes the read fail.
	 */
	public function recordsOf(int $sourceId): array {
		if ($this->recordsFail === true) {
			throw new RuntimeException('database gone');
		}

		return ($this->records[$sourceId] ?? []);
	}//end recordsOf()

	/**
	 * A publication as OpenRegister's object.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return object|null
	 */
	public function objectOf(string $uuid): ?object {
		if (in_array($uuid, $this->unreadable, true) === true) {
			throw new RuntimeException('object store gone');
		}

		if (isset($this->publications[$uuid]) === false) {
			return null;
		}

		return new class($this->publications[$uuid]) {
			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $json The object.
			 */
			public function __construct(private array $json) {
			}//end __construct()

			/**
			 * The object.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->json;
			}//end jsonSerialize()
		};
	}//end objectOf()

	/**
	 * Ask the listener as the overview does, on the real event.
	 *
	 * @param string $appId The source asked.
	 *
	 * @return array<int, array<string, mixed>>|null What it answered.
	 */
	private function ask(string $appId='harvest'): ?array {
		$event = new ObligationsRequestedEvent(appId: $appId);
		(new HarvestObligationsListener(obligations: $this->reader()))->handle($event);

		return $event->getObligations();
	}//end ask()

	/**
	 * A draft first imported 20 days ago on a feed with a 14-day term is late.
	 *
	 * @return void
	 */
	public function testAnUnpublishedRecordPastItsTermIsLate(): void {
		$this->sources    = [self::source(id: 3, config: ['sourceUrl' => 'https://data.example.nl', 'publishWithinDays' => 14])];
		$this->records[3] = [self::record(status: 'imported', objectUuid: 'pub-late')];
		$this->publication(uuid: 'pub-late', created: '2026-11-08T12:00:00+00:00');

		$answer = $this->ask();

		$this->assertSame(
			expected: [[
				'title' => 'Dataset pub-late',
				'reference' => 'pub-late',
				'category' => '',
				'dueDate' => '2026-11-22T12:00:00+00:00',
				'publishedAt' => '',
			]],
			actual: $answer
		);
		$state = (new ObligationOverviewService())->stateOf(obligation: $answer[0], now: new DateTimeImmutable(self::NOW));
		$this->assertSame(expected: 'late', actual: $state);
	}//end testAnUnpublishedRecordPastItsTermIsLate()

	/**
	 * An item that left its source, a record without a publication, a failed
	 * record and another app's source are no obligations.
	 *
	 * @return void
	 */
	public function testATombstonedRecordIsNoObligation(): void {
		$this->sources    = [
			self::source(id: 3, config: ['publishWithinDays' => 14]),
			self::source(id: 4, config: ['publishWithinDays' => 14], application: 'integriq'),
		];
		$this->records[3] = [
			self::record(status: 'imported', objectUuid: 'pub-gone-upstream', tombstoned: true),
			self::record(status: 'import_error', objectUuid: 'pub-error'),
			self::record(status: 'imported', objectUuid: ''),
			self::record(status: 'imported', objectUuid: 'pub-deleted-here'),
			self::record(status: 'unchanged', objectUuid: 'pub-kept'),
		];
		$this->records[4] = [self::record(status: 'imported', objectUuid: 'pub-other-app')];
		$this->publication(uuid: 'pub-gone-upstream', created: '2026-11-01T00:00:00+00:00');
		$this->publication(uuid: 'pub-error', created: '2026-11-01T00:00:00+00:00');
		$this->publication(uuid: 'pub-kept', created: '2026-11-01T00:00:00+00:00');
		$this->publication(uuid: 'pub-other-app', created: '2026-11-01T00:00:00+00:00');

		$answer = $this->ask();

		$this->assertSame(expected: ['pub-kept'], actual: array_column($answer, 'reference'));
	}//end testATombstonedRecordIsNoObligation()

	/**
	 * Without a term on the feed the due date is unknown.
	 *
	 * @return void
	 */
	public function testWithoutATermTheDueDateIsUnknown(): void {
		$this->sources    = [
			self::source(id: 3, config: []),
			self::source(id: 5, config: ['publishWithinDays' => 'soon']),
		];
		$this->records[3] = [self::record(status: 'conflict', objectUuid: 'pub-a')];
		$this->records[5] = [self::record(status: 'shadowed', objectUuid: 'pub-b')];
		$this->publication(uuid: 'pub-a', created: '2026-11-01T00:00:00+00:00');
		$this->publication(uuid: 'pub-b', created: '2026-11-01T00:00:00+00:00');

		$answer = $this->ask();

		$this->assertSame(expected: ['', ''], actual: array_column($answer, 'dueDate'));
		$state = (new ObligationOverviewService())->stateOf(obligation: $answer[0], now: new DateTimeImmutable(self::NOW));
		$this->assertSame(expected: 'unknown', actual: $state);
	}//end testWithoutATermTheDueDateIsUnknown()

	/**
	 * A harvested publication that is public is a met obligation, with its publication date.
	 *
	 * @return void
	 */
	public function testAPublicHarvestedPublicationIsPublished(): void {
		$this->sources    = [self::source(id: 3, config: ['publishWithinDays' => 14])];
		$this->records[3] = [self::record(status: 'imported', objectUuid: 'pub-public')];
		$this->publication(
			uuid: 'pub-public',
			created: '2026-11-01T00:00:00+00:00',
			extra: ['status' => 'published', 'publicationDate' => '2026-11-05T09:00:00+00:00', 'wooCategory' => 'infocat008']
		);

		$answer = $this->ask();

		$this->assertSame(expected: '2026-11-05T09:00:00+00:00', actual: $answer[0]['publishedAt']);
		$this->assertSame(expected: 'infocat008', actual: $answer[0]['category']);
		$state = (new ObligationOverviewService())->stateOf(obligation: $answer[0], now: new DateTimeImmutable(self::NOW));
		$this->assertSame(expected: 'published', actual: $state);
	}//end testAPublicHarvestedPublicationIsPublished()

	/**
	 * Without OpenRegister the harvest source cannot be read, and says why.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterTheSourceIsUnread(): void {
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(['files']);
		$reader = new HarvestObligations(
			container: $this->createMock(originalClassName: ContainerInterface::class),
			appManager: $apps,
			states: new PublicationStateService()
		);

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'The harvest sources could not be read: OpenRegister is not installed.');
		$reader->read();
	}//end testWithoutOpenRegisterTheSourceIsUnread()

	/**
	 * The listener answers only for the harvest source, and a source whose
	 * records cannot be read fails the whole answer with the reason.
	 *
	 * @return void
	 */
	public function testOnlyTheHarvestSourceIsAnsweredAndAFailedReadIsRaised(): void {
		$this->sources = [self::source(id: 3, config: [])];

		$this->assertNull(actual: $this->ask(appId: 'dossiq'));
		$this->assertSame(expected: [], actual: $this->ask());

		$this->recordsFail = true;
		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'The sync records of harvest feed Feed 3 could not be read: database gone');
		$this->ask();
	}//end testOnlyTheHarvestSourceIsAnsweredAndAFailedReadIsRaised()

	/**
	 * The term and the due date are read strictly.
	 *
	 * @return void
	 */
	public function testTheTermAndTheDueDateAreReadStrictly(): void {
		$this->assertSame(expected: 7, actual: HarvestObligations::publishWithinDays(config: ['publishWithinDays' => '7']));
		$this->assertNull(actual: HarvestObligations::publishWithinDays(config: ['publishWithinDays' => 0]));
		$this->assertNull(actual: HarvestObligations::publishWithinDays(config: null));
		$this->assertSame(expected: '', actual: HarvestObligations::dueDate(created: 'not a date', days: 3));
		$this->assertSame(expected: '', actual: HarvestObligations::dueDate(created: null, days: 3));
	}//end testTheTermAndTheDueDateAreReadStrictly()

	/**
	 * A publication whose read fails is left out; the others are still answered.
	 *
	 * @return void
	 */
	public function testAPublicationThatCannotBeReadIsLeftOut(): void {
		$this->sources    = [self::source(id: 3, config: ['publishWithinDays' => 14])];
		$this->records[3] = [
			self::record(status: 'imported', objectUuid: 'pub-unreadable'),
			self::record(status: 'imported', objectUuid: 'pub-kept'),
		];
		$this->publication(uuid: 'pub-unreadable', created: '2026-11-01T00:00:00+00:00');
		$this->publication(uuid: 'pub-kept', created: '2026-11-01T00:00:00+00:00');
		$this->unreadable = ['pub-unreadable'];

		$this->assertSame(expected: ['pub-kept'], actual: array_column($this->ask(), 'reference'));
	}//end testAPublicationThatCannotBeReadIsLeftOut()
}//end class
