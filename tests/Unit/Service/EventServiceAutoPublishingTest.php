<?php

/**
 * The auto-publishing scenarios of the auto-publishing change, end to end through EventService.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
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
 * @spec openspec/changes/archive/2026-11-24-auto-publishing/specs/auto-publishing/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\EventService;
use OCA\OpenCatalogi\Service\Publication\CompletenessSweepService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Files\Db\FileMapper;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;

/**
 * @covers \OCA\OpenCatalogi\Service\EventService
 * @covers \OCA\OpenCatalogi\Service\EventAttachmentSharing
 * @covers \OCA\OpenCatalogi\Service\EventObjectPublisher
 * @uses \OCA\OpenCatalogi\Service\Publication\FrozenRecord
 */
final class EventServiceAutoPublishingTest extends TestCase {

	/**
	 * The paths createShareLink() was asked for, in order.
	 *
	 * @var array<int, string>
	 */
	private array $sharedPaths = [];

	/**
	 * The service over OpenRegister doubles: the object service finds the object,
	 * the file mapper lists the given files, and the file service shares them.
	 *
	 * @param array<int, array<string, mixed>> $files   The files the mapper lists.
	 * @param array<string, mixed>             $options The publishing options.
	 * @param ObjectService|null               $objects An object service to use instead.
	 * @param CompletenessSweepService|null    $sweeps  The completeness re-evaluation, none when null.
	 *
	 * @return EventService
	 */
	private function service(
		array $files,
		array $options,
		?ObjectService $objects = null,
		?CompletenessSweepService $sweeps = null,
		?IRootFolder $root = null
	): EventService {
		$fileService = $this->createMock(FileService::class);
		$fileService->method('createShareLink')->willReturnCallback(
			function (string $path): string {
				$this->sharedPaths[] = $path;
				return 'https://example.org/s/' . count($this->sharedPaths);
			}
		);

		$entity = new ObjectEntity();
		$fileMapper = $this->createMock(FileMapper::class);
		$fileMapper->expects($this->atMost(1))->method('getFilesForObject')->with($entity)->willReturn($files);

		if ($objects === null) {
			$objects = $this->objectServiceFinding(entity: $entity);
		}

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(
			static fn (string $id): bool => $id === CompletenessSweepService::class && $sweeps !== null
		);
		$container->method('get')->willReturnCallback(
			static fn (string $id): ?object => match ($id) {
				CompletenessSweepService::class => $sweeps,
				'OCA\OpenRegister\Service\FileService' => $fileService,
				'OCA\OpenRegister\Files\Db\FileMapper' => $fileMapper,
				IRootFolder::class => ($root ?? $objects),
				default => $objects,
			}
		);

		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(['openregister']);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getPublishingOptions')->willReturn($options);
		$settings->method('getSettings')->willReturn(['configuration' => ['catalog_register' => '1', 'catalog_schema' => '2']]);

		return new EventService($container, $apps, $settings, $this->createMock(LoggerInterface::class));
	}//end service()

