<?php

/**
 * Contract of HermiqUploadSuggestions, for callers in other components.
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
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
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

/**
 * Hermiq's suggestions for a document uploaded to a publication.
 *
 * Callers outside Service/ (the upload listener and its job) depend on this
 * interface instead of on the class.
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */
interface HermiqUploadSuggesterInterface {
	/**
	 * Whether an upload can lead to suggestions now: the suggestions are set up and Hermiq can be asked.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function isAvailable(): bool;

	/**
	 * Whether OpenRegister has extracted text from the file yet.
	 *
	 * @param int $fileId The file id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function hasText(int $fileId): bool;

	/**
	 * Ask Hermiq about the publication's missing fields on the uploader's behalf and store each answer as a pending suggestion.
	 *
	 * @param string $register The register id.
	 * @param string $schema   The schema id.
	 * @param string $id       The publication's uuid.
	 * @param string $userId   The editor who uploaded the file.
	 *
	 * @return int How many suggestions were stored.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function suggest(string $register, string $schema, string $id, string $userId): int;
}//end interface
