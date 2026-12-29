<?php

/**
 * Unit tests for BackfillPublicationLifecycleState: a legacy publication with a
 * date becomes published, one without becomes a draft, a stored state is kept,
 * a second run changes nothing, the date-only read rule gets the published
 * condition, and the step is registered post-migration.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Repair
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
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-existing-publications-get-a-stored-state-on-upgrade-req-plc-007
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\BackfillPublicationLifecycleState;
use OCA\OpenCatalogi\Service\SettingsService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\OpenCatalogi\Repair\BackfillPublicationLifecycleState
 * @uses \OCA\OpenCatalogi\Service\Publication\RequiredToPublish
 */
class BackfillPublicationLifecycleStateTest extends TestCase {

	/**
	 * How many writes ran as the system.
	 *
	 * @var integer
	 */
	private int $asSystem = 0;

	/** @var list<array{bool, bool}> The _rbac and _multitenancy flags of every save. */
	private array $saveFlags = [];

	/**
	 * The declared-state entries and leaves, in order.
	 *
	 * @var list<string>
	 */
	private array $declared = [];

	/**
	 * The uuids whose save OpenRegister refuses.
	 *
	 * @var list<string>
	 */
	private array $refused = [];


	/**
	 * The stored publications, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * The saves the step made: register, schema and uuid.
	 *
	 * @var array<int, array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private array $saves = [];

	/**
	 * The info lines the step wrote.
	 *
	 * @var array<int, string>
	 */
	private array $info = [];

	/**
	 * The schemas the schema mapper answers.
	 *
	 * @var array<int, MockObject>
	 */
	private array $schemas = [];

	/**
	 * The schemas the step updated.
	 *
	 * @var array<int, object>
	 */
	private array $updated = [];

	/**
	 * The warning lines the step wrote.
	 *
	 * @var array<int, string>
	 */
	private array $warnings = [];

	/**
	 * When set, the container throws this for the schema mapper.
	 */
	private ?\Throwable $mapperFailure = null;

	/**
	 * When set, the schema mapper's update throws this.
	 */
	private ?\Throwable $updateFailure = null;

	/**
	 * The lifecycle action context: `default` the recording one, `missing` a container failure, `plain` an object without the calls.
	 */
	private string $context = 'default';

	/**
	 * Whether the search answers entities instead of arrays.
	 */
	private bool $entityRows = false;

	/**
	 * Builds a double of an OpenRegister class whose methods may be absent from the stub.
	 *
	 * Same helper as SitemapServiceTest::environmentAwareDouble().
	 *
	 * @param class-string       $class   The class to double.
	 * @param array<int, string> $methods The methods to configure.
	 *
	 * @return MockObject The double.
	 */
	private function environmentAwareDouble(string $class, array $methods): MockObject {
		$existing = [];
		$absent   = [];
		foreach ($methods as $method) {
			if (method_exists($class, $method) === true) {
				$existing[] = $method;
			} else {
				$absent[] = $method;
			}
		}

		$builder = $this->getMockBuilder($class)->disableOriginalConstructor();
		if ($existing !== []) {
			$builder->onlyMethods($existing);
		}

		if ($absent !== []) {
			$builder->addMethods($absent);
		}

		return $builder->getMock();
	}//end environmentAwareDouble()

	/**
	 * A schema double with a slug, an id and an authorization block that the step may replace.
	 *
	 * @param string               $slug          The slug.
	 * @param array<string, mixed> $authorization The authorization block.
	 *
	 * @return MockObject The schema.
	 */
	private function schema(string $slug, array $authorization): MockObject {
		$schema = $this->environmentAwareDouble(\OCA\OpenRegister\Db\Schema::class, ['getSlug', 'getId', 'getAuthorization', 'setAuthorization']);
		$state  = new \ArrayObject(['authorization' => $authorization]);
		$schema->method('getSlug')->willReturn($slug);
		$schema->method('getId')->willReturn(12);
		$schema->method('getAuthorization')->willReturnCallback(static fn (): array => $state['authorization']);
		$schema->method('setAuthorization')->willReturnCallback(
			static function (array $value) use ($state): void {
				$state['authorization'] = $value;
			}
		);

		return $schema;
	}//end schema()

