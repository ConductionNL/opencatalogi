<?php

/**
 * OpenCatalogi auto-publish of an object's attachments.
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
 * @spec openspec/specs/auto-publishing/spec.md#requirement-auto-publish-file-attachments-when-auto_publish_attachments-is-enabled-apb-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Publication\FrozenRecord;
use DateTime;
use OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface;
use OCP\Files\IRootFolder;
use Psr\Container\ContainerInterface;

/**
 * Shares the attachments of a live object that have no share link yet, skips
 * the withdrawn ones, and queues each shared file to be read.
 *
 * @spec openspec/specs/auto-publishing/spec.md#requirement-auto-publish-file-attachments-when-auto_publish_attachments-is-enabled-apb-004
 */
final class EventAttachmentSharing {

	/**
	 * Constructor.
	 *
	 * @param EventService $events Resolves OpenRegister's object service, file service and file mapper.
	 * @param ContainerInterface $container Resolves the reading queue and the root folder.
	 */
	public function __construct(
		private readonly EventService $events,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Publish all unpublished attachments for an object.
	 *
	 * This method processes all files attached to an object and publishes
	 * any that don't already have an access url (indicating they're unpublished).
	 *
	 * @param array $objectData The object data containing object information.
	 *
	 * @return array Result of the attachment publishing operation.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 */
	public function share(array $objectData): array {
		$objectId = ($objectData['@self']['uuid'] ?? $objectData['@self']['id']);

		// A frozen publication shares nothing new (REQ-PWA-003).
		$frozen = (new FrozenRecord())->refusal(record: $objectData);
		if ($frozen !== null) {
			return self::tally(errors: [$frozen]);
		}

		try {
			$read = $this->readFiles(objectId: $objectId);
		} catch (\Exception $e) {
			return self::tally(errors: ['Failed to access file service: ' . $e->getMessage()]);
		}

		return $this->shareEach(read: $read, publication: (string)$objectId);
	}//end share()

	/**
	 * An attachment tally with nothing shared yet.
	 *
	 * @param array<int, string> $errors The errors so far.
	 *
	 * @return array{published: int, skipped: int, errors: array<int, string>}
	 */
	private static function tally(array $errors): array {
		return ['published' => 0, 'skipped' => 0, 'errors' => $errors];
	}//end tally()

	/**
	 * The file service, the object's files and the ids of the ones that were withdrawn.
	 *
	 * @param mixed $objectId The object uuid or id.
	 *
	 * @return array{fileService: mixed, files: array, withdrawn: array<int, true>}
	 *
	 * @throws \Exception When the file service or the file windows cannot be read.
	 */
	private function readFiles(mixed $objectId): array {
		$fileService = $this->events->getFileService();
		$files = $this->objectFiles(objectId: $objectId);

		return ['fileService' => $fileService, 'files' => $files, 'withdrawn' => $this->withdrawnFileIds(files: $files)];
	}//end readFiles()

	/**
	 * Share every file that is not withdrawn and tally the outcome.
	 *
	 * @param array{fileService: mixed, files: array, withdrawn: array<int, true>} $read        What readFiles found.
	 * @param string                                                               $publication The publication id.
	 *
	 * @return array The published and skipped counts and the errors.
	 */
	private function shareEach(array $read, string $publication): array {
		$result = self::tally(errors: []);
		foreach ($read['files'] as $file) {
			if (isset($read['withdrawn'][(int)($file['fileid'] ?? 0)]) === true) {
				$result['skipped']++;
				continue;
			}

			$result = $this->withSharedFile(result: $result, share: ['fileService' => $read['fileService'], 'file' => $file, 'publication' => $publication]);
		}

		return $result;
	}//end shareEach()

