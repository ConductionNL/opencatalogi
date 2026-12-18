<?php

/**
 * OpenCatalogi DiWoo Completeness Listener.
 *
 * Before OpenRegister writes a publication, this listener stores a document
 * type as the resource address of its member in the national list, refuses a
 * document type the list does not hold, refuses a validity that ends before it
 * starts, and refuses to make a Woo publication public (now or on a scheduled
 * date) while a field the DiWoo metadata XSD makes mandatory is missing. The
 * safe state is unpublished: the save is stopped with every missing field named.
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
 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\CategorySchemaDeclarationsInterface;
use OCA\OpenCatalogi\Contract\DiwooCompletenessInterface;
use OCA\OpenCatalogi\Contract\DocumentTypeVocabularyInterface;
use OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface;
use OCA\OpenCatalogi\Service\PublicationDates;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Normalises and checks a publication's DiWoo metadata before it is saved.
 *
 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
 *
 * The category registry's optional CategorySchemaDeclarationsInterface lets a write skip
 * building the category set; that one extra type is what lifts the coupling count.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @template-implements IEventListener<Event>
 */
class DiwooCompletenessListener implements IEventListener {

	/**
	 * The start of the refusal message; the field names follow it.
	 */
	public const REFUSAL = 'This Woo publication cannot be made public, the DiWoo metadata is incomplete';

	/**
	 * Constructor.
	 *
	 * @param DocumentTypeVocabularyInterface $vocabulary The bundled value lists.
	 * @param DiwooCompletenessInterface $documents The DiWoo document mapping, which decides what is mandatory.
	 * @param InformationCategoryRegistryInterface $categories The Woo categories, which may name the schemas they cover.
	 * @param CatalogiServiceInterface $catalogi Reaches OpenRegister's schema mapper for a schema's slug.
	 * @param IAppConfig $appConfig Holds the publication schema.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly DocumentTypeVocabularyInterface $vocabulary,
		private readonly DiwooCompletenessInterface $documents,
		private readonly InformationCategoryRegistryInterface $categories,
		private readonly CatalogiServiceInterface $catalogi,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Normalise the document types and stop the save when the metadata does not hold.
	 *
	 * @param Event $event The pre-save event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectCreatingEvent || $event instanceof ObjectUpdatingEvent) {
			$this->check(event: $event);
		}

	}//end handle()

	/**
	 * Normalise the document types of a pre-save event and stop the save when the metadata does not hold.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function check(ObjectCreatingEvent|ObjectUpdatingEvent $event): void {
		$scope = $this->scopeOf(event: $event);
		if ($scope === null) {
			return;
		}

		$data = array_merge(($scope[0]->getObject() ?? []), $event->getModifiedData());
		$errors = [];
		$modified = $this->fieldRules()->normalised(data: $data, errors: $errors);
		$errors = array_merge($errors, $this->metadataErrors(data: array_merge($data, $modified), scope: $scope));

		$this->refuseOrNormalise(event: $event, outcome: ['errors' => $errors, 'modified' => $modified]);
	}//end check()

	/**
	 * The validity errors of the normalised data, plus the mandatory-field errors when the publication must be complete.
	 *
	 * @param array<string, mixed>          $data  The data the save writes, normalised.
	 * @param array{0: ObjectEntity, 1: bool} $scope The object and whether a category declares its schema.
	 *
	 * @return array<string, mixed> The errors per field.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function metadataErrors(array $data, array $scope): array {
		[$entity, $declared] = $scope;
		$errors = $this->fieldRules()->validityErrors(data: $data);
		if ($this->mustBeComplete(data: $data, declared: $declared) === true) {
			$errors = array_merge($errors, $this->mandatoryErrors(data: $data, entity: $entity));
		}

		return $errors;
	}//end metadataErrors()

	/**
	 * Stop the save when the metadata has errors; otherwise add the normalised values to the data it writes.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent                         $event   The pre-save event.
	 * @param array{errors: array<string, mixed>, modified: array<string, mixed>} $outcome The field errors and the normalised values.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function refuseOrNormalise(ObjectCreatingEvent|ObjectUpdatingEvent $event, array $outcome): void {
		$errors = $outcome['errors'];
		$modified = $outcome['modified'];
		if ($errors !== []) {
			$event->setErrors(['message' => self::REFUSAL . ': ' . implode(', ', array_keys($errors)), 'fields' => $errors]);
			$event->stopPropagation();
			return;
		}

		if ($modified !== []) {
			$event->setModifiedData(array_merge($event->getModifiedData(), $modified));
		}

	}//end refuseOrNormalise()

	/**
	 * The object a pre-save event writes and whether a category declares its schema,
	 * or null when the object is neither a publication nor in a declared schema.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 *
	 * @return array{0: ObjectEntity, 1: bool}|null The object and whether its schema is declared.
	 */
	private function scopeOf(ObjectCreatingEvent|ObjectUpdatingEvent $event): ?array {
		$entity = $this->entityOf(event: $event);
		$declared = $this->schemaIsDeclared(entity: $entity);
		if ($declared === false && $this->isPublicationSchema(entity: $entity) === false) {
			return null;
		}

		return [$entity, $declared];
	}//end scopeOf()

