<?php

/**
 * Unit tests for the document-to-file migration rules.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\AttachmentMigrationService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Locks the rules that decide what a migrated attachment keeps.
 */
class AttachmentMigrationServiceTest extends TestCase {

	/**
	 * @var AttachmentMigrationService
	 */
	private AttachmentMigrationService $service;

	/**
	 * Build the service over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->service = new AttachmentMigrationService(
			container: $this->createMock(ContainerInterface::class),
			logger: $this->createMock(LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * A publication is found by its id; a failed id lookup falls back to the `@self` slug; no match or an odd answer is null.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function testAPublicationIsFoundByIdThenBySlug(): void {
		$store = new class {
			/**
			 * @var mixed What searchObjectsBySlug answers.
			 */
			public mixed $slugAnswer = [['@self' => ['slug' => 'other'], 'uuid' => 'u-other'], ['@self' => ['slug' => 'wanted'], 'uuid' => 'u-wanted']];

			/**
			 * @param string $id            The id.
			 * @param bool   $_rbac         Unused.
			 * @param bool   $_multitenancy Unused.
			 *
			 * @return object The object, named by its id.
			 */
			public function find(string $id, bool $_rbac=true, bool $_multitenancy=true): object {
				if ($id === 'gone') {
					throw new \RuntimeException('not found');
				}

				return (object) ['id' => $id];
			}

