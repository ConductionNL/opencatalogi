<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\EventService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenRegister\Files\Db\FileMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;

/**
 * Unit tests for the EventService class.
 *
 * Tests all public and private methods including auto-publish logic,
 * object/attachment publishing, and service resolution.
 */
class EventServiceTest extends \PHPUnit\Framework\TestCase {

	/**
	 * @var ContainerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $containerMock;

	/**
	 * @var IAppManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $appManagerMock;

	/**
	 * @var SettingsService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $settingsServiceMock;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $loggerMock;

	/**
	 * @var EventService
	 */
	private EventService $eventService;

	protected function setUp(): void {
		$this->containerMock = $this->createMock(ContainerInterface::class);
		$this->appManagerMock = $this->createMock(IAppManager::class);
		$this->settingsServiceMock = $this->createMock(SettingsService::class);
		$this->loggerMock = $this->createMock(LoggerInterface::class);

		$this->eventService = new EventService(
			$this->containerMock,
			$this->appManagerMock,
			$this->settingsServiceMock,
			$this->loggerMock
		);

	}//end setUp()

	/**
	 * Helper to invoke private methods via reflection.
	 *
	 * @param object $object The object instance.
	 * @param string $methodName The private method name.
	 * @param array $parameters The method parameters.
	 *
	 * @return mixed The method return value.
	 */
	private function invokePrivateMethod(object $object, string $methodName, array $parameters = []): mixed {
		$reflection = new \ReflectionClass($object);
		$method = $reflection->getMethod($methodName);
		$method->setAccessible(true);

		return $method->invokeArgs($object, $parameters);
	}//end invokePrivateMethod()

	// ===== getObjectService tests =====

	/**
	 * Test getObjectService returns the service when OpenRegister is installed.
	 */
	public function testGetObjectServiceAvailable(): void {
		$mockObjectService = $this->createMock(ObjectService::class);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister', 'opencatalogi']);

		$this->containerMock->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($mockObjectService);

		$result = $this->eventService->getObjectService();
		$this->assertSame($mockObjectService, $result);

	}//end testGetObjectServiceAvailable()

	/**
	 * Test getObjectService throws RuntimeException when OpenRegister is not installed.
	 */
	public function testGetObjectServiceNotAvailable(): void {
		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['opencatalogi']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister object service is not available.');

		$this->eventService->getObjectService();

	}//end testGetObjectServiceNotAvailable()

	// ===== getFileService tests =====

	/**
	 * Test getFileService returns the service when OpenRegister is installed.
	 */
	public function testGetFileServiceAvailable(): void {
		$mockFileService = $this->createMock(FileService::class);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->containerMock->method('get')
			->with('OCA\OpenRegister\Service\FileService')
			->willReturn($mockFileService);

		$result = $this->eventService->getFileService();
		$this->assertSame($mockFileService, $result);

	}//end testGetFileServiceAvailable()

	/**
	 * Test getFileService throws RuntimeException when OpenRegister is not installed.
	 */
	public function testGetFileServiceNotAvailable(): void {
		$this->appManagerMock->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister file service is not available.');

		$this->eventService->getFileService();

	}//end testGetFileServiceNotAvailable()

	// ===== getFileMapper tests =====

	/**
	 * Test getFileMapper returns the mapper when OpenRegister is installed.
	 */
	public function testGetFileMapperAvailable(): void {
		$mockMapper = $this->createMock(FileMapper::class);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->containerMock->method('get')
			->with('OCA\OpenRegister\Files\Db\FileMapper')
			->willReturn($mockMapper);

		$result = $this->eventService->getFileMapper();
		$this->assertSame($mockMapper, $result);

	}//end testGetFileMapperAvailable()

	/**
	 * Test getFileMapper throws RuntimeException when OpenRegister is not installed.
	 */
	public function testGetFileMapperNotAvailable(): void {
		$this->appManagerMock->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister FileMapper is not available.');

		$this->eventService->getFileMapper();

	}//end testGetFileMapperNotAvailable()

	// ===== isObjectPublished tests (RBAC publicationDate model, APB-006) =====

