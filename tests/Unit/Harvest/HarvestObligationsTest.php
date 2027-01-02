<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Harvest;

use DateTimeImmutable;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Harvest\HarvestObligations;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Unit tests for the publication obligations a harvest feed brings.
 *
 * @covers \OCA\OpenCatalogi\Harvest\HarvestObligations
 * @uses   \OCA\OpenCatalogi\Service\Harvest\SourceLister
 */
class HarvestObligationsTest extends TestCase {

	/**
	 * A configured number of days is read, anything else is none.
	 *
	 * @return void
	 */
	public function testPublishWithinDaysReadsAPositiveWholeNumber(): void {
		$this->assertSame(14, HarvestObligations::publishWithinDays(['publishWithinDays' => 14]));
		$this->assertSame(14, HarvestObligations::publishWithinDays(['publishWithinDays' => '14']));
		$this->assertNull(HarvestObligations::publishWithinDays(['publishWithinDays' => 0]));
		$this->assertNull(HarvestObligations::publishWithinDays(['publishWithinDays' => 'soon']));
		$this->assertNull(HarvestObligations::publishWithinDays([]));
		$this->assertNull(HarvestObligations::publishWithinDays('not an array'));
	}

	/**
	 * The due date is the creation moment plus the days, and empty when either is missing.
	 *
	 * @return void
	 */
	public function testDueDateAddsTheDaysToTheCreationMoment(): void {
		$this->assertSame('2026-12-15T10:00:00+00:00', HarvestObligations::dueDate('2026-12-01T10:00:00+00:00', 14));
		$this->assertSame('', HarvestObligations::dueDate('2026-12-01T10:00:00+00:00', null));
		$this->assertSame('', HarvestObligations::dueDate(null, 14));
		$this->assertSame('', HarvestObligations::dueDate('   ', 14));
		$this->assertSame('', HarvestObligations::dueDate('not a moment', 14));
	}

	/**
	 * Only live, non-tombstoned records with an object uuid count.
	 *
	 * @return void
	 */
	public function testCountsOnlyLiveRecordsWithAnObject(): void {
		$this->assertTrue(HarvestObligations::counts($this->record('imported', false, 'u1')));
		$this->assertTrue(HarvestObligations::counts($this->record('shadowed', null, 'u1')));
		$this->assertFalse(HarvestObligations::counts($this->record('failed', false, 'u1')));
		$this->assertFalse(HarvestObligations::counts($this->record('imported', true, 'u1')));
		$this->assertFalse(HarvestObligations::counts($this->record('imported', false, '  ')));
		$this->assertFalse(HarvestObligations::counts('not a record'));
	}

	/**
	 * An obligation carries the publication's title, reference, category and due date.
	 *
	 * @return void
	 */
	public function testObligationOfAPublicPublication(): void {
		$obligations = $this->obligations(PublicationStateServiceInterface::STATE_PUBLIC);

		$result = $obligations->obligation(
			[
				'title' => 'Besluit',
				'@self' => ['id' => 'ref-1', 'created' => '2026-12-01T10:00:00+00:00'],
				'wooCategory' => 'Besluiten',
				'publicationDate' => '2026-12-05',
			],
			14,
			new DateTimeImmutable('2026-12-29')
		);

		$this->assertSame(
			[
				'title' => 'Besluit',
				'reference' => 'ref-1',
				'category' => 'Besluiten',
				'dueDate' => '2026-12-15T10:00:00+00:00',
				'publishedAt' => '2026-12-05',
			],
			$result
		);
	}

	/**
	 * A publication that is not public yet has no published date, and falls back to its name and id.
	 *
	 * @return void
	 */
	public function testObligationOfAPublicationThatIsNotPublic(): void {
		$obligations = $this->obligations('concept');

		$result = $obligations->obligation(
			['id' => 'plain-id', '@self' => ['name' => 'Named'], 'publicationDate' => '2026-12-05'],
			null,
			new DateTimeImmutable('2026-12-29')
		);

		$this->assertSame('Named', $result['title']);
		$this->assertSame('plain-id', $result['reference']);
		$this->assertSame('', $result['dueDate']);
		$this->assertSame('', $result['publishedAt']);
	}

	/**
	 * Reading refuses when OpenRegister is not installed.
	 *
	 * @return void
	 */
	public function testReadRefusesWithoutOpenRegister(): void {
		$obligations = $this->obligations('concept', installed: []);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The harvest sources could not be read: OpenRegister is not installed.');

		$obligations->read();
	}