			/**
			 * @param string       $register     Unused.
			 * @param string       $schema       Unused.
			 * @param array<mixed> $filters      Unused.
			 * @param bool         $rbac         Unused.
			 * @param bool         $multitenancy Unused.
			 *
			 * @return mixed The listed objects.
			 */
			public function searchObjectsBySlug(string $register, string $schema, array $filters=[], bool $rbac=true, bool $multitenancy=true): mixed {
				return $this->slugAnswer;
			}
		};

		$found = fn (array $link): mixed => $this->service->findPublication(objectService: $store, link: $link)?->id;

		$this->assertSame(expected: 'known', actual: $found(['id' => 'known', 'slug' => 'wanted']));
		$this->assertSame(expected: 'u-wanted', actual: $found(['id' => 'gone', 'slug' => 'wanted']));
		$this->assertNull(actual: $found(['id' => 'gone', 'slug' => 'nobody']));
		$this->assertNull(actual: $found(['id' => 'gone', 'slug' => null]));

		$store->slugAnswer = 'not a list';
		$this->assertNull(actual: $found(['id' => null, 'slug' => 'wanted']));
	}//end testAPublicationIsFoundByIdThenBySlug()

	/**
	 * A bare uuid string identifies the publication by id.
	 *
	 * @return void
	 */
	public function testABareUuidIsReadAsAnId(): void {
		$link = $this->service->readPublicationLink(link: 'a98463c8-aabf-4ec4-81fb-74e443e75296');

		$this->assertSame('a98463c8-aabf-4ec4-81fb-74e443e75296', $link['id']);
		$this->assertNull($link['slug']);

	}//end testABareUuidIsReadAsAnId()

	/**
	 * A bare string that is not a uuid is a slug. Treating it as a uuid finds
	 * nothing and reports the publication as missing, which reads as data loss
	 * rather than a lookup mistake.
	 *
	 * @return void
	 */
	public function testABareNonUuidIsReadAsASlug(): void {
		$link = $this->service->readPublicationLink(link: 'jaarverslag-2024');

		$this->assertNull($link['id']);
		$this->assertSame('jaarverslag-2024', $link['slug']);

	}//end testABareNonUuidIsReadAsASlug()

	/**
	 * The oldest link shape on live data carries only a slug and a title.
	 *
	 * @return void
	 */
	public function testASlugOnlyObjectIsReadAsASlug(): void {
		$link = $this->service->readPublicationLink(
			link: ['slug' => 'content-search-pub', 'title' => 'Content Search Publication']
		);

		$this->assertNull($link['id']);
		$this->assertSame('content-search-pub', $link['slug']);

	}//end testASlugOnlyObjectIsReadAsASlug()

	/**
	 * An object carrying an id yields the id, and the slug alongside it.
	 *
	 * @return void
	 */
	public function testAnObjectWithAnIdYieldsBoth(): void {
		$link = $this->service->readPublicationLink(
			link: ['id' => 'a98463c8-aabf-4ec4-81fb-74e443e75296', 'slug' => 'pub']
		);

		$this->assertSame('a98463c8-aabf-4ec4-81fb-74e443e75296', $link['id']);
		$this->assertSame('pub', $link['slug']);

	}//end testAnObjectWithAnIdYieldsBoth()

	/**
	 * An object carrying only a uuid (no id) is read through the uuid key.
	 *
	 * @return void
	 */
	public function testAnObjectWithOnlyAUuidYieldsTheUuidAsId(): void {
		$link = $this->service->readPublicationLink(link: ['uuid' => 'a98463c8-aabf-4ec4-81fb-74e443e75296']);

		$this->assertSame('a98463c8-aabf-4ec4-81fb-74e443e75296', $link['id']);
		$this->assertNull($link['slug']);

	}//end testAnObjectWithOnlyAUuidYieldsTheUuidAsId()

	/**
	 * A link that identifies nothing yields nothing, so the caller skips the
	 * document rather than attaching it somewhere arbitrary.
	 *
	 * @return void
	 */
	public function testAnEmptyLinkIdentifiesNothing(): void {
		foreach (['', '   ', null, [], ['slug' => ''], 42] as $value) {
			$link = $this->service->readPublicationLink(link: $value);
			$this->assertNull($link['id']);
			$this->assertNull($link['slug']);
		}

	}//end testAnEmptyLinkIdentifiesNothing()

	/**
	 * Summary and description are two pieces of prose about the same
	 * attachment, so both are carried rather than one overwriting the other.
	 *
	 * @return void
	 */
	public function testSummaryAndDescriptionAreBothKept(): void {
		$metadata = $this->service->fileMetadataFor(
			document: ['summary' => 'Short form.', 'description' => 'The long form.']
		);

		$this->assertStringContainsString('Short form.', $metadata['description']);
		$this->assertStringContainsString('The long form.', $metadata['description']);

	}//end testSummaryAndDescriptionAreBothKept()

	/**
	 * When the two are the same text, it appears once rather than twice.
	 *
	 * @return void
	 */
	public function testIdenticalProseIsNotDuplicated(): void {
		$metadata = $this->service->fileMetadataFor(
			document: ['summary' => 'Same text.', 'description' => 'Same text.']
		);

		$this->assertSame('Same text.', $metadata['description']);

	}//end testIdenticalProseIsNotDuplicated()

	/**
	 * A document with no prose yields no description, rather than an empty
	 * string that would overwrite whatever the file already carried.
	 *
	 * @return void
	 */
	public function testNoProseYieldsNoDescription(): void {
		$this->assertNull($this->service->fileMetadataFor(document: ['title' => 'T'])['description']);

	}//end testNoProseYieldsNoDescription()

	/**
	 * The title becomes a label, which is how the file keeps a human name
	 * distinct from its filename.
	 *
	 * @return void
	 */
	public function testTheTitleBecomesALabel(): void {
		$this->assertSame(
			['Jaarverslag 2024'],
			$this->service->fileMetadataFor(document: ['title' => 'Jaarverslag 2024'])['labels']
		);

	}//end testTheTitleBecomesALabel()

	/**
	 * The publication window is carried over.
	 *
	 * @return void
	 */
	public function testTheWindowIsCarriedOver(): void {
		$metadata = $this->service->fileMetadataFor(
			document: [
				'publicationDate' => '2024-01-01T00:00:00+00:00',
				'depublicationDate' => '2030-01-01T00:00:00+00:00',
			]
		);

		$this->assertSame('2024-01-01T00:00:00+00:00', $metadata['published']);
		$this->assertSame('2030-01-01T00:00:00+00:00', $metadata['depublished']);

	}//end testTheWindowIsCarriedOver()

	/**
	 * An unparseable date becomes null, never the migration's own runtime. A
	 * window starting when the command ran would publish every attachment at
	 * that moment, which is the opposite of preserving what a publisher set.
	 *
	 * @return void
	 */
	public function testAnUnparseableDateBecomesNullNotNow(): void {
		foreach (['not a date', '', '   ', null, 12345, []] as $value) {
			$this->assertNull($this->service->readDate(value: $value));
		}

	}//end testAnUnparseableDateBecomesNullNotNow()

	/**
	 * A document carrying no dates yields an open window rather than one that
	 * starts now.
	 *
	 * @return void
	 */
	public function testNoDatesYieldNoWindow(): void {
		$metadata = $this->service->fileMetadataFor(document: ['title' => 'T']);

		$this->assertNull($metadata['published']);
		$this->assertNull($metadata['depublished']);

	}//end testNoDatesYieldNoWindow()

	/**
	 * The slug is read from `@self` first, then from the top level.
	 *
	 * @return void
	 */
	public function testTheSlugIsReadFromSelfThenTheTopLevel(): void {
		$this->assertSame('besluit', $this->service->slugOf(row: ['@self' => ['slug' => ' besluit '], 'slug' => 'oud']));
		$this->assertSame('oud', $this->service->slugOf(row: ['@self' => ['slug' => ' '], 'slug' => ' oud ']));
		$this->assertSame('', $this->service->slugOf(row: 'not a row'));

	}//end testTheSlugIsReadFromSelfThenTheTopLevel()

	/**
	 * A row is resolved to its entity: an entity as is, a row by its uuid, and
	 * nothing when it has no uuid or the lookup fails.
	 *
	 * @return void
	 */
	public function testARowIsResolvedToItsEntity(): void {
		$objects = new class {
			/**
			 * The lookups made.
			 *
			 * @var array<int, array{0: string, 1: bool, 2: bool}>
			 */
			public array $finds = [];

			public function find(string $id, bool $_rbac=true, bool $_multitenancy=true): object {
				$this->finds[] = [$id, $_rbac, $_multitenancy];
				if ($id === 'gone') {
					throw new \RuntimeException('not found');
				}

				return (object)['uuid' => $id];
			}
		};
		$entity = new class {
			public function getUuid(): string {
				return 'entity-1';
			}
		};

		$this->assertSame($entity, $this->service->entityOf(row: $entity, objectService: $objects));
		$this->assertEquals((object)['uuid' => 'doc-1'], $this->service->entityOf(row: ['@self' => ['id' => 'doc-1']], objectService: $objects));
		$this->assertNull($this->service->entityOf(row: ['title' => 'Zonder id'], objectService: $objects));
		$this->assertNull($this->service->entityOf(row: ['uuid' => 'gone'], objectService: $objects));
		$this->assertSame([['doc-1', false, false], ['gone', false, false]], $objects->finds);

	}//end testARowIsResolvedToItsEntity()

	/**
	 * An OpenRegister service that cannot be resolved, or resolves to something
	 * other than an object, is null.
	 *
	 * @return void
	 */
	public function testAnUnresolvableOpenRegisterServiceIsNull(): void {
		$service = new \stdClass();
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): mixed => match ($id) {
				'ok' => $service,
				'scalar' => 'not a service',
				default => throw new \RuntimeException('not installed'),
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'OpenCatalogi: attachment migration could not resolve an OpenRegister service',
			['service' => 'gone', 'error' => 'not installed']
		);
		$migration = new AttachmentMigrationService(container: $container, logger: $logger);

		$this->assertSame($service, $migration->openRegister(id: 'ok'));
		$this->assertNull($migration->openRegister(id: 'scalar'));
		$this->assertNull($migration->openRegister(id: 'gone'));

	}//end testAnUnresolvableOpenRegisterServiceIsNull()
}//end class
