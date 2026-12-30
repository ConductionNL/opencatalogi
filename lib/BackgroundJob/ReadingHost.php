<?php

/**
 * What an attachment read asks of its host: OpenRegister's system scope and the file's MIME type.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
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
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Wraps a read in OpenRegister's system scope contract, or its older static form, and reads a file's MIME type.
 */
final class ReadingHost {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's system scope contract and the root folder.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The read wrapped in OpenRegister's system scope, or the read itself without one.
	 *
	 * Through the SystemOperationContextInterface contract; an OpenRegister from
	 * before the contract offers a static run(), used only when it is statically
	 * callable (since openregister 23323cda it is an instance method).
	 *
	 * @param callable(): mixed $read The read.
	 *
	 * @return callable(): mixed The scoped read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	public function inSystemScope(callable $read): callable {
		$context = $this->contract();
		if ($context !== null) {
			return static fn (): mixed => $context->run($read);
		}

		if (class_exists(AttachmentReadingJob::SYSTEM_SCOPE) === true && is_callable([AttachmentReadingJob::SYSTEM_SCOPE, 'run']) === true) {
			return static fn (): mixed => call_user_func([AttachmentReadingJob::SYSTEM_SCOPE, 'run'], $read);
		}

		return $read;
	}//end inSystemScope()

	/**
	 * The file's MIME type, or null when the file cannot be found.
	 *
	 * @param int $fileId The Nextcloud file id.
	 *
	 * @return string|null The MIME type.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	public function mimeType(int $fileId): ?string {
		try {
			// Resolved on use, so the job keeps five collaborators.
			$node = $this->container->get(IRootFolder::class)->getFirstNodeById($fileId);
		} catch (Throwable $e) {
			return null;
		}

		if ($node instanceof File === false) {
			return null;
		}

		return $node->getMimeType();
	}//end mimeType()

	/**
	 * OpenRegister's system scope contract, or null when it is not there.
	 *
	 * Asked through get() alone: the app container's has() answers false for
	 * another app's interface alias that get() does resolve.
	 *
	 * @return object|null The scope contract.
	 */
	private function contract(): ?object {
		if (interface_exists(AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT) === false) {
			return null;
		}

		try {
			return $this->container->get(AttachmentReadingJob::SYSTEM_SCOPE_CONTRACT);
		} catch (Throwable) {
			return null;
		}
	}//end contract()
}//end class
