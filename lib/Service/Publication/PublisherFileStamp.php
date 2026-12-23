<?php
/**
 * Publisher file stamp
 *
 * Writes the publisher's identity onto a document attached to a publication,
 * as labels in OpenRegister's file metadata: `rsin:<rsin>`,
 * `publisherName:<name>` and `publisherTooi:<tooi>` when the RSIN passes the
 * 11-proef, and otherwise `rsinStatus:missing` and `rsinReason:<reason>` with
 * nothing stamped. Labels are the one open field of OpenRegister's file
 * metadata (it holds description, category and labels), the same place a
 * withdrawal is recorded (`PublicationTransitions::recordFileWithdrawal()`).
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
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\PublisherFileStampInterface;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Stamps the publisher's RSIN, name and TOOI identifier onto an attached file.
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
 */
class PublisherFileStamp implements PublisherFileStampInterface {
	use ReadsObjectProperties;

	/**
	 * OpenRegister's file metadata change, named as a string so this class loads without OpenRegister.
	 *
	 * @var string
	 */
	private const METADATA_CHANGE = 'OCA\OpenRegister\Service\File\FileMetadataChange';

	/**
	 * The publication property that holds the publisher's RSIN.
	 *
	 * @var string
	 */
	public const PROPERTY = 'publisherRsin';

	/**
	 * The label prefix that carries a valid RSIN.
	 *
	 * @var string
	 */
	private const RSIN_LABEL = 'rsin:';

	/**
	 * Constructor.
	 *
	 * @param PublisherIdentity       $identity  Resolves the publisher of a publication.
	 * @param LoggerInterface|null    $logger    Says why the RSIN could not be stored on the publication.
	 * @param ContainerInterface|null $container Resolves OpenRegister's file and object services for an upload.
	 */
	public function __construct(
		private readonly PublisherIdentity $identity,
		private readonly ?LoggerInterface $logger=null,
		private readonly ?ContainerInterface $container=null,
	) {

	}//end __construct()

	/**
	 * Write the publisher's labels onto a file attached to this publication.
	 *
	 * Writes nothing when OpenRegister's file service cannot change file
	 * metadata. The file is one just attached, so it has no labels to keep.
	 *
	 * @param object $files       OpenRegister's FileService.
	 * @param mixed  $publication The publication: its entity, or its properties.
	 * @param int    $fileId      The attached file.
	 *
	 * @return array<int, string>|null The labels written, or null when nothing could be written.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 */
	public function stamp(object $files, mixed $publication, int $fileId): ?array {
		$change = self::METADATA_CHANGE;
		if (method_exists($files, 'changeFileMetadata') === false || class_exists($change) === false) {
			return null;
		}

		$labels = self::labels(identity: $this->identity->of(publication: $this->asArray(object: $publication)));
		$files->changeFileMetadata(new $change(fileId: $fileId, labels: $labels));

		return $labels;
	}//end stamp()

	/**
	 * Stamp a file uploaded to a publication, the same way an attached batch
	 * document is: the labels on the file, the RSIN on the publication. The
	 * publication is read past RBAC, as the batch path writes it.
	 *
	 * @param string $publicationId The publication's uuid.
	 * @param int    $fileId        The uploaded file.
	 * @param string $register      The publication register.
	 * @param string $schema        The publication schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2d
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function stampUploaded(string $publicationId, int $fileId, string $register, string $schema): void {
		$this->stampOn(
			publication: ['id' => $publicationId, 'target' => new ObjectFindTarget(register: $register, schema: $schema)],
			fileId: $fileId
		);
	}//end stampUploaded()

	/**
	 * Stamp the publisher on one uploaded file of a publication and keep its RSIN; a failure is logged.
	 *
	 * @param array{id: string, target: ObjectFindTarget} $publication The publication and its register/schema.
	 * @param int                                         $fileId      The uploaded file.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function stampOn(array $publication, int $fileId): void {
		try {
			$this->stampThrough(publication: $publication, fileId: $fileId);
		} catch (Throwable $e) {
			$this->logger?->warning(
				'[PublisherFileStamp] The publisher was not stamped on file {file} of publication {id}: {error}',
				['file' => $fileId, 'id' => $publication['id'], 'error' => $e->getMessage()]
			);
		}
	}//end stampOn()

	/**
	 * Stamp the publisher on one uploaded file and keep its RSIN; does nothing without OpenRegister's services.
	 *
	 * @param array{id: string, target: ObjectFindTarget} $publication The publication and its register/schema.
	 * @param int                                         $fileId      The uploaded file.
	 *
	 * @return void
	 *
	 * @throws Throwable When a service fails; the caller logs it.
	 */
	private function stampThrough(array $publication, int $fileId): void {
		$services = $this->openRegisterServices(publication: $publication, fileId: $fileId);
		if ($services === null) {
			return;
		}

		[$objects, $files] = $services;

		$labels = $this->stamp(files: $files, publication: $this->findPublication(objects: $objects, publication: $publication), fileId: $fileId);
		if ($labels !== null) {
			$this->record(objects: $objects, publicationId: $publication['id'], labels: $labels, target: $publication['target']);
		}
	}//end stampThrough()

