<?php

/**
 * Unit tests for HarvestFeedFlow.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Harvest
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Harvest;

use OCA\OpenCatalogi\Service\Harvest\HarvestFeedFlow;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A feed's flow status: its schedule, its next firing and its latest run with the summary it emitted.
 *
 * @covers \OCA\OpenCatalogi\Service\Harvest\HarvestFeedFlow
 */
final class HarvestFeedFlowTest extends TestCase {

	private const FLOW_SERVICE = 'OCA\OpenRegister\Service\Flow\FlowService';

	private const FLOW_MAPPER = 'OCA\OpenRegister\Db\FlowMapper';

	private const FLOW_RUN_MAPPER = 'OCA\OpenRegister\Db\FlowRunMapper';

	/**
	 * @var OpenRegisterLookup&MockObject
	 */
	private $lookup;

	/**
	 * A fresh lookup for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->lookup = $this->createMock(OpenRegisterLookup::class);
	}//end setUp()

	/**
	 * Serve the given services by id; an absent service throws like an uninstalled OpenRegister.
	 *
	 * @param array<string, object> $services The services by id.
	 *
	 * @return HarvestFeedFlow
	 */
	private function flowWith(array $services): HarvestFeedFlow {
		$this->lookup->method('installedService')->willReturnCallback(
			static function (string $serviceId) use ($services): object {
				return $services[$serviceId] ?? throw new RuntimeException('OpenRegister is not installed.');
			}
		);

		return new HarvestFeedFlow($this->lookup);
	}//end flowWith()

	/**
	 * A source that names a flow.
	 *
	 * @param string $flowId The flow uuid, possibly padded.
	 *
	 * @return object
	 */
	private function source(string $flowId): object {
		return new class($flowId) {
			/**
			 * @param string $flowId The flow uuid.
			 */
			public function __construct(private string $flowId) {
			}//end __construct()

			/**
			 * @return string
			 */
			public function getFlowId(): string {
				return $this->flowId;
			}//end getFlowId()
		};
	}//end source()

	/**
	 * A flow entity.
	 *
	 * @param string    $cron    The cron expression.
	 * @param bool|null $enabled Whether it runs.
	 *
	 * @return object
	 */
	private function flow(string $cron, ?bool $enabled): object {
		return new class($cron, $enabled) {
			/**
			 * @param string    $cron    The cron expression.
			 * @param bool|null $enabled Whether it runs.
			 */
			public function __construct(private string $cron, private ?bool $enabled) {
			}//end __construct()

			/**
			 * @return string
			 */
			public function getCron(): string {
				return $this->cron;
			}//end getCron()

			/**
			 * @return bool|null
			 */
			public function getEnabled(): ?bool {
				return $this->enabled;
			}//end getEnabled()

			/**
			 * @return string
			 */
			public function getUuid(): string {
				return 'flow-1';
			}//end getUuid()

			/**
			 * @return int
			 */
			public function getRetentionDays(): int {
				return 7;
			}//end getRetentionDays()
		};
	}//end flow()

	/**
	 * A flow mapper that answers the given flow, or throws.
	 *
	 * @param object|null $flow The flow, null to throw.
	 *
	 * @return object
	 */
	private function flowMapper(?object $flow): object {
		return new class($flow) {
			/**
			 * @param object|null $flow The flow.
			 */
			public function __construct(private ?object $flow) {
			}//end __construct()

			/**
			 * @param string $uuid The flow uuid.
			 *
			 * @return object
			 */
			public function findByUuid(string $uuid): object {
				return $this->flow ?? throw new RuntimeException('no such flow');
			}//end findByUuid()
		};
	}//end flowMapper()

	/**
	 * A flow-run mapper whose latest run row carries the given JSON, and whose stored run carries the given items.
	 *
	 * @param array<string, mixed>|null $row    The latest run row, null for no run.
	 * @param array<int, mixed>         $stored The items of the stored run.
	 *
	 * @return object
	 */
	private function runMapper(?array $row, array $stored = []): object {
		return new class($row, $stored) {
			/**
			 * @param array<string, mixed>|null $row    The latest run row.
			 * @param array<int, mixed>         $stored The stored run's items.
			 */
			public function __construct(private ?array $row, private array $stored) {
			}//end __construct()

			/**
			 * @param array  $flowIds The flow uuids.
			 * @param object $viewer  Who reads.
			 *
			 * @return array<string, object>
			 */
			public function latestRunsByFlow(array $flowIds, object $viewer): array {
				if ($this->row === null) {
					return [];
				}

				return ['flow-1' => $this->entity(json: $this->row)];
			}//end latestRunsByFlow()

			/**
			 * @param string $uuid   The run uuid.
			 * @param object $viewer Who reads.
			 *
			 * @return object
			 */
			public function findByUuidVisibleTo(string $uuid, object $viewer): object {
				return $this->entity(json: ['uuid' => $uuid, 'items' => $this->stored]);
			}//end findByUuidVisibleTo()

			/**
			 * @param array<string, mixed> $json The JSON the entity serialises to.
			 *
			 * @return object
			 */
			private function entity(array $json): object {
				return new class($json) {
					/**
					 * @param array<string, mixed> $json The JSON.
					 */
					public function __construct(private array $json) {
					}//end __construct()

					/**
					 * @return array<string, mixed>
					 */
					public function jsonSerialize(): array {
						return $this->json;
					}//end jsonSerialize()
				};
			}//end entity()
		};
	}//end runMapper()

