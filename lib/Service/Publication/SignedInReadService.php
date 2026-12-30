<?php

/**
 * OpenCatalogi SignedInReadService.
 *
 * The trusted read of a publication limited to signed-in readers
 * (publications-for-signed-in-readers, REQ-PSR-003). A portal that holds a
 * feed consumer key with `actForSignedInReaders`, for the publication's own
 * catalogue, sends the key and the login level of its reader
 * (`X-Reader-Assurance`). When that level is at least the publication's
 * `minimumAssurance` and the publication's window is open, the one object is
 * read with RBAC off and the read is written to OpenRegister's audit trail.
 * Every other request gets nothing, so the caller answers 404, the same as for
 * a publication that does not exist.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\FeedConsumerServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads a signed-in publication for a trusted portal, or refuses.
 *
 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
 */
class SignedInReadService {

	/**
	 * The request header that carries the reader's login level.
	 */
	public const ASSURANCE_HEADER = 'X-Reader-Assurance';

	/**
	 * The audit trail action of a trusted read.
	 */
	public const AUDIT_ACTION = 'read.signedInReader';

	/**
	 * The login levels, lowest first, with their rank.
	 */
	public const LEVELS = ['substantial' => 1, 'high' => 2];

	/**
	 * OpenRegister's audit trail mapper, resolved lazily: OpenRegister is optional.
	 */
	private const AUDIT_MAPPER = 'OCA\OpenRegister\Db\AuditTrailMapper';

	/**
	 * Constructor.
	 *
	 * @param FeedConsumerServiceInterface     $consumers    Checks the key.
	 * @param SettingsServiceInterface         $settings     OpenRegister's ObjectService.
	 * @param PublicationQueryServiceInterface $publications The publication window.
	 * @param ContainerInterface               $container    Resolves the audit trail mapper.
	 * @param LoggerInterface                  $logger       Records a refused or unaudited read.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly FeedConsumerServiceInterface $consumers,
		private readonly SettingsServiceInterface $settings,
		private readonly PublicationQueryServiceInterface $publications,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The publication for a trusted portal's signed-in reader, or null.
	 *
	 * @param string                 $catalogId The catalogue the URL names.
	 * @param array<int, int|string> $registers The catalogue's registers.
	 * @param array<int, int|string> $schemas   The catalogue's schemas.
	 * @param string                 $id        The publication's UUID.
	 * @param string|null            $key       The feed consumer key the request carries.
	 * @param string|null            $level     The reader's login level the portal sends.
	 *
	 * @return object|null The publication's ObjectEntity, read and audited; null for every refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
	 */
	public function read(string $catalogId, array $registers, array $schemas, string $id, ?string $key, ?string $level): ?object {
		$level    = strtolower(trim((string)$level));
		$consumer = $this->consumerFor(request: ['catalogId' => $catalogId, 'id' => $id, 'key' => $key, 'level' => $level]);
		if ($consumer === null) {
			return null;
		}

		return $this->auditedRead(scope: ['registers' => $registers, 'schemas' => $schemas, 'id' => $id], consumer: $consumer, level: $level);
	}//end read()

	/**
	 * The admitted publication once its read is audited, or null when it is not admitted or the audit entry was not written.
	 *
	 * @param array{registers: array<int, int|string>, schemas: array<int, int|string>, id: string} $scope    Where the publication may be.
	 * @param array<string, mixed>                                                                   $consumer The trusted consumer.
	 * @param string                                                                                 $level    The reader's login level.
	 *
	 * @return object|null The publication's ObjectEntity.
	 */
	private function auditedRead(array $scope, array $consumer, string $level): ?object {
		$object = $this->admitted(scope: $scope, level: $level);
		if ($object === null || $this->audit(object: $object, consumer: $consumer, level: $level) === false) {
			return null;
		}

		return $object;
	}//end auditedRead()

