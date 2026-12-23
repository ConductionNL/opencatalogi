<?php

/**
 * The withheldDocument objects of a publication, read and written as the system.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-dossiq-records-the-withheld-documents-through-one-named-method-req-wdw-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenCatalogi\Service\SchemaObjects;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * OpenRegister access for WithheldDocuments: whether the publication exists,
 * and replacing its stored entries.
 *
 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-dossiq-records-the-withheld-documents-through-one-named-method-req-wdw-002
 */
class WithheldDocumentStore {
	use ReadsObjectProperties;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config Holds the register and schema ids.
	 * @param OpenRegisterLookup $openRegister Whether OpenRegister is installed, and its ObjectService.
	 * @param LoggerInterface $logger Records an unavailable OpenRegister.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly OpenRegisterLookup $openRegister,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * OpenRegister's ObjectService, or a refusal naming why it is not there.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When OpenRegister is not available.
	 */
	private function requireObjects(): object {
		$objects = $this->objects();
		if ($objects === null) {
			throw new RuntimeException('OpenRegister is not available, so the withheld documents cannot be written.');
		}

		return $objects;
	}//end requireObjects()

	/**
	 * Write the accepted entries of the publication, then remove the entries they replace.
	 *
	 * The new entries are written first and the superseded ones deleted afterwards, so a
	 * write that fails halfway leaves the previous complete list: the entries already written
	 * by this call are removed again and the error is passed on. A failed delete of the
	 * superseded rows leaves them next to the new ones until the next record().
	 *
	 * @param string $publicationId The publication.
	 * @param list<array{position: int, grounds: list<array<string, string>>}> $accepted The entries to store.
	 * @param string $source The recording app.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When OpenRegister or the register configuration is not there.
	 * @throws Throwable When a write fails; the previous list is kept.
	 *
	 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-dossiq-records-the-withheld-documents-through-one-named-method-req-wdw-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function replace(string $publicationId, array $accepted, string $source): void {
		$this->replaceWith(stamp: ['publication' => $publicationId, 'source' => $source], accepted: $accepted);
	}//end replace()

	/**
	 * Store the accepted entries for a publication, then remove the ones they supersede.
	 *
	 * @param array{publication: string, source: string}                     $stamp    The publication and the recording app.
	 * @param list<array{position: int, grounds: list<array<string, string>>}> $accepted The entries to store.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When OpenRegister or the register configuration is not there.
	 * @throws Throwable When a write fails; the previous list is kept.
	 *
	 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-dossiq-records-the-withheld-documents-through-one-named-method-req-wdw-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function replaceWith(array $stamp, array $accepted): void {
		$publicationId = $stamp['publication'];
		$target = new SchemaObjects(objects: $this->requireObjects(), target: $this->target(key: 'withheld_document_schema'));
		$superseded = $this->storedIds(target: $target, publicationId: $publicationId);

		$this->writeAccepted(target: $target, write: ['stamp' => $stamp, 'accepted' => $accepted]);

		foreach ($superseded as $id) {
			$target->delete(id: $id);
		}
	}//end replaceWith()

	/**
	 * Save the accepted entries, discarding the ones already written when a save fails.
	 *
	 * @param SchemaObjects $target The withheldDocument objects.
	 * @param array         $write  The publication and its source (`stamp`) and the entries to save (`accepted`).
	 *
	 * @return void
	 *
	 * @throws Throwable When a write fails.
	 */
	private function writeAccepted(SchemaObjects $target, array $write): void {
		['stamp' => $stamp, 'accepted' => $accepted] = $write;
		$now = (new DateTimeImmutable())->format('c');
		$written = [];
		try {
			foreach ($accepted as $entry) {
				$object = ['publication' => $stamp['publication'], 'position' => $entry['position'], 'grounds' => $entry['grounds']];
				$saved = $target->save(object: $object + ['source' => $stamp['source'], 'recordedAt' => $now]);
				$written[] = (string)($this->asRecord(object: $saved)['id'] ?? '');
			}
		} catch (Throwable $e) {
			$this->discard(target: $target, ids: $written);
			throw $e;
		}
	}//end writeAccepted()