	/**
	 * Define OpenRegister's run viewer, which the unit environment does not load. Only called from tests that
	 * run in their own process, so no other test sees the class.
	 *
	 * @return void
	 */
	private function defineRunViewer(): void {
		if (class_exists('OCA\\OpenRegister\\Db\\FlowRunViewer') === false) {
			eval('namespace OCA\\OpenRegister\\Db; class FlowRunViewer { public function __construct(public ?string $user, public array $groups) {} }');
		}
	}//end defineRunViewer()

	/**
	 * A source without a flow id has no status.
	 *
	 * @return void
	 */
	public function testASourceWithoutAFlowHasNoStatus(): void {
		$flow = $this->flowWith([]);

		$empty = ['flow' => null, 'nextRun' => null, 'latestRun' => null];
		$this->assertSame($empty, $flow->statusOf(new \stdClass()));
		$this->assertSame($empty, $flow->statusOf($this->source('   ')));
	}//end testASourceWithoutAFlowHasNoStatus()

	/**
	 * A flow that is gone, or an OpenRegister that is not installed, leaves the status empty.
	 *
	 * @return void
	 */
	public function testAMissingFlowOrOpenRegisterLeavesTheStatusEmpty(): void {
		$empty = ['flow' => null, 'nextRun' => null, 'latestRun' => null];

		$this->assertSame($empty, $this->flowWith([self::FLOW_MAPPER => $this->flowMapper(null)])->statusOf($this->source('flow-1')));
	}//end testAMissingFlowOrOpenRegisterLeavesTheStatusEmpty()