	/**
	 * The trusted consumer behind a well-formed read, or null when the request is malformed or the key is not trusted.
	 *
	 * @param array{catalogId: string, id: string, key: string|null, level: string} $request The read, its level trimmed and lower-cased.
	 *
	 * @return array<string, mixed>|null The consumer, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
	 */
	private function consumerFor(array $request): ?array {
		if ($this->isWellFormed(catalogId: $request['catalogId'], id: $request['id'], key: $request['key'], level: $request['level']) === false) {
			return null;
		}

		return $this->trustedConsumer(key: (string)$request['key'], catalogId: $request['catalogId']);
	}//end consumerFor()

	/**
	 * The publication when it exists and may be served at the level; null otherwise.
	 *
	 * @param array{registers: array<int, int|string>, schemas: array<int, int|string>, id: string} $scope The catalogue and publication to read.
	 * @param string $level The reader's level, trimmed and lower-cased.
	 *
	 * @return object|null The publication's ObjectEntity, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
	 */
	private function admitted(array $scope, string $level): ?object {
		$object = $this->find(registers: $scope['registers'], schemas: $scope['schemas'], id: $scope['id']);
		if ($object === null || $this->admits(publication: $this->data(object: $object), level: $level) === false) {
			return null;
		}

		return $object;
	}//end admitted()

	/**
	 * Whether the request names a catalogue, a publication, a key and a known
	 * login level; anything missing refuses the read.
	 *
	 * @param string      $catalogId The catalogue the URL names.
	 * @param string      $id        The publication's UUID.
	 * @param string|null $key       The feed consumer key the request carries.
	 * @param string      $level     The reader's login level, trimmed and lower-cased.
	 *
	 * @return bool
	 */
	private function isWellFormed(string $catalogId, string $id, ?string $key, string $level): bool {
		return $key !== null && $key !== '' && isset(self::LEVELS[$level]) === true && $catalogId !== '' && $id !== '';
	}//end isWellFormed()

	/**
	 * Whether a publication may be served at a login level: it is limited to
	 * signed-in readers, its window is open, and the level reaches its minimum.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param string               $level       The reader's level, a key of LEVELS.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-05-publications-for-signed-in-readers/specs/publications/spec.md#requirement-a-trusted-portal-reads-it-for-a-reader-at-the-required-level-req-psr-003
	 */
	public function admits(array $publication, string $level): bool {
		if (($publication['audience'] ?? null) !== PublicationValidationService::SIGNED_IN || isset(self::LEVELS[$level]) === false) {
			return false;
		}

		// The window is the public one; only the audience differs.
		if ($this->publications->isObjectPublic(objectData: ['audience' => 'public'] + $publication) === false) {
			return false;
		}

		$minimum = (string)($publication['minimumAssurance'] ?? 'substantial');
		if (isset(self::LEVELS[$minimum]) === false) {
			// An unknown minimum is read as the highest: refuse rather than guess.
			$minimum = 'high';
		}

		return self::LEVELS[$level] >= self::LEVELS[$minimum];
	}//end admits()

	/**
	 * The consumer behind a key that may act for signed-in readers of this catalogue.
	 *
	 * @param string $key       The key as sent.
	 * @param string $catalogId The catalogue.
	 *
	 * @return array<string, mixed>|null The consumer, or null.
	 */
	private function trustedConsumer(string $key, string $catalogId): ?array {
		try {
			$match = $this->consumers->authenticate($key);
		} catch (Throwable $e) {
			$this->logger->warning('OpenCatalogi: a signed-in read key could not be checked', ['reason' => $e->getMessage()]);
			return null;
		}

		$consumer = ($match['consumer'] ?? null);
		$trusted = (($consumer['actForSignedInReaders'] ?? false) === true);
		if (is_array($consumer) === false || (string)($consumer['catalog'] ?? '') !== $catalogId || $trusted === false) {
			return null;
		}

		return $consumer;
	}//end trustedConsumer()