	/**
	 * Run the step once over the store and the schemas.
	 *
	 * @return void
	 */
	private function runStep(): void {
		$objects = $this->environmentAwareDouble(
			class: \OCA\OpenRegister\Service\ObjectService::class,
			methods: ['searchObjectsPaginated', 'saveObject', 'runAsSystem']
		);
		$objects->method('runAsSystem')->willReturnCallback(
			function (callable $operation): mixed {
				$this->asSystem++;
				return $operation();
			}
		);
		$objects->method('searchObjectsPaginated')->willReturnCallback(
			fn (array $query = []): array => ($query['@self'] === ['register' => '7', 'schema' => '12'] && $query['_page'] === 1)
				? ['results' => array_map(fn (array $row): mixed => $this->entityRows === true ? new class ($row) implements \JsonSerializable {
					public function __construct(private readonly array $row) {
					}

					public function jsonSerialize(): array {
						return $this->row;
					}
				} : $row, array_values($this->store))]
				: ['results' => []]
		);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, \OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions $options, bool $_rbac = true, bool $_multitenancy = true): \OCA\OpenRegister\Db\ObjectEntity {
				$this->saveFlags[] = [$_rbac, $_multitenancy];
				$this->saves[] = [$options->target->register, $options->target->schema, $options->uuid];
				if (in_array((string)$options->uuid, $this->refused, true) === true) {
					throw new \RuntimeException('refused');
				}

				$this->store[(string)$options->uuid] = $object;
				$entity = new \OCA\OpenRegister\Db\ObjectEntity();
				$entity->setObject($object);
				return $entity;
			}
		);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objects);
		$settings->method('getSettings')->willReturn([
			'availableRegisters' => [
				['id' => '7', 'schemas' => [['id' => '12', 'slug' => 'publication'], ['id' => '13', 'slug' => 'catalog']]],
			],
		]);

		$mapper = $this->environmentAwareDouble(\OCA\OpenRegister\Db\SchemaMapper::class, ['findAll', 'update']);
		$mapper->method('findAll')->willReturnCallback(fn (): array => $this->schemas);
		$mapper->method('update')->willReturnCallback(
			function (object $schema): object {
				if ($this->updateFailure !== null) {
					throw $this->updateFailure;
				}

				$this->updated[] = $schema;
				return $schema;
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$declared = new class($this->declared) {

			/**
			 * Constructor.
			 *
			 * @param list<string> $calls The calls.
			 */
			public function __construct(private array &$calls) {
			}

			/**
			 * Record an entry.
			 *
			 * @param string $uuid The object.
			 *
			 * @return void
			 */
			public function enterDeclaredState(string $uuid): void {
				$this->calls[] = 'enter ' . $uuid;
			}

			/**
			 * Record a leave.
			 *
			 * @param string $uuid The object.
			 *
			 * @return void
			 */
			public function leaveDeclaredState(string $uuid): void {
				$this->calls[] = 'leave ' . $uuid;
			}
		};
		$container->method('get')->willReturnCallback(
			function (string $id) use ($mapper, $declared): object {
				if ($id === 'OCA\\OpenRegister\\Db\\SchemaMapper' && $this->mapperFailure !== null) {
					throw $this->mapperFailure;
				}

				if ($id === 'OCA\\OpenRegister\\Service\\Lifecycle\\LifecycleActionContext' && $this->context === 'missing') {
					throw new \RuntimeException('no lifecycle context');
				}

				if ($id === 'OCA\\OpenRegister\\Service\\Lifecycle\\LifecycleActionContext' && $this->context === 'plain') {
					return new \stdClass();
				}

				return match ($id) {
					'OCA\\OpenRegister\\Db\\SchemaMapper' => $mapper,
					'OCA\\OpenRegister\\Service\\Lifecycle\\LifecycleActionContext' => $declared,
				};
			}
		);

		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(
			function (string $line): void {
				$this->info[] = $line;
			}
		);
		$output->method('warning')->willReturnCallback(
			function (string $line): void {
				$this->warnings[] = $line;
			}
		);

		(new BackfillPublicationLifecycleState($settings, $container, $this->createMock(LoggerInterface::class)))->run($output);
	}//end runStep()

	/**
	 * REQ-PLC-007: a legacy publication with a publication date becomes published, released at that date.
	 *
	 * @return void
	 */
	public function testALegacyPublicationWithADateBecomesPublished(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'title' => 'Besluit', 'publicationDate' => '2025-03-01T00:00:00+00:00', '@self' => ['id' => 'pub-1']]];
		$this->runStep();

		$this->assertSame('published', $this->store['pub-1']['status']);
		$this->assertSame('2025-03-01T00:00:00+00:00', $this->store['pub-1']['firstReleasedAt']);
		$this->assertSame('2025-03-01T00:00:00+00:00', $this->store['pub-1']['publicationDate']);
		$this->assertSame('Besluit', $this->store['pub-1']['title']);
		$this->assertArrayNotHasKey('@self', $this->store['pub-1']);
		$this->assertSame([['7', '12', 'pub-1']], $this->saves);
		$this->assertStringContainsString('1 publication(s) set to published, 0 set to draft, 0 kept', $this->info[0]);
	}//end testALegacyPublicationWithADateBecomesPublished()

	/**
	 * REQ-PLC-007: an empty state is written as the system, with the declared state entered and left around the save.
	 *
	 * A user could not make that move: the lifecycle has no transition out of an empty state.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-existing-publications-get-a-stored-state-on-upgrade-req-plc-007
	 *
	 * @return void
	 */
	public function testAnEmptyStateIsWrittenAsTheSystemWritingTheDeclaredState(): void {
		$this->store = ['pub-9' => ['id' => 'pub-9', 'title' => 'Oud besluit', 'status' => '', 'publicationDate' => '2025-06-01T09:00:00+00:00']];
		$this->runStep();

		$this->assertSame(expected: 'published', actual: $this->store['pub-9']['status']);
		$this->assertSame(expected: 1, actual: $this->asSystem);
		$this->assertSame(expected: [[false, false]], actual: $this->saveFlags);
		$this->assertSame(expected: ['enter pub-9', 'leave pub-9'], actual: $this->declared);
	}//end testAnEmptyStateIsWrittenAsTheSystemWritingTheDeclaredState()

	/**
	 * REQ-PLC-007: a legacy publication without a date becomes a draft and gets no release moment.
	 *
	 * @return void
	 */
	public function testALegacyPublicationWithoutADateBecomesADraft(): void {
		$this->store = ['pub-2' => ['id' => 'pub-2', 'title' => 'Concept', 'status' => '', 'publicationDate' => null]];
		$this->runStep();

		$this->assertSame('draft', $this->store['pub-2']['status']);
		$this->assertArrayNotHasKey('firstReleasedAt', $this->store['pub-2']);
		$this->assertStringContainsString('0 publication(s) set to published, 1 set to draft', $this->info[0]);
	}//end testALegacyPublicationWithoutADateBecomesADraft()

	/**
	 * A backfill OpenRegister refuses is counted as not saved, and the declared state is still left.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function testARefusedBackfillIsCountedAndTheDeclaredStateIsLeft(): void {
		$this->store = ['pub-3' => ['id' => 'pub-3', 'title' => 'Besluit', 'status' => '', 'publicationDate' => '2026-01-02']];
		$this->refused = ['pub-3'];
		$this->runStep();

		$this->assertSame(expected: '', actual: $this->store['pub-3']['status']);
		$this->assertStringContainsString(
			needle: '0 publication(s) set to published, 0 set to draft, 0 kept their state, 1 could not be saved',
			haystack: $this->info[0]
		);
		$this->assertSame(expected: ['enter pub-3', 'leave pub-3'], actual: $this->declared);
	}//end testARefusedBackfillIsCountedAndTheDeclaredStateIsLeft()

	/**
	 * Design D2 of publication-required-at-publish: the log counts the published publications that miss a field
	 * required to publish, a complete one and a draft are not counted, and nothing is moved back to draft.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/design.md#d2-existing-publications
	 */
	public function testThePublishedPublicationsMissingARequiredFieldAreCounted(): void {
		$this->store = [
			'pub-5' => ['id' => 'pub-5', 'status' => 'published', 'summary' => 'Kort', 'description' => 'Lang', 'organization' => ['id' => 'org-1']],
			'pub-6' => ['id' => 'pub-6', 'status' => 'published', 'summary' => ' ', 'description' => 'Lang', 'organization' => ['id' => 'org-1']],
			'pub-7' => ['id' => 'pub-7', 'publicationDate' => '2025-03-01T00:00:00+00:00', 'summary' => 'Kort', 'description' => 'Lang'],
			'pub-8' => ['id' => 'pub-8', 'status' => 'draft'],
		];
		$this->runStep();

		$this->assertSame('published', $this->store['pub-6']['status']);
		$this->assertSame('published', $this->store['pub-7']['status']);
		$this->assertStringContainsString('2 published publication(s) miss a field required to publish (summary, description, organization)', $this->info[0]);
	}//end testThePublishedPublicationsMissingARequiredFieldAreCounted()

	/**
	 * Design D2: a legacy publication that becomes published without a description or organisation is saved with
	 * those gaps recorded as not supplied, so the required-to-publish rule lets the system save it; one that becomes
	 * a draft gets no record.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/design.md#d2-existing-publications
	 */
	public function testABackfilledPublicationIsSavedWithItsGapsRecorded(): void {
		$this->store = [
			'pub-9'  => ['id' => 'pub-9', 'title' => 'Besluit', 'summary' => 'Kort', 'publicationDate' => '2025-03-01T00:00:00+00:00'],
			'pub-10' => ['id' => 'pub-10', 'title' => 'Concept'],
		];
		$this->runStep();

		$this->assertSame(expected: 'published', actual: $this->store['pub-9']['status']);
		$this->assertSame(
			expected: ['description' => 'published-before-required', 'organization' => 'published-before-required'],
			actual: $this->store['pub-9']['@notSupplied']
		);
		$this->assertSame(expected: 'Kort', actual: $this->store['pub-9']['summary']);
		$this->assertArrayNotHasKey(key: '@notSupplied', array: $this->store['pub-10']);
	}//end testABackfilledPublicationIsSavedWithItsGapsRecorded()

	/**
	 * REQ-PLC-007: a stored state, archived included, is left as it is.
	 *
	 * @return void
	 */
	public function testAStoredStateIsKept(): void {
		$this->store = [
			'pub-3' => ['id' => 'pub-3', 'status' => 'archived', 'publicationDate' => '2024-01-01T00:00:00+00:00'],
			'pub-4' => ['id' => 'pub-4', 'status' => 'in_review'],
		];
		$before = $this->store;
		$this->runStep();

		$this->assertSame($before, $this->store);
		$this->assertSame([], $this->saves);
		$this->assertStringContainsString('2 kept their state', $this->info[0]);
	}//end testAStoredStateIsKept()

	/**
	 * REQ-PLC-007: a second run changes nothing.
	 *
	 * @return void
	 */
	public function testASecondRunChangesNothing(): void {
		$this->store   = ['pub-1' => ['id' => 'pub-1', 'publicationDate' => '2025-03-01T00:00:00+00:00'], 'pub-2' => ['id' => 'pub-2']];
		$this->schemas = [$this->schema(slug: 'publication', authorization: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]]]])];
		$this->runStep();
		$afterFirst    = $this->store;
		$this->saves   = [];
		$this->updated = [];
		$this->runStep();

		$this->assertSame($afterFirst, $this->store);
		$this->assertSame([], $this->saves);
		$this->assertSame([], $this->updated);
		$this->assertStringContainsString('0 publication(s) set to published, 0 set to draft, 2 kept', $this->info[count($this->info) - 1]);
	}//end testASecondRunChangesNothing()

	/**
	 * REQ-PLC-007: a date-only public read rule of the publication schema gets the published condition; other rules stay.
	 *
	 * @return void
	 */
	public function testADateOnlyReadRuleGetsThePublishedCondition(): void {
		$dateOnly = ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]], 'crossOrganisation' => true];
		$custom   = ['group' => 'public', 'match' => ['status' => 'published', 'publicationDate' => ['$lte' => '$now']]];
		$this->schemas = [
			$this->schema(slug: 'publication', authorization: ['read' => [$dateOnly, $custom, 'authenticated'], 'update' => ['editors']]),
			$this->schema(slug: 'catalog', authorization: ['read' => [$dateOnly]]),
		];
		$this->runStep();

		$this->assertCount(1, $this->updated);
		$this->assertCount(1, array_filter($this->info, static fn (string $line): bool => str_contains($line, 'public read rule of schema') && str_contains($line, 'now requires published.')));
		$this->assertSame(
			[
				'read' => [
					['group' => 'public', 'match' => ['status' => 'published', 'publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]], 'crossOrganisation' => true],
					$custom,
					'authenticated',
				],
				'update' => ['editors'],
			],
			$this->schemas[0]->getAuthorization()
		);
		$this->assertSame(['read' => [$dateOnly]], $this->schemas[1]->getAuthorization());
	}//end testADateOnlyReadRuleGetsThePublishedCondition()

	/**
	 * A publication schema without a read rule, or with a read rule that is not a list, is left and not saved.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function testAPublicationSchemaWithoutAReadRuleIsLeft(): void {
		$this->schemas = [
			$this->schema(slug: 'publication', authorization: ['update' => ['editors']]),
			$this->schema(slug: 'Publication', authorization: ['read' => 'public']),
		];
		$this->runStep();

		$this->assertSame(expected: [], actual: $this->updated);
		$this->assertSame(expected: ['update' => ['editors']], actual: $this->schemas[0]->getAuthorization());
		$this->assertSame(expected: ['read' => 'public'], actual: $this->schemas[1]->getAuthorization());
	}//end testAPublicationSchemaWithoutAReadRuleIsLeft()

	/**
	 * REQ-PLC-007: without OpenRegister the step reports it and writes nothing.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterNothingIsWritten(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn(null);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('BackfillPublicationLifecycleState: OpenRegister is not available; nothing to do.');

		(new BackfillPublicationLifecycleState($settings, $container, $this->createMock(LoggerInterface::class)))->run($output);
	}//end testWithoutOpenRegisterNothingIsWritten()

	/**
	 * REQ-PLC-007: the step is a post-migration repair step right after InitializeSettings.
	 *
	 * @return void
	 */
	public function testTheStepIsRegisteredPostMigration(): void {
		$info  = simplexml_load_string(data: (string)file_get_contents(filename: __DIR__ . '/../../../appinfo/info.xml'));
		$steps = array_map('strval', iterator_to_array($info->{'repair-steps'}->{'post-migration'}->step, false));

		$position = array_search('OCA\OpenCatalogi\Repair\BackfillPublicationLifecycleState', $steps, true);
		$this->assertIsInt($position);
		$this->assertSame(array_search('OCA\OpenCatalogi\Repair\InitializeSettings', $steps, true) + 1, $position);
	}//end testTheStepIsRegisteredPostMigration()

	/**
	 * The step names what it does.
	 *
	 * @return void
	 */
	public function testTheStepNamesWhatItDoes(): void {
		$step = new BackfillPublicationLifecycleState($this->createMock(SettingsService::class), $this->createMock(ContainerInterface::class), $this->createMock(LoggerInterface::class));

		$this->assertSame('Give every existing publication a stored lifecycle state', $step->getName());
	}//end testTheStepNamesWhatItDoes()

	/**
	 * Without a usable lifecycle action context the state is still written, just not declared.
	 *
	 * @return void
	 */
	public function testWithoutALifecycleContextTheStateIsStillWritten(): void {
		foreach (['missing', 'plain'] as $context) {
			$this->context  = $context;
			$this->store    = ['pub-2' => ['id' => 'pub-2', 'title' => 'Concept']];
			$this->saves    = [];
			$this->declared = [];
			$this->runStep();

			$this->assertSame('draft', $this->store['pub-2']['status'], $context);
			$this->assertSame([['7', '12', 'pub-2']], $this->saves, $context);
			$this->assertSame([], $this->declared, $context);
		}
	}//end testWithoutALifecycleContextTheStateIsStillWritten()

	/**
	 * Serialisable search rows are read through jsonSerialize().
	 *
	 * @return void
	 */
	public function testSerialisableRowsAreReadAsArrays(): void {
		$this->entityRows = true;
		$this->store      = ['pub-3' => ['id' => 'pub-3', 'status' => 'archived'], 'pub-2' => ['id' => 'pub-2']];
		$this->runStep();

		$this->assertSame([['7', '12', 'pub-2']], $this->saves);
		$this->assertSame('draft', $this->store['pub-2']['status']);
		$this->assertStringContainsString('0 publication(s) set to published, 1 set to draft, 1 kept their state', $this->info[0]);
	}//end testSerialisableRowsAreReadAsArrays()

	/**
	 * An unavailable schema mapper leaves the read rule unchecked with a warning.
	 *
	 * @return void
	 */
	public function testAnUnavailableSchemaMapperIsReportedAndSkipped(): void {
		$this->mapperFailure = new \RuntimeException('mapper gone');
		$this->schemas       = [$this->schema(slug: 'publication', authorization: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]]]])];
		$this->runStep();

		$this->assertSame([], $this->updated);
		$this->assertSame(['BackfillPublicationLifecycleState: schema mapper unavailable, read rule not checked: mapper gone'], $this->warnings);
	}//end testAnUnavailableSchemaMapperIsReportedAndSkipped()

	/**
	 * A read rule that cannot be saved is reported, and the step does not stop.
	 *
	 * @return void
	 */
	public function testAnUnsavableReadRuleIsReported(): void {
		$this->updateFailure = new \RuntimeException('database locked');
		$this->schemas       = [$this->schema(slug: 'publication', authorization: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]]]])];
		$this->runStep();

		$this->assertSame([], $this->updated);
		$this->assertSame(['BackfillPublicationLifecycleState: read rule of schema 12 not saved: database locked'], $this->warnings);
		$this->assertCount(1, $this->info);
	}//end testAnUnsavableReadRuleIsReported()
}//end class