	/**
	 * The ids of the entries stored for a publication.
	 *
	 * @param SchemaObjects $target The withheldDocument objects.
	 * @param string $publicationId The publication.
	 *
	 * @return list<string>
	 */
	private function storedIds(SchemaObjects $target, string $publicationId): array {
		$result = $target->search(filters: ['publication' => $publicationId, '_limit' => 1000]);

		$ids = [];
		foreach ((array)($result['results'] ?? []) as $row) {
			$stored = $this->asRecord(object: $row);
			if ((string)($stored['publication'] ?? '') !== $publicationId) {
				continue;
			}

			$ids[] = (string)($stored['id'] ?? '');
		}

		return $ids;
	}//end storedIds()

	/**
	 * Remove entries a failed replace had already written, so the previous list stands alone.
	 *
	 * @param SchemaObjects $target The withheldDocument objects.
	 * @param list<string> $ids The ids written by the failed call.
	 *
	 * @return void
	 */
	private function discard(SchemaObjects $target, array $ids): void {
		foreach ($ids as $id) {
			if ($id === '') {
				$this->logger->error('WithheldDocuments: an entry of a failed replace came back without an id and could not be removed');
				continue;
			}

			try {
				$target->delete(id: $id);
			} catch (Throwable $e) {
				$this->logger->error('WithheldDocuments: an entry of a failed replace could not be removed', ['id' => $id, 'exception' => $e->getMessage()]);
			}
		}
	}//end discard()

	/**
	 * Whether the publication exists, or null when that cannot be told.
	 *
	 * Only OpenRegister saying the object does not exist answers false. When
	 * OpenRegister or the register configuration is not there, or the read fails
	 * otherwise, that is not an answer about the publication: it answers null, so
	 * the caller is not told a publication is missing that a retry or an
	 * administrator would find.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return bool|null
	 *
	 * @spec openspec/changes/archive/2026-12-05-woo-decision-shows-what-was-withheld/specs/publications/spec.md#requirement-dossiq-records-the-withheld-documents-through-one-named-method-req-wdw-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function publicationExists(string $publicationId): ?bool {
		if (trim($publicationId) === '') {
			return false;
		}

		$objects = $this->objects();
		if ($objects === null) {
			return null;
		}

		return $this->lookUpPublication(objects: $objects, publicationId: $publicationId);
	}//end publicationExists()

	/**
	 * Whether the publication store holds this publication; null when it cannot be asked.
	 *
	 * @param object $objects       OpenRegister's object service.
	 * @param string $publicationId The publication.
	 *
	 * @return bool|null Whether it exists, or null when the lookup failed.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function lookUpPublication(object $objects, string $publicationId): ?bool {
		try {
			[$register, $schema] = $this->target(key: 'publication_schema');
			$options = new ObjectFindOptions(register: $register, schema: $schema);
			$found = $objects->find(id: $publicationId, options: $options, _rbac: false, _multitenancy: false);
		} catch (DoesNotExistException $e) {
			return false;
		} catch (Throwable $e) {
			$context = ['publication' => $publicationId, 'exception' => $e->getMessage()];
			$this->logger->warning('WithheldDocuments: the publication could not be looked up', $context);
			return null;
		}

		return $found !== null && $found !== [];
	}//end lookUpPublication()

	/**
	 * OpenRegister's ObjectService, or null when OpenRegister is not there.
	 *
	 * @return object|null
	 */
	private function objects(): ?object {
		if ($this->openRegister->isInstalled() === false) {
			return null;
		}

		try {
			$objects = $this->openRegister->objectService();
		} catch (Throwable $e) {
			$this->logger->warning('WithheldDocuments: OpenRegister is unavailable', ['exception' => $e->getMessage()]);
			return null;
		}

		if (is_object($objects) === false) {
			return null;
		}

		return $objects;
	}//end objects()

	/**
	 * The publication register and a schema id from the app config.
	 *
	 * @param string $key The schema config key.
	 *
	 * @return array{0: string, 1: string}
	 *
	 * @throws RuntimeException When either is not configured.
	 */
	private function target(string $key): array {
		$register = trim($this->config->getValueString('opencatalogi', 'publication_register', ''));
		$schema = trim($this->config->getValueString('opencatalogi', $key, ''));
		if ($register === '' || $schema === '') {
			throw new RuntimeException('Register configuration is not set for publication_register / ' . $key . '.');
		}

		return [$register, $schema];
	}//end target()
}//end class
