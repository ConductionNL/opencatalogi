<?php

/**
 * OpenCatalogi Portal Object Store.
 *
 * The one place the Woo citizen journey reads and writes OpenRegister objects
 * of the `publication` register. A resident has no Nextcloud account, so the
 * portal endpoints read and write as the system (`_rbac` and `_multitenancy`
 * off) and check ownership themselves. A publication is the exception: it is
 * read inside OpenRegister's anonymous scope, so what counts as public here is
 * what an anonymous visitor can read.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Portal
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Portal;

use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Reads and writes the journey's objects through OpenRegister.
 *
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
 */
class PortalObjectStore {

	/**
	 * The register every journey schema lives in.
	 */
	public const REGISTER = 'publication';

	/**
	 * The publication schema.
	 */
	public const PUBLICATION_SCHEMA = 'publication';

	/**
	 * The register of the resident's portal inbox (portaliq's own).
	 */
	public const PORTAL_MESSAGE_REGISTER = 'portaliq';

	/**
	 * The schema of one message in the resident's portal inbox.
	 */
	public const PORTAL_MESSAGE_SCHEMA = 'portalMessage';

	/**
	 * The most rows one owner query returns.
	 */
	private const OWNER_LIMIT = 1000;

	/**
	 * The OpenRegister ObjectService, resolved once.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookup $openRegister Whether OpenRegister is installed, and its ObjectService.
	 * @param PublicationQueryService $publications The public-ness rule.
	 * @param LoggerInterface $logger The logger.
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
		private readonly PublicationQueryService $publications,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * One object by id, as the system, or null.
	 *
	 * @param string $schema The schema slug.
	 * @param string $id The object uuid.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
	 */
	public function find(string $schema, string $id): ?array {
		if ($id === '') {
			return null;
		}

		try {
			$options = new ObjectFindOptions(register: self::REGISTER, schema: $schema);
			$entity = $this->objectService()->find(id: $id, options: $options, _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->debug('OpenCatalogi: portal object not found', ['schema' => $schema, 'reason' => $e->getMessage()]);
			return null;
		}

		return $this->toArray(entity: $entity);
	}//end find()

	/**
	 * Save an object as the system and return it as stored.
	 *
	 * @param string $schema The schema slug.
	 * @param array<string, mixed> $data The object's own fields.
	 * @param string|null $id The uuid of an existing object.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function save(string $schema, array $data, ?string $id = null): array {
		return $this->saveWith(
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER, schema: $schema), uuid: $id),
			data: $data
		);
	}//end save()

	/**
	 * Save an object's own fields as the system, to the target and uuid the options name, and return it as stored.
	 *
	 * @param ObjectSaveOptions    $options Where it goes: the portal register, the schema, and the uuid of an existing object.
	 * @param array<string, mixed> $data    The object's fields; `@self` and `id` are dropped.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When OpenRegister returns nothing for the save.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function saveWith(ObjectSaveOptions $options, array $data): array {
		unset($data['@self'], $data['id']);
		$entity = $this->objectService()->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);

		$saved = $this->toArray(entity: $entity);
		if ($saved === null) {
			throw new RuntimeException('OpenRegister returned nothing for the save');
		}

		return $saved;
	}//end saveWith()

	/**
	 * Write a message into the resident's portal inbox (portaliq's
	 * `portalMessage`), as the system. portaliq sends the e-mail for it when
	 * the message carries a rule key this app declares.
	 *
	 * @param array<string, mixed> $message The message: subjectRef, subject, body, ruleKey, recordLink.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the message was not stored.
	 *
	 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-notice-reaches-the-resident-through-portaliq-and-a-crash-sends-late-not-never-req-ssa-004
	 */
	public function writePortalMessage(array $message): void {
		$entity = $this->objectService()->saveObject(
			object: $message,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(
					register: self::PORTAL_MESSAGE_REGISTER,
					schema: self::PORTAL_MESSAGE_SCHEMA
				)),
			_rbac: false,
			_multitenancy: false
		);

		if ($this->toArray(entity: $entity) === null) {
			throw new RuntimeException('OpenRegister returned nothing for the portal message');
		}

	}//end writePortalMessage()

