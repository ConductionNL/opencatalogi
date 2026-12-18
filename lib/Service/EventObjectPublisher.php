<?php

/**
 * OpenCatalogi auto-publish of one object.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec openspec/specs/auto-publishing/spec.md#APB-006
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use DateTime;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Publishes an object the auto-publish rules picked: a publication through its
 * lifecycle, any other object by setting its publication date.
 *
 * @spec openspec/specs/auto-publishing/spec.md#APB-006
 */
final class EventObjectPublisher {

	/**
	 * Constructor.
	 *
	 * @param EventService $events Resolves OpenRegister's object service.
	 * @param ContainerInterface $container Resolves the publish transition.
	 * @param SettingsService $settingsService The configured publication schema.
	 */
	public function __construct(
		private readonly EventService $events,
		private readonly ContainerInterface $container,
		private readonly SettingsService $settingsService,
	) {
	}//end __construct()

	/**
	 * Publish an object via the live OpenRegister RBAC model.
	 *
	 * The removed `ObjectService::publish()` predicate is no longer used.
	 * "Publish" means setting the object's own `publicationDate` field to "now"
	 * (and clearing any `depublicationDate`) and persisting it through the
	 * normal OpenRegister save path, so the public RBAC rule
	 * `{group:public, match:{publicationDate:{$lte:$now}}}` makes it visible.
	 *
	 * @param array $objectData The object data to publish.
	 *
	 * @return array Result of the publish operation.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 * @SuppressWarnings(PHPMD.StaticAccess) PublicationDates reads and writes the dates under either name, a pure static helper (PSA-006).
	 */
	public function publish(array $objectData): array {
		try {
			$objectService = $this->events->getObjectService();
			$target = self::publicationTarget(objectSelf: ($objectData['@self'] ?? []));
			$data = self::publishedPayload(objectData: $objectData);
			if ($this->isPublication(schema: (string)$target['schema']) === true) {
				// A publication moves through its lifecycle; a refused move writes no date (REQ-PLC-003).
				$this->container->get(PublishTransition::class)->publish(
					id: (string)$target['id'],
					stored: (string)($objectData['status'] ?? ''),
					publicationDate: (string)PublicationDates::publication(data: $data)
				);
				return ['success' => true, 'objectId' => $target['id'], 'publishedAt' => PublicationDates::publication(data: $data)];
			}

			$objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: (string)$target['register'], schema: (string)$target['schema']),
					uuid: (string)$target['id']
				)
			);

			return ['success' => true, 'objectId' => $target['id'], 'publishedAt' => PublicationDates::publication(data: $data)];
		} catch (\Exception $e) {
			return ['success' => false, 'objectId' => ($objectData['@self']['id'] ?? 'unknown'), 'error' => $e->getMessage()];
		}//end try
	}//end publish()

	/**
	 * Whether a schema id is the configured publication schema, whose publish is a lifecycle transition.
	 *
	 * @param string $schema The object's schema id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-publication-is-public-only-in-the-published-state-and-every-publish-path-moves-the-lifecycle-req-plc-003
	 */
	private function isPublication(string $schema): bool {
		$configured = (string)($this->settingsService->getSettings()['configuration']['publication_schema'] ?? '');

		return $configured !== '' && $configured === $schema;
	}//end isPublication()

	/**
	 * The id, register and schema an object is saved under.
	 *
	 * @param array $objectSelf The object's @self envelope.
	 *
	 * @return array{id: mixed, register: mixed, schema: mixed}
	 *
	 * @throws RuntimeException When one of them is missing.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 */
	private static function publicationTarget(array $objectSelf): array {
		$target = [
			'id' => ($objectSelf['uuid'] ?? $objectSelf['id'] ?? null),
			'register' => ($objectSelf['register'] ?? null),
			'schema' => ($objectSelf['schema'] ?? null),
		];
		if (in_array(null, $target, true) === true) {
			throw new RuntimeException('Object is missing id, register or schema and cannot be published.');
		}

		return $target;
	}//end publicationTarget()

	/**
	 * The object's own fields without the read-only @self envelope, published now.
	 *
	 * Clearing any prior depublication date keeps the object live.
	 *
	 * @param array $objectData The object data.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 * @SuppressWarnings(PHPMD.StaticAccess) PublicationDates reads and writes the dates under either name, a pure static helper (PSA-006).
	 */
	private static function publishedPayload(array $objectData): array {
		$data = $objectData;
		unset($data['@self']);
		$data = PublicationDates::withPublication(data: $data, value: (new DateTime())->format(\DateTimeInterface::ATOM));
		$data = PublicationDates::withDepublication(data: $data, value: null);

		return $data;
	}//end publishedPayload()
}//end class
