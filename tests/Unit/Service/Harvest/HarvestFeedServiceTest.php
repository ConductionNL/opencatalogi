<?php

/**
 * Tests for the harvest feeds: OpenRegister sources owned by OpenCatalogi.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Harvest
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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-a-harvest-feed-is-an-openregister-source-owned-by-opencatalogi-req-hfi-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Harvest;

use OCA\OpenCatalogi\Service\Harvest\HarvestFeedCatalogues;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedFields;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedRefused;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedService;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenRegister\Service\Sync\SourceRefused;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The service is admin only, lists this app's sources, targets the catalogue
 * and writes the draft-only and provenance fields on every save.
 */
class HarvestFeedServiceTest extends TestCase {

	/**
	 * The catalogue the feeds land in.
	 */
	private const CATALOG = 'c0ffee00-0000-4000-8000-000000000001';

	/**
	 * OpenRegister's source writer, recording each write.
	 *
	 * @var object
	 */
	private object $sources;

	/**
	 * OpenRegister's source table.
	 *
	 * @var object
	 */
	private object $mapper;

	/**
	 * OpenRegister's register table.
	 *
	 * @var object
	 */
	private object $registers;

	/**
	 * OpenRegister's flow service, recording each save.
	 *
	 * @var object
	 */
	private object $flows;

	/**
	 * OpenRegister's flow table.
	 *
	 * @var object
	 */
	private object $flowMapper;

	/**
	 * OpenRegister's flow-run table.
	 *
	 * @var object
	 */
	private object $runMapper;

