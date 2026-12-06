<?php

/**
 * OpenCatalogi Rule Category Listener.
 *
 * Before OpenRegister writes a record, writes on it the Woo information
 * category of the published collection that publishes it, so the record
 * lands in that category's sitemap (REQ-CVS-003), the same category its
 * anonymous view shows. A configuration or condition that cannot be read
 * leaves the record as it was: filing is never a reason to refuse a save.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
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
 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Service\Publication\RuleCategoryStamp;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Files a record a published collection publishes under that collection's category.
 *
 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
 *
 * @template-implements IEventListener<Event>
 */
class RuleCategoryListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param RuleCategoryStamp $stamp Decides the category.
	 * @param ContainerInterface $container Resolves OpenRegister's SchemaMapper for a schema's slug.
	 * @param LoggerInterface $logger Records a configuration that could not be read.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly RuleCategoryStamp $stamp,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Write the category on the record before it is saved.
	 *
	 * @param Event $event The OpenRegister pre-save event.
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectCreatingEvent === true) {
			$this->stamp(event: $event, object: $event->getObject());
			return;
		}

		if ($event instanceof ObjectUpdatingEvent === true) {
			$this->stamp(event: $event, object: $event->getNewObject());
		}

	}//end handle()

	/**
	 * Add the category to the data the save writes, when a collection files the record.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 * @param ObjectEntity $object The object as it would be written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function stamp(ObjectCreatingEvent|ObjectUpdatingEvent $event, ObjectEntity $object): void {
		try {
			$category = $this->ruledCategory(event: $event, object: $object);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'[RuleCategoryListener] The publication rules could not be read; the record is saved without a category from them: '
				. $e->getMessage()
			);
			return;
		}

		if ($category === null) {
			return;
		}

		$event->setModifiedData(array_merge($event->getModifiedData(), ['wooCategory' => $category]));

	}//end stamp()

	/**
	 * The category a publication rule files the record under, or null when no collection files it.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event  The pre-save event.
	 * @param ObjectEntity                            $object The object as it would be written.
	 *
	 * @return string|null
	 *
	 * @throws \Throwable When the publication rules cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function ruledCategory(ObjectCreatingEvent|ObjectUpdatingEvent $event, ObjectEntity $object): ?string {
		$types = $this->stamp->recordTypes();
		if ($types === []) {
			return null;
		}

		$typeNames = $this->typeNames(object: $object, types: $types);
		if ($typeNames === []) {
			return null;
		}

		$record = array_merge((array)$object->getObject(), $event->getModifiedData());
		return $this->stamp->categoryFor(record: $record, typeNames: $typeNames);
	}//end ruledCategory()

	/**
	 * The names the object's schema goes by that a collection governs: its id, else its slug.
	 *
	 * The slug is only looked up when the id is not a governed type.
	 *
	 * @param ObjectEntity $object The object.
	 * @param array<int, string> $types The governed record types.
	 *
	 * @return array<int, string> The matching names; empty when no collection governs the schema,
	 *                            or when the schema cannot be looked up.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function typeNames(ObjectEntity $object, array $types): array {
		$schemaId = trim((string)$object->getSchema());
		if ($schemaId === '') {
			return [];
		}

		if (in_array($schemaId, $types, true) === true) {
			return [$schemaId];
		}

		$slug = $this->schemaSlug(schemaId: $schemaId);
		if ($slug === '' || in_array($slug, $types, true) === false) {
			return [];
		}

		return [$slug];

	}//end typeNames()

	/**
	 * The slug of a schema, or '' when it has none or cannot be looked up.
	 *
	 * @param string $schemaId The schema id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-compliance/spec.md#requirement-a-publication-rule-names-the-information-category-its-records-are-filed-under-req-cvs-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function schemaSlug(string $schemaId): string {
		try {
			$schema = $this->container->get('OCA\OpenRegister\Db\SchemaMapper')->find($schemaId);
		} catch (\Throwable $e) {
			// No OpenRegister or no such schema: nothing governs it, and the save goes on.
			$this->logger->warning('[RuleCategoryListener] The schema could not be looked up; the record is saved without a category: ' . $e->getMessage());
			return '';
		}

		return trim((string)($schema?->getSlug() ?? ''));
	}//end schemaSlug()
}//end class
