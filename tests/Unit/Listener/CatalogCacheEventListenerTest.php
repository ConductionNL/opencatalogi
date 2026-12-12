<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\CatalogCacheEventListener;
use OCA\OpenCatalogi\Service\Publication\CatalogSchemaSlugs;
use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for CatalogCacheEventListener.
 */
class CatalogCacheEventListenerTest extends TestCase {
	private CatalogCacheEventListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->listener = new CatalogCacheEventListener(
			$this->createMock(CatalogiService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(CatalogSchemaSlugs::class),
		);
	}

	/**
	 * Create a mock ObjectEntity with magic method support.
	 */
	private function createObjectEntityMock(
		string $schema = 'cat-schema',
		string $register = 'cat-reg',
		string $uuid = 'test-uuid',
		?string $slug = 'test-slug',
	): ObjectEntity&MockObject {
		// ObjectEntity really declares jsonSerialize(), and — since OpenRegister
		// published its ObjectService/ObjectEntity interfaces — getUuid(),
		// getRegister() and getSchema() as well. They used to be magic, served by
		// OCP\AppFramework\Db\Entity::__call(), and were doubled with addMethods();
		// addMethods() now throws CannotUseAddMethodsException because the methods
		// exist. Which builder is correct is decided by the real class, so this must
		// move whenever it does.
		$entity = $this->getMockBuilder(ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['jsonSerialize', 'getUuid', 'getRegister', 'getSchema'])
			->getMock();

		$entity->method('getSchema')->willReturn($schema);
		$entity->method('getRegister')->willReturn($register);
		$entity->method('getUuid')->willReturn($uuid);
		$serializeData = [];
		if ($slug !== null) {
			$serializeData['slug'] = $slug;
		}
		$entity->method('jsonSerialize')->willReturn($serializeData);
		return $entity;
	}

	/**
	 * Build the listener around per-test doubles.
	 *
	 * The listener takes its collaborators through the constructor, so each
	 * test builds its own instance instead of registering mocks on the global
	 * server (which never resets between tests).
	 */
	private function buildListener(
		CatalogiService $catalogiService,
		IAppConfig $appConfig,
		LoggerInterface $logger,
		?CatalogSchemaSlugs $schemaSlugs = null,
	): void {
		$this->listener = new CatalogCacheEventListener($catalogiService, $appConfig, $logger, $schemaSlugs ?? $this->createMock(CatalogSchemaSlugs::class));
	}

	/**
	 * Create a mock IAppConfig.
	 */
	private function createMockAppConfig(string $catalogSchema = 'cat-schema', string $catalogRegister = 'cat-reg'): IAppConfig&MockObject {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(function (string $app, string $key, string $default) use ($catalogSchema, $catalogRegister) {
				if ($key === 'catalog_schema') {
					return $catalogSchema;
				}
				if ($key === 'catalog_register') {
					return $catalogRegister;
				}
				return $default;
			});
		return $appConfig;
	}

	public function testHandleIgnoresUnsupportedEvent(): void {
		$event = $this->createMock(Event::class);
		$this->listener->handle($event);
		$this->assertTrue(true);
	}

	/**
	 * Every catalogue write, a slugless one too, forgets which catalogue lists which schema;
	 * a write to any other object does not.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-carries-its-public-page-and-its-officer-page-req-pts-001
	 */
	public function testACatalogueWriteForgetsTheCatalogueSchemas(): void {
		$schemaSlugs = $this->createMock(CatalogSchemaSlugs::class);
		$schemaSlugs->expects($this->exactly(4))->method('forget');
		$this->buildListener($this->createMock(CatalogiService::class), $this->createMockAppConfig('cat-schema', 'cat-reg'), $this->createMock(LoggerInterface::class), $schemaSlugs);

		$this->listener->handle(new ObjectCreatedEvent($this->createObjectEntityMock('cat-schema', 'cat-reg', 'u1', 'a')));
		$this->listener->handle(new ObjectUpdatedEvent($this->createObjectEntityMock('cat-schema', 'cat-reg', 'u1', 'a'), null));
		$this->listener->handle(new ObjectDeletedEvent($this->createObjectEntityMock('cat-schema', 'cat-reg', 'u1', 'a')));
		$this->listener->handle(new ObjectCreatedEvent($this->createObjectEntityMock('cat-schema', 'cat-reg', 'u2', null)));
		$this->listener->handle(new ObjectCreatedEvent($this->createObjectEntityMock('other-schema', 'cat-reg', 'u3', 'b')));
		$this->listener->handle(new ObjectCreatedEvent($this->createObjectEntityMock('cat-schema', 'other-reg', 'u4', 'c')));
	}