	/**
	 * The catalogues the object service answers with.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $catalogs = [];

	/**
	 * How often the catalogues were searched.
	 *
	 * @var integer
	 */
	private int $catalogSearches = 0;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->catalogs = [
			['id' => self::CATALOG, 'title' => 'Open data', 'registers' => [5], 'schemas' => [12]],
		];
		$this->sources   = new class {

			/**
			 * The writes.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $writes = [];

			/**
			 * The refusal the next write throws, if any.
			 *
			 * @var \Throwable|null
			 */
			public ?\Throwable $refusal = null;

			/**
			 * The flow id the stored source answers with, if any.
			 *
			 * @var string|null
			 */
			public ?string $flowId = null;

			/**
			 * Create.
			 *
			 * @param array<string, mixed> $data The fields.
			 *
			 * @return object
			 */
			public function create(array $data): object {
				return $this->record(write: ['create', $data]);
			}//end create()

			/**
			 * Update.
			 *
			 * @param int                  $id   The id.
			 * @param array<string, mixed> $data The fields.
			 *
			 * @return object
			 */
			public function update(int $id, array $data): object {
				return $this->record(write: ['update', $data, $id]);
			}//end update()

			/**
			 * Delete.
			 *
			 * @param int $id The id.
			 *
			 * @return object
			 */
			public function delete(int $id): object {
				return $this->record(write: ['delete', [], $id]);
			}//end delete()

			/**
			 * Record a write and answer with its fields.
			 *
			 * @param array<int, mixed> $write The write.
			 *
			 * @return object
			 */
			private function record(array $write): object {
				if ($this->refusal !== null) {
					throw $this->refusal;
				}

				$this->writes[] = $write;
				return new class($write[1], $this->flowId) {
					/**
					 * Constructor.
					 *
					 * @param array<string, mixed> $data   The fields.
					 * @param string|null          $flowId The source's flow.
					 */
					public function __construct(private array $data, private ?string $flowId) {
					}//end __construct()

					/**
					 * The flow, answered by __call as on OpenRegister's Source Entity.
					 *
					 * @param string       $name      The method.
					 * @param array<mixed> $arguments Its arguments.
					 *
					 * @return mixed
					 */
					public function __call(string $name, array $arguments): mixed {
						if ($name === 'getFlowId') {
							return $this->flowId;
						}

						return null;
					}//end __call()

					/**
					 * The fields.
					 *
					 * @return array<string, mixed>
					 */
					public function jsonSerialize(): array {
						return $this->data;
					}//end jsonSerialize()
				};
			}//end record()
		};
		$this->mapper    = new class {

			/**
			 * The stored sources.
			 *
			 * @var array<int, object>
			 */
			public array $stored = [];

			/**
			 * The filters the list was asked with.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $filters = null;

			/**
			 * All sources.
			 *
			 * @param int|null                  $limit   The limit.
			 * @param int|null                  $offset  The offset.
			 * @param array<string, mixed>|null $filters The filters.
			 *
			 * @return array<int, object>
			 */
			public function findAll(?int $limit=null, ?int $offset=null, ?array $filters=[]): array {
				$this->filters = $filters;
				return array_values($this->stored);
			}//end findAll()

			/**
			 * One source.
			 *
			 * @param int $id The id.
			 *
			 * @return object
			 */
			public function find(int $id): object {
				if (isset($this->stored[$id]) === false) {
					throw new RuntimeException('Source not found');
				}

				return $this->stored[$id];
			}//end find()
		};
		$this->registers = new class {

			/**
			 * The schemas per register.
			 *
			 * @var array<int, array<int, int>>
			 */
			public array $schemas = [];

			/**
			 * One register.
			 *
			 * @param int $id The id.
			 *
			 * @return object
			 */
			public function find(int $id): object {
				$schemas = ($this->schemas[$id] ?? []);
				return new class($schemas) {
					/**
					 * Constructor.
					 *
					 * @param array<int, int> $schemas The schemas.
					 */
					public function __construct(private array $schemas) {
					}//end __construct()

					/**
					 * The schemas.
					 *
					 * @return array<int, int>
					 */
					public function getSchemas(): array {
						return $this->schemas;
					}//end getSchemas()
				};
			}//end find()
		};
		$this->flows      = new class {

			/**
			 * The saves, as [data, uuid].
			 *
			 * @var array<int, array{0: array<string, mixed>, 1: string|null}>
			 */
			public array $saves = [];

			/**
			 * The refusal the next save throws, if any.
			 *
			 * @var \Throwable|null
			 */
			public ?\Throwable $refusal = null;

			/**
			 * Save a flow.
			 *
			 * @param array<string, mixed> $data The fields.
			 * @param string|null          $uuid The flow.
			 *
			 * @return object
			 */
			public function save(array $data, ?string $uuid=null): object {
				if ($this->refusal !== null) {
					throw $this->refusal;
				}

				$this->saves[] = [$data, $uuid];
				return new \stdClass();
			}//end save()
		};
		$this->flowMapper = new class {

			/**
			 * The stored flows by uuid.
			 *
			 * @var array<string, object>
			 */
			public array $stored = [];

			/**
			 * One flow.
			 *
			 * @param string $uuid The uuid.
			 *
			 * @return object
			 */
			public function findByUuid(string $uuid): object {
				if (isset($this->stored[$uuid]) === false) {
					throw new RuntimeException('No such flow');
				}

				return $this->stored[$uuid];
			}//end findByUuid()
		};
		$this->runMapper  = new class {

			/**
			 * The newest run per flow, serialised.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $latest = [];

			/**
			 * The viewers asked with.
			 *
			 * @var array<int, object>
			 */
			public array $viewers = [];

			/**
			 * Whether the newest runs cannot be read.
			 *
			 * @var bool
			 */
			public bool $latestFails = false;

			/**
			 * Whether the summary rows keep their items.
			 *
			 * @var bool
			 */
			public bool $rowsKeepItems = false;

			/**
			 * What reading one run answers instead of the stored run: 'throw', 'nothing' or 'scalar items'.
			 *
			 * @var string|null
			 */
			public ?string $findAnswers = null;

			/**
			 * The newest run of each flow.
			 *
			 * @param array<int, string> $flowIds The flows.
			 * @param object             $viewer  Who reads.
			 *
			 * @return array<int, object>
			 */
			public function latestRunsByFlow(array $flowIds, object $viewer): array {
				$this->viewers[] = $viewer;
				if ($this->latestFails === true) {
					throw new \RuntimeException('flow runs unreadable');
				}

				$runs = [];
				foreach ($flowIds as $flowId) {
					if (isset($this->latest[$flowId]) === true) {
						// Like OpenRegister's mapper: summary rows, without items.
						$row = $this->latest[$flowId];
						if ($this->rowsKeepItems === false) {
							unset($row['items']);
						}

						$runs[] = new class($row) {
							/**
							 * Constructor.
							 *
							 * @param array<string, mixed> $json The run.
							 */
							public function __construct(private array $json) {
							}//end __construct()

							/**
							 * The run.
							 *
							 * @return array<string, mixed>
							 */
							public function jsonSerialize(): array {
								return $this->json;
							}//end jsonSerialize()
						};
					}
				}

				return $runs;
			}//end latestRunsByFlow()

			/**
			 * One run, with its items.
			 *
			 * @param string $uuid   The run.
			 * @param object $viewer Who reads.
			 *
			 * @return object|null
			 */
			public function findByUuidVisibleTo(string $uuid, object $viewer): ?object {
				$this->viewers[] = $viewer;
				if ($this->findAnswers === 'throw') {
					throw new \RuntimeException('run unreadable');
				}

				if ($this->findAnswers === 'nothing') {
					return null;
				}

				if ($this->findAnswers === 'scalar items') {
					return new class {
						/**
						 * A run whose items are not a list.
						 *
						 * @return array<string, mixed>
						 */
						public function jsonSerialize(): array {
							return ['items' => 'none'];
						}//end jsonSerialize()
					};
				}

				foreach ($this->latest as $json) {
					if (($json['uuid'] ?? null) === $uuid) {
						return new class($json) {
							/**
							 * Constructor.
							 *
							 * @param array<string, mixed> $json The run.
							 */
							public function __construct(private array $json) {
							}//end __construct()

							/**
							 * The run.
							 *
							 * @return array<string, mixed>
							 */
							public function jsonSerialize(): array {
								return $this->json;
							}//end jsonSerialize()
						};
					}
				}

				return null;
			}//end findByUuidVisibleTo()
		};

	}//end setUp()

	/**
	 * A stored source double.
	 *
	 * @param string               $application The owning app.
	 * @param array<string, mixed> $config      Its config.
	 * @param string|null          $schema      Its target schema.
	 * @param string|null          $flowId      Its flow.
	 *
	 * @return object
	 */
	private static function storedSource(string $application, array $config=[], ?string $schema='12', ?string $flowId=null): object {
		return new class($application, $config, $schema, $flowId) {
			/**
			 * Constructor.
			 *
			 * @param string               $application The owning app.
			 * @param array<string, mixed> $config      Its config.
			 * @param string|null          $schema      Its target schema.
			 * @param string|null          $flowId      Its flow.
			 */
			public function __construct(private string $application, private array $config, private ?string $schema, private ?string $flowId) {
			}//end __construct()

			/**
			 * The flow.
			 *
			 * @return string|null
			 */
			public function getFlowId(): ?string {
				return $this->flowId;
			}//end getFlowId()

			/**
			 * The owning app.
			 *
			 * @return string
			 */
			public function getApplication(): string {
				return $this->application;
			}//end getApplication()

			/**
			 * The config.
			 *
			 * @return array<string, mixed>
			 */
			public function getConfig(): array {
				return $this->config;
			}//end getConfig()

			/**
			 * The target schema.
			 *
			 * @return string|null
			 */
			public function getTargetSchema(): ?string {
				return $this->schema;
			}//end getTargetSchema()

			/**
			 * The serialised source.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['application' => $this->application];
			}//end jsonSerialize()
		};

	}//end storedSource()

	/**
	 * The service, as an administrator or not.
	 *
	 * @param bool $admin Whether the caller is an administrator.
	 *
	 * @return HarvestFeedService
	 */
	private function service(bool $admin=true): HarvestFeedService {
		$lookup = $this->createMock(originalClassName: OpenRegisterLookup::class);
		$lookup->method('installedService')->willReturnCallback(
			fn (string $serviceId, string $unavailable): object => match ($serviceId) {
				'OCA\OpenRegister\Service\Sync\SourceService' => $this->sources,
				'OCA\OpenRegister\Db\SourceMapper' => $this->mapper,
				'OCA\OpenRegister\Db\RegisterMapper' => $this->registers,
				'OCA\OpenRegister\Service\Flow\FlowService' => $this->flows,
				'OCA\OpenRegister\Db\FlowMapper' => $this->flowMapper,
				'OCA\OpenRegister\Db\FlowRunMapper' => $this->runMapper,
			}
		);
		$objects = new class($this) {
			/**
			 * Constructor.
			 *
			 * @param HarvestFeedServiceTest $test The test, holding the catalogues.
			 */
			public function __construct(private HarvestFeedServiceTest $test) {
			}//end __construct()

			/**
			 * The catalogues.
			 *
			 * @param array<string, mixed> $query         The query.
			 * @param bool                 $_rbac         RBAC.
			 * @param bool                 $_multitenancy Multitenancy.
			 *
			 * @return array{results: array<int, array<string, mixed>>}
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac=true, bool $_multitenancy=true): array {
				return ['results' => $this->test->searchCatalogs(query: $query)];
			}//end searchObjectsPaginated()
		};
		$lookup->method('installedObjectService')->willReturn($objects);

		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => match ($key) {
				'catalog_register' => '1',
				'catalog_schema' => '2',
				default => $default,
			}
		);

		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);

		return new HarvestFeedService(
			openRegister: $lookup,
			catalogues: new HarvestFeedCatalogues(config: $config, openRegister: $lookup),
			session: $session,
			groups: $groups
		);

	}//end service()

	/**
	 * The catalogue search, answered from the fixture catalogues.
	 *
	 * @param array<string, mixed> $query The query.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function searchCatalogs(array $query): array {
		$this->assertSame(expected: ['register' => '1', 'schema' => '2'], actual: $query['@self']);
		$this->catalogSearches++;
		return $this->catalogs;

	}//end searchCatalogs()

	/**
	 * A valid new feed.
	 *
	 * @param array<string, mixed> $extra Fields to add or override.
	 *
	 * @return array<string, mixed>
	 */
	private static function feed(array $extra=[]): array {
		return array_merge(
			[
				'title' => 'Open data Zuiddrecht',
				'config' => ['sourceUrl' => 'https://data.example.nl/catalog.jsonld', 'targetCatalog' => self::CATALOG],
				'targetSchema' => '12',
				'mappingId' => 3,
				'schedule' => '15 3 * * *',
				'runAs' => 'harvest-bot',
			],
			$extra
		);

	}//end feed()

	/**
	 * The refusal a call throws.
	 *
	 * @param callable $call The call.
	 *
	 * @return HarvestFeedRefused
	 */
	private function refusalOf(callable $call): HarvestFeedRefused {
		try {
			$call();
		} catch (HarvestFeedRefused $e) {
			return $e;
		}

		$this->fail(message: 'Expected a refusal');

	}//end refusalOf()

	/**
	 * A valid feed is written through the source service, targeted at the catalogue.
	 *
	 * @return void
	 */
	public function testAValidFeedIsSaved(): void {
		$stored = $this->service()->create(data: self::feed());

		$this->assertCount(expectedCount: 1, haystack: $this->sources->writes);
		$this->assertSame(expected: 'create', actual: $this->sources->writes[0][0]);
		$this->assertSame(expected: 'opencatalogi', actual: $stored['application']);
		$this->assertSame(expected: '5', actual: $stored['targetRegister']);
		$this->assertSame(expected: '12', actual: $stored['targetSchema']);
		$this->assertSame(expected: 'harvest-bot', actual: $stored['runAs']);
		$this->assertSame(expected: 'manual', actual: $stored['conflictStrategy']);
		$this->assertTrue(condition: $stored['syncEnabled']);

	}//end testAValidFeedIsSaved()

	/**
	 * A schema outside the catalogue is refused, naming it, and nothing is saved.
	 *
	 * @return void
	 */
	public function testASchemaOutsideTheCatalogueIsRefused(): void {
		$refusal = $this->refusalOf(call: fn () => $this->service()->create(data: self::feed(extra: ['targetSchema' => '13'])));

		$this->assertSame(expected: 422, actual: $refusal->status);
		$this->assertSame(expected: 'targetSchema', actual: $refusal->field);
		$this->assertStringContainsString(needle: '13', haystack: $refusal->getMessage());
		$this->assertStringContainsString(needle: '"Open data"', haystack: $refusal->getMessage());
		$this->assertSame(expected: [], actual: $this->sources->writes);

	}//end testASchemaOutsideTheCatalogueIsRefused()

	/**
	 * A catalogue that does not exist is refused on the catalogue field.
	 *
	 * @return void
	 */
	public function testAnUnknownCatalogueIsRefused(): void {
		$feed    = self::feed(extra: ['config' => ['sourceUrl' => 'https://x.example/c', 'targetCatalog' => 'missing']]);
		$refusal = $this->refusalOf(call: fn () => $this->service()->create(data: $feed));

		$this->assertSame(expected: 'targetCatalog', actual: $refusal->field);
		$this->assertSame(expected: [], actual: $this->sources->writes);

	}//end testAnUnknownCatalogueIsRefused()

	/**
	 * A feed without catalogue or schema says which is missing.
	 *
	 * @return void
	 */
	public function testAFeedNeedsACatalogueAndASchema(): void {
		$withoutCatalog = self::feed(extra: ['config' => ['sourceUrl' => 'https://x.example/c']]);
		$noCatalog      = $this->refusalOf(call: fn () => $this->service()->create(data: $withoutCatalog));
		$noSchema  = $this->refusalOf(call: fn () => $this->service()->create(data: self::feed(extra: ['targetSchema' => ''])));

		$this->assertSame(expected: 'targetCatalog', actual: $noCatalog->field);
		$this->assertSame(expected: 'targetSchema', actual: $noSchema->field);

	}//end testAFeedNeedsACatalogueAndASchema()

	/**
	 * With several registers the one holding the schema is the target.
	 *
	 * @return void
	 */
	public function testOfSeveralRegistersTheOneHoldingTheSchemaIsTheTarget(): void {
		$this->catalogs[0]['registers'] = [5, 7];
		$this->registers->schemas       = [5 => [11], 7 => [12, 14]];

		$stored = $this->service()->create(data: self::feed());

		$this->assertSame(expected: '7', actual: $stored['targetRegister']);

		$this->registers->schemas = [5 => [11], 7 => [14]];
		$refusal = $this->refusalOf(call: fn () => $this->service()->create(data: self::feed()));
		$this->assertSame(expected: 'targetSchema', actual: $refusal->field);

	}//end testOfSeveralRegistersTheOneHoldingTheSchemaIsTheTarget()

	/**
	 * Every save writes the draft-only and provenance fields, whatever the request says.
	 *
	 * @return void
	 */
	public function testEveryFeedProtectsThePublicationFields(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi', config: self::feed()['config']);
		$forged = [
			'application' => 'elsewhere',
			'protectedFields' => [],
			'provenance' => ['externalIdProperty' => 'title'],
			'identityProperty' => 'title',
			'deleteStrategy' => 'hard-delete',
		];

		$created = $this->service()->create(data: self::feed(extra: $forged));
		$updated = $this->service()->update(id: 4, data: $forged);

		$this->assertSame(expected: 'opencatalogi.dcat-jsonld', actual: $created['type']);
		foreach ([$created, $updated] as $stored) {
			$this->assertSame(expected: 'opencatalogi', actual: $stored['application']);
			$this->assertSame(expected: ['publicationDate', 'depublicationDate', 'status'], actual: $stored['protectedFields']);
			$this->assertSame(expected: ['externalIdProperty' => 'source', 'sourceProperty' => 'derivedFrom'], actual: $stored['provenance']);
			$this->assertSame(expected: 'source', actual: $stored['identityProperty']);
			$this->assertSame(expected: 'flag', actual: $stored['deleteStrategy']);
		}

	}//end testEveryFeedProtectsThePublicationFields()

	/**
	 * OpenRegister's refusal of a schedule without an account is shown on Run as.
	 *
	 * @return void
	 */
	public function testARunAsRefusalIsShownOnTheField(): void {
		if (class_exists(SourceRefused::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s SourceRefused is not next to the app.');
		}

		$this->sources->refusal = new SourceRefused(field: 'runAs', message: 'A scheduled harvest needs an account to act as.');

		$refusal = $this->refusalOf(call: fn () => $this->service()->create(data: self::feed(extra: ['runAs' => ''])));

		$this->assertSame(expected: 422, actual: $refusal->status);
		$this->assertSame(expected: 'runAs', actual: $refusal->field);
		$this->assertSame(expected: ['error' => 'A scheduled harvest needs an account to act as.', 'field' => 'runAs'], actual: $refusal->jsonSerialize());

	}//end testARunAsRefusalIsShownOnTheField()

	/**
	 * Switch off saves syncEnabled false and leaves the target alone.
	 *
	 * @return void
	 */
	public function testSwitchOffSavesSyncDisabled(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');

		$stored = $this->service()->update(id: 4, data: ['syncEnabled' => false]);

		$this->assertSame(expected: ['update'], actual: [$this->sources->writes[0][0]]);
		$this->assertSame(expected: 4, actual: $this->sources->writes[0][2]);
		$this->assertFalse(condition: $stored['syncEnabled']);
		$this->assertArrayNotHasKey(key: 'targetSchema', array: $stored);
		$this->assertSame(expected: 0, actual: $this->catalogSearches);

	}//end testSwitchOffSavesSyncDisabled()

	/**
	 * A new source on update targets the catalogue again, keeping the stored schema.
	 *
	 * @return void
	 */
	public function testANewSourceOnUpdateIsTargetedAgain(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi', config: self::feed()['config'], schema: '12');

		$stored = $this->service()->update(
			id: 4,
			data: ['config' => ['sourceSlug' => 'data-overheid', 'targetCatalog' => self::CATALOG]]
		);

		$this->assertSame(expected: '12', actual: $stored['targetSchema']);
		$this->assertSame(expected: '5', actual: $stored['targetRegister']);
		$this->assertSame(expected: 1, actual: $this->catalogSearches);

	}//end testANewSourceOnUpdateIsTargetedAgain()

	/**
	 * A new schema alone on update targets the catalogue again with that schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 */
	public function testANewSchemaAloneOnUpdateIsTargetedAgain(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi', config: self::feed()['config'], schema: '99');

		$stored = $this->service()->update(id: 4, data: ['targetSchema' => '12']);

		$this->assertSame(expected: '12', actual: $stored['targetSchema']);
		$this->assertSame(expected: '5', actual: $stored['targetRegister']);
		$this->assertSame(expected: 1, actual: $this->catalogSearches);

	}//end testANewSchemaAloneOnUpdateIsTargetedAgain()

	/**
	 * A non-administrator reads and writes nothing.
	 *
	 * @return void
	 */
	public function testANonAdminIsRefused(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');
		$service = $this->service(admin: false);

		foreach ([
			fn () => $service->list(),
			fn () => $service->create(data: self::feed()),
			fn () => $service->update(id: 4, data: ['syncEnabled' => false]),
			fn () => $service->delete(id: 4),
		] as $call) {
			$this->assertSame(expected: 403, actual: $this->refusalOf(call: $call)->status);
		}

		$this->assertNull(actual: $this->mapper->filters);
		$this->assertSame(expected: [], actual: $this->sources->writes);

	}//end testANonAdminIsRefused()

	/**
	 * The list holds only this app's sources.
	 *
	 * @return void
	 */
	public function testTheListHoldsOnlyThisAppsSources(): void {
		$this->mapper->stored = [
			1 => self::storedSource(application: 'opencatalogi'),
			2 => self::storedSource(application: 'pipelinq'),
		];

		$feeds = $this->service()->list();

		$this->assertSame(expected: ['opencatalogi'], actual: array_column($feeds, 'application'));
		$this->assertSame(expected: 'manual-review', actual: $feeds[0]['conflictPolicy']);
		$this->assertSame(expected: ['application' => 'opencatalogi'], actual: $this->mapper->filters);

	}//end testTheListHoldsOnlyThisAppsSources()

	/**
	 * On the OpenRegister that has findList and no findAll the list still reads this app's sources.
	 *
	 * @return void
	 */
	public function testTheListReadsThroughFindListOnTheCurrentOpenRegister(): void {
		$sources      = [
			self::storedSource(application: 'opencatalogi'),
			self::storedSource(application: 'pipelinq'),
		];
		$this->mapper = new class($sources) {

			/**
			 * The listing the mapper was asked for.
			 *
			 * @var \OCA\OpenRegister\Kernel\Contracts\ListQuery|null
			 */
			public $query = null;

			/**
			 * Constructor.
			 *
			 * @param array<int, object> $sources The sources to list.
			 */
			public function __construct(private array $sources) {
			}//end __construct()

			/**
			 * The listed sources: one of this app, one of another.
			 *
			 * @param \OCA\OpenRegister\Kernel\Contracts\ListQuery $query The listing.
			 *
			 * @return array<int, object>
			 */
			public function findList(\OCA\OpenRegister\Kernel\Contracts\ListQuery $query): array {
				$this->query = $query;
				return $this->sources;
			}//end findList()
		};

		$feeds = $this->service()->list();

		$this->assertSame(expected: ['opencatalogi'], actual: array_column($feeds, 'application'));
		$this->assertSame(expected: ['application' => 'opencatalogi'], actual: $this->mapper->query->filters);
		$this->assertTrue(condition: $this->mapper->query->isUnbounded());

	}//end testTheListReadsThroughFindListOnTheCurrentOpenRegister()

	/**
	 * Another app's source, or none, is not a feed.
	 *
	 * @return void
	 */
	public function testAnotherAppsSourceIsNotFound(): void {
		$this->mapper->stored[2] = self::storedSource(application: 'pipelinq');

		$other   = $this->refusalOf(call: fn () => $this->service()->update(id: 2, data: ['syncEnabled' => false]));
		$missing = $this->refusalOf(call: fn () => $this->service()->delete(id: 9));

		$this->assertSame(expected: 404, actual: $other->status);
		$this->assertSame(expected: 404, actual: $missing->status);
		$this->assertSame(expected: [], actual: $this->sources->writes);

	}//end testAnotherAppsSourceIsNotFound()

	/**
	 * Delete removes the source through the source service.
	 *
	 * @return void
	 */
	public function testDeleteRemovesTheSource(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');

		$this->service()->delete(id: 4);

		$this->assertSame(expected: [['delete', [], 4]], actual: $this->sources->writes);

	}//end testDeleteRemovesTheSource()

	/**
	 * A stored flow double.
	 *
	 * @param string $uuid    The uuid.
	 * @param string $cron    The cron expression.
	 * @param bool   $enabled Whether it runs.
	 *
	 * @return object
	 */
	private static function storedFlow(string $uuid, string $cron, bool $enabled=true): object {
		return new class($uuid, $cron, $enabled) {
			/**
			 * Constructor.
			 *
			 * @param string $uuid    The uuid.
			 * @param string $cron    The cron.
			 * @param bool   $enabled Whether it runs.
			 */
			public function __construct(private string $uuid, private string $cron, private bool $enabled) {
			}//end __construct()

			/**
			 * The uuid.
			 *
			 * @return string
			 */
			public function getUuid(): string {
				return $this->uuid;
			}//end getUuid()

			/**
			 * The cron.
			 *
			 * @return string
			 */
			public function getCron(): string {
				return $this->cron;
			}//end getCron()

			/**
			 * Whether it runs.
			 *
			 * @return bool
			 */
			public function getEnabled(): bool {
				return $this->enabled;
			}//end getEnabled()

			/**
			 * The retention.
			 *
			 * @return int
			 */
			public function getRetentionDays(): int {
				return 30;
			}//end getRetentionDays()
		};

	}//end storedFlow()

	/**
	 * Every save of a scheduled feed keeps its flow's runs thirty days; a feed without a flow writes no flow.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-3.1
	 */
	public function testTheFlowKeepsRunsThirtyDays(): void {
		$this->service()->create(data: self::feed(extra: ['schedule' => '']));
		$this->assertSame(expected: [], actual: $this->flows->saves);

		$this->sources->flowId   = 'flow-7';
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');
		$this->service()->create(data: self::feed());
		$this->service()->update(id: 4, data: ['schedule' => '0 4 * * *']);

		$this->assertSame(
			expected: [[['retentionDays' => 30], 'flow-7'], [['retentionDays' => 30], 'flow-7']],
			actual: $this->flows->saves
		);

		// A refused flow write leaves the stored feed as OpenRegister saved it.
		$this->flows->refusal = new RuntimeException('No such flow');
		$stored = $this->service()->update(id: 4, data: ['syncEnabled' => false]);
		$this->assertFalse(condition: $stored['syncEnabled']);

	}//end testTheFlowKeepsRunsThirtyDays()

	/**
	 * The status combines the feed, its flow, the next firing and the latest run's summary.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function testTheStatusCombinesFeedFlowNextRunAndLatestSummary(): void {
		$this->mapper->stored[4]            = self::storedSource(application: 'opencatalogi', flowId: 'flow-7');
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *');
		$summary                            = ['status' => 'partial', 'created' => 2, 'errors' => 1, 'complete' => false];
		$this->runMapper->latest['flow-7']  = [
			'uuid' => 'run-1',
			'status' => 'completed',
			'created' => '2026-11-28T03:15:00+00:00',
			'updated' => '2026-11-28T03:15:09+00:00',
			'items' => [$summary],
		];

		$status = $this->service()->status(id: 4);

		$this->assertSame(expected: ['application' => 'opencatalogi'], actual: $status['feed']);
		$this->assertSame(expected: ['id' => 'flow-7', 'enabled' => true, 'cron' => '15 3 * * *', 'retentionDays' => 30], actual: $status['flow']);
		$this->assertSame(expected: 'run-1', actual: $status['latestRun']['id']);
		$this->assertSame(expected: ['2026-11-28T03:15:00+00:00', '2026-11-28T03:15:09+00:00'], actual: [$status['latestRun']['created'], $status['latestRun']['updated']]);
		$this->assertSame(expected: $summary, actual: $status['latestRun']['summary']);
		if (class_exists('Cron\CronExpression') === true) {
			$this->assertNotNull(actual: $status['nextRun']);
			$next = new \DateTimeImmutable($status['nextRun']);
			$this->assertSame(expected: '03:15', actual: $next->format('H:i'));
			$this->assertGreaterThan(expected: time(), actual: $next->getTimestamp());
		}

		$this->assertNull(actual: $this->runMapper->viewers[0]->requesterUid);

	}//end testTheStatusCombinesFeedFlowNextRunAndLatestSummary()

	/**
	 * A stored source whose getters are answered by __call, as on a Nextcloud
	 * Entity such as OpenRegister's Source.
	 *
	 * @param string $flowId Its flow.
	 *
	 * @return object
	 */
	private static function entitySource(string $flowId): object {
		return new class($flowId) {
			/**
			 * Constructor.
			 *
			 * @param string $flowId Its flow.
			 */
			public function __construct(private string $flowId) {
			}//end __construct()

			/**
			 * The magic getters of an Entity.
			 *
			 * @param string       $name      The method.
			 * @param array<mixed> $arguments Its arguments.
			 *
			 * @return mixed
			 */
			public function __call(string $name, array $arguments): mixed {
				return match ($name) {
					'getFlowId' => $this->flowId,
					'getApplication' => 'opencatalogi',
					'getConfig' => [],
					'getTargetSchema' => '12',
					default => null,
				};
			}//end __call()

			/**
			 * The serialised source.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['application' => 'opencatalogi'];
			}//end jsonSerialize()
		};

	}//end entitySource()

	/**
	 * A source whose flow id is a magic Entity getter still shows its flow,
	 * next run and latest run, and still has its runs kept thirty days.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-3.1
	 */
	public function testAnEntitySourceShowsItsFlow(): void {
		$this->mapper->stored[4]            = self::entitySource(flowId: 'flow-7');
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *');
		$this->runMapper->latest['flow-7']  = ['uuid' => 'run-1', 'status' => 'completed', 'items' => [['status' => 'partial']]];

		$status = $this->service()->status(id: 4);

		$this->assertSame(expected: 'flow-7', actual: $status['flow']['id']);
		$this->assertSame(expected: 'run-1', actual: $status['latestRun']['id']);

		$this->sources->flowId = 'flow-7';
		$this->service()->update(id: 4, data: ['schedule' => '15 3 * * *']);
		$this->assertContains(needle: [['retentionDays' => 30], 'flow-7'], haystack: $this->flows->saves);

	}//end testAnEntitySourceShowsItsFlow()

	/**
	 * The latest run's summary is read from OpenRegister's item envelope
	 * ({json, binary, pairedItem}) as well as from a bare item.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function testTheLatestSummaryIsReadFromTheItemEnvelope(): void {
		$summary                            = ['status' => 'partial', 'created' => 2, 'errors' => 1, 'complete' => false];
		$this->mapper->stored[4]            = self::storedSource(application: 'opencatalogi', flowId: 'flow-7');
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *');
		$this->runMapper->latest['flow-7']  = [
			'uuid' => 'run-1',
			'status' => 'stopped',
			'items' => [['json' => $summary, 'binary' => [], 'pairedItem' => ['item' => 0]]],
		];

		$this->assertSame(expected: $summary, actual: $this->service()->status(id: 4)['latestRun']['summary']);

	}//end testTheLatestSummaryIsReadFromTheItemEnvelope()

	/**
	 * A feed without a flow, a switched-off flow and a flow that never ran answer what they have.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function testTheStatusOfAFeedWithoutRunsOrFlow(): void {
		$this->mapper->stored[3]            = self::storedSource(application: 'opencatalogi');
		$this->mapper->stored[4]            = self::storedSource(application: 'opencatalogi', flowId: 'flow-off');
		$this->mapper->stored[5]            = self::storedSource(application: 'opencatalogi', flowId: 'flow-gone');
		$this->flowMapper->stored['flow-off'] = self::storedFlow(uuid: 'flow-off', cron: '15 3 * * *', enabled: false);
		$this->runMapper->latest['flow-off']  = ['uuid' => 'run-2', 'status' => 'failed', 'items' => []];

		$noFlow = $this->service()->status(id: 3);
		$this->assertSame(expected: ['feed' => ['application' => 'opencatalogi'], 'flow' => null, 'nextRun' => null, 'latestRun' => null], actual: $noFlow);

		$off = $this->service()->status(id: 4);
		$this->assertFalse(condition: $off['flow']['enabled']);
		$this->assertNull(actual: $off['nextRun']);
		$this->assertSame(expected: 'failed', actual: $off['latestRun']['status']);
		$this->assertNull(actual: $off['latestRun']['summary']);

		$this->assertNull(actual: $this->service()->status(id: 5)['flow']);

	}//end testTheStatusOfAFeedWithoutRunsOrFlow()

	/**
	 * A run OpenRegister stopped because another run held the source's lock
	 * answers its reason, so the card can show it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
	 */
	public function testTheStatusCarriesTheReasonARunStopped(): void {
		$this->mapper->stored[4]            = self::storedSource(application: 'opencatalogi', flowId: 'flow-7');
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *');
		$this->runMapper->latest['flow-7']  = ['uuid' => 'run-3', 'status' => 'stopped', 'error' => 'already-running', 'items' => []];

		$status = $this->service()->status(id: 4);

		$this->assertSame(expected: 'stopped', actual: $status['latestRun']['status']);
		$this->assertSame(expected: 'already-running', actual: $status['latestRun']['error']);

	}//end testTheStatusCarriesTheReasonARunStopped()

	/**
	 * A non-administrator, another app's source and a missing source get no status.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function testTheStatusIsRefusedOutsideTheAdminsOwnFeeds(): void {
		$this->mapper->stored[2] = self::storedSource(application: 'pipelinq');
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');

		$this->assertSame(expected: 403, actual: $this->refusalOf(call: fn () => $this->service(admin: false)->status(id: 4))->status);
		$this->assertSame(expected: 404, actual: $this->refusalOf(call: fn () => $this->service()->status(id: 2))->status);
		$this->assertSame(expected: 404, actual: $this->refusalOf(call: fn () => $this->service()->status(id: 9))->status);

	}//end testTheStatusIsRefusedOutsideTheAdminsOwnFeeds()

	/**
	 * Every type this app registers gets the draft-only settings, on create and on update.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function testEveryTypeGetsTheDraftOnlySettings(): void {
		$types = HarvestFeedFields::types();
		$this->assertContains(needle: 'opencatalogi.dcat-jsonld', haystack: $types);
		$this->assertContains(needle: 'opencatalogi.wordpress-rest', haystack: $types);
		$this->assertContains(needle: 'opencatalogi.website-sitemap', haystack: $types);

		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');
		foreach ($types as $type) {
			$created = $this->service()->create(data: self::feed(extra: ['type' => $type]));
			$updated = $this->service()->update(id: 4, data: ['type' => $type]);

			foreach ([$created, $updated] as $stored) {
				$this->assertSame(expected: $type, actual: $stored['type']);
				$this->assertSame(expected: ['publicationDate', 'depublicationDate', 'status'], actual: $stored['protectedFields'], message: $type);
				$this->assertSame(expected: ['externalIdProperty' => 'source', 'sourceProperty' => 'derivedFrom'], actual: $stored['provenance'], message: $type);
				$this->assertSame(expected: 'source', actual: $stored['identityProperty'], message: $type);
				$this->assertSame(expected: 'flag', actual: $stored['deleteStrategy'], message: $type);
			}

			$this->assertSame(expected: 'manual', actual: $created['conflictStrategy'], message: $type);
		}

	}//end testEveryTypeGetsTheDraftOnlySettings()

	/**
	 * A feed without a type runs the DCAT catalogue fetcher; an update without one keeps the stored type.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function testTheTypeDefaultsOnCreateAndIsKeptOnUpdate(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');

		$this->assertSame(expected: 'opencatalogi.dcat-jsonld', actual: $this->service()->create(data: self::feed())['type']);
		$this->assertArrayNotHasKey(key: 'type', array: $this->service()->update(id: 4, data: ['syncEnabled' => false]));

	}//end testTheTypeDefaultsOnCreateAndIsKeptOnUpdate()

	/**
	 * A type that is not this app's is refused on the type field, and nothing is saved.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function testAnotherTypeIsRefused(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');

		foreach ([
			fn () => $this->service()->create(data: self::feed(extra: ['type' => 'rest-api'])),
			fn () => $this->service()->update(id: 4, data: ['type' => ['opencatalogi.ckan-api']]),
		] as $call) {
			$refusal = $this->refusalOf(call: $call);
			$this->assertSame(expected: 422, actual: $refusal->status);
			$this->assertSame(expected: 'type', actual: $refusal->field);
		}

		$this->assertSame(expected: [], actual: $this->sources->writes);

	}//end testAnotherTypeIsRefused()

	/**
	 * A new feed stores its policy's strategy and its overrides' table; without either it asks a person.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
	 */
	public function testTheFeedsPolicyAndOverridesAreStored(): void {
		$plain = $this->service()->create(data: self::feed());
		$this->assertSame(expected: 'manual', actual: $plain['conflictStrategy']);
		$this->assertArrayNotHasKey(key: 'conflictRules', array: $plain);

		$overrides = ['local-edited' => 'reject-on-conflict', 'pre-existing-claim' => 'default'];
		$chosen    = $this->service()->create(data: self::feed(extra: ['conflictPolicy' => 'overlay', 'conflictOverrides' => $overrides]));
		$this->assertSame(expected: 'source-wins', actual: $chosen['conflictStrategy']);
		$this->assertSame(expected: 'FIRST', actual: $chosen['conflictRules']['hitPolicy']);
		$this->assertSame(
			expected: [['id' => 'local-edited', 'inputEntries' => ['"local-edited"'], 'outputEntries' => ['reject']]],
			actual: $chosen['conflictRules']['rules']
		);
		$this->assertSame(expected: 'overlay', actual: $chosen['conflictPolicy']);
		$this->assertSame(expected: 'reject-on-conflict', actual: $chosen['conflictOverrides']['local-edited']);

	}//end testTheFeedsPolicyAndOverridesAreStored()

	/**
	 * A change writes the strategy only when it names a policy, and the table only when it sends overrides.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
	 */
	public function testAChangeWritesOnlyThePolicyPartsItNames(): void {
		$this->mapper->stored[4] = self::storedSource(application: 'opencatalogi');

		$switchOff = $this->service()->update(id: 4, data: ['syncEnabled' => false]);
		$this->assertArrayNotHasKey(key: 'conflictStrategy', array: $switchOff);
		$this->assertArrayNotHasKey(key: 'conflictRules', array: $switchOff);

		$policy = $this->service()->update(id: 4, data: ['conflictPolicy' => 'shadow-local']);
		$this->assertSame(expected: 'local-wins', actual: $policy['conflictStrategy']);
		$this->assertArrayNotHasKey(key: 'conflictRules', array: $policy);

		$cleared = $this->service()->update(id: 4, data: ['conflictOverrides' => ['local-edited' => 'default']]);
		$this->assertArrayHasKey(key: 'conflictRules', array: $cleared);
		$this->assertNull(actual: $cleared['conflictRules']);

	}//end testAChangeWritesOnlyThePolicyPartsItNames()

	/**
	 * Saving overrides keeps a hand-written conflict table the form does not manage, read from a
	 * source whose getConflictRules() is answered by __call, as on OpenRegister's Source Entity.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
	 */
	public function testOverridesKeepAForeignTableOnAnEntitySource(): void {
		$foreign = [
			'hitPolicy' => 'FIRST',
			'inputs' => [['name' => 'field', 'type' => 'string']],
			'outputs' => [['name' => 'strategy', 'type' => 'string']],
			'rules' => [['id' => 'title', 'inputEntries' => ['"title"'], 'outputEntries' => ['local-wins']]],
		];
		$this->mapper->stored[4] = new class($foreign) {
			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $rules The stored conflict table.
			 */
			public function __construct(private array $rules) {
			}//end __construct()

			/**
			 * The magic getters of an Entity.
			 *
			 * @param string       $name      The method.
			 * @param array<mixed> $arguments Its arguments.
			 *
			 * @return mixed
			 */
			public function __call(string $name, array $arguments): mixed {
				return match ($name) {
					'getApplication' => 'opencatalogi',
					'getConfig' => [],
					'getTargetSchema' => '12',
					'getConflictRules' => $this->rules,
					default => null,
				};
			}//end __call()

			/**
			 * The serialised source.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['application' => 'opencatalogi'];
			}//end jsonSerialize()
		};

		$saved = $this->service()->update(id: 4, data: ['conflictOverrides' => ['local-edited' => 'overlay']]);

		$this->assertSame(expected: $foreign, actual: $saved['conflictRules']);

	}//end testOverridesKeepAForeignTableOnAnEntitySource()

	/**
	 * A policy or override the form does not offer is refused on its field, and nothing is saved.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
	 */
	public function testAnUnknownPolicyOrOverrideIsRefusedOnItsField(): void {
		$cases = [
			'conflictPolicy' => ['conflictPolicy' => 'newest-wins'],
			'conflictOverrides' => ['conflictOverrides' => ['local-deleted' => 'overlay']],
		];
		foreach ($cases as $field => $extra) {
			$refusal = $this->refusalOf(call: fn () => $this->service()->create(data: self::feed(extra: $extra)));
			$this->assertSame(expected: 422, actual: $refusal->status);
			$this->assertSame(expected: $field, actual: $refusal->field);
		}

		$merge     = self::feed(extra: ['conflictOverrides' => ['local-edited' => 'merge']]);
		$badChoice = $this->refusalOf(call: fn () => $this->service()->create(data: $merge));
		$this->assertSame(expected: 'conflictOverrides', actual: $badChoice->field);
		$this->assertSame(expected: [], actual: $this->sources->writes);

	}//end testAnUnknownPolicyOrOverrideIsRefusedOnItsField()

	/**
	 * With a cron reader loaded the next firing is its next run date in ATOM form,
	 * and an expression the reader refuses has no next run. Runs in its own process
	 * because it defines the reader class.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function testTheNextRunComesFromTheCronReader(): void {
		eval(
			'namespace Cron; class CronExpression {
				public function __construct(private string $expression) {
					if ($expression === "not a cron") { throw new \\InvalidArgumentException("bad cron"); }
				}
				public function getNextRunDate(\\DateTimeInterface $now): \\DateTimeImmutable {
					return new \\DateTimeImmutable("2026-12-11T03:15:00+00:00");
				}
			}'
		);
		$flows = new \OCA\OpenCatalogi\Service\Harvest\HarvestFeedFlow(openRegister: $this->lookup());
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *');
		$this->flowMapper->stored['flow-8'] = self::storedFlow(uuid: 'flow-8', cron: 'not a cron');

		$this->assertSame(
			expected: '2026-12-11T03:15:00+00:00',
			actual: $flows->statusOf(source: self::storedSource(application: 'opencatalogi', flowId: 'flow-7'))['nextRun']
		);
		$this->assertNull(actual: $flows->statusOf(source: self::storedSource(application: 'opencatalogi', flowId: 'flow-8'))['nextRun']);
	}//end testTheNextRunComesFromTheCronReader()

	/**
	 * The flow part of the status when the source names no flow getter, the runs
	 * cannot be read, or the flow never ran.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function testTheFlowStatusOfAnUnreadableOrEmptyRunHistoryIsEmpty(): void {
		$flows = new \OCA\OpenCatalogi\Service\Harvest\HarvestFeedFlow(openRegister: $this->lookup());
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *', enabled: false);

		$this->assertSame(expected: ['flow' => null, 'nextRun' => null, 'latestRun' => null], actual: $flows->statusOf(source: new \stdClass()));

		$neverRan = $flows->statusOf(source: self::storedSource(application: 'opencatalogi', flowId: 'flow-7'));
		$this->assertSame(expected: 'flow-7', actual: $neverRan['flow']['id']);
		$this->assertNull(actual: $neverRan['latestRun']);

		$this->runMapper->latest['flow-7'] = ['uuid' => 'run-1', 'status' => 'completed'];
		$this->runMapper->latestFails      = true;
		$this->assertNull(actual: $flows->statusOf(source: self::storedSource(application: 'opencatalogi', flowId: 'flow-7'))['latestRun']);

	}//end testTheFlowStatusOfAnUnreadableOrEmptyRunHistoryIsEmpty()

	/**
	 * The latest summary is taken from the row's own items when it carries them,
	 * and is absent when the run itself has no uuid, cannot be read, is gone or
	 * holds no item list.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	public function testTheLatestSummaryOfARunWithoutReadableItemsIsEmpty(): void {
		$flows  = new \OCA\OpenCatalogi\Service\Harvest\HarvestFeedFlow(openRegister: $this->lookup());
		$source = self::storedSource(application: 'opencatalogi', flowId: 'flow-7');
		$this->flowMapper->stored['flow-7'] = self::storedFlow(uuid: 'flow-7', cron: '15 3 * * *', enabled: false);

		$this->runMapper->rowsKeepItems    = true;
		$this->runMapper->latest['flow-7'] = ['uuid' => 'run-1', 'status' => 'completed', 'items' => [['status' => 'partial']]];
		$this->runMapper->findAnswers      = 'throw';
		$this->assertSame(expected: ['status' => 'partial'], actual: $flows->statusOf(source: $source)['latestRun']['summary']);

		$this->runMapper->rowsKeepItems    = false;
		$this->runMapper->latest['flow-7'] = ['uuid' => '', 'status' => 'completed', 'items' => [['status' => 'partial']]];
		$this->runMapper->viewers          = [];
		$this->assertNull(actual: $flows->statusOf(source: $source)['latestRun']['summary']);
		$this->assertCount(expectedCount: 1, haystack: $this->runMapper->viewers, message: 'A run without uuid is not read again.');

		$this->runMapper->latest['flow-7'] = ['uuid' => 'run-1', 'status' => 'completed', 'items' => [['status' => 'partial']]];
		foreach (['throw', 'nothing', 'scalar items'] as $answer) {
			$this->runMapper->findAnswers = $answer;
			$status = $flows->statusOf(source: $source);
			$this->assertSame(expected: 'run-1', actual: $status['latestRun']['id'], message: $answer);
			$this->assertNull(actual: $status['latestRun']['summary'], message: $answer);
		}

	}//end testTheLatestSummaryOfARunWithoutReadableItemsIsEmpty()

	/**
	 * OpenRegister's services as the flow part reads them.
	 *
	 * @return OpenRegisterLookup
	 */
	private function lookup(): OpenRegisterLookup {
		$lookup = $this->createMock(originalClassName: OpenRegisterLookup::class);
		$lookup->method('installedService')->willReturnCallback(
			fn (string $serviceId, string $unavailable): object => match ($serviceId) {
				'OCA\OpenRegister\Db\FlowMapper' => $this->flowMapper,
				'OCA\OpenRegister\Db\FlowRunMapper' => $this->runMapper,
			}
		);

		return $lookup;

	}//end lookup()
}//end class
