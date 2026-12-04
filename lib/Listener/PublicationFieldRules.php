<?php

/**
 * OpenCatalogi publication field rules.
 *
 * The field rules a publication save is held to: its document types, and those
 * of its files, rewritten to the URI of the national list member they name (one
 * that names none is an error), and a validity that does not end before it starts.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\DocumentTypeVocabularyInterface;

/**
 * Rewrites document types to list URIs and checks the validity period.
 *
 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
 */
final class PublicationFieldRules {

	/**
	 * Constructor.
	 *
	 * @param DocumentTypeVocabularyInterface $vocabulary The national list of document types.
	 */
	public function __construct(
		private readonly DocumentTypeVocabularyInterface $vocabulary,
	) {
	}//end __construct()

	/**
	 * The document types rewritten to their list member's URI; an unknown one is an error.
	 *
	 * @param array<string, mixed> $data The publication.
	 * @param array<string, string> $errors The errors, appended to.
	 *
	 * @return array<string, mixed> The rewritten fields.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	public function normalised(array $data, array &$errors): array {
		return array_merge(
			$this->normalisedType(data: $data, errors: $errors),
			$this->normalisedPerFileTypes(data: $data, errors: $errors)
		);
	}//end normalised()

	/**
	 * The publication's document type rewritten to its list member's URI; an unknown one is an error.
	 *
	 * @param array<string, mixed>  $data   The publication.
	 * @param array<string, string> $errors The errors, appended to.
	 *
	 * @return array<string, mixed> The rewritten field, or none.
	 */
	private function normalisedType(array $data, array &$errors): array {
		$type = $data['documentsoort'] ?? null;
		if ($type === null || $type === '') {
			return [];
		}

		$uri = $this->documentsoortUri(type: $type);
		if ($uri === null) {
			$errors['documentsoort'] = 'is not a member of the national list of document types';
			return [];
		}

		if ($uri !== $type) {
			return ['documentsoort' => $uri];
		}

		return [];
	}//end normalisedType()

	/**
	 * The per-file document types rewritten to their list members' URIs; an unknown one is an error.
	 *
	 * @param array<string, mixed>  $data   The publication.
	 * @param array<string, string> $errors The errors, appended to.
	 *
	 * @return array<string, mixed> The rewritten field, or none.
	 */
	private function normalisedPerFileTypes(array $data, array &$errors): array {
		$perFile = $data['fileDocumentsoorten'] ?? null;
		if ($perFile === null || $perFile === []) {
			return [];
		}

		$rewritten = $this->normalisedFileTypes(perFile: $perFile);
		if ($rewritten === null) {
			$errors['fileDocumentsoorten'] = 'names a document type that is not a member of the national list of document types';
			return [];
		}

		if ($rewritten !== $perFile) {
			return ['fileDocumentsoorten' => $rewritten];
		}

		return [];
	}//end normalisedPerFileTypes()

	/**
	 * The per-file document types as URIs, or null when one does not resolve.
	 *
	 * @param mixed $perFile The stored value: file id to document type.
	 *
	 * @return array<string, string>|null The rewritten map, or null.
	 */
	private function normalisedFileTypes(mixed $perFile): ?array {
		if (is_array($perFile) === false) {
			return null;
		}

		$rewritten = [];
		foreach ($perFile as $fileId => $type) {
			$uri = $this->documentsoortUri(type: $type);
			if ($uri === null) {
				return null;
			}

			$rewritten[$fileId] = $uri;
		}

		return $rewritten;
	}//end normalisedFileTypes()

	/**
	 * The URI of the list member a document type names, or null when it names none.
	 *
	 * @param mixed $type The value given: a URI, code or label.
	 *
	 * @return string|null The member's URI.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	private function documentsoortUri(mixed $type): ?string {
		if (is_string($type) === false) {
			return null;
		}

		try {
			return ($this->vocabulary->resolveDocumentsoort($type)['uri'] ?? null);
		} catch (\Throwable) {
			// An unreadable vocabulary register names no member: the save is refused, never waved through.
			return null;
		}
	}//end documentsoortUri()
	/**
	 * A validity that ends before it starts, as an error on validUntil.
	 *
	 * @param array<string, mixed> $data The publication.
	 *
	 * @return array<string, string> The error, or none.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	public function validityErrors(array $data): array {
		$from = self::dayOf(value: $data['validFrom'] ?? null);
		$until = self::dayOf(value: $data['validUntil'] ?? null);
		if ($from !== null && $until !== null && $until < $from) {
			return ['validUntil' => 'ends before validFrom'];
		}

		return [];
	}//end validityErrors()

	/**
	 * A date value as Y-m-d, or null when there is none or it does not parse.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return string|null The day.
	 */
	private static function dayOf(mixed $value): ?string {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		$time = strtotime($value);
		if ($time === false) {
			return null;
		}

		return gmdate('Y-m-d', $time);
	}//end dayOf()
}//end class