	/**
	 * The ids of the files whose own publication window has ended.
	 *
	 * A withdrawn attachment keeps its withdrawal on the file's window
	 * (REQ-ATT-103), so an automatic path must never share it again
	 * (REQ-ATT-104). The windows are read through FileMapper, like the files.
	 * An OpenRegister without file publication windows has no withdrawn files;
	 * a failure to read the windows is thrown, so the caller shares nothing.
	 *
	 * @param array $files The files, as FileMapper lists them.
	 *
	 * @return array<int, true> The withdrawn file ids.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function withdrawnFileIds(array $files): array {
		$fileIds    = self::fileIdsOf(files: $files);
		$fileMapper = $this->events->getFileMapper();
		if ($fileIds === [] || method_exists($fileMapper, 'findByFileIds') === false) {
			return [];
		}

		$now = new DateTime();
		$withdrawn = [];
		foreach ($fileMapper->findByFileIds($fileIds) as $fileId => $record) {
			if ($record->getDepublished() instanceof \DateTimeInterface && $record->getDepublished() <= $now) {
				$withdrawn[(int)$fileId] = true;
			}
		}

		return $withdrawn;
	}//end withdrawnFileIds()

	/**
	 * The Nextcloud file ids of the files that carry one.
	 *
	 * @param array<int, array<string, mixed>> $files The files.
	 *
	 * @return array<int, int> The file ids.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function fileIdsOf(array $files): array {
		$fileIds = [];
		foreach ($files as $file) {
			if (isset($file['fileid']) === true) {
				$fileIds[] = (int)$file['fileid'];
			}
		}

		return $fileIds;
	}//end fileIdsOf()

	/**
	 * The files of an object, read through FileMapper, or none when the object does not exist.
	 *
	 * FileMapper reads the files straight from the database, so listing them
	 * triggers no object update (and no new event).
	 *
	 * @param mixed $objectId The object uuid or id.
	 *
	 * @return array The files, with their share information.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function objectFiles(mixed $objectId): array {
		$fileMapper = $this->events->getFileMapper();
		$objectEntity = $this->events->getObjectService()->find($objectId);
		if ($objectEntity === null) {
			return [];
		}

		return $fileMapper->getFilesForObject($objectEntity);
	}//end objectFiles()

	/**
	 * The attachment tally after sharing one file: skipped when it already has a share token.
	 *
	 * @param array $result The published and skipped counts and the errors so far.
	 * @param array $share The file service and the file.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/auto-publishing/spec.md
	 */
	private function withSharedFile(array $result, array $share): array {
		if (empty($share['file']['share_token']) === false) {
			$result['skipped']++;
			return $result;
		}

		$error = $this->shareFileError(fileService: $share['fileService'], file: $share['file']);
		if ($error === null) {
			$result['published']++;
			$this->readingQueue()?->queue(fileId: (int)($share['file']['fileid'] ?? 0), publicationId: (string)($share['publication'] ?? ''));
			return $result;
		}

		$result['errors'][] = $error;
		return $result;
	}//end withSharedFile()

	/**
	 * The queue that reads each shared attachment, or null when it cannot be resolved.
	 *
	 * Resolved from the container on use rather than injected, so this
	 * service's constructor keeps its four collaborators.
	 *
	 * @return AttachmentReadingQueueInterface|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function readingQueue(): ?AttachmentReadingQueueInterface {
		try {
			$queue = $this->container->get(AttachmentReadingQueueInterface::class);
		} catch (\Throwable $e) {
			return null;
		}

		if ($queue instanceof AttachmentReadingQueueInterface) {
			return $queue;
		}

		return null;
	}//end readingQueue()

	/**
	 * Create the share link of one file, and say why when that failed.
	 *
	 * The file service is handed the file's absolute path ({@see absolutePathOf()}).
	 * An empty link, or one that says the file was not found, counts as a failure.
	 *
	 * @param mixed $fileService The OpenRegister file service.
	 * @param array $file The file, as FileMapper lists it.
	 *
	 * @return string|null The error, or null when the share link was created.
	 */
	private function shareFileError(mixed $fileService, array $file): ?string {
		$fileName = ($file['name'] ?? 'unknown');
		try {
			$shareLink = $fileService->createShareLink($this->absolutePathOf(file: $file));
		} catch (\Exception $e) {
			return "Failed to publish file {$fileName}: " . $e->getMessage();
		}

		if (self::isFailedShareLink(shareLink: $shareLink) === true) {
			return "Failed to create share link for file {$fileName}";
		}

		return null;
	}//end shareFileError()

	/**
	 * The absolute path of a listed file, read from Nextcloud's root folder by its id.
	 *
	 * The FileMapper path is relative to the home of OpenRegister's system user,
	 * and that user's folder is not named the same on every instance
	 * (`/openregister/` on a current install, where a hard-coded `/OpenRegister/`
	 * prefix pointed at no file, so no attachment was ever shared). The node the
	 * id names carries its real path. Only when the id resolves to nothing is the
	 * historical prefix used.
	 *
	 * @param array $file The file, as FileMapper lists it.
	 *
	 * @return string The path from the root.
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#requirement-auto-publish-file-attachments-when-auto_publish_attachments-is-enabled-apb-004
	 */
	private function absolutePathOf(array $file): string {
		$fallback = '/OpenRegister/' . ($file['path'] ?? '');
		$fileId = (int)($file['fileid'] ?? 0);
		try {
			$root = $this->container->get(IRootFolder::class);
			$node = null;
			if ($root instanceof IRootFolder && $fileId > 0) {
				$node = $root->getFirstNodeById($fileId);
			}
		} catch (\Throwable) {
			return $fallback;
		}

		return ($node?->getPath() ?? $fallback);
	}//end absolutePathOf()

	/**
	 * Whether a share link answer is empty or says the file was not found.
	 *
	 * @param mixed $shareLink The answer of createShareLink().
	 *
	 * @return boolean
	 */
	private static function isFailedShareLink(mixed $shareLink): bool {
		return $shareLink === null
			|| $shareLink === ''
			|| str_contains($shareLink, 'not found') === true
			|| str_contains($shareLink, 'couldn\'t be found') === true;
	}//end isFailedShareLink()
}//end class
