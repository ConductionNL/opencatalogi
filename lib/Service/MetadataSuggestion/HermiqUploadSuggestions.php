<?php

/**
 * OpenCatalogi Woo metadata suggestions: Hermiq asked about an uploaded document.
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
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\MetadataSuggestion;

use OCA\OpenCatalogi\Contract\HermiqUploadSuggesterInterface;
use OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterServicesInterface;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;

/**
 * The same question as Ask Hermiq (REQ-WMS-002), asked after an upload: only
 * the missing fields, every value checked against its value list, each answer
 * stored as a pending suggestion. Nothing reaches the publication until an
 * editor accepts it (REQ-WMS-003). The publication is read without a session,
 * as the background job that calls this has none; the editor added the file,
 * so they could write to it.
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */
class HermiqUploadSuggestions implements HermiqUploadSuggesterInterface {
	use ReadsObjectProperties;

	/**
	 * Constructor.
	 *
	 * @param MetadataSuggestionService $suggestions The fields Hermiq is asked about, and its answers checked.
	 * @param HermiqMetadataClient $hermiq Hermiq, when installed.
	 * @param PublicationDocumentText $documents The extracted text of the publication's files.
	 * @param MetadataSuggestionStoreInterface $store Where suggestions are stored.
	 * @param OpenRegisterServicesInterface $openRegister OpenRegister's services.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly MetadataSuggestionService $suggestions,
		private readonly HermiqMetadataClient $hermiq,
		private readonly PublicationDocumentText $documents,
		private readonly MetadataSuggestionStoreInterface $store,
		private readonly OpenRegisterServicesInterface $openRegister,
	) {

	}//end __construct()

	/**
	 * Whether an upload can lead to suggestions now.
	 *
	 * @return bool True when the suggestions are set up and Hermiq can be asked.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function isAvailable(): bool {
		return $this->store->isConfigured() === true && $this->hermiq->isAvailable() === true;
	}//end isAvailable()

	/**
	 * Whether OpenRegister has extracted text from the file yet.
	 *
	 * @param int $fileId The file id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function hasText(int $fileId): bool {
		return $this->documents->hasText(fileId: $fileId);
	}//end hasText()

	/**
	 * Ask Hermiq about the publication's missing fields and store each answer as a pending suggestion.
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
	public function suggest(string $register, string $schema, string $id, string $userId): int {
		$publication = $this->asArray(
			object: $this->openRegister->objectService()->find(id: $id, register: $register, schema: $schema)
		);
		$fields = $this->suggestions->hermiqFields(publication: $publication);
		if ($publication === [] || $fields === []) {
			return 0;
		}

		$values = $this->hermiq->propose(text: $this->documents->forPublication(publicationId: $id), fields: $fields, userId: $userId);
		if ($values === null) {
			return 0;
		}

		return $this->storeProposals(publication: $publication, proposed: ['values' => $values, 'id' => $id]);
	}//end suggest()

	/**
	 * Store hermiq's values as proposals the publication does not hold yet.
	 *
	 * @param array<string, mixed>                              $publication The publication.
	 * @param array{values: array<string, mixed>, id: string} $proposed    Hermiq's values and the publication id.
	 *
	 * @return int The number of proposals stored.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	private function storeProposals(array $publication, array $proposed): int {
		$id        = $proposed['id'];
		$proposals = $this->suggestions->fromHermiq(
			publication: $publication,
			values: $proposed['values'],
			existing: $this->store->forPublication(publicationId: $id)
		);
		foreach ($proposals as $proposal) {
			$this->store->create(proposal: $proposal, publicationId: $id);
		}

		return count($proposals);
	}//end storeProposals()
}//end class