	/**
	 * An enabled flow shows its schedule and a next firing; a run that never happened is null.
	 *
	 * @return void
	 */
	public function testAnEnabledFlowShowsItsScheduleAndNextRun(): void {
		$flow = $this->flowWith([
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: ' 0 * * * * ', enabled: true)),
			self::FLOW_RUN_MAPPER => $this->runMapper(null),
		]);

		$status = $flow->statusOf($this->source(' flow-1 '));

		$this->assertSame(['id' => 'flow-1', 'enabled' => true, 'cron' => '0 * * * *', 'retentionDays' => 7], $status['flow']);
		$this->assertNull($status['latestRun']);
		if (class_exists('Cron\CronExpression') === true) {
			$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:00:00[+-]\d{2}:\d{2}$/', (string)$status['nextRun']);
		}
	}//end testAnEnabledFlowShowsItsScheduleAndNextRun()

	/**
	 * A paused flow shows no next firing, an unset flag counts as running.
	 *
	 * @return void
	 */
	public function testAPausedFlowHasNoNextRun(): void {
		$paused = $this->flowWith([
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: '0 * * * *', enabled: false)),
			self::FLOW_RUN_MAPPER => $this->runMapper(null),
		])->statusOf($this->source('flow-1'));

		$this->assertFalse($paused['flow']['enabled']);
		$this->assertNull($paused['nextRun']);
	}//end testAPausedFlowHasNoNextRun()

	/**
	 * An unreadable cron expression gives no next firing but keeps the flow.
	 *
	 * @return void
	 */
	public function testAnUnreadableCronGivesNoNextRun(): void {
		$status = $this->flowWith([
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: 'not a cron', enabled: true)),
			self::FLOW_RUN_MAPPER => $this->runMapper(null),
		])->statusOf($this->source('flow-1'));

		$this->assertSame('not a cron', $status['flow']['cron']);
		$this->assertNull($status['nextRun']);
	}//end testAnUnreadableCronGivesNoNextRun()

	/**
	 * The latest run carries the summary of its first item, unwrapped from the json envelope.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function testTheLatestRunCarriesTheSummaryOfItsFirstItem(): void {
		$this->defineRunViewer();
		$row = ['uuid' => 'run-1', 'status' => 'success', 'created' => 'c', 'updated' => 'u', 'error' => null,
			'items' => [['json' => ['harvested' => 4], 'binary' => [], 'pairedItem' => 0]]];

		$status = $this->flowWith([
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: '', enabled: true)),
			self::FLOW_RUN_MAPPER => $this->runMapper($row),
		])->statusOf($this->source('flow-1'));

		$this->assertSame(
			['id' => 'run-1', 'status' => 'success', 'created' => 'c', 'updated' => 'u', 'error' => null, 'summary' => ['harvested' => 4]],
			$status['latestRun']
		);
		$this->assertNull($status['nextRun']);
	}//end testTheLatestRunCarriesTheSummaryOfItsFirstItem()

	/**
	 * A bare summary item is read as it is, and a run without items has no summary.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function testABareSummaryIsReadAsItIsAndNoItemsMeansNoSummary(): void {
		$this->defineRunViewer();
		$services = fn (array $items): array => [
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: '', enabled: true)),
			self::FLOW_RUN_MAPPER => $this->runMapper(['uuid' => 'run-2', 'status' => 'failed', 'error' => 'boom', 'items' => $items]),
		];

		$bare = $this->flowWith($services([['harvested' => 2]]))->statusOf($this->source('flow-1'));
		$this->assertSame(['harvested' => 2], $bare['latestRun']['summary']);
		$this->assertSame('boom', $bare['latestRun']['error']);
	}//end testABareSummaryIsReadAsItIsAndNoItemsMeansNoSummary()

	/**
	 * A run row without items reads the stored run for them, as the viewer.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function testARowWithoutItemsReadsTheStoredRun(): void {
		$this->defineRunViewer();
		$status = $this->flowWith([
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: '', enabled: true)),
			self::FLOW_RUN_MAPPER => $this->runMapper(['uuid' => 'run-3', 'status' => 'success'], [['json' => ['harvested' => 9]]]),
		])->statusOf($this->source('flow-1'));

		$this->assertSame(['harvested' => 9], $status['latestRun']['summary']);
	}//end testARowWithoutItemsReadsTheStoredRun()

	/**
	 * A run without a uuid cannot be read further and has no summary.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function testARunWithoutAUuidHasNoSummary(): void {
		$this->defineRunViewer();
		$status = $this->flowWith([
			self::FLOW_MAPPER => $this->flowMapper($this->flow(cron: '', enabled: true)),
			self::FLOW_RUN_MAPPER => $this->runMapper(['status' => 'success']),
		])->statusOf($this->source('flow-1'));

		$this->assertNull($status['latestRun']['id']);
		$this->assertNull($status['latestRun']['summary']);
	}//end testARunWithoutAUuidHasNoSummary()

	/**
	 * Keeping runs saves the retention days on the feed's flow.
	 *
	 * @return void
	 */
	public function testKeepRunsSavesTheRetentionOnTheFlow(): void {
		$service = new class {
			/**
			 * @var list<array{0: array<string, mixed>, 1: string}>
			 */
			public array $saved = [];

			/**
			 * @param array<string, mixed> $data The fields to save.
			 * @param string               $id   The flow uuid.
			 *
			 * @return void
			 */
			public function save(array $data, string $id): void {
				$this->saved[] = [$data, $id];
			}//end save()
		};

		$this->flowWith([self::FLOW_SERVICE => $service])->keepRuns($this->source(' flow-1 '));

		$this->assertSame([[['retentionDays' => HarvestFeedFlow::RUN_RETENTION_DAYS], 'flow-1']], $service->saved);
		$this->assertSame(30, HarvestFeedFlow::RUN_RETENTION_DAYS);
	}//end testKeepRunsSavesTheRetentionOnTheFlow()

	/**
	 * A source without a flow saves nothing, and a refused save does not fail the feed's save.
	 *
	 * @return void
	 */
	public function testKeepRunsSkipsAFlowlessSourceAndSwallowsARefusal(): void {
		$refusing = new class {
			/**
			 * @param array<string, mixed> $data The fields to save.
			 * @param string               $id   The flow uuid.
			 *
			 * @return void
			 */
			public function save(array $data, string $id): void {
				throw new RuntimeException('another administrator owns this flow');
			}//end save()
		};
		$flow = $this->flowWith([self::FLOW_SERVICE => $refusing]);

		$flow->keepRuns(new \stdClass());
		$flow->keepRuns($this->source('flow-1'));

		$this->addToAssertionCount(1);
	}//end testKeepRunsSkipsAFlowlessSourceAndSwallowsARefusal()
}//end class
