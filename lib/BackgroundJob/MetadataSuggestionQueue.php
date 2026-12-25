<?php

/**
 * Queues the metadata suggestions of a created publication.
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
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use OCA\OpenCatalogi\Contract\MetadataSuggestionQueueInterface;
use OCP\BackgroundJob\IJobList;

/**
 * Adds a SuggestPublicationMetadata job, so a save never waits on the suggestions.
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
 */
class MetadataSuggestionQueue implements MetadataSuggestionQueueInterface {

	/**
	 * Constructor.
	 *
	 * @param IJobList $jobList The background job list.
	 */
	public function __construct(
		private readonly IJobList $jobList,
	) {

	}//end __construct()

	/**
	 * Queue the suggestions for one created publication.
	 *
	 * @param string $register The register id.
	 * @param string $schema   The schema id.
	 * @param string $id       The publication's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
	 */
	public function queue(string $register, string $schema, string $id): void {
		$this->jobList->add(
			SuggestPublicationMetadata::class,
			['register' => $register, 'schema' => $schema, 'id' => $id]
		);

	}//end queue()

	/**
	 * Queue Hermiq's suggestions for a file added to a publication.
	 *
	 * A job already waiting for the same file is not queued again, so a file
	 * reported twice still asks Hermiq once.
	 *
	 * @param string $register The register id.
	 * @param string $schema   The schema id.
	 * @param string $id       The publication's uuid.
	 * @param int    $fileId   The file added.
	 * @param string $userId   The editor who added it.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SuggestMetadataOnUpload::argument() is a pure static function.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function queueHermiqForFile(string $register, string $schema, string $id, int $fileId, string $userId): void {
		$argument = SuggestMetadataOnUpload::argument(
			file: [
				'register' => $register,
				'schema'   => $schema,
				'id'       => $id,
				'fileId'   => $fileId,
				'userId'   => $userId,
			]
		);
		if ($this->jobList->has(SuggestMetadataOnUpload::class, $argument) === true) {
			return;
		}

		$this->jobList->add(SuggestMetadataOnUpload::class, $argument);

	}//end queueHermiqForFile()
}//end class