	/**
	 * OpenRegister's object and file services, or null when OpenRegister does not provide them.
	 *
	 * @param array{id: string, target: ObjectFindTarget} $publication The publication the stamp is for, named in the log.
	 * @param int                                         $fileId      The uploaded file, named in the log.
	 *
	 * @return array{0: object, 1: object}|null The object service and the file service.
	 */
	private function openRegisterServices(array $publication, int $fileId): ?array {
		try {
			$objects = $this->container?->get('OCA\OpenRegister\Service\ObjectService');
			$files = $this->container?->get('OCA\OpenRegister\Service\FileService');
		} catch (Throwable $e) {
			$context = ['file' => $fileId, 'id' => $publication['id'], 'error' => $e->getMessage()];
			$this->logger?->warning('[PublisherFileStamp] The publisher was not stamped on file {file} of publication {id}: {error}', $context);
			return null;
		}

		if (is_object($objects) === false || is_object($files) === false) {
			return null;
		}

		return [$objects, $files];
	}//end openRegisterServices()

	/**
	 * Read the publication without the caller's rights.
	 *
	 * @param object                                      $objects     OpenRegister's object service.
	 * @param array{id: string, target: ObjectFindTarget} $publication The publication and its register/schema.
	 *
	 * @return mixed The publication as read.
	 */
	private function findPublication(object $objects, array $publication): mixed {
		$target = $publication['target'];

		return $objects->find(
			id: $publication['id'],
			options: new ObjectFindOptions(register: $target->register, schema: $target->schema),
			_rbac: false,
			_multitenancy: false
		);
	}//end findPublication()

	/**
	 * The labels for a publisher's identity.
	 *
	 * A valid RSIN gives `rsin:`, and `publisherName:` and `publisherTooi:` for
	 * whichever of the two is known. Anything else stamps no RSIN and gives
	 * `rsinStatus:missing` with the reason.
	 *
	 * @param array{rsin: ?string, name: ?string, tooi: ?string, rsinStatus: string, reason: ?string} $identity The identity.
	 *
	 * @return array<int, string> The labels.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 */
	public static function labels(array $identity): array {
		$rsin = ($identity['rsin'] ?? null);
		if ($identity['rsinStatus'] !== PublisherIdentity::STATUS_VALID || is_string($rsin) === false || $rsin === '') {
			return ['rsinStatus:' . PublisherIdentity::STATUS_MISSING, 'rsinReason:' . (string) ($identity['reason'] ?? '')];
		}

		$labels = ['rsin:' . $rsin];
		if (($identity['name'] ?? null) !== null) {
			$labels[] = 'publisherName:' . $identity['name'];
		}

		if (($identity['tooi'] ?? null) !== null) {
			$labels[] = 'publisherTooi:' . $identity['tooi'];
		}

		return $labels;
	}//end labels()

	/**
	 * The valid RSIN the labels carry, or null when they stamp none.
	 *
	 * @param array<int, string> $labels The labels `labels()` gave.
	 *
	 * @return string|null The RSIN.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2b
	 */
	public static function rsinOf(array $labels): ?string {
		return self::valueOf(labels: $labels, prefix: self::RSIN_LABEL);
	}//end rsinOf()

	/**
	 * The publisher's name the labels carry, only beside a valid RSIN.
	 *
	 * @param array<int, string> $labels The labels `labels()` gave.
	 *
	 * @return string|null The name.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
	 */
	public static function publisherOf(array $labels): ?string {
		if (self::rsinOf(labels: $labels) === null) {
			return null;
		}

		return self::valueOf(labels: $labels, prefix: 'publisherName:');
	}//end publisherOf()

	/**
	 * The value of the first label with a prefix, or null when there is none or it is empty.
	 *
	 * @param array<int, string> $labels The labels.
	 * @param string             $prefix The prefix, with its colon.
	 *
	 * @return string|null The value.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2b
	 */
	private static function valueOf(array $labels, string $prefix): ?string {
		foreach ($labels as $label) {
			if (str_starts_with($label, $prefix) === true) {
				$value = substr($label, strlen($prefix));
				if ($value === '') {
					return null;
				}

				return $value;
			}
		}

		return null;
	}//end valueOf()

