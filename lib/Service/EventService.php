<?php

/**
 * OpenCatalogi Event Service
 *
 * This file contains the service class for handling events in the OpenCatalogi application.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec openspec/specs/auto-publishing/spec.md
 * @spec openspec/specs/auto-publishing/spec.md
 * @spec openspec/specs/auto-publishing/spec.md
 * @spec openspec/specs/auto-publishing/spec.md
 * @spec openspec/specs/auto-publishing/spec.md
 * @spec openspec/specs/auto-publishing/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\EventServiceInterface;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Service for handling events and auto-publishing logic.
 *
 * Provides functionality for processing object creation and update events,
 * implementing auto-publishing features based on configuration settings.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 *
 * @spec openspec/specs/auto-publishing/spec.md
 */
class EventService implements EventServiceInterface {

	/**
	 * The tally of an event before any object is processed.
	 *
	 * @var array<string, mixed>
	 */
	private const EMPTY_RESULTS = [
		'processed' => 0,
		'published' => 0,
		'attachmentsPublished' => 0,
		'errors' => [],
		'details' => [],
	];

	/**
	 * The counts and error of one object before it is processed.
	 *
	 * @var array<string, mixed>
	 */
	private const EMPTY_OUTCOME = [
		'processed' => 0,
		'published' => 0,
		'attachmentsPublished' => 0,
		'error' => null,
	];
	use ChecksPublicationWindow;

