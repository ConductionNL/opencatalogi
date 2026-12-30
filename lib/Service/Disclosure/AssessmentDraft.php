<?php

/**
 * A new document assessment for one collected document.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Service
 * @package   OCA\OpenCatalogi\Service\Disclosure
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://github.com/ConductionNL/opencatalogi
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\FileFacts;
use OCP\IUserSession;

/**
 * Builds the assessment object a collected document waits in, with its file type taken from its bytes.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */
final class AssessmentDraft {

	/**
	 * Constructor.
	 *
	 * @param BatchPublicationWriter $publications The writer that resolves a document reference to its file.
	 * @param IUserSession           $userSession  The signed-in user, who owns the file lookup.
	 * @param FileFacts|null         $fileFacts    Reads a file's type from its bytes; null keeps the caller's value.
	 */
	public function __construct(
		private readonly BatchPublicationWriter $publications,
		private readonly IUserSession $userSession,
		private readonly ?FileFacts $fileFacts = null,
	) {
	}//end __construct()

	/**
	 * A new assessment object for one collected document, waiting to be assessed.
	 *
	 * @param array<string, mixed> $document      The collected document.
	 * @param string               $caseReference The case the batch belongs to.
	 *
	 * @return array<string, mixed> The assessment object data.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function forDocument(array $document, string $caseReference): array {
		$reference = (string)($document['documentReference'] ?? ($document['id'] ?? ''));

		return [
			'documentReference' => $reference,
			'fileName' => (string)($document['fileName'] ?? ''),
			...$this->assessedFileType(reference: $reference, claimed: (string)($document['fileType'] ?? '')),
			'assessment' => 'te_beoordelen',
			'weigeringsgronden' => [],
			'redactionInstructions' => '',
			'anonymizedDocument' => '',
			'caseReference' => $caseReference,
			'assessedBy' => '',
			'assessedAt' => '',
		];
	}//end forDocument()

	/**
	 * The assessment's `fileType` from the document's stored bytes, and the
	 * caller's value as `fileTypeClaimed` when it differs (REQ-PFF-001).
	 *
	 * Bytes that cannot be read, or a document that cannot be found, give an
	 * empty `fileType`: the caller's value is kept only as the claim, never
	 * taken as the type.
	 *
	 * @param string $reference The document reference (file id or path).
	 * @param string $claimed   The type the caller sent.
	 *
	 * @return array{fileType: string, fileTypeClaimed?: string} The assessment fields.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-a-files-type-comes-from-its-bytes-req-pff-001
	 */
	private function assessedFileType(string $reference, string $claimed): array {
		if ($this->fileFacts === null) {
			return ['fileType' => $claimed];
		}

		$file     = $this->publications->resolve(reference: $reference, owner: (string)$this->userSession->getUser()?->getUID());
		$detected = null;
		if ($file !== null) {
			$detected = $this->fileFacts->mimeTypeOf(file: $file);
		}

		$fields = ['fileType' => (string)$detected];
		if ($claimed !== '' && $claimed !== $detected) {
			$fields['fileTypeClaimed'] = $claimed;
		}

		return $fields;
	}//end assessedFileType()
}//end class