	/**
	 * Store the stamped RSIN on the publication as `publisherRsin`.
	 *
	 * Reads the publication fresh, so the write carries its current state and
	 * never an earlier copy, and writes only when the value differs: the first
	 * attached document stores it, the next ones find it there. Labels without
	 * a valid RSIN store nothing, so an RSIN that fails the 11-proef never
	 * reaches the publication. A failing read or write is logged and answers
	 * null; the document is already attached and the DiWoo validator still
	 * lists a publication without its RSIN.
	 *
	 * @param object             $objects       OpenRegister's ObjectService.
	 * @param string             $publicationId The publication's uuid.
	 * @param array<int, string> $labels        The labels written onto the file.
	 * @param ObjectFindTarget   $target        The publication register and schema.
	 *
	 * @return string|null The RSIN the publication holds after the call, or null when none was stored.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2b
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function record(object $objects, string $publicationId, array $labels, ObjectFindTarget $target): ?string {
		$rsin = self::rsinOf(labels: $labels);
		if ($rsin === null || $publicationId === '') {
			return null;
		}

		return $this->storeRsin(objects: $objects, stamp: ['id' => $publicationId, 'rsin' => $rsin, 'target' => $target]);
	}//end record()

	/**
	 * Store an RSIN on a publication unless it already holds one; a failure is logged.
	 *
	 * @param object                                                $objects OpenRegister's object service.
	 * @param array{id: string, rsin: string, target: ObjectFindTarget} $stamp   The publication, the RSIN and its register/schema.
	 *
	 * @return string|null The RSIN the publication holds, or null when it is not found or not stored.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function storeRsin(object $objects, array $stamp): ?string {
		try {
			$properties = $this->storedProperties(objects: $objects, stamp: $stamp);
			if ($properties === [] || ($properties[self::PROPERTY] ?? null) === $stamp['rsin']) {
				return self::heldRsin(properties: $properties, rsin: $stamp['rsin']);
			}

			$this->saveRsin(objects: $objects, stamp: $stamp + ['properties' => $properties]);
		} catch (Throwable $e) {
			$context = ['id' => $stamp['id'], 'error' => $e->getMessage()];
			$this->logger?->warning('[PublisherFileStamp] The RSIN was not stored on publication {id}: {error}', $context);
			return null;
		}//end try

		return $stamp['rsin'];
	}//end storeRsin()

	/**
	 * The publication's stored properties, read without RBAC; empty when it
	 * holds none.
	 *
	 * @param object                                                $objects OpenRegister's object service.
	 * @param array{id: string, rsin: string, target: ObjectFindTarget} $stamp   The publication, the RSIN and its register/schema.
	 *
	 * @return array<string, mixed> The properties.
	 */
	private function storedProperties(object $objects, array $stamp): array {
		$target = $stamp['target'];

		return $this->asArray(
			object: $objects->find(
				id: $stamp['id'],
				options: new ObjectFindOptions(register: $target->register, schema: $target->schema),
				_rbac: false,
				_multitenancy: false
			)
		);
	}//end storedProperties()

	/**
	 * Save the publication with the RSIN added, without RBAC.
	 *
	 * @param object               $objects OpenRegister's object service.
	 * @param array<string, mixed> $stamp   The publication (`id`), the RSIN (`rsin`), its register/schema (`target`)
	 *                                      and its stored properties (`properties`).
	 *
	 * @return void
	 */
	private function saveRsin(object $objects, array $stamp): void {
		$objects->saveObject(
			object: self::withRsin(properties: $stamp['properties'], rsin: $stamp['rsin']),
			options: new ObjectSaveOptions(target: $stamp['target'], uuid: $stamp['id']),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveRsin()

	/**
	 * The register and schema a publication is stored in, as the one value record() takes.
	 *
	 * @param string $register The publication register.
	 * @param string $schema   The publication schema.
	 *
	 * @return ObjectFindTarget The target.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public static function publicationTarget(string $register, string $schema): ObjectFindTarget {
		return new ObjectFindTarget(register: $register, schema: $schema);
	}//end publicationTarget()

	/**
	 * The RSIN a publication that needs no save holds: null when it was not found.
	 *
	 * @param array<string, mixed> $properties The publication's properties, empty when not found.
	 * @param string               $rsin       The RSIN from the labels.
	 *
	 * @return string|null The RSIN, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private static function heldRsin(array $properties, string $rsin): ?string {
		if ($properties === []) {
			return null;
		}

		return $rsin;
	}//end heldRsin()

	/**
	 * A publication's properties to save with the RSIN, without its id and metadata.
	 *
	 * @param array<string, mixed> $properties The publication's properties.
	 * @param string               $rsin       The RSIN to store.
	 *
	 * @return array<string, mixed> The properties to save.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private static function withRsin(array $properties, string $rsin): array {
		unset($properties['id'], $properties['@self']);
		$properties[self::PROPERTY] = $rsin;

		return $properties;
	}//end withRsin()
}//end class
