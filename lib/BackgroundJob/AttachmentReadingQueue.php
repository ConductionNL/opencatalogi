<?php

/**
 * Queues the reading of a published attachment.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Adds an AttachmentReadingJob, so a publish never waits on reading.
 *
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
 */
class AttachmentReadingQueue implements AttachmentReadingQueueInterface {

	/**
	 * Constructor.
	 *
	 * @param IJobList $jobList The background job list.
	 * @param LoggerInterface $logger Records a job that could not be queued.
	 */
	public function __construct(
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Queue the reading of one published attachment.
	 *
	 * A failure to queue is logged and never thrown: the publish has already happened.
	 *
	 * @param int $fileId The Nextcloud file id that is published.
	 * @param string $publicationId The publication.
	 *
	 * @return bool Whether the job was queued.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	public function queue(int $fileId, string $publicationId): bool {
		return $this->add(job: ['fileId' => $fileId, 'publication' => $publicationId, 'force' => false]);

	}//end queue()

	/**
	 * Queue a fresh reading of an attachment that was read before ("Read again").
	 *
	 * @param int $fileId The Nextcloud file id that is published.
	 * @param string $publicationId The publication.
	 *
	 * @return bool Whether the job was queued.
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
	 */
	public function queueAgain(int $fileId, string $publicationId): bool {
		return $this->add(job: ['fileId' => $fileId, 'publication' => $publicationId, 'force' => true]);

	}//end queueAgain()

	/**
	 * Add the job.
	 *
	 * @param array{fileId: int, publication: string, force: bool} $job The job argument: the Nextcloud file id,
	 *                                                                 the publication, and whether to read the file again.
	 *
	 * @return bool Whether the job was queued.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function add(array $job): bool {
		if ($job['fileId'] <= 0 || $job['publication'] === '') {
			return false;
		}

		try {
			$this->jobList->add(AttachmentReadingJob::class, $job);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[AttachmentReadingQueue] the reading job could not be queued',
				['fileId' => $job['fileId'], 'exception' => $e->getMessage()]
			);
			return false;
		}

		return true;

	}//end add()
}//end class