	/**
	 * The publication by UUID in the catalogue's registers and schemas, RBAC off.
	 *
	 * @param array<int, int|string> $registers The registers.
	 * @param array<int, int|string> $schemas   The schemas.
	 * @param string                 $id        The UUID.
	 *
	 * @return object|null
	 */
	private function find(array $registers, array $schemas, string $id): ?object {
		$objectService = $this->settings->getObjectService();
		if ($objectService === null) {
			return null;
		}

		foreach (self::optionsOf(registers: $registers, schemas: $schemas) as $options) {
			$object = self::tryFind(objectService: $objectService, lookup: ['id' => $id, 'options' => $options]);
			if ($object !== null) {
				return $object;
			}
		}

		return null;
	}//end find()

	/**
	 * Every numeric register and schema pair, as find options, registers first.
	 *
	 * @param array<int, int|string> $registers The registers.
	 * @param array<int, int|string> $schemas   The schemas.
	 *
	 * @return iterable<ObjectFindOptions> The options.
	 */
	private static function optionsOf(array $registers, array $schemas): iterable {
		foreach (array_filter($registers, 'is_numeric') as $register) {
			foreach (array_filter($schemas, 'is_numeric') as $schema) {
				yield new ObjectFindOptions(register: (int)$register, schema: (int)$schema);
			}
		}
	}//end optionsOf()

	/**
	 * Read one publication past RBAC and multitenancy, or null when it is not there or the read fails.
	 *
	 * @param object                                         $objectService OpenRegister's object service.
	 * @param array{id: string, options: ObjectFindOptions} $lookup        The UUID and the register and schema to read it in.
	 *
	 * @return object|null The publication.
	 */
	private static function tryFind(object $objectService, array $lookup): ?object {
		try {
			$object = $objectService->find(id: $lookup['id'], options: $lookup['options'], _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return null;
		}

		if (is_object($object) === true) {
			return $object;
		}

		return null;
	}//end tryFind()

	/**
	 * Write the trusted read to OpenRegister's audit trail.
	 *
	 * A read that cannot be audited is not served.
	 *
	 * @param object               $object   The publication's ObjectEntity.
	 * @param array<string, mixed> $consumer The consumer.
	 * @param string               $level    The reader's level.
	 *
	 * @return bool Whether the entry was written.
	 */
	private function audit(object $object, array $consumer, string $level): bool {
		try {
			$this->container->get(self::AUDIT_MAPPER)->createAuditTrailEntry(
				object: $object,
				action: self::AUDIT_ACTION,
				context: $this->auditContext(object: $object, reader: ['consumer' => $consumer, 'level' => $level]),
				actorId: (string)($consumer['account'] ?? ''),
				actorName: (string)($consumer['name'] ?? '')
			);
		} catch (Throwable $e) {
			$this->logger->error('OpenCatalogi: a signed-in read could not be audited and was refused', ['reason' => $e->getMessage()]);
			return false;
		}

		return true;
	}//end audit()

	/**
	 * The audit trail context of one signed-in read: who read which publication, at which level and when.
	 *
	 * @param object $object The publication read.
	 * @param array  $reader The feed consumer that read it (`consumer`) and the read level (`level`).
	 *
	 * @return array<string, string> The context.
	 */
	private function auditContext(object $object, array $reader): array {
		['consumer' => $consumer, 'level' => $level] = $reader;
		return [
			'consumer' => (string)($consumer['id'] ?? ($consumer['@self']['id'] ?? '')),
			'consumerName' => (string)($consumer['name'] ?? ''),
			'publication' => (string)$object->getUuid(),
			'level' => $level,
			'at' => gmdate('c'),
		];
	}//end auditContext()

	/**
	 * The object's own fields.
	 *
	 * @param object $object The ObjectEntity.
	 *
	 * @return array<string, mixed>
	 */
	private function data(object $object): array {
		if (method_exists($object, 'getObject') === true) {
			return (array)($object->getObject() ?? []);
		}

		return [];
	}//end data()
}//end class
