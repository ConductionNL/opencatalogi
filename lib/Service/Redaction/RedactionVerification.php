<?php

/**
 * OpenCatalogi redaction verification.
 *
 * Whether a redacted version may stand in for its original: it changed the
 * file, no finding remains, a person verified it, and a batch publishes only
 * documents whose redaction is verified and grounded.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Redaction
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
 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Woo\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Woo\DocumentRedactor;
use OCP\Files\File;
use OCP\IL10N;
use RuntimeException;
use Throwable;

/**
 * Verifies redactions and refuses to publish an unverified one.
 *
 * @phpstan-import-type RedactionFields from DocumentRedactor
 *
 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
 */
final class RedactionVerification {

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n The translator.
	 * @param BatchPublicationWriter $writer Reads the verified redaction of a listed document.
	 */
	public function __construct(
		private readonly IL10N $l10n,
		private readonly BatchPublicationWriter $writer,
	) {
	}//end __construct()

	/**
	 * Accept a redacted file only when it is a different file, with different
	 * bytes, and OpenRegister reports nothing left readable.
	 *
	 * @param File $original The original document.
	 * @param mixed $redacted What OpenRegister returned.
	 * @param mixed $residuals Findings OpenRegister could not remove.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function verify(File $original, mixed $redacted, mixed $residuals): array {
		if (($redacted instanceof File) === false || $redacted->getId() === $original->getId()) {
			return $this->failed(reason: $this->l10n->t('OpenRegister did not return a separate redacted file.'));
		}

		$refusal = $this->residualRefusal(residuals: $residuals);
		if ($refusal !== null) {
			return $this->failed(reason: $refusal);
		}

		$hash = $this->changedHash(original: $original, redacted: $redacted);
		if ($hash === null) {
			return $this->failed(reason: $this->l10n->t('The redacted file cannot be verified.'));
		}

		return [
			'anonymizedDocument' => (string)$redacted->getId(),
			'anonymizedDocumentHash' => $hash,
			'redactionStatus' => DocumentRedactor::VERIFIED,
			'redactionMessage' => '',
			'redactionLog' => [],
		];

	}//end verify()

	/**
	 * Why the findings OpenRegister could not remove refuse the redaction:
	 * unreadable, or some still readable.
	 *
	 * @param mixed $residuals Findings OpenRegister could not remove.
	 *
	 * @return string|null The officer's reason, or null when nothing is left.
	 */
	private function residualRefusal(mixed $residuals): ?string {
		if (is_array($residuals) === false) {
			return $this->l10n->t('The redacted file cannot be verified.');
		}

		if ($residuals !== []) {
			return $this->l10n->t(
				'%s findings are still readable in the redacted file. Review the findings and assess again.',
				[(string)count($residuals)]
			);
		}

		return null;
	}//end residualRefusal()

	/**
	 * The redacted file's SHA-256, when it can be read and differs from the
	 * original's.
	 *
	 * @param File $original The original document.
	 * @param File $redacted The redacted file.
	 *
	 * @return string|null The hash, or null when it cannot vouch for a change.
	 */
	private function changedHash(File $original, File $redacted): ?string {
		try {
			$hash = (string)$redacted->hash('sha256');
			$originalHash = (string)$original->hash('sha256');
		} catch (Throwable) {
			return null;
		}

		if ($hash === '' || $hash === $originalHash) {
			return null;
		}

		return $hash;
	}//end changedHash()