	/**
	 * Test isObjectPublished returns true when a past publicationDate is set and no depublicationDate.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedWithPastPublicatiedatumOnly(): void {
		$objectData = [
			'publicationDate' => '2024-01-15T10:00:00+00:00',
		];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertTrue($result);

	}//end testIsObjectPublishedWithPastPublicatiedatumOnly()

	/**
	 * Test isObjectPublished returns true when a past publicationDate is set and depublicationDate is null.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedWithNullDepublicationDate(): void {
		$objectData = [
			'publicationDate' => '2024-01-15T10:00:00+00:00',
			'depublicationDate' => null,
		];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertTrue($result);

	}//end testIsObjectPublishedWithNullDepublicationDate()

	/**
	 * Test isObjectPublished returns false when no publicationDate is set (concept).
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedNeitherSet(): void {
		$objectData = [];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertFalse($result);

	}//end testIsObjectPublishedNeitherSet()

	/**
	 * Test isObjectPublished returns false when only depublicationDate is set.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedOnlyDepublicationDate(): void {
		$objectData = [
			'depublicationDate' => '2024-01-15T10:00:00+00:00',
		];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertFalse($result);

	}//end testIsObjectPublishedOnlyDepublicationDate()

	/**
	 * Test isObjectPublished returns false when publicationDate is in the future (scheduled/embargo).
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedFuturePublicatiedatum(): void {
		$future = (new \DateTime('+10 days'))->format(\DateTimeInterface::ATOM);
		$objectData = [
			'publicationDate' => $future,
		];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertFalse($result);

	}//end testIsObjectPublishedFuturePublicatiedatum()

	/**
	 * Test isObjectPublished returns true when depublicationDate is still in the future.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedWithFutureDepublicationDate(): void {
		$future = (new \DateTime('+10 days'))->format(\DateTimeInterface::ATOM);
		$objectData = [
			'publicationDate' => '2024-01-15T10:00:00+00:00',
			'depublicationDate' => $future,
		];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertTrue($result);

	}//end testIsObjectPublishedWithFutureDepublicationDate()

	/**
	 * Test isObjectPublished returns false when the depublicationDate has passed.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testIsObjectPublishedDepublicationDatePassed(): void {
		$objectData = [
			'publicationDate' => '2024-01-15T10:00:00+00:00',
			'depublicationDate' => '2024-06-01T10:00:00+00:00',
		];

		$result = $this->invokePrivateMethod($this->eventService, 'isObjectPublished', [$objectData]);
		$this->assertFalse($result);

	}//end testIsObjectPublishedDepublicationDatePassed()

	// ===== shouldAutoPublishObject tests =====

	/**
	 * Test shouldAutoPublishObject returns false when register is missing.
	 */
	public function testShouldAutoPublishObjectMissingRegister(): void {
		$objectData = [
			'@self' => [
				'schema' => '1',
			],
		];

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertFalse($result);

	}//end testShouldAutoPublishObjectMissingRegister()

	/**
	 * Test shouldAutoPublishObject returns false when schema is missing.
	 */
	public function testShouldAutoPublishObjectMissingSchema(): void {
		$objectData = [
			'@self' => [
				'register' => '1',
			],
		];

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertFalse($result);

	}//end testShouldAutoPublishObjectMissingSchema()

	/**
	 * Test shouldAutoPublishObject returns false when @self is missing entirely.
	 */
	public function testShouldAutoPublishObjectMissingSelf(): void {
		$objectData = ['title' => 'test'];

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertFalse($result);

	}//end testShouldAutoPublishObjectMissingSelf()

