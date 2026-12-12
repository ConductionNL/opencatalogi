<?php

/**
 * OpenCatalogi Catalog Cache Event Listener.
 *
 * This file contains the listener class for handling catalog object events from OpenRegister
 * to manage cache invalidation and warmup.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 */

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Service\Publication\CatalogSchemaSlugs;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Event listener for catalog object events from OpenRegister.
 *
 * Listens to object creation, update, and deletion events and manages
 * the catalog cache accordingly through invalidation and warmup operations.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-11-25-catalogs/tasks.md#task-7
 */
class CatalogCacheEventListener implements IEventListener {
	/**
	 * CatalogCacheEventListener constructor.
	 *
	 * The collaborators are injected rather than looked up on the global server
	 * at handle time: the listener is only built when a catalog event fires, so
	 * nothing here runs at boot, and a unit test can hand in its own doubles.
	 *
	 * @param CatalogiServiceInterface $catalogiService Owns the catalog cache.
	 * @param IAppConfig $appConfig Holds the catalog schema and register ids.
	 * @param LoggerInterface $logger Logger for cache operations and failures.
	 * @param CatalogSchemaSlugs $schemaSlugs Forgets which catalogue lists which schema on every catalogue write.
	 */
	public function __construct(
		private readonly CatalogiServiceInterface $catalogiService,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly CatalogSchemaSlugs $schemaSlugs,
	) {

	}//end __construct()

	/**
	 * Extract the object entity from the event based on event type.
	 *
	 * @param Event $event The event object.
	 *
	 * @return object|null The object entity or null if event type is unsupported.
	 *
	 * @psalm-suppress TypeDoesNotContainType — OpenRegister events extend Event
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function extractObjectFromEvent(Event $event): ?object {
		if ($event instanceof ObjectCreatedEvent) {
			return $event->getObject();
		}

		if ($event instanceof ObjectUpdatedEvent) {
			return $event->getNewObject();
		}

		if ($event instanceof ObjectDeletedEvent) {
			return $event->getObject();
		}

		return null;
	}//end extractObjectFromEvent()

	/**
	 * Handle the event when a catalog object is created, updated, or deleted.
	 *
	 * This method checks if the event relates to a catalog object and performs
	 * appropriate cache operations (invalidation and warmup).
	 *
	 * @param Event $event The event object containing the ObjectEntity.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function handle(Event $event): void {
		try {
			$this->refreshIfCatalog(event: $event);
		} catch (\Exception $e) {
			// Log unexpected errors and continue gracefully.
			$this->logger->error(
				message: 'OpenCatalogi: Exception in catalog cache event listener: ' . $e->getMessage(),
				context: ['exception' => $e]
			);
		}//end try

	}//end handle()

	/**
	 * Refresh the cache of the catalog the event is about; any other object, or
	 * a catalog without a slug, is left alone.
	 *
	 * @param Event $event The object event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function refreshIfCatalog(Event $event): void {
		$objectEntity = $this->extractObjectFromEvent(event: $event);
		if ($objectEntity === null || $this->isCatalogObject(objectEntity: $objectEntity) === false) {
			return;
		}

		// Any catalogue write may change which catalogue lists which schema.
		$this->schemaSlugs->forget();

		$catalogData = $objectEntity->jsonSerialize();
		if (isset($catalogData['slug']) === false) {
			return;
		}

		$this->refreshCatalogCache(
			event: $event,
			catalog: ['entity' => $objectEntity, 'slug' => $catalogData['slug']]
		);
	}//end refreshIfCatalog()

	/**
	 * Whether an object sits in the configured catalog schema and register.
	 *
	 * @param object $objectEntity The object from the event.
	 *
	 * @return bool True for a catalog object.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function isCatalogObject(object $objectEntity): bool {
		$catalogSchema = $this->appConfig->getValueString(
			app: 'opencatalogi',
			key: 'catalog_schema',
			default: ''
		);
		$catalogRegister = $this->appConfig->getValueString(
			app: 'opencatalogi',
			key: 'catalog_register',
			default: ''
		);

		return $objectEntity->getSchema() === $catalogSchema
			&& $objectEntity->getRegister() === $catalogRegister;

	}//end isCatalogObject()

	/**
	 * Invalidate the cache of a deleted catalog, or warm up the cache of a created or updated one.
	 *
	 * @param Event $event The object event.
	 * @param array{entity: object, slug: mixed} $catalog The catalog object and its slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function refreshCatalogCache(Event $event, array $catalog): void {
		if ($event instanceof ObjectDeletedEvent) {
			$this->catalogiService->invalidateCatalogCache($catalog['slug']);
			$this->logger->info(
				message: 'OpenCatalogi: Catalog cache invalidated after deletion',
				context: ['catalogId' => $catalog['entity']->getUuid(), 'slug' => $catalog['slug']]
			);
			return;
		}

		$this->warmUp(event: $event, catalog: $catalog);
	}//end refreshCatalogCache()

	/**
	 * Warm up the cache of a created or updated catalog and log which it was.
	 *
	 * @param Event                              $event   The object event.
	 * @param array{entity: object, slug: mixed} $catalog The catalog object and its slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function warmUp(Event $event, array $catalog): void {
		$this->catalogiService->warmupCatalogCache($catalog['slug']);
		$eventType = 'update';
		if ($event instanceof ObjectCreatedEvent) {
			$eventType = 'creation';
		}

		$this->logger->info(
			message: 'OpenCatalogi: Catalog cache warmed up after ' . $eventType,
			context: ['catalogId' => $catalog['entity']->getUuid(), 'slug' => $catalog['slug']]
		);

	}//end warmUp()
}//end class