	/**
	 * Whether a partly public listing points at its verified redacted file.
	 *
	 * @param array<string, mixed> $listing The listing.
	 * @param string $owner The batch's creator.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function isVerified(array $listing, string $owner): bool {
		$reference = (string)($listing['document'] ?? '');
		$expected = (string)($listing['redactionHash'] ?? '');
		// The original reached under its own reference, or under another
		// one, is caught by the file id comparison below.
		if ((string)($listing['redactionStatus'] ?? '') !== DocumentRedactor::VERIFIED || $expected === '') {
			return false;
		}

		$redacted = $this->writer->resolve(reference: $reference, owner: $owner);
		if ($redacted === null) {
			return false;
		}

		$original = $this->writer->resolve(reference: (string)($listing['original'] ?? ''), owner: $owner);
		if ($original !== null && $original->getId() === $redacted->getId()) {
			return false;
		}

		try {
			return hash_equals($expected, (string)$redacted->hash('sha256'));
		} catch (Throwable) {
			return false;
		}

	}//end isVerified()

	/**
	 * Refuse the publish while a partly public document has no verified
	 * redacted version (fail closed).
	 *
	 * A `deels_openbaar` document passes only when its redaction was verified,
	 * its redacted file still exists, is not the original, and still has the
	 * bytes that were verified, and a person marked it verified. A verified
	 * one also needs a redaction log that lists what was removed with a ground
	 * for each passage. Anything else names the document and stops the publish
	 * before anything is written.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $owner The batch's creator.
	 *
	 * @return void
	 *
	 * @throws RuntimeException Naming every partly public document without a verified redacted version,
	 *                          or without a redaction log that names a ground for every passage.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function assertPublishable(array $listings, string $owner): void {
		[$unredacted, $unchecked, $unlogged] = $this->publishBlocks(listings: $listings, owner: $owner);

		if ($unredacted !== []) {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked: these partly public documents have no verified redacted version: %s', [implode(', ', $unredacted)])
			);
		}

		if ($unchecked !== []) {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked, redaction not checked by a person: %s', [implode(', ', $unchecked)])
			);
		}

		if ($unlogged !== []) {
			throw new RuntimeException(
				$this->l10n->t(
					'Publishing is blocked: the redaction log of these partly public documents is missing, empty or has a passage without a ground: %s',
					[implode(', ', $unlogged)]
				)
			);
		}

	}//end assertPublishable()

	/**
	 * The partly public documents that block a publish: without a verified
	 * redacted version, verified mechanically but not checked by a person,
	 * and verified with a redaction log that does not ground every passage.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $owner The batch's creator.
	 *
	 * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>} The names, unredacted, unchecked and unlogged.
	 *
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private function publishBlocks(array $listings, string $owner): array {
		$unredacted = [];
		$unchecked = [];
		$unlogged = [];
		foreach ($listings as $listing) {
			if ((string)($listing['assessment'] ?? '') !== 'deels_openbaar') {
				continue;
			}

			if ($this->isVerified(listing: $listing, owner: $owner) === false) {
				$unredacted[] = $this->listingName(listing: $listing);
				continue;
			}

			if ((string)($listing['redactionVerifiedBy'] ?? '') === '') {
				$unchecked[] = $this->listingName(listing: $listing);
			}

			if ((string)($listing['redactionLogState'] ?? DocumentRedactor::LOG_UNREADABLE) !== DocumentRedactor::LOG_GROUNDED) {
				$unlogged[] = $this->listingName(listing: $listing);
			}
		}//end foreach

		return [$unredacted, $unchecked, $unlogged];
	}//end publishBlocks()

	/**
	 * The name a refusal gives a listing: its title, else its original reference.
	 *
	 * @param array<string, mixed> $listing The listing.
	 *
	 * @return string
	 */
	private function listingName(array $listing): string {
		$name = (string)($listing['title'] ?? '');
		if ($name === '') {
			$name = (string)($listing['original'] ?? '');
		}

		return $name;
	}//end listingName()

	/**
	 * The fields a failed redaction leaves on the assessment.
	 *
	 * @param string $reason Why the document cannot be published.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function failed(string $reason): array {
		return [
			'anonymizedDocument' => '',
			'anonymizedDocumentHash' => '',
			'redactionStatus' => DocumentRedactor::FAILED,
			'redactionMessage' => $reason,
			'redactionLog' => [],
		];

	}//end failed()
}//end class
