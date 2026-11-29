<?php

/**
 * Creates a publication as the system and publishes it through its lifecycle.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-publication-is-public-only-in-the-published-state-and-every-publish-path-moves-the-lifecycle-req-plc-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Takes the publication an earlier attempt made, or saves a new one, and moves
 * it to published as the system: the caller's own review is its approval.
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-publication-is-public-only-in-the-published-state-and-every-publish-path-moves-the-lifecycle-req-plc-003
 */
class SystemPublicationStore {

	/**
	 * The register and schema of a publication.
	 */
	public const REGISTER = 'publication';

	public const SCHEMA = 'publication';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container  Resolves OpenRegister, the lifecycle transition and the category registry.
	 * @param IAppManager|null   $appManager Whether OpenRegister is installed.
	 *
	 * @spec openspec/changes/publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?IAppManager $appManager = null,
	) {
	}//end __construct()

	/**
	 * The publication an earlier attempt made, or a new one saved from the payload, published.
	 *
	 * @param string   $earlier The uuid an earlier attempt recorded, empty for none.
	 * @param callable $payload Gives the new publication's properties; called only when one is made.
	 * @param string   $now     The moment of publishing.
	 *
	 * @return array{id: string, entity: mixed, title: string}
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function findOrCreate(string $earlier, callable $payload, string $now): array {
		$this->requireOpenRegister();
		$objects = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		if ($earlier !== '') {
			try {
				$entity = $objects->find(
					id: $earlier,
					options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA),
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

		$properties = $payload();
		$entity = $objects->saveObject(
			object: $properties,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA)),
			_rbac: false,
			_multitenancy: false
		);

		$id = $this->idOf(entity: $entity);

		return ['id' => $id, 'entity' => $this->published(entity: $entity, id: $id, now: $now), 'title' => $properties['title']];
	}//end findOrCreate()

	/**
	 * The category code when the information category registry serves it, else the fallback.
	 *
	 * The registry holds the value-list members the vocabulary register answers
	 * and the categories an operator added, so a record filed under an
	 * operator-added category keeps it. Without a readable registry every
	 * record gets the fallback, as for an unknown code.
	 *
	 * @param string $code     The category code the record names, empty for none.
	 * @param string $fallback The category for a code the registry does not serve.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/woo-value-lists-on-the-concept-register/tasks.md#task-2.3
	 * @spec openspec/changes/publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function servedCategory(string $code, string $fallback): string {
		if ($code !== '' && $this->categoryRegistry()?->find(code: $code) !== null) {
			return $code;
		}

		return $fallback;
	}//end servedCategory()

	/**
	 * The information category registry, or null when it cannot be resolved.
	 *
	 * Resolved from the container on use rather than injected, so this
	 * store's constructor keeps its collaborators.
	 *
	 * @return InformationCategoryRegistryInterface|null
	 *
	 * @spec openspec/changes/woo-value-lists-on-the-concept-register/tasks.md#task-2.3
	 */
	private function categoryRegistry(): ?InformationCategoryRegistryInterface {
		$registry = null;
		try {
			$registry = $this->container->get(InformationCategoryRegistryInterface::class);
		} catch (Throwable) {
			// No registry: every record gets the fallback category.
		}

		if ($registry instanceof InformationCategoryRegistryInterface === false) {
			return null;
		}

		return $registry;
	}//end categoryRegistry()

	/**
	 * Publish the publication through its lifecycle: one still in draft or in review is moved to
	 * `approved` as the system, then `publish` runs with the date (REQ-PLC-003). OpenRegister creates
	 * every publication in draft. One already published stays.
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
		$stored = PublishTransition::storedState(stored: (string)(self::propertiesOf(entity: $entity)['status'] ?? ''));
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
	 *
	 * @spec exclude Shape adaptation over the OpenRegister entity.
	 */
	private static function propertiesOf(mixed $entity): array {
		if (is_object($entity) === true && method_exists($entity, 'getObject') === true) {
			return (array)$entity->getObject();
		}

		if (is_object($entity) === true && method_exists($entity, 'jsonSerialize') === true) {
			return (array)$entity->jsonSerialize();
		}

		return (array)$entity;
	}//end propertiesOf()

	/**
	 * ADR-083: establish OpenRegister before any lookup of it.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 *
	 * @spec exclude pure framework plumbing: the runtime-guarded OpenRegister dependency (ADR-083).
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
	 *
	 * @spec exclude Shape adaptation over the OpenRegister entity.
	 */
	private function titleOf(mixed $entity): string {
		return (string)(self::propertiesOf(entity: $entity)['title'] ?? '');
	}//end titleOf()

	/**
	 * The uuid of a saved entity or array.
	 *
	 * @param mixed $entity The saved publication.
	 *
	 * @return string
	 *
	 * @spec exclude Shape adaptation over the OpenRegister entity.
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
