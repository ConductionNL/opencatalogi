<?php

/**
 * OpenCatalogi batch publication record.
 *
 * The publication a published batch becomes: its payload from the batch, the
 * record saved in OpenRegister and moved to published through the lifecycle,
 * and the id and title read back from what was saved.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\Woo\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\WooCategory;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Composes, saves and publishes the publication record of a batch.
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */
final class BatchPublicationRecord {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister.
	 * @param IAppManager|null $appManager Whether OpenRegister is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?IAppManager $appManager = null,
	) {
	}//end __construct()

	/**
	 * Create the batch's publication, or take the one an earlier attempt made.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param string $now The moment of publishing.
	 *
	 * @return array{id: string, entity: mixed, title: string}
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 */
	public function publication(array $batch, string $now): array {
		$this->requireOpenRegister();
		$objects = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		$earlier = (string)($batch['wooPublication']['publication'] ?? '');
		if ($earlier !== '') {
			try {
				$entity = $objects->find(
					id: $earlier,
					options: new ObjectFindOptions(register: BatchPublicationWriter::REGISTER, schema: BatchPublicationWriter::SCHEMA),
					_rbac: false,
					_multitenancy: false
				);
				if ($entity !== null) {
					return ['id' => $earlier, 'entity' => $this->published(entity: $entity, id: $earlier, now: $now), 'title' => $this->titleOf(entity: $entity)];
				}
			} catch (Throwable) {
				// Gone since the last attempt: make a new one below.
			}
		}

		$payload = $this->payload(batch: $batch);
		$entity = $objects->saveObject(
			object: $payload,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: BatchPublicationWriter::REGISTER, schema: BatchPublicationWriter::SCHEMA)),
			_rbac: false,
			_multitenancy: false
		);

		$id = $this->idOf(entity: $entity);

		return ['id' => $id, 'entity' => $this->published(entity: $entity, id: $id, now: $now), 'title' => $payload['title']];
	}//end publication()

	/**
	 * Publish the batch's publication through its lifecycle: the batch review is its approval, so a publication
	 * still in draft or in review is moved to `approved` as the system, then `publish` runs with the date
	 * (REQ-PLC-003). OpenRegister creates every publication in draft. One already published stays.
	 *
	 * @param mixed  $entity The publication as saved or found.
	 * @param string $id     The publication uuid.
	 * @param string $now    The moment of publishing.
	 *
	 * @return mixed The publication as saved or found: files attach to it by id, which the move does not change.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-publication-is-public-only-in-the-published-state-and-every-publish-path-moves-the-lifecycle-req-plc-003
	 * @SuppressWarnings(PHPMD.StaticAccess) PublishTransition::storedState() is a pure state helper.
	 */
	private function published(mixed $entity, string $id, string $now): mixed {
		$stored = PublishTransition::storedState(stored: (string)($this->propertiesOf(entity: $entity)['status'] ?? ''));
		if ($stored === 'published') {
			return $entity;
		}

		$transition = $this->container->get(PublishTransition::class);
		$stored     = $transition->approveAsSystem(id: $id, stored: $stored);
		$transition->publishAsSystem(id: $id, stored: $stored, publicationDate: $now);

		return $entity;
	}//end published()

	/**
	 * The properties of a saved or found publication.
	 *
	 * @param mixed $entity The entity or array.
	 *
	 * @return array<string, mixed> The properties.
	 */
	private function propertiesOf(mixed $entity): array {
		if (is_object($entity) === true && method_exists($entity, 'getObject') === true) {
			return (array)$entity->getObject();
		}

		if (is_object($entity) === true && method_exists($entity, 'jsonSerialize') === true) {
			return (array)$entity->jsonSerialize();
		}

		return (array)$entity;
	}//end propertiesOf()

	/**
	 * The publication a batch becomes.
	 *
	 * The publish transition writes the publication date (REQ-PLC-003), so the payload carries none.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/publication-required-at-publish/tasks.md#task-1.1
	 */
	public function payload(array $batch): array {
		$caseReference = (string)($batch['caseReference'] ?? '');
		$title = trim((string)($batch['title'] ?? ''));
		if ($title === '') {
			$title = trim('Woo-publicatie ' . $caseReference);
		}

		$payload = [
			'title' => $title,
			'summary' => $this->summaryOf(batch: $batch, title: $title),
			'description' => $this->descriptionOf(batch: $batch, title: $title, caseReference: $caseReference),
			'wooCategory' => $this->category(batch: $batch),
			'publicationKind' => 'actief',
		];
		if ($caseReference !== '') {
			$payload['caseReference'] = $caseReference;
		}

		$organisation = $this->organisationOf(batch: $batch);
		if ($organisation !== '') {
			$payload['organization'] = $organisation;
		}

		return $payload;
	}//end payload()

	/**
	 * The summary the publication gets: the batch's own, else its title, cut to the schema's 255 characters.
	 *
	 * The publication schema requires a summary from `in_review` on (REQ-PRP-001), and a batch publication is
	 * created `approved`, so it always carries one.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param string $title The publication's title.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/publication-required-at-publish/tasks.md#task-1.1
	 */
	private function summaryOf(array $batch, string $title): string {
		$summary = trim((string)($batch['summary'] ?? ''));
		if ($summary === '') {
			$summary = $title;
		}

		return mb_substr($summary, 0, 255);
	}//end summaryOf()

	/**
	 * The description the publication gets: the batch's own, else one naming the decision and its case.
	 *
	 * Written in Dutch like the title fallback above: it is the public record's text, not the officer's interface.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param string $title The publication's title.
	 * @param string $caseReference The batch's case reference, empty when it has none.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/publication-required-at-publish/tasks.md#task-1.1
	 */
	private function descriptionOf(array $batch, string $title, string $caseReference): string {
		$description = trim((string)($batch['description'] ?? ''));
		if ($description !== '') {
			return mb_substr($description, 0, 2555);
		}

		$description = 'Besluit en openbaar gemaakte documenten: ' . rtrim($title, '.') . '.';
		if ($caseReference !== '') {
			$description .= ' Zaak ' . $caseReference . '.';
		}

		return mb_substr($description, 0, 2555);
	}//end descriptionOf()

	/**
	 * The organisation the publication names: the batch's own property, else the organisation OpenRegister
	 * recorded on the batch. Empty when neither is known, so OpenRegister's refusal names the missing field.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/publication-required-at-publish/tasks.md#task-1.1
	 */
	private function organisationOf(array $batch): string {
		foreach ([($batch['organization'] ?? null), ($batch['@self']['organisation'] ?? null)] as $candidate) {
			if (is_string($candidate) === true && trim($candidate) !== '') {
				return trim($candidate);
			}
		}

		return '';
	}//end organisationOf()

	/**
	 * The batch's information category, else the Woo request category.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 */
	public function category(array $batch): string {
		$category = (string)($batch['wooCategory'] ?? '');
		if (array_key_exists($category, WooCategory::ALL) === true) {
			return $category;
		}

		return WooCategory::WOO_REQUEST;
	}//end category()

	/**
	 * ADR-083: establish OpenRegister before any lookup of it.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 */
	private function requireOpenRegister(): void {
		if ($this->appManager !== null && $this->appManager->isInstalled('openregister') === false) {
			throw new RuntimeException('OpenRegister is not installed');
		}

	}//end requireOpenRegister()

	/**
	 * The title of a saved publication entity or array.
	 *
	 * @param mixed $entity The saved publication.
	 *
	 * @return string
	 */
	private function titleOf(mixed $entity): string {
		if (is_object($entity) === true && method_exists($entity, 'getObject') === true) {
			return (string)(((array)$entity->getObject())['title'] ?? '');
		}

		if (is_object($entity) === true && method_exists($entity, 'jsonSerialize') === true) {
			$entity = $entity->jsonSerialize();
		}

		return (string)(((array)$entity)['title'] ?? '');
	}//end titleOf()

	/**
	 * The uuid of a saved entity or array.
	 *
	 * @param mixed $entity The saved publication.
	 *
	 * @return string
	 */
	private function idOf(mixed $entity): string {
		if (is_object($entity) === true && method_exists($entity, 'getUuid') === true) {
			return (string)$entity->getUuid();
		}

		if (is_object($entity) === true && method_exists($entity, 'jsonSerialize') === true) {
			$entity = $entity->jsonSerialize();
		}

		return (string)($entity['@self']['id'] ?? ($entity['id'] ?? ''));
	}//end idOf()
}//end class