	/**
	 * EventService constructor.
	 *
	 * @param ContainerInterface $container Container for dependency injection.
	 * @param IAppManager $appManager App manager interface.
	 * @param SettingsService $settingsService Settings service for configuration access.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly SettingsService $settingsService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Attempts to retrieve the OpenRegister object service from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The OpenRegister service if available, null otherwise.
	 * @throws \RuntimeException If the service is not available.
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       ObjectService from the container; pure framework plumbing, no domain behavior.
	 */
	public function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService');
		}

		throw new RuntimeException('OpenRegister object service is not available.');
	}//end getObjectService()

	/**
	 * Attempts to retrieve the OpenRegister file service from the container.
	 *
	 * @return \OCA\OpenRegister\Service\FileService|null The OpenRegister file service if available, null otherwise.
	 * @throws \RuntimeException If the service is not available.
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       FileService from the container; pure framework plumbing, no domain behavior.
	 */
	public function getFileService(): ?\OCA\OpenRegister\Service\FileService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Service\FileService');
		}

		throw new RuntimeException('OpenRegister file service is not available.');
	}//end getFileService()

	/**
	 * Get the FileMapper from the container.
	 *
	 * This method provides access to the FileMapper for direct database access
	 * to file information without triggering object updates.
	 *
	 * @return \OCA\OpenRegister\Files\Db\FileMapper The FileMapper instance.
	 * @throws \RuntimeException If the FileMapper is not available.
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       FileMapper from the container; pure framework plumbing, no domain behavior.
	 */
	public function getFileMapper(): ?\OCA\OpenRegister\Files\Db\FileMapper {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Files\Db\FileMapper');
		}

		throw new RuntimeException('OpenRegister FileMapper is not available.');
	}//end getFileMapper()

	/**
	 * Handle object creation events with auto-publishing logic.
	 *
	 * This method processes newly created objects and applies auto-publishing
	 * rules based on the configuration settings.
	 *
	 * @param array $objects Array of created object data.
	 *
	 * @return array Results of the event processing including any auto-publishing actions.
	 * @throws \RuntimeException If event processing fails.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	public function handleObjectCreateEvents(array $objects): array {
		return $this->handleObjectEvents(objects: $objects, event: 'create');
	}//end handleObjectCreateEvents()

	/**
	 * Handle object update events with auto-publishing logic.
	 *
	 * This method processes updated objects and applies auto-publishing
	 * rules based on the configuration settings and object changes.
	 *
	 * @param array $objects Array of updated object data.
	 *
	 * @return array Results of the event processing including any auto-publishing actions.
	 * @throws \RuntimeException If event processing fails.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	public function handleObjectUpdateEvents(array $objects): array {
		return $this->handleObjectEvents(objects: $objects, event: 'update');
	}//end handleObjectUpdateEvents()

	/**
	 * Apply the auto-publish rules to every object of one event and tally the outcome.
	 *
	 * Only a create event may publish the object itself; both events publish the
	 * attachments of an object that is live.
	 *
	 * @param array $objects The event's object data.
	 * @param string $event 'create' or 'update'.
	 *
	 * @return array The processed, published and attachmentsPublished counts, errors and per-object details.
	 * @throws \RuntimeException If the publishing options cannot be read.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function handleObjectEvents(array $objects, string $event): array {
		$results = self::EMPTY_RESULTS;

		try {
			$run = ['event' => $event, 'options' => $this->settingsService->getPublishingOptions()];
			foreach ($objects as $objectData) {
				$results = self::withOutcome(results: $results, outcome: $this->processObject(objectData: $objectData, run: $run));
			}

			return $results;
		} catch (\Exception $e) {
			throw new RuntimeException('Failed to handle object ' . $event . ' events: ' . $e->getMessage());
		}//end try
	}//end handleObjectEvents()

	/**
	 * The event's tally with one object's outcome added.
	 *
	 * @param array $results The tally so far.
	 * @param array $outcome The object's counts, error and detail.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private static function withOutcome(array $results, array $outcome): array {
		foreach (['processed', 'published', 'attachmentsPublished'] as $count) {
			$results[$count] += $outcome[$count];
		}

		if ($outcome['error'] !== null) {
			$results['errors'][] = $outcome['error'];
		}

		$results['details'][] = $outcome['detail'];
		return $results;
	}//end withOutcome()

	/**
	 * Apply the auto-publish rules to one object.
	 *
	 * @param array $objectData The object data.
	 * @param array<string, mixed> $run The event ('create' or 'update') and the publishing options.
	 *
	 * @return array The object's detail, its counts and the error to report, if any.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function processObject(array $objectData, array $run): array {
		$outcome = [
			'detail' => ['objectId' => ($objectData['@self']['id'] ?? 'unknown'), 'actions' => [], 'errors' => []],
		] + self::EMPTY_OUTCOME;

		$context = ['objectData' => $objectData, 'run' => $run];
		try {
			$outcome = $this->withAttachments(outcome: $this->autoPublishObject(outcome: $outcome, context: $context), context: $context);
			$outcome['processed'] = 1;
		} catch (\Exception $e) {
			$outcome['detail']['errors'][] = $e->getMessage();
			$outcome['error'] = 'Error processing object ' . $outcome['detail']['objectId'] . ': ' . $e->getMessage();
		}//end try

		return $outcome;
	}//end processObject()

	/**
	 * The outcome after publishing the attachments of a live object, when the options say so.
	 *
	 * An object without a uuid or id in its @self envelope cannot be looked up, so its
	 * attachments are skipped with a warning and the rest of the batch goes on.
	 *
	 * @param array $outcome The object's outcome so far.
	 * @param array $context The object data and the run (event and publishing options).
	 *
	 * @return array
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function withAttachments(array $outcome, array $context): array {
		$objectData = $context['objectData'];
		if ($context['run']['options']['auto_publish_attachments'] !== true || $this->isObjectPublished(objectData: $objectData) === false) {
			return $outcome;
		}

		if (($objectData['@self']['uuid'] ?? $objectData['@self']['id'] ?? null) === null) {
			$this->logger->warning('OpenCatalogi: skipped the attachments of an object without an id', ['object' => $outcome['detail']['objectId']]);
			return $outcome;
		}

		return $this->publishAttachments(outcome: $outcome, objectData: $objectData);
	}//end withAttachments()

	/**
	 * Publish the object's attachments and record what happened on the outcome.
	 *
	 * @param array $outcome    The outcome so far.
	 * @param array $objectData The published object.
	 *
	 * @return array The outcome.
	 */
	private function publishAttachments(array $outcome, array $objectData): array {
		$attachmentResult = $this->publishObjectAttachments(objectData: $objectData);
		$outcome['detail']['actions'][] = 'attachments_processed';
		$outcome['attachmentsPublished'] = $attachmentResult['published'];
		if ($attachmentResult['published'] > 0) {
			// Sharing files writes no publication: re-evaluate it now (REQ-PTS-002).
			$this->reevaluateCompleteness(id: (string)($objectData['@self']['uuid'] ?? $objectData['@self']['id']));
		}

		$outcome['detail']['errors'] = array_merge($outcome['detail']['errors'], $attachmentResult['errors']);

		return $outcome;
	}//end publishAttachments()

	/**
	 * Re-evaluate a publication's completeness after its files were shared.
	 *
	 * Only a run that shared a file calls this, so the save it may cause
	 * (whose update event shares nothing new) does not call it again.
	 *
	 * @param string $id The publication's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 */
	private function reevaluateCompleteness(string $id): void {
		// Named by string, like the OpenRegister services this class resolves lazily.
		$sweeps = 'OCA\OpenCatalogi\Service\Publication\CompletenessSweepService';
		if ($this->container->has($sweeps) === true) {
			$this->container->get($sweeps)->reevaluate(id: $id);
		}
	}//end reevaluateCompleteness()

	/**
	 * On a create event with auto-publishing on, publish an object that matches a catalog, and record the result.
	 *
	 * @param array<string, mixed> $outcome The object's outcome so far.
	 * @param array<string, mixed> $context The object data and the run (event and publishing options).
	 *
	 * @return array<string, mixed> The outcome with the publish action or error added.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function autoPublishObject(array $outcome, array $context): array {
		if ($this->wantsAutoPublish(context: $context) === false) {
			return $outcome;
		}

		$publishResult = $this->publishObject(objectData: $context['objectData']);
		if ($publishResult['success'] === true) {
			$outcome['detail']['actions'][] = 'object_published';
			$outcome['published'] = 1;
			return $outcome;
		}

		$outcome['detail']['errors'][] = 'Failed to auto-publish object: ' . $publishResult['error'];
		return $outcome;
	}//end autoPublishObject()

	/**
	 * Whether the object is to be published: a create event, auto-publishing on, and a catalog that lists it.
	 *
	 * @param array<string, mixed> $context The object data and the run (event and publishing options).
	 *
	 * @return boolean
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function wantsAutoPublish(array $context): bool {
		return $context['run']['event'] === 'create'
			&& $context['run']['options']['auto_publish_objects'] === true
			&& $this->shouldAutoPublishObject(objectData: $context['objectData']) === true;
	}//end wantsAutoPublish()

	/**
	 * Determine if an object should be auto-published based on catalog matching.
	 *
	 * This method checks if the object's schema and register match any catalog
	 * configuration, which indicates it should be automatically published.
	 *
	 * @param array $objectData The object data to evaluate.
	 *
	 * @return boolean True if the object should be auto-published, false otherwise.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function shouldAutoPublishObject(array $objectData): bool {
		// Check if object has register and schema information.
		if (isset($objectData['@self']['register']) === false || isset($objectData['@self']['schema']) === false) {
			return false;
		}

		try {
			return $this->inAnyCatalog(objectSelf: $objectData['@self']);
		} catch (\Exception $e) {
			// Log error but don't fail the process.
			$this->logger->error(
				'OpenCatalogi shouldAutoPublishObject: Error checking auto-publish criteria: ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}//end try
	}//end shouldAutoPublishObject()

	/**
	 * Whether any configured catalog lists the object's register and schema.
	 *
	 * @param array $objectSelf The object's @self envelope.
	 *
	 * @return boolean False when the catalog register or schema is not configured.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function inAnyCatalog(array $objectSelf): bool {
		$objectService = $this->getObjectService();
		$catalogQuery = $this->catalogQuery();
		if ($catalogQuery === null) {
			return false;
		}

		foreach ($objectService->searchObjects(query: $catalogQuery) as $catalog) {
			if ($this->catalogIncludes(catalogData: $catalog->jsonSerialize(), objectSelf: $objectSelf) === true) {
				return true;
			}
		}

		return false;
	}//end inAnyCatalog()

	/**
	 * The search query for the configured catalogs.
	 *
	 * @return array|null The query, or null when the catalog register or schema is not configured.
	 */
	private function catalogQuery(): ?array {
		$settings = $this->settingsService->getSettings();
		$catalogRegister = $settings['configuration']['catalog_register'] ?? null;
		$catalogSchema = $settings['configuration']['catalog_schema'] ?? null;
		if ($catalogRegister === null || $catalogSchema === null) {
			return null;
		}

		return [
			'@self' => [
				'register' => $catalogRegister,
				'schema' => $catalogSchema,
			],
		];
	}//end catalogQuery()

	/**
	 * Whether a catalog includes both the register and the schema of an object.
	 *
	 * The object's register and schema are compared as integers, loosely, against the catalog's lists.
	 *
	 * @param mixed $catalogData The catalog's data.
	 * @param array $objectSelf The object's `@self`, with its register and schema.
	 *
	 * @return bool True when both are in the catalog.
	 */
	private function catalogIncludes(mixed $catalogData, array $objectSelf): bool {
		return in_array((int)$objectSelf['register'], ($catalogData['registers'] ?? [])) === true
			&& in_array((int)$objectSelf['schema'], ($catalogData['schemas'] ?? [])) === true;
	}//end catalogIncludes()

	/**
	 * Publish an object the auto-publish rules picked.
	 *
	 * @param array $objectData The object data to publish.
	 *
	 * @return array Result of the publish operation.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	private function publishObject(array $objectData): array {
		return (new EventObjectPublisher(events: $this, container: $this->container, settingsService: $this->settingsService))
			->publish(objectData: $objectData);
	}//end publishObject()

	/**
	 * Publish all unpublished attachments for an object.
	 *
	 * @param array $objectData The object data containing object information.
	 *
	 * @return array Result of the attachment publishing operation.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function publishObjectAttachments(array $objectData): array {
		return (new EventAttachmentSharing(events: $this, container: $this->container))->share(objectData: $objectData);
	}//end publishObjectAttachments()
}//end class