	/**
	 * Reading walks the sources of the app, their counted records and their publications.
	 *
	 * @return void
	 */
	public function testReadListsAnObligationPerCountedRecord(): void {
		$sourceMapper = new class {

			/**
			 * Two sources, one of another application.
			 *
			 * @param mixed $a Unused.
			 * @param mixed $b Unused.
			 * @param array $filters Unused.
			 *
			 * @return array
			 */
			public function findAll($a, $b, array $filters): array {
				return [
					new class {

						/**
						 * @return string
						 */
						public function getApplication(): string {
							return 'opencatalogi';
						}

						/**
						 * @return array
						 */
						public function getConfig(): array {
							return ['publishWithinDays' => 10];
						}

						/**
						 * @return int
						 */
						public function getId(): int {
							return 3;
						}
					},
					new class {

						/**
						 * @return string
						 */
						public function getApplication(): string {
							return 'other';
						}
					},
					'not an object',
				];
			}
		};
		$recordMapper = new class($this->record('imported', false, 'uuid-1'), $this->record('failed', false, 'uuid-2')) {

			/**
			 * @param object $one A counted record.
			 * @param object $two A record that does not count.
			 */
			public function __construct(private object $one, private object $two) {
			}

			/**
			 * @param int $sourceId The source.
			 *
			 * @return array
			 */
			public function findLatestBySource(int $sourceId): array {
				return ($sourceId === 3) ? [$this->one, $this->two] : [];
			}
		};
		$objectService = new class {

			/**
			 * @param string $id The uuid.
			 * @param bool $_rbac Unused.
			 * @param bool $_multitenancy Unused.
			 *
			 * @return object
			 */
			public function find(string $id, bool $_rbac, bool $_multitenancy): object {
				return new class($id) implements \JsonSerializable {

					/**
					 * @param string $id The uuid.
					 */
					public function __construct(private string $id) {
					}

					/**
					 * @return array
					 */
					public function jsonSerialize(): array {
						return ['title' => 'Found ' . $this->id, '@self' => ['id' => $this->id, 'created' => '2026-12-01T00:00:00+00:00']];
					}
				};
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				['OCA\OpenRegister\Db\SourceMapper', $sourceMapper],
				['OCA\OpenRegister\Db\SyncRecordMapper', $recordMapper],
				['OCA\OpenRegister\Service\ObjectService', $objectService],
			]
		);
		$obligations = $this->obligations('concept', container: $container);

		$result = $obligations->read(new DateTimeImmutable('2026-12-29'));

		$this->assertCount(1, $result);
		$this->assertSame('Found uuid-1', $result[0]['title']);
		$this->assertSame('uuid-1', $result[0]['reference']);
		$this->assertSame('2026-12-11T00:00:00+00:00', $result[0]['dueDate']);
	}

	/**
	 * On the OpenRegister that has findList and no findAll the sources are still read.
	 *
	 * @return void
	 */
	public function testReadListsTheSourcesThroughFindListOnTheCurrentOpenRegister(): void {
		$sourceMapper = new class {

			/**
			 * The listing the mapper was asked for.
			 *
			 * @var \OCA\OpenRegister\Kernel\Contracts\ListQuery|null
			 */
			public $query = null;

			/**
			 * One source of this app and one of another.
			 *
			 * @param \OCA\OpenRegister\Kernel\Contracts\ListQuery $query The listing.
			 *
			 * @return array
			 */
			public function findList(\OCA\OpenRegister\Kernel\Contracts\ListQuery $query): array {
				$this->query = $query;
				return [
					new class {

						/**
						 * @return string
						 */
						public function getApplication(): string {
							return 'opencatalogi';
						}

						/**
						 * @return array
						 */
						public function getConfig(): array {
							return [];
						}

						/**
						 * @return int
						 */
						public function getId(): int {
							return 3;
						}
					},
					new class {

						/**
						 * @return string
						 */
						public function getApplication(): string {
							return 'other';
						}
					},
				];
			}
		};
		$recordMapper = new class {

			/**
			 * @param int $sourceId The source.
			 *
			 * @return array
			 */
			public function findLatestBySource(int $sourceId): array {
				return [];
			}
		};
		$container    = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				['OCA\OpenRegister\Db\SourceMapper', $sourceMapper],
				['OCA\OpenRegister\Db\SyncRecordMapper', $recordMapper],
			]
		);
		$obligations = $this->obligations('concept', container: $container);

		$result = $obligations->read(new DateTimeImmutable('2026-12-29'));

		$this->assertSame([], $result);
		$this->assertSame(['application' => 'opencatalogi'], $sourceMapper->query->filters);
		$this->assertTrue($sourceMapper->query->isUnbounded());
	}

	/**
	 * Build the obligations over a state service that answers one state.
	 *
	 * @param string          $state     The state every publication is in.
	 * @param array           $installed The installed apps.
	 * @param ContainerInterface|null $container The container, or a mock that has nothing.
	 *
	 * @return HarvestObligations
	 */
	private function obligations(string $state, array $installed=['openregister'], ?ContainerInterface $container=null): HarvestObligations {
		$states = $this->createMock(PublicationStateServiceInterface::class);
		$states->method('stateOf')->willReturn($state);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn($installed);

		return new HarvestObligations($container ?? $this->createMock(ContainerInterface::class), $apps, $states);
	}

	/**
	 * A sync record as the mapper hands it out.
	 *
	 * @param string    $status    The record status.
	 * @param bool|null $tombstone Whether it is tombstoned.
	 * @param string    $uuid      The object uuid.
	 *
	 * @return object
	 */
	private function record(string $status, ?bool $tombstone, string $uuid): object {
		return new class($status, $tombstone, $uuid) {

			/**
			 * @param string    $status    The status.
			 * @param bool|null $tombstone Tombstoned or not.
			 * @param string    $uuid      The object uuid.
			 */
			public function __construct(private string $status, private ?bool $tombstone, private string $uuid) {
			}

			/**
			 * @return string
			 */
			public function getStatus(): string {
				return $this->status;
			}

			/**
			 * @return bool|null
			 */
			public function getTombstoned(): ?bool {
				return $this->tombstone;
			}

			/**
			 * @return string
			 */
			public function getObjectUuid(): string {
				return $this->uuid;
			}
		};
	}
}