	/**
	 * Delete an object as the system.
	 *
	 * @param string $schema The schema slug.
	 * @param string $id The uuid.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-removing-a-portal-account-deletes-that-residents-dossiers-req-ccol-007
	 */
	public function delete(string $schema, string $id): bool {
		return (bool)$this->objectService()->deleteObject(
			new ObjectDeletion(
				uuid: $id,
				target: new ObjectFindTarget(register: self::REGISTER, schema: $schema)
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end delete()

	/**
	 * Every object of a schema whose `owner` is this subject.
	 *
	 * @param string $schema The schema slug.
	 * @param string $owner The subject reference.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-removing-a-portal-account-deletes-that-residents-dossiers-req-ccol-007
	 */
	public function findByOwner(string $schema, string $owner): array {
		if ($owner === '') {
			return [];
		}

		return $this->findWhere(schema: $schema, filters: ['owner' => $owner], limit: self::OWNER_LIMIT);
	}//end findByOwner()

	/**
	 * Objects of a schema matching plain field filters, as the system.
	 *
	 * @param string $schema The schema slug.
	 * @param array<string, mixed> $filters Field filters.
	 * @param int $limit The most rows.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function findWhere(string $schema, array $filters, int $limit): array {
		$rows = $this->objectService()->searchObjects(
			query: array_merge(
				$filters,
				[
					'@self' => ['register' => self::REGISTER, 'schema' => $schema],
					'_limit' => $limit,
				]
			),
			_rbac: false,
			_multitenancy: false
		);

		return $this->matching(rows: (array)$rows, filters: $filters);
	}//end findWhere()

	/**
	 * The found rows as arrays, keeping those that match every plain field filter.
	 *
	 * @param array<int, mixed>    $rows    The rows OpenRegister found.
	 * @param array<string, mixed> $filters Field filters; none keeps every row.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function matching(array $rows, array $filters): array {
		$out = [];
		foreach ($rows as $row) {
			$array = $this->toArray(entity: $row);
			if ($array !== null && ($filters === [] || $this->matches(row: $array, filters: $filters) === true)) {
				$out[] = $array;
			}
		}

		return $out;
	}//end matching()

	/**
	 * A publication, only when it is public at this moment, else null.
	 *
	 * The read runs in OpenRegister's anonymous scope, and the date rule is
	 * checked again on the answer, so a signed-in caller's rights never widen it.
	 *
	 * @param string $id The publication uuid.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-shared-dossier-shows-only-what-is-public-now-and-a-revoked-link-answers-404-req-ccol-005
	 */
	public function publicPublication(string $id): ?array {
		if ($id === '') {
			return null;
		}

		$publication = $this->toArray(entity: $this->anonymousRead(id: $id));
		if ($publication === null || $this->publications->isObjectPublic(objectData: $publication) === false) {
			return null;
		}

		return $publication;
	}//end publicPublication()

	/**
	 * Read a publication in OpenRegister's anonymous scope; a failed read is null.
	 *
	 * An OpenRegister without that scope reads it directly; the caller checks
	 * the date rule on the answer either way.
	 *
	 * @param string $id The publication uuid.
	 *
	 * @return mixed The entity, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-shared-dossier-shows-only-what-is-public-now-and-a-revoked-link-answers-404-req-ccol-005
	 */
	private function anonymousRead(string $id): mixed {
		$service = $this->objectService();
		$read    = function () use ($service, $id): mixed {
			try {
				$options = new ObjectFindOptions(register: self::REGISTER, schema: self::PUBLICATION_SCHEMA);
				return $service->find(id: $id, options: $options, _rbac: true, _multitenancy: false);
			} catch (Throwable) {
				return null;
			}
		};

		if (method_exists($service, 'runAsAnonymous') === true) {
			return $service->runAsAnonymous($read);
		}

		return $read();
	}//end anonymousRead()

	/**
	 * Whether a row carries every filter value (a guard on OpenRegister's filter).
	 *
	 * @param array<string, mixed> $row The row.
	 * @param array<string, mixed> $filters The filters.
	 *
	 * @return bool
	 */
	private function matches(array $row, array $filters): bool {
		foreach ($filters as $field => $value) {
			if (is_scalar($value) === true && ($row[$field] ?? null) !== $value) {
				return false;
			}
		}

		return true;
	}//end matches()

	/**
	 * An OpenRegister entity or array as a plain array with its uuid under `id`.
	 *
	 * @param mixed $entity The entity.
	 *
	 * @return array<string, mixed>|null
	 */
	private function toArray(mixed $entity): ?array {
		$entity = self::serialised(entity: $entity);
		if (is_array($entity) === false) {
			return null;
		}

		$id = self::uuidOf(entity: $entity);
		if ($id !== null) {
			$entity['id'] = $id;
		}

		return $entity;
	}//end toArray()

	/**
	 * What an entity serialises to, or the value itself when it cannot.
	 *
	 * @param mixed $entity The entity.
	 *
	 * @return mixed The serialised entity, or the value as given.
	 */
	private static function serialised(mixed $entity): mixed {
		if (is_object($entity) === true && method_exists($entity, 'jsonSerialize') === true) {
			return $entity->jsonSerialize();
		}

		return $entity;
	}//end serialised()

	/**
	 * The entity's uuid: from `@self` first, then from the entity itself.
	 *
	 * @param array<string, mixed> $entity The entity as an array.
	 *
	 * @return string|null The uuid, or null when it has none.
	 */
	private static function uuidOf(array $entity): ?string {
		$self = ($entity['@self'] ?? []);
		if (is_array($self) === false) {
			$self = [];
		}

		$id = ($self['id'] ?? ($self['uuid'] ?? ($entity['id'] ?? ($entity['uuid'] ?? null))));
		if (is_string($id) === false || $id === '') {
			return null;
		}

		return $id;
	}//end uuidOf()

	/**
	 * The OpenRegister ObjectService.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 */
	private function objectService(): object {
		if ($this->objectService === null) {
			// ADR-083: OpenRegister is optional for this app, so establish it first.
			if ($this->openRegister->isInstalled() === false) {
				throw new RuntimeException('OpenRegister is not installed');
			}

			try {
				$this->objectService = $this->openRegister->objectService();
			} catch (Throwable $e) {
				throw new RuntimeException('OpenRegister is not available: ' . $e->getMessage());
			}
		}

		return $this->objectService;
	}//end objectService()
}//end class
