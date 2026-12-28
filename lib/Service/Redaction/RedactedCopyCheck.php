<?php

/**
 * OpenCatalogi redacted copy check.
 *
 * Whether a partly public document's redacted copy is still the one that was
 * verified: mechanically verified with a clean verdict from OpenRegister, not
 * the original, and still carrying the recorded bytes, in the files of the
 * batch's creator.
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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Publication\RedactionVerdict;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Checks that a redacted copy is still the verified one.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
 */
final class RedactedCopyCheck {

	/**
	 * Constructor.
	 *
	 * @param BatchPublicationWriter $writer Resolves a document reference to a file.
	 * @param ContainerInterface $container Resolves OpenRegister's ObjectService, for the batch's creator.
	 * @param IL10N $l10n The officer-facing reasons.
	 */
	public function __construct(
		private readonly BatchPublicationWriter $writer,
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Whether a redacted file may be accepted: it is a different file, with
	 * different bytes, OpenRegister reports nothing left readable, and its
	 * verifier's verdict is `clean`. Changed bytes alone are never enough.
	 *
	 * @param File $original The original document.
	 * @param array{file: mixed, residuals: mixed, verification: mixed} $redaction What OpenRegister returned, the findings it
	 *                                                                             could not remove, and its verdict on the
	 *                                                                             redacted file (REQ-RRS-001).
	 *
	 * @return array{refusal: string|null, hash: string, verification: array<string, mixed>} Why it is refused, or null;
	 *     the redacted file's hash; and the verdict's summary once the bytes passed.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	public function acceptance(File $original, array $redaction): array {
		$redacted = $redaction['file'];
		if (($redacted instanceof File) === false || $redacted->getId() === $original->getId()) {
			return self::refusedWith(refusal: $this->l10n->t('OpenRegister did not return a separate redacted file.'));
		}

		$refusal = $this->residualRefusal(residuals: $redaction['residuals']);
		if ($refusal !== null) {
			return self::refusedWith(refusal: $refusal);
		}

		$hash = $this->changedHash(original: $original, redacted: $redacted);
		if ($hash === null) {
			return self::refusedWith(refusal: $this->l10n->t('The redacted file cannot be verified.'));
		}

		return $this->verdictOf(verification: $redaction['verification'], hash: $hash);
	}//end acceptance()

	/**
	 * The acceptance answer from the verification OpenRegister reported.
	 *
	 * @param mixed  $verification The verification report, when OpenRegister gave one.
	 * @param string $hash         The changed file's hash.
	 *
	 * @return array{refusal: string|null, hash: string, verification: array} The answer.
	 */
	private function verdictOf(mixed $verification, string $hash): array {
		$verdict = new RedactionVerdict(verification: $verification);

		return ['refusal' => $verdict->refusal(l10n: $this->l10n), 'hash' => $hash, 'verification' => $verdict->summary()];
	}//end verdictOf()

	/**
	 * An acceptance answer that refuses the redacted copy.
	 *
	 * @param string $refusal Why the copy is refused.
	 *
	 * @return array{refusal: string|null, hash: string, verification: array} The answer.
	 */
	private static function refusedWith(string $refusal): array {
		return ['refusal' => $refusal, 'hash' => '', 'verification' => []];
	}//end refusedWith()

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
	 * Why the redaction of an assessment cannot be marked verified by a person,
	 * or null when it can: it must be partly public, mechanically verified, and
	 * its redacted file must still carry the recorded hash.
	 *
	 * @param array<string, mixed> $assessment The assessment.
	 * @param string $owner The owner of relative references: the batch's creator, else the acting officer ({@see ownerOf()}).
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	public function refusal(array $assessment, string $owner): ?string {
		$refusal = $this->statusRefusal(assessment: $assessment);
		if ($refusal !== null) {
			return $refusal;
		}

		$listing = $this->verifiedListing(assessment: $assessment);
		if ($this->isVerified(listing: $listing, owner: $owner) === false) {
			return $this->l10n->t('The redacted file no longer matches the version that was verified.');
		}

		return null;
	}//end refusal()

	/**
	 * The listing a verified assessment stands for: its redacted file, hash and verdict.
	 *
	 * @param array<string, mixed> $assessment The assessment.
	 *
	 * @return array<string, mixed>
	 */
	private function verifiedListing(array $assessment): array {
		return [
			'document' => (string)($assessment['anonymizedDocument'] ?? ''),
			'original' => (string)($assessment['documentReference'] ?? ''),
			'redactionStatus' => DocumentRedactor::VERIFIED,
			'redactionHash' => (string)($assessment['anonymizedDocumentHash'] ?? ''),
			'redactionVerdict' => (new RedactionVerdict(verification: ($assessment['redactionVerification'] ?? null)))->verdict(),
		];
	}//end verifiedListing()

	/**
	 * Why the assessment has no mechanically verified redaction, or null when it has.
	 *
	 * @param array<string, mixed> $assessment The assessment.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	private function statusRefusal(array $assessment): ?string {
		if ((string)($assessment['assessment'] ?? '') !== 'deels_openbaar') {
			return $this->l10n->t('Only a partly public document has a redaction to verify.');
		}

		$status = (string)($assessment['redactionStatus'] ?? '');
		if ($status !== DocumentRedactor::VERIFIED) {
			return $this->notVerified(status: $status);
		}

		return $this->unconfirmedRefusal(assessment: $assessment);
	}//end statusRefusal()

	/**
	 * The refusal for a verified redaction whose verdict is not clean, or null when it is.
	 *
	 * @param array<string, mixed> $assessment The assessment.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	private function unconfirmedRefusal(array $assessment): ?string {
		$verdict = new RedactionVerdict(verification: ($assessment['redactionVerification'] ?? null));
		if ($verdict->isClean() === false) {
			return $this->l10n->t('OpenRegister has not confirmed that the redacted values are gone from the redacted file.');
		}

		return null;
	}//end unconfirmedRefusal()

	/**
	 * The refusal for a redaction status other than verified.
	 *
	 * @param string $status The redaction status, empty when none.
	 *
	 * @return string
	 */
	private function notVerified(string $status): string {
		if ($status === '') {
			$status = $this->l10n->t('none');
		}

		return $this->l10n->t('The redaction status is %s, not verified.', [$status]);
	}//end notVerified()

	/**
	 * Whether a partly public listing points at its verified redacted file.
	 *
	 * @param array<string, mixed> $listing The listing.
	 * @param string $owner The batch's creator.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function isVerified(array $listing, string $owner): bool {
		$reference = (string)($listing['document'] ?? '');
		$expected  = (string)($listing['redactionHash'] ?? '');
		// The original reached under its own reference, or under another
		// one, is caught by the file id comparison below.
		if (self::claimsACleanRedaction(listing: $listing) === false) {
			return false;
		}

		$redacted = $this->writer->resolve(reference: $reference, owner: $owner);
		if ($redacted === null) {
			return false;
		}

		if ($this->isOriginal(listing: $listing, owner: $owner, redacted: $redacted) === true) {
			return false;
		}

		return self::hashMatches(file: $redacted, expected: $expected);
	}//end isVerified()

	/**
	 * Whether the listing's redacted file is the very file its original resolves to.
	 *
	 * @param array<string, mixed> $listing  The listing.
	 * @param string               $owner    The batch's creator.
	 * @param File                 $redacted The resolved redacted file.
	 *
	 * @return bool
	 */
	private function isOriginal(array $listing, string $owner, File $redacted): bool {
		$original = $this->writer->resolve(reference: (string)($listing['original'] ?? ''), owner: $owner);

		return $original !== null && $original->getId() === $redacted->getId();
	}//end isOriginal()

	/**
	 * Whether the file's sha256 is the expected hash, false when it cannot be hashed.
	 *
	 * @param File   $file     The file.
	 * @param string $expected The hash the verification recorded.
	 *
	 * @return bool
	 */
	private static function hashMatches(File $file, string $expected): bool {
		try {
			return hash_equals($expected, (string)$file->hash('sha256'));
		} catch (Throwable) {
			return false;
		}
	}//end hashMatches()

	/**
	 * Whether the listing claims a verified redaction with a hash and a clean engine verdict.
	 *
	 * Changed bytes are not enough: the engine's verdict must be clean (REQ-WRT-002).
	 *
	 * @param array<string, mixed> $listing The partly public document.
	 *
	 * @return bool True when status, hash and verdict all say verified and clean.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function claimsACleanRedaction(array $listing): bool {
		return (string)($listing['redactionStatus'] ?? '') === DocumentRedactor::VERIFIED
			&& (string)($listing['redactionHash'] ?? '') !== ''
			&& (string)($listing['redactionVerdict'] ?? '') === RedactionVerdict::CLEAN;
	}//end claimsACleanRedaction()

	/**
	 * Whose files a relative document reference lives in: the batch's
	 * creator, the same owner the publish resolves against.
	 *
	 * @param string|null $batchId The batch uuid, when known.
	 * @param string $fallback The acting officer.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function ownerOf(?string $batchId, string $fallback): string {
		if ((string)$batchId === '') {
			return $fallback;
		}

		$owner = $this->batchCreator(batchId: (string)$batchId);
		if ($owner === '') {
			return $fallback;
		}

		return $owner;
	}//end ownerOf()

	/**
	 * The user who created a batch, or an empty string when it cannot be read.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return string
	 */
	private function batchCreator(string $batchId): string {
		try {
			$batch = $this->container->get('OCA\OpenRegister\Service\ObjectService')->find($batchId);
			if (is_object($batch) === true && method_exists($batch, 'jsonSerialize') === true) {
				$batch = $batch->jsonSerialize();
			}

			return (string)($batch['createdBy'] ?? '');
		} catch (Throwable) {
			return '';
		}
	}//end batchCreator()
}//end class