	/**
	 * An object service that only finds the object: file data never comes from it (APB-010).
	 *
	 * @param ObjectEntity $entity The object it finds.
	 *
	 * @return ObjectService&MockObject
	 */
	private function objectServiceFinding(ObjectEntity $entity): ObjectService&MockObject {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('find')->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'obj-uuid',
			]))->willReturn($entity);
		return $objects;
	}//end objectServiceFinding()

	/**
	 * A published object of the catalog's register and schema.
	 *
	 * @return array<string, mixed>
	 */
	private static function publishedObject(): array {
		return [
			'title' => 'Besluit',
			'publicationDate' => '2024-01-15T10:00:00+00:00',
			'@self' => ['id' => 'obj-uuid', 'uuid' => 'obj-uuid', 'register' => 3, 'schema' => 7],
		];
	}//end publishedObject()

	/**
	 * The share link is made for the file's real path, read from the root folder
	 * by its id: OpenRegister's system user folder is `/openregister/` on a
	 * current install, where the hard-coded `/OpenRegister/` prefix named no
	 * file and no attachment was ever shared.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#requirement-auto-publish-file-attachments-when-auto_publish_attachments-is-enabled-apb-004
	 */
	public function testTheShareLinkIsMadeForThePathTheFileIdResolvesTo(): void {
		$node = $this->createMock(originalClassName: Node::class);
		$node->method('getPath')->willReturn('/openregister/files/Open Registers/Publication Register/obj-uuid/scan.pdf');
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getFirstNodeById')->willReturnMap([[110, $node], [111, null]]);

		$service = $this->service(
			files: [
				['fileid' => 110, 'name' => 'scan.pdf', 'path' => 'files/Open Registers/Publication Register/obj-uuid/scan.pdf', 'share_token' => null],
				['fileid' => 111, 'name' => 'gone.pdf', 'path' => 'files/obj-uuid/gone.pdf', 'share_token' => null],
			],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true],
			root: $root
		);

		$service->handleObjectUpdateEvents([self::publishedObject()]);

		$this->assertSame(
			expected: ['/openregister/files/Open Registers/Publication Register/obj-uuid/scan.pdf', '/OpenRegister/files/obj-uuid/gone.pdf'],
			actual: $this->sharedPaths,
			message: 'A file the id names is shared at its real path; one it names nothing for keeps the historical prefix.'
		);
	}//end testTheShareLinkIsMadeForThePathTheFileIdResolvesTo()

	/**
	 * A file without an id keeps the historical prefix: the root folder is not asked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#requirement-auto-publish-file-attachments-when-auto_publish_attachments-is-enabled-apb-004
	 */
	public function testAFileWithoutAnIdKeepsTheHistoricalPrefix(): void {
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->expects($this->never())->method('getFirstNodeById');

		$service = $this->service(
			files: [['fileid' => 0, 'name' => 'scan.pdf', 'path' => 'files/obj-uuid/scan.pdf', 'share_token' => null]],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true],
			root: $root
		);

		$service->handleObjectUpdateEvents([self::publishedObject()]);

		$this->assertSame(['/OpenRegister/files/obj-uuid/scan.pdf'], $this->sharedPaths);
	}//end testAFileWithoutAnIdKeepsTheHistoricalPrefix()

	/**
	 * APB-004: the FileMapper path is passed to the file service with the /OpenRegister/ prefix.
	 *
	 * @return void
	 */
	public function testTheShareLinkPathGetsTheOpenRegisterPrefix(): void {
		$service = $this->service(
			files: [['name' => 'document.pdf', 'path' => 'files/object-uuid/document.pdf', 'share_token' => null]],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true]
		);

		$result = $service->handleObjectUpdateEvents([self::publishedObject()]);

		$this->assertSame(['/OpenRegister/files/object-uuid/document.pdf'], $this->sharedPaths);
		$this->assertSame(1, $result['attachmentsPublished']);
	}//end testTheShareLinkPathGetsTheOpenRegisterPrefix()

	/**
	 * APB-017: an update of a published object shares both unshared files it has.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-an-update-shares-both-unshared-files
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-update-on-a-published-object-shares-its-unshared-files
	 */
	public function testAnUpdateSharesTheRealFileList(): void {
		$service = $this->service(
			files: [
				['name' => 'a.pdf', 'path' => 'files/obj-uuid/a.pdf', 'share_token' => null],
				['name' => 'b.pdf', 'path' => 'files/obj-uuid/b.pdf', 'share_token' => ''],
			],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true]
		);

		$object = self::publishedObject();
		// What the update listener hands over: no file list of its own.
		$object['@self']['files'] = [];

		$result = $service->handleObjectUpdateEvents([$object]);

		$this->assertSame(2, $result['attachmentsPublished']);
		$this->assertSame(['/OpenRegister/files/obj-uuid/a.pdf', '/OpenRegister/files/obj-uuid/b.pdf'], $this->sharedPaths);
		$this->assertSame(['attachments_processed'], $result['details'][0]['actions']);
	}//end testAnUpdateSharesTheRealFileList()

	/**
	 * APB-010: sharing the three files of a published object reads them through FileMapper and writes no object.
	 *
	 * The object service only finds the object: it is never asked to save or
	 * list files, so sharing dispatches no new ObjectUpdatedEvent and the
	 * handler cannot recurse.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-sharing-three-files-writes-no-object
	 */
	public function testSharingThreeFilesWritesNoObject(): void {
		$entity = new ObjectEntity();
		$objects = $this->objectServiceFinding(entity: $entity);
		$objects->expects($this->never())->method('saveObject');

		$service = $this->service(
			files: [
				['name' => 'a.pdf', 'path' => 'files/obj-uuid/a.pdf', 'share_token' => null],
				['name' => 'b.pdf', 'path' => 'files/obj-uuid/b.pdf', 'share_token' => null],
				['name' => 'c.pdf', 'path' => 'files/obj-uuid/c.pdf', 'share_token' => null],
			],
			options: ['auto_publish_objects' => true, 'auto_publish_attachments' => true],
			objects: $objects
		);

		$result = $service->handleObjectUpdateEvents([self::publishedObject()]);

		$this->assertSame(expected: 3, actual: $result['attachmentsPublished']);
		$this->assertSame(expected: 0, actual: $result['published']);
		$this->assertCount(expectedCount: 3, haystack: $this->sharedPaths);
	}//end testSharingThreeFilesWritesNoObject()

	/**
	 * APB-005: a created object whose register and schema no catalog lists is not published.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-object-does-not-belong-to-any-catalog
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-only-catalog-matching-objects-are-published
	 */
	public function testAnObjectNoCatalogListsIsNotPublished(): void {
		$catalog = new class {
			/**
			 * The catalog's data: another register than the object's.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['registers' => [99], 'schemas' => [7]];
			}//end jsonSerialize()
		};

		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->expects($this->once())->method('searchObjects')->willReturn([$catalog]);
		$objects->expects($this->never())->method('saveObject');

		$service = $this->service(files: [], options: ['auto_publish_objects' => true, 'auto_publish_attachments' => false], objects: $objects);

		$object = self::publishedObject();
		unset($object['publicationDate']);
		$result = $service->handleObjectCreateEvents([$object]);

		$this->assertSame(expected: 1, actual: $result['processed']);
		$this->assertSame(expected: 0, actual: $result['published']);
		$this->assertSame(expected: [], actual: $result['details'][0]['actions']);
		$this->assertSame(expected: [], actual: $result['errors']);
	}//end testAnObjectNoCatalogListsIsNotPublished()

	/**
	 * REQ-PTS-002: sharing files re-evaluates the publication's completeness once, after the shares exist.
	 *
	 * @return void
	 */
	public function testSharingFilesReevaluatesTheCompleteness(): void {
		$sweeps = $this->createMock(CompletenessSweepService::class);
		$sweeps->expects($this->once())->method('reevaluate')->willReturnCallback(
			function (string $id): string {
				$this->assertSame('obj-uuid', $id);
				$this->assertCount(1, $this->sharedPaths);
				return 'changed';
			}
		);
		$service = $this->service(
			files: [['name' => 'a.pdf', 'path' => 'files/obj-uuid/a.pdf', 'share_token' => null]],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true],
			sweeps: $sweeps
		);

		$this->assertSame(1, $service->handleObjectUpdateEvents([self::publishedObject()])['attachmentsPublished']);
	}//end testSharingFilesReevaluatesTheCompleteness()

	/**
	 * REQ-PTS-002: a run that shares nothing re-evaluates nothing, so the save a re-evaluation causes does not loop.
	 *
	 * @return void
	 */
	public function testARunThatSharesNothingReevaluatesNothing(): void {
		$sweeps = $this->createMock(CompletenessSweepService::class);
		$sweeps->expects($this->never())->method('reevaluate');
		$service = $this->service(
			files: [['name' => 'a.pdf', 'path' => 'files/obj-uuid/a.pdf', 'share_token' => 'abc123']],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true],
			sweeps: $sweeps
		);

		$this->assertSame(0, $service->handleObjectUpdateEvents([self::publishedObject()])['attachmentsPublished']);
	}//end testARunThatSharesNothingReevaluatesNothing()

	/**
	 * APB-011: a file that already has a share token is skipped.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-already-shared-files-are-skipped
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-one-shared-and-one-unshared-file
	 */
	public function testAlreadySharedFilesAreSkipped(): void {
		$service = $this->service(
			files: [
				['name' => 'a.pdf', 'path' => 'files/obj-uuid/a.pdf', 'share_token' => 'abc123'],
				['name' => 'b.pdf', 'path' => 'files/obj-uuid/b.pdf', 'share_token' => null],
			],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true]
		);

		$result = $service->handleObjectUpdateEvents([self::publishedObject()]);

		$this->assertSame(['/OpenRegister/files/obj-uuid/b.pdf'], $this->sharedPaths);
		$this->assertSame(1, $result['attachmentsPublished']);
	}//end testAlreadySharedFilesAreSkipped()

	/**
	 * APB-012: one object with one unshared attachment yields the full structured result.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-processing-returns-structured-counts
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-the-result-carries-per-object-details
	 */
	public function testTheResultIsStructured(): void {
		$service = $this->service(
			files: [['name' => 'a.pdf', 'path' => 'files/obj-uuid/a.pdf', 'share_token' => null]],
			options: ['auto_publish_objects' => false, 'auto_publish_attachments' => true]
		);

		$this->assertSame(
			[
				'processed' => 1,
				'published' => 0,
				'attachmentsPublished' => 1,
				'errors' => [],
				'details' => [['objectId' => 'obj-uuid', 'actions' => ['attachments_processed'], 'errors' => []]],
			],
			$service->handleObjectUpdateEvents([self::publishedObject()])
		);
	}//end testTheResultIsStructured()

	/**
	 * APB-014: a failing publish is recorded, and the result keeps its structure.
	 *
	 * @return void
	 */
	public function testAFailingPublishIsRecordedInTheResult(): void {
		$catalog = new class {
			/**
			 * The catalog's data.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['registers' => [3], 'schemas' => [7]];
			}//end jsonSerialize()
		};

		$objects = $this->createMock(ObjectService::class);
		$objects->method('searchObjects')->willReturn([$catalog]);
		$objects->expects($this->once())->method('saveObject')->willThrowException(new RuntimeException('database is down'));

		$service = $this->service(files: [], options: ['auto_publish_objects' => true, 'auto_publish_attachments' => false], objects: $objects);

		$object = self::publishedObject();
		unset($object['publicationDate']);
		$result = $service->handleObjectCreateEvents([$object]);

		$this->assertSame(1, $result['processed']);
		$this->assertSame(0, $result['published']);
		$this->assertSame(0, $result['attachmentsPublished']);
		$this->assertSame([], $result['errors']);
		$this->assertSame(['Failed to auto-publish object: database is down'], $result['details'][0]['errors']);
		$this->assertSame([], $this->sharedPaths);
	}//end testAFailingPublishIsRecordedInTheResult()
}//end class