	/**
	 * The object being written.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 *
	 * @return ObjectEntity The object.
	 */
	private function entityOf(ObjectCreatingEvent|ObjectUpdatingEvent $event): ObjectEntity {
		if ($event instanceof ObjectCreatingEvent) {
			return $event->getObject();
		}

		return $event->getNewObject();
	}//end entityOf()

	/**
	 * Whether the object is in OpenCatalogi's publication schema.
	 *
	 * @param ObjectEntity $entity The object.
	 *
	 * @return bool True for a publication.
	 */
	private function isPublicationSchema(ObjectEntity $entity): bool {
		$schema = trim($this->appConfig->getValueString('opencatalogi', 'publication_schema', ''));

		return $schema !== '' && (string)$entity->getSchema() === $schema;
	}//end isPublicationSchema()

	/**
	 * Whether a Woo category names the object's schema for its sitemap (REQ-WIC-003).
	 *
	 * Only asked of OpenRegister when some category names schemas at all. A schema
	 * whose slug cannot be read is not declared: that object is then judged by its
	 * own wooCategory, as any publication is.
	 *
	 * @param ObjectEntity $entity The object.
	 *
	 * @return bool True when a category declares the schema.
	 */
	private function schemaIsDeclared(ObjectEntity $entity): bool {
		$declared = $this->declaredSlugs();
		if ($declared === [] || $entity->getSchema() === null) {
			return false;
		}

		try {
			$slug = $this->catalogi->getSchemaMapper()?->find($entity->getSchema())->getSlug();
		} catch (\Throwable $e) {
			$this->logger->warning('OpenCatalogi: the schema of a saved object could not be read for the DiWoo check: ' . $e->getMessage());
			return false;
		}

		return is_string($slug) === true && in_array(strtolower($slug), $declared, true) === true;
	}//end schemaIsDeclared()

	/**
	 * The lower-cased schema slugs the Woo categories name for their sitemaps.
	 *
	 * @return array<int, string> The slugs.
	 */
	private function declaredSlugs(): array {
		// Only a stored category declares a schema: when none names any, the answer is
		// "none" without building the category set (vocabulary register, every write).
		if ($this->categories instanceof CategorySchemaDeclarationsInterface === true
			&& $this->categories->mayDeclareAny() === false
		) {
			return [];
		}

		$declared = [];
		foreach (array_keys($this->categories->all()) as $code) {
			foreach ($this->categories->schemasFor(code: (string)$code) as $slug) {
				$declared[] = strtolower((string)$slug);
			}
		}

		return $declared;
	}//end declaredSlugs()

	/**
	 * The field rules a save is held to.
	 *
	 * @return PublicationFieldRules The rules.
	 */
	private function fieldRules(): PublicationFieldRules {
		return new PublicationFieldRules(vocabulary: $this->vocabulary);
	}//end fieldRules()

	/**
	 * Whether the save makes a Woo publication public, now or on a scheduled date.
	 *
	 * A Woo publication has a wooCategory or sits in a schema a category declares.
	 * A save without a publication date is a draft and may be incomplete.
	 *
	 * @param array<string, mixed> $data The publication.
	 * @param bool $declared Whether a category declares the schema.
	 *
	 * @return bool True when the mandatory fields must be present.
	 * @SuppressWarnings(PHPMD.StaticAccess) PublicationDates reads and writes the dates under either name, a pure static helper (PSA-006).
	 */
	private function mustBeComplete(array $data, bool $declared): bool {
		$publicationDate = PublicationDates::publication(data: $data);
		if (is_string($publicationDate) === false || trim($publicationDate) === '') {
			return false;
		}

		$category = $data['wooCategory'] ?? null;

		return $declared === true || (is_string($category) === true && trim($category) !== '');
	}//end mustBeComplete()

	/**
	 * The mandatory DiWoo fields the publication cannot fill.
	 *
	 * A check that cannot run refuses: the publication stays unpublished.
	 *
	 * @param array<string, mixed> $data The publication.
	 * @param ObjectEntity $entity The object, for its organisation.
	 *
	 * @return array<string, string> The missing fields and why.
	 */
	private function mandatoryErrors(array $data, ObjectEntity $entity): array {
		$data['@self'] = ['organisation' => $entity->getOrganisation()];
		try {
			return $this->documents->mandatoryGaps(publication: $data);
		} catch (\Throwable $e) {
			$this->logger->error('OpenCatalogi: the DiWoo metadata of a publication could not be checked: ' . $e->getMessage());
			return ['metadata' => 'could not be checked'];
		}
	}//end mandatoryErrors()
}//end class