	/**
	 * Test shouldAutoPublishObject returns false when catalog config is null.
	 */
	public function testShouldAutoPublishObjectNoCatalogConfig(): void {
		$objectData = [
			'@self' => [
				'register' => '1',
				'schema' => '2',
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$mockObjectService = $this->createMock(ObjectService::class);
		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$this->settingsServiceMock->method('getSettings')
			->willReturn([
				'configuration' => [
					'catalog_register' => null,
					'catalog_schema' => null,
				],
			]);

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertFalse($result);

	}//end testShouldAutoPublishObjectNoCatalogConfig()

	/**
	 * Test shouldAutoPublishObject returns true when object matches a catalog.
	 */
	public function testShouldAutoPublishObjectMatchesCatalog(): void {
		$objectData = [
			'@self' => [
				'register' => '10',
				'schema' => '20',
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		// Create a catalog mock that has matching registers and schemas.
		$catalogMock = new class {
			public function jsonSerialize(): array {
				return [
					'registers' => [10, 30],
					'schemas' => [20, 40],
				];
			}
		};

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('searchObjects')
			->willReturn([$catalogMock]);

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$this->settingsServiceMock->method('getSettings')
			->willReturn([
				'configuration' => [
					'catalog_register' => '100',
					'catalog_schema' => '200',
				],
			]);

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertTrue($result);

	}//end testShouldAutoPublishObjectMatchesCatalog()

	/**
	 * Test shouldAutoPublishObject returns false when object does not match any catalog.
	 */
	public function testShouldAutoPublishObjectNoMatch(): void {
		$objectData = [
			'@self' => [
				'register' => '10',
				'schema' => '20',
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$catalogMock = new class {
			public function jsonSerialize(): array {
				return [
					'registers' => [99],
					'schemas' => [88],
				];
			}
		};

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('searchObjects')
			->willReturn([$catalogMock]);

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$this->settingsServiceMock->method('getSettings')
			->willReturn([
				'configuration' => [
					'catalog_register' => '100',
					'catalog_schema' => '200',
				],
			]);

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertFalse($result);

	}//end testShouldAutoPublishObjectNoMatch()

	/**
	 * Test shouldAutoPublishObject returns false and logs error on exception.
	 */
	public function testShouldAutoPublishObjectException(): void {
		$objectData = [
			'@self' => [
				'register' => '1',
				'schema' => '2',
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->containerMock->method('get')
			->willThrowException(new \Exception('Container error'));

		$this->loggerMock->expects($this->once())
			->method('error')
			->with($this->stringContains('Error checking auto-publish criteria'));

		$result = $this->invokePrivateMethod($this->eventService, 'shouldAutoPublishObject', [$objectData]);
		$this->assertFalse($result);

	}//end testShouldAutoPublishObjectException()

	// ===== publishObject tests =====

	/**
	 * Test publishObject sets publicationDate and persists via the OR save path.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-new-object-is-auto-published
	 */
	public function testPublishObjectSuccess(): void {
		$objectData = [
			'@self' => [
				'uuid' => 'abc-123',
				'id' => 1,
				'register' => '5',
				'schema' => '9',
			],
			'title' => 'Some publication',
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		// Capture what was persisted: publish() is gone; saveObject() carries the
		// publicationDate (now) and a cleared depublicationDate, dropping @self.
		$captured = null;
		$mockObjectService = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['saveObject'])
			->getMock();
		$mockObjectService->method('saveObject')
			->willReturnCallback(
				function (...$args) use (&$captured) {
					$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
					// saveObject(object:, register:, schema:, uuid:) — named args.
					$captured = func_get_args();
					return new ObjectEntity();
				}
			);

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData]);

		$this->assertTrue($result['success']);
		$this->assertEquals('abc-123', $result['objectId']);
		$this->assertNotEmpty($result['publishedAt']);
		// The persisted payload sets publicationDate and clears depublicationDate,
		// and never carries the read-only @self envelope.
		$this->assertIsArray($captured);
		$this->assertArrayHasKey('publicationDate', $captured[0]);
		$this->assertNull($captured[0]['depublicationDate']);
		$this->assertArrayNotHasKey('@self', $captured[0]);

	}//end testPublishObjectSuccess()

	/**
	 * Test publishObject uses id when uuid is absent.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testPublishObjectUsesIdFallback(): void {
		$objectData = [
			'@self' => [
				'id' => 42,
				'register' => '5',
				'schema' => '9',
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$mockObjectService = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['saveObject'])
			->getMock();
		$mockObjectService->method('saveObject')
			->willReturn(new ObjectEntity());

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData]);

		$this->assertTrue($result['success']);
		$this->assertEquals(42, $result['objectId']);
		$this->assertNotEmpty($result['publishedAt']);

	}//end testPublishObjectUsesIdFallback()

	/**
	 * Test publishObject returns failure when OpenRegister is unavailable.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testPublishObjectFailure(): void {
		$objectData = [
			'@self' => [
				'id' => 1,
				'register' => '5',
				'schema' => '9',
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn([]);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData]);

		$this->assertFalse($result['success']);
		$this->assertNotEmpty($result['error']);

	}//end testPublishObjectFailure()

	/**
	 * Test publishObject fails fast when register or schema is missing.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	public function testPublishObjectMissingRegisterSchema(): void {
		$objectData = [
			'@self' => [
				'id' => 7,
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$mockObjectService = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['saveObject'])
			->getMock();
		$mockObjectService->expects($this->never())->method('saveObject');

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData]);

		$this->assertFalse($result['success']);
		$this->assertNotEmpty($result['error']);

	}//end testPublishObjectMissingRegisterSchema()

	// ===== publishObjectAttachments tests =====

	/**
	 * Test publishObjectAttachments successfully publishes unpublished files.
	 */
	public function testPublishObjectAttachmentsSuccess(): void {
		$objectData = [
			'@self' => [
				'uuid' => 'obj-uuid',
				'id' => 1,
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$objectEntity = new ObjectEntity();

		$files = [
			['name' => 'doc.pdf', 'path' => 'files/doc.pdf', 'share_token' => ''],
			['name' => 'image.png', 'path' => 'files/image.png', 'share_token' => 'existing-token'],
		];

		$mockFileService = $this->createMock(FileService::class);
		$mockFileService->method('createShareLink')
			->willReturn('https://example.com/share/abc');

		$mockFileMapper = $this->createMock(FileMapper::class);
		$mockFileMapper->method('getFilesForObject')
			->willReturn($files);

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')
			->willReturn($objectEntity);

		$this->containerMock->method('get')
			->willReturnCallback(function (string $class) use ($mockObjectService, $mockFileService, $mockFileMapper) {
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $mockFileService;
				}

				if ($class === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $mockFileMapper;
				}

				return $mockObjectService;
			});

		$result = $this->invokePrivateMethod($this->eventService, 'publishObjectAttachments', [$objectData]);

		$this->assertEquals(1, $result['published']);
		$this->assertEquals(1, $result['skipped']);
		$this->assertEmpty($result['errors']);

	}//end testPublishObjectAttachmentsSuccess()

	/**
	 * The attachment publishing of one object over the given files and their stored windows.
	 *
	 * @param array $files   The files FileMapper lists.
	 * @param mixed $windows The window rows by file id, or a Throwable findByFileIds throws.
	 *
	 * @return array{result: array, shared: array<int, string>}
	 */
	private function publishAttachmentsOver(array $files, mixed $windows): array {
		$this->appManagerMock->method('getInstalledApps')->willReturn(['openregister']);
		$shared = new \ArrayObject();

		$mockFileService = $this->createMock(FileService::class);
		$mockFileService->method('createShareLink')->willReturnCallback(
			static function (string $path) use ($shared): string {
				$shared[] = $path;
				return 'https://example.com/s/' . count($shared);
			}
		);

		$mockFileMapper = $this->createMock(FileMapper::class);
		$mockFileMapper->method('getFilesForObject')->willReturn($files);
		if ($windows instanceof \Throwable) {
			$mockFileMapper->method('findByFileIds')->willThrowException($windows);
		} else {
			$mockFileMapper->method('findByFileIds')->with(array_map(static fn (array $f): int => (int)$f['fileid'], $files))->willReturn($windows);
		}

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')->willReturn(new ObjectEntity());

		$this->containerMock->method('get')->willReturnCallback(
			static fn (string $class): object => match ($class) {
				'OCA\OpenRegister\Service\FileService' => $mockFileService,
				'OCA\OpenRegister\Files\Db\FileMapper' => $mockFileMapper,
				default => $mockObjectService,
			}
		);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObjectAttachments', [['@self' => ['uuid' => 'obj-uuid', 'id' => 1]]]);

		return ['result' => $result, 'shared' => $shared->getArrayCopy()];
	}//end publishAttachmentsOver()

	/**
	 * A stored window row ending at the given moment, or open-ended.
	 *
	 * @param string|null $end The depublication moment.
	 *
	 * @return object
	 */
	private static function windowEnding(?string $end): object {
		return new class($end) {
			public function __construct(private ?string $end) {
			}

			public function getDepublished(): ?\DateTime {
				return $this->end === null ? null : new \DateTime($this->end);
			}
		};
	}//end windowEnding()

	/**
	 * REQ-ATT-104: auto-publishing never shares a file whose own window has ended.
	 */
	public function testAutoPublishSkipsAWithdrawnFile(): void {
		$run = $this->publishAttachmentsOver(
			files: [
				['fileid' => 11, 'name' => 'besluit.pdf', 'path' => 'files/besluit.pdf', 'share_token' => ''],
				['fileid' => 12, 'name' => 'bijlage.pdf', 'path' => 'files/bijlage.pdf', 'share_token' => ''],
				['fileid' => 13, 'name' => 'later.pdf', 'path' => 'files/later.pdf', 'share_token' => ''],
			],
			windows: [
				12 => self::windowEnding('2020-01-01T00:00:00+00:00'),
				13 => self::windowEnding('2999-01-01T00:00:00+00:00'),
			]
		);

		$this->assertSame(['/OpenRegister/files/besluit.pdf', '/OpenRegister/files/later.pdf'], $run['shared']);
		$this->assertSame(['published' => 2, 'skipped' => 1, 'errors' => []], $run['result']);
	}//end testAutoPublishSkipsAWithdrawnFile()

	/**
	 * REQ-ATT-104: when the windows cannot be read, nothing is shared.
	 */
	public function testAutoPublishSharesNothingWhenTheWindowsCannotBeRead(): void {
		$run = $this->publishAttachmentsOver(
			files: [['fileid' => 11, 'name' => 'besluit.pdf', 'path' => 'files/besluit.pdf', 'share_token' => '']],
			windows: new RuntimeException('database is down')
		);

		$this->assertSame([], $run['shared']);
		$this->assertSame(['published' => 0, 'skipped' => 0, 'errors' => ['Failed to access file service: database is down']], $run['result']);
	}//end testAutoPublishSharesNothingWhenTheWindowsCannotBeRead()

	/**
	 * Test publishObjectAttachments returns empty result when object entity is null.
	 */
	public function testPublishObjectAttachmentsNullEntity(): void {
		$objectData = [
			'@self' => [
				'id' => 999,
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$mockFileService = $this->createMock(FileService::class);
		$mockFileMapper = $this->createMock(FileMapper::class);

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')
			->willReturn(null);

		$this->containerMock->method('get')
			->willReturnCallback(function (string $class) use ($mockObjectService, $mockFileService, $mockFileMapper) {
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $mockFileService;
				}

				if ($class === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $mockFileMapper;
				}

				return $mockObjectService;
			});

		$result = $this->invokePrivateMethod($this->eventService, 'publishObjectAttachments', [$objectData]);

		$this->assertEquals(0, $result['published']);
		$this->assertEquals(0, $result['skipped']);

	}//end testPublishObjectAttachmentsNullEntity()

	/**
	 * A frozen publication shares none of its files: nothing reaches the file service (REQ-PWA-003).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 */
	public function testPublishObjectAttachmentsOfAFrozenPublicationSharesNothing(): void {
		$objectData = [
			'@self' => [
				'uuid' => 'obj-uuid',
				'id' => 1,
				'frozen' => ['by' => 'redacteur', 'at' => '2026-11-20T10:00:00+00:00', 'reason' => 'Verkeerde bijlage'],
			],
		];

		$this->appManagerMock->method('getInstalledApps')->willReturn(['openregister']);
		$this->containerMock->expects($this->never())->method('get');

		$result = $this->invokePrivateMethod(object: $this->eventService, methodName: 'publishObjectAttachments', parameters: [$objectData]);

		$this->assertSame(expected: 0, actual: $result['published']);
		$this->assertSame(
			expected: ['Cannot write to this object: it was frozen by redacteur on 2026-11-20T10:00:00+00:00. Unfreeze it before changing it.'],
			actual: $result['errors']
		);

	}//end testPublishObjectAttachmentsOfAFrozenPublicationSharesNothing()

	/**
	 * Test publishObjectAttachments handles file service unavailable.
	 */
	public function testPublishObjectAttachmentsServiceUnavailable(): void {
		$objectData = [
			'@self' => [
				'id' => 1,
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn([]);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObjectAttachments', [$objectData]);

		$this->assertEquals(0, $result['published']);
		$this->assertNotEmpty($result['errors']);
		$this->assertStringContainsString('Failed to access file service', $result['errors'][0]);

	}//end testPublishObjectAttachmentsServiceUnavailable()

	/**
	 * Test publishObjectAttachments records error when share link creation fails.
	 */
	public function testPublishObjectAttachmentsShareLinkFailure(): void {
		$objectData = [
			'@self' => [
				'uuid' => 'obj-uuid',
				'id' => 1,
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$objectEntity = new ObjectEntity();

		$files = [
			['name' => 'doc.pdf', 'path' => 'files/doc.pdf', 'share_token' => ''],
		];

		$mockFileService = $this->createMock(FileService::class);
		$mockFileService->method('createShareLink')
			->willReturn('File not found');

		$mockFileMapper = $this->createMock(FileMapper::class);
		$mockFileMapper->method('getFilesForObject')
			->willReturn($files);

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')
			->willReturn($objectEntity);

		$this->containerMock->method('get')
			->willReturnCallback(function (string $class) use ($mockObjectService, $mockFileService, $mockFileMapper) {
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $mockFileService;
				}

				if ($class === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $mockFileMapper;
				}

				return $mockObjectService;
			});

		$result = $this->invokePrivateMethod($this->eventService, 'publishObjectAttachments', [$objectData]);

		$this->assertEquals(0, $result['published']);
		$this->assertNotEmpty($result['errors']);
		$this->assertStringContainsString('Failed to create share link', $result['errors'][0]);

	}//end testPublishObjectAttachmentsShareLinkFailure()

	/**
	 * Test publishObjectAttachments handles share link exception.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-a-failing-share-does-not-break-the-originating-operation
	 */
	public function testPublishObjectAttachmentsShareLinkException(): void {
		$objectData = [
			'@self' => [
				'uuid' => 'obj-uuid',
				'id' => 1,
			],
		];

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$objectEntity = new ObjectEntity();

		$files = [
			['name' => 'doc.pdf', 'path' => 'files/doc.pdf', 'share_token' => ''],
		];

		$mockFileService = $this->createMock(FileService::class);
		$mockFileService->method('createShareLink')
			->willThrowException(new \Exception('Share creation failed'));

		$mockFileMapper = $this->createMock(FileMapper::class);
		$mockFileMapper->method('getFilesForObject')
			->willReturn($files);

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')
			->willReturn($objectEntity);

		$this->containerMock->method('get')
			->willReturnCallback(function (string $class) use ($mockObjectService, $mockFileService, $mockFileMapper) {
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $mockFileService;
				}

				if ($class === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $mockFileMapper;
				}

				return $mockObjectService;
			});

		$result = $this->invokePrivateMethod($this->eventService, 'publishObjectAttachments', [$objectData]);

		$this->assertEquals(0, $result['published']);
		$this->assertNotEmpty($result['errors']);
		$this->assertStringContainsString('Failed to publish file', $result['errors'][0]);

	}//end testPublishObjectAttachmentsShareLinkException()

	// ===== handleObjectCreateEvents tests =====

	/**
	 * Test handleObjectCreateEvents with empty objects array.
	 */
	public function testHandleObjectCreateEventsEmpty(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => false,
				'auto_publish_attachments' => false,
			]);

		$result = $this->eventService->handleObjectCreateEvents([]);

		$this->assertEquals(0, $result['processed']);
		$this->assertEquals(0, $result['published']);
		$this->assertEquals(0, $result['attachmentsPublished']);
		$this->assertEmpty($result['errors']);
		$this->assertEmpty($result['details']);

	}//end testHandleObjectCreateEventsEmpty()

	/**
	 * Test handleObjectCreateEvents with auto-publish disabled.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-no-work-when-both-options-are-off
	 */
	public function testHandleObjectCreateEventsAutoPublishDisabled(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => false,
				'auto_publish_attachments' => false,
			]);

		$objects = [
			[
				'@self' => [
					'id' => 1,
					'published' => '2024-01-01T00:00:00+00:00',
				],
			],
		];

		$result = $this->eventService->handleObjectCreateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(0, $result['published']);
		$this->assertCount(1, $result['details']);

	}//end testHandleObjectCreateEventsAutoPublishDisabled()

	/**
	 * Test handleObjectCreateEvents with auto-publish enabled and object matches catalog.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-object-creation-triggers-auto-publishing
	 */
	public function testHandleObjectCreateEventsAutoPublishSuccess(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => true,
				'auto_publish_attachments' => false,
			]);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$catalogMock = new class {
			public function jsonSerialize(): array {
				return [
					'registers' => [1],
					'schemas' => [2],
				];
			}
		};

		// Publishing now persists via saveObject (the removed publish() predicate
		// is gone); it sets the object's publicationDate under the RBAC model.
		$mockObjectService = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['searchObjects', 'saveObject'])
			->getMock();
		$mockObjectService->method('searchObjects')
			->willReturn([$catalogMock]);
		$mockObjectService->method('saveObject')
			->willReturn(new ObjectEntity());

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$this->settingsServiceMock->method('getSettings')
			->willReturn([
				'configuration' => [
					'catalog_register' => '100',
					'catalog_schema' => '200',
				],
			]);

		$objects = [
			[
				'@self' => [
					'id' => 1,
					'uuid' => 'uuid-1',
					'register' => '1',
					'schema' => '2',
				],
			],
		];

		$result = $this->eventService->handleObjectCreateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(1, $result['published']);
		$this->assertContains('object_published', $result['details'][0]['actions']);

	}//end testHandleObjectCreateEventsAutoPublishSuccess()

	/**
	 * Test handleObjectCreateEvents with auto-publish enabled but publish fails.
	 */
	public function testHandleObjectCreateEventsAutoPublishFails(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => true,
				'auto_publish_attachments' => false,
			]);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$catalogMock = new class {
			public function jsonSerialize(): array {
				return [
					'registers' => [1],
					'schemas' => [2],
				];
			}
		};

		$mockObjectService = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['searchObjects', 'saveObject'])
			->getMock();
		$mockObjectService->method('searchObjects')
			->willReturn([$catalogMock]);
		$mockObjectService->method('saveObject')
			->willThrowException(new \Exception('Publish failed'));

		$this->containerMock->method('get')
			->willReturn($mockObjectService);

		$this->settingsServiceMock->method('getSettings')
			->willReturn([
				'configuration' => [
					'catalog_register' => '100',
					'catalog_schema' => '200',
				],
			]);

		$objects = [
			[
				'@self' => [
					'id' => 1,
					'register' => '1',
					'schema' => '2',
				],
			],
		];

		$result = $this->eventService->handleObjectCreateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(0, $result['published']);
		$this->assertNotEmpty($result['details'][0]['errors']);

	}//end testHandleObjectCreateEventsAutoPublishFails()