	public function testHandleWarmsUpCacheOnObjectCreated(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->once())
			->method('warmupCatalogCache')
			->with('my-catalog');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('info')
			->with($this->stringContains('Catalog cache warmed up after creation'));

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock('cat-schema', 'cat-reg', 'uuid-1', 'my-catalog');
		$event = new ObjectCreatedEvent($entity);
		$this->listener->handle($event);
	}

	public function testHandleWarmsUpCacheOnObjectUpdated(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->once())
			->method('warmupCatalogCache')
			->with('updated-catalog');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('info')
			->with($this->stringContains('Catalog cache warmed up after update'));

		$this->buildListener($catalogiService, $appConfig, $logger);

		$newEntity = $this->createObjectEntityMock('cat-schema', 'cat-reg', 'uuid-2', 'updated-catalog');
		$event = new ObjectUpdatedEvent($newEntity, null);
		$this->listener->handle($event);
	}

	public function testHandleInvalidatesCacheOnObjectDeleted(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->once())
			->method('invalidateCatalogCache')
			->with('deleted-catalog');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('info')
			->with($this->stringContains('Catalog cache invalidated after deletion'));

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock('cat-schema', 'cat-reg', 'uuid-3', 'deleted-catalog');
		$event = new ObjectDeletedEvent($entity);
		$this->listener->handle($event);
	}

	public function testHandleIgnoresNonCatalogObjectDifferentSchema(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->never())->method('warmupCatalogCache');
		$catalogiService->expects($this->never())->method('invalidateCatalogCache');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock('other-schema', 'cat-reg', 'uuid-4', 'some-slug');
		$event = new ObjectCreatedEvent($entity);
		$this->listener->handle($event);
		$this->assertTrue(true);
	}

	public function testHandleIgnoresNonCatalogObjectDifferentRegister(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->never())->method('warmupCatalogCache');
		$catalogiService->expects($this->never())->method('invalidateCatalogCache');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock('cat-schema', 'other-reg', 'uuid-5', 'some-slug');
		$event = new ObjectCreatedEvent($entity);
		$this->listener->handle($event);
		$this->assertTrue(true);
	}

	public function testHandleSkipsCacheWhenNoSlug(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->never())->method('warmupCatalogCache');
		$catalogiService->expects($this->never())->method('invalidateCatalogCache');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock('cat-schema', 'cat-reg', 'uuid-6', null);
		$event = new ObjectCreatedEvent($entity);
		$this->listener->handle($event);
		$this->assertTrue(true);
	}

	public function testHandleDeletionWithNoSlug(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->expects($this->never())->method('invalidateCatalogCache');

		$appConfig = $this->createMockAppConfig('cat-schema', 'cat-reg');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock('cat-schema', 'cat-reg', 'uuid-7', null);
		$event = new ObjectDeletedEvent($entity);
		$this->listener->handle($event);
		$this->assertTrue(true);
	}

	public function testHandleCatchesExceptionAndLogs(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willThrowException(new \RuntimeException('Config broken'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with($this->stringContains('Exception in catalog cache event listener'));

		$this->buildListener($catalogiService, $appConfig, $logger);

		$entity = $this->createObjectEntityMock();
		$event = new ObjectCreatedEvent($entity);
		$this->listener->handle($event);
	}

	public function testHandleCatchesExceptionFromCacheWarmup(): void {
		$catalogiService = $this->createMock(CatalogiService::class);
		$catalogiService->method('warmupCatalogCache')
			->willThrowException(new \RuntimeException('Cache unavailable'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$logger->expects($this->once())
			->method('error')
			->with($this->stringContains('Exception in catalog cache event listener'));

		$this->buildListener($catalogiService, $this->createMockAppConfig('cat-schema', 'cat-reg'), $logger);

		$entity = $this->createObjectEntityMock();
		$event = new ObjectCreatedEvent($entity);
		$this->listener->handle($event);
	}
}