	/**
	 * Test handleObjectCreateEvents with auto-publish attachments on published object.
	 */
	public function testHandleObjectCreateEventsAutoPublishAttachments(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => false,
				'auto_publish_attachments' => true,
			]);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$objectEntity = new ObjectEntity();

		$files = [
			['name' => 'doc.pdf', 'path' => 'files/doc.pdf', 'share_token' => ''],
		];

		$mockFileService = $this->createMock(FileService::class);
		$mockFileService->method('createShareLink')
			->willReturn('https://example.com/share/abc');

		$mockFileMapper = $this->createMock(FileMapper::class);
		$mockFileMapper->method('getFilesForObject')
			->willReturn($files);

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')
			->willReturn($objectEntity);

		$this->containerMock->method('get')
			->willReturnCallback(function (string $class) use ($mockObjectService, $mockFileService, $mockFileMapper) {
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $mockFileService;
				}

				if ($class === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $mockFileMapper;
				}

				return $mockObjectService;
			});

		$objects = [
			[
				// Published under the RBAC model (past publicationDate).
				'publicationDate' => '2024-01-15T10:00:00+00:00',
				'@self' => [
					'id' => 1,
					'uuid' => 'uuid-1',
				],
			],
		];

		$result = $this->eventService->handleObjectCreateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(1, $result['attachmentsPublished']);
		$this->assertContains('attachments_processed', $result['details'][0]['actions']);

	}//end testHandleObjectCreateEventsAutoPublishAttachments()

	/**
	 * Test handleObjectCreateEvents catches per-object exceptions.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-exception-does-not-break-the-or-operation
	 */
	public function testHandleObjectCreateEventsPerObjectException(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => false,
				'auto_publish_attachments' => true,
			]);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn([]);

		$objects = [
			[
				// Published under the RBAC model: past publicationDate -> the
				// attachment branch runs and fails because OR is not installed.
				'publicationDate' => '2024-01-15T10:00:00+00:00',
				'@self' => [
					'id' => 1,
				],
			],
		];

		$result = $this->eventService->handleObjectCreateEvents($objects);

		// Should still process but record the error in details.
		$this->assertNotEmpty($result['details'][0]['errors']);

	}//end testHandleObjectCreateEventsPerObjectException()

	/**
	 * Test handleObjectCreateEvents throws RuntimeException on outer failure.
	 */
	public function testHandleObjectCreateEventsOuterException(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willThrowException(new \Exception('Settings failed'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Failed to handle object create events');

		$this->eventService->handleObjectCreateEvents([['@self' => ['id' => 1]]]);

	}//end testHandleObjectCreateEventsOuterException()

	/**
	 * Test handleObjectCreateEvents with object id fallback to 'unknown'.
	 */
	public function testHandleObjectCreateEventsUnknownObjectId(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_objects' => false,
				'auto_publish_attachments' => false,
			]);

		$objects = [
			['@self' => []],
		];

		$result = $this->eventService->handleObjectCreateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals('unknown', $result['details'][0]['objectId']);

	}//end testHandleObjectCreateEventsUnknownObjectId()

	// ===== handleObjectUpdateEvents tests =====

	/**
	 * Test handleObjectUpdateEvents with empty objects array.
	 */
	public function testHandleObjectUpdateEventsEmpty(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_attachments' => false,
			]);

		$result = $this->eventService->handleObjectUpdateEvents([]);

		$this->assertEquals(0, $result['processed']);
		$this->assertEquals(0, $result['published']);
		$this->assertEquals(0, $result['attachmentsPublished']);
		$this->assertEmpty($result['errors']);

	}//end testHandleObjectUpdateEventsEmpty()

	/**
	 * Test handleObjectUpdateEvents with auto-publish attachments disabled.
	 */
	public function testHandleObjectUpdateEventsAttachmentsDisabled(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_attachments' => false,
			]);

		$objects = [
			[
				'@self' => [
					'id' => 1,
					'published' => '2024-01-15T10:00:00+00:00',
				],
			],
		];

		$result = $this->eventService->handleObjectUpdateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(0, $result['attachmentsPublished']);

	}//end testHandleObjectUpdateEventsAttachmentsDisabled()

	/**
	 * Test handleObjectUpdateEvents with auto-publish attachments on published object.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-object-update-triggers-auto-publishing
	 */
	public function testHandleObjectUpdateEventsWithAttachments(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_attachments' => true,
			]);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn(['openregister']);

		$objectEntity = new ObjectEntity();

		$files = [
			['name' => 'report.pdf', 'path' => 'files/report.pdf', 'share_token' => ''],
		];

		$mockFileService = $this->createMock(FileService::class);
		$mockFileService->method('createShareLink')
			->willReturn('https://example.com/share/xyz');

		$mockFileMapper = $this->createMock(FileMapper::class);
		$mockFileMapper->method('getFilesForObject')
			->willReturn($files);

		$mockObjectService = $this->createMock(ObjectService::class);
		$mockObjectService->method('find')
			->willReturn($objectEntity);

		$this->containerMock->method('get')
			->willReturnCallback(function (string $class) use ($mockObjectService, $mockFileService, $mockFileMapper) {
				if ($class === 'OCA\OpenRegister\Service\FileService') {
					return $mockFileService;
				}

				if ($class === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $mockFileMapper;
				}

				return $mockObjectService;
			});

		$objects = [
			[
				// Published under the RBAC model (past publicationDate).
				'publicationDate' => '2024-01-15T10:00:00+00:00',
				'@self' => [
					'id' => 1,
					'uuid' => 'uuid-1',
				],
			],
		];

		$result = $this->eventService->handleObjectUpdateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(1, $result['attachmentsPublished']);

	}//end testHandleObjectUpdateEventsWithAttachments()

	/**
	 * Test handleObjectUpdateEvents skips unpublished objects.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-update-only-publishes-attachments-for-published-objects
	 */
	public function testHandleObjectUpdateEventsSkipsUnpublishedObjects(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_attachments' => true,
			]);

		$objects = [
			[
				'@self' => [
					'id' => 1,
				],
			],
		];

		$result = $this->eventService->handleObjectUpdateEvents($objects);

		$this->assertEquals(1, $result['processed']);
		$this->assertEquals(0, $result['attachmentsPublished']);

	}//end testHandleObjectUpdateEventsSkipsUnpublishedObjects()

	/**
	 * Test handleObjectUpdateEvents catches per-object exceptions.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#scenario-exception-does-not-break-the-or-operation
	 */
	public function testHandleObjectUpdateEventsPerObjectException(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_attachments' => true,
			]);

		$this->appManagerMock->method('getInstalledApps')
			->willReturn([]);

		$objects = [
			[
				// Published under the RBAC model: past publicationDate -> the
				// attachment branch runs and fails because OR is not installed.
				'publicationDate' => '2024-01-15T10:00:00+00:00',
				'@self' => [
					'id' => 1,
				],
			],
		];

		$result = $this->eventService->handleObjectUpdateEvents($objects);

		// Should still process but record the error in details.
		$this->assertNotEmpty($result['details'][0]['errors']);

	}//end testHandleObjectUpdateEventsPerObjectException()

	/**
	 * Test handleObjectUpdateEvents throws RuntimeException on outer failure.
	 */
	public function testHandleObjectUpdateEventsOuterException(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willThrowException(new \Exception('Settings failed'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Failed to handle object update events');

		$this->eventService->handleObjectUpdateEvents([['@self' => ['id' => 1]]]);

	}//end testHandleObjectUpdateEventsOuterException()

	/**
	 * Test handleObjectUpdateEvents with multiple objects mixed published/unpublished.
	 */
	public function testHandleObjectUpdateEventsMultipleObjects(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn([
				'auto_publish_attachments' => false,
			]);

		$objects = [
			['@self' => ['id' => 1, 'published' => '2024-01-15T10:00:00+00:00']],
			['@self' => ['id' => 2]],
			['@self' => ['id' => 3, 'published' => '2024-02-15T10:00:00+00:00']],
		];

		$result = $this->eventService->handleObjectUpdateEvents($objects);

		$this->assertEquals(3, $result['processed']);
		$this->assertCount(3, $result['details']);

	}//end testHandleObjectUpdateEventsMultipleObjects()

	/**
	 * An object that fails while it is processed is reported on its own, and the next object is still processed.
	 */
	public function testAFailingObjectIsReportedAndTheNextOneStillRuns(): void {
		$this->settingsServiceMock->method('getPublishingOptions')
			->willReturn(['auto_publish_objects' => false, 'auto_publish_attachments' => true]);

		$unreadableDate = new class {
			public function __toString(): string {
				throw new \RuntimeException('date unreadable');
			}
		};

		foreach (['handleObjectCreateEvents', 'handleObjectUpdateEvents'] as $handler) {
			$result = $this->eventService->$handler(
				[
					['publicationDate' => $unreadableDate, '@self' => ['id' => 'bad']],
					['@self' => ['id' => 'fine']],
				]
			);

			$this->assertSame(1, $result['processed'], $handler);
			$this->assertSame(['Error processing object bad: date unreadable'], $result['errors'], $handler);
			$this->assertSame(['objectId' => 'bad', 'actions' => [], 'errors' => ['date unreadable']], $result['details'][0], $handler);
			$this->assertSame(['objectId' => 'fine', 'actions' => [], 'errors' => []], $result['details'][1], $handler);
		}
	}//end testAFailingObjectIsReportedAndTheNextOneStillRuns()

	/**
	 * REQ-PLC-003: auto-publishing a publication runs its publish transition with the date, and saves nothing itself.
	 *
	 * @return void
	 */
	public function testPublishObjectRunsTheTransition(): void {
		$objectData = ['title' => 'Besluit', 'status' => 'approved', '@self' => ['id' => 'pub-1', 'register' => '10', 'schema' => '20']];
		$this->appManagerMock->method('getInstalledApps')->willReturn(['openregister']);
		$this->settingsServiceMock->method('getSettings')->willReturn(['configuration' => ['publication_schema' => '20']]);

		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->never())->method('saveObject');
		$publisher = $this->createMock(\OCA\OpenCatalogi\Service\Publication\PublishTransition::class);
		$publisher->expects($this->once())->method('publish')
			->with('pub-1', 'approved', $this->callback(static fn (string $date): bool => \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $date) !== false))
			->willReturn(new \stdClass());
		$this->containerMock->method('get')->willReturnCallback(
			static fn (string $id): object => $id === \OCA\OpenCatalogi\Service\Publication\PublishTransition::class ? $publisher : $objects
		);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData]);

		$this->assertTrue($result['success']);
		$this->assertSame('pub-1', $result['objectId']);
	}//end testPublishObjectRunsTheTransition()

	/**
	 * REQ-PLC-003: a refused publish transition is reported as a failed publish and writes no date.
	 *
	 * @return void
	 */
	public function testARefusedPublishTransitionIsReported(): void {
		$objectData = ['status' => 'draft', '@self' => ['id' => 'pub-2', 'register' => '10', 'schema' => '20']];
		$this->appManagerMock->method('getInstalledApps')->willReturn(['openregister']);
		$this->settingsServiceMock->method('getSettings')->willReturn(['configuration' => ['publication_schema' => '20']]);

		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->never())->method('saveObject');
		$publisher = $this->createMock(\OCA\OpenCatalogi\Service\Publication\PublishTransition::class);
		$publisher->method('publish')->willThrowException(new \OCA\OpenCatalogi\Service\Publication\PublishRefusedException(state: 'draft'));
		$this->containerMock->method('get')->willReturnCallback(
			static fn (string $id): object => $id === \OCA\OpenCatalogi\Service\Publication\PublishTransition::class ? $publisher : $objects
		);

		$result = $this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData]);

		$this->assertFalse($result['success']);
		$this->assertSame('The transition publish is not allowed from the state draft.', $result['error']);
	}//end testARefusedPublishTransitionIsReported()

	/**
	 * Auto-publishing an object of another schema still saves its publication date directly.
	 *
	 * @return void
	 */
	public function testAnotherSchemaIsStillSaved(): void {
		$objectData = ['title' => 'Dienst', '@self' => ['id' => 'obj-3', 'register' => '10', 'schema' => '30']];
		$this->appManagerMock->method('getInstalledApps')->willReturn(['openregister']);
		$this->settingsServiceMock->method('getSettings')->willReturn(['configuration' => ['publication_schema' => '20']]);

		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('saveObject');
		$this->containerMock->method('get')->willReturn($objects);

		$this->assertTrue($this->invokePrivateMethod($this->eventService, 'publishObject', [$objectData])['success']);
	}//end testAnotherSchemaIsStillSaved()
}//end class
