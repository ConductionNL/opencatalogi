<?php

/**
 * OpenCatalogi Woo Document Redactor.
 *
 * Produces the redacted version of a partly public (`deels_openbaar`) Woo
 * document through OpenRegister's redaction pipeline, and verifies it before
 * it may be published. OpenCatalogi redacts nothing itself: detection, the
 * officer's per-finding skip decisions, the PDF/DOCX/ODT text replacement and
 * the strict residual check are all OpenRegister's (`FileService::
 * anonymizeDocument`, the same call `POST /api/files/{id}/anonymize` makes).
 *
 * Fail closed. Every path that does not end in a verified redacted file
 * returns `redactionStatus: failed` with an empty `anonymizedDocument`, so the
 * publish has nothing to attach and refuses. The original is never offered in
 * place of the redacted version.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\Publication\RedactionVerdict;
use OCA\OpenCatalogi\Service\Redaction\RedactionSetup;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Redacts a partly public Woo document through OpenRegister and verifies it.
 *
 * @phpstan-type RedactionFields array{
 *     anonymizedDocument: string,
 *     anonymizedDocumentHash: string,
 *     redactionStatus: string,
 *     redactionMessage: string,
 *     redactionLog: array<int, array<string, mixed>>,
 *     redactionVerification: array<string, mixed>,
 *     redactionOcr: array<string, mixed>,
 *     redactionText: array<string, mixed>
 * }
 *
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */
class DocumentRedactor {

	/**
	 * The redacted version exists and passed every check.
	 */
	public const VERIFIED = 'verified';

	/**
	 * No verified redacted version exists; the document cannot be published.
	 */
	public const FAILED = 'failed';

	/**
	 * OpenRegister's review gate refused the redaction: a person must check
	 * the findings first, and nothing was written.
	 */
	public const AWAITING_REVIEW = 'awaiting-review';

	/**
	 * The exception OpenRegister's review gate throws (REQ-RRS-002), named as
	 * a string so an OpenRegister without the gate loads this class.
	 */
	private const REVIEW_REQUIRED = 'OCA\\OpenRegister\\Exception\\ReviewRequiredException';

	/**
	 * The redaction log lists every redacted passage, each with a ground.
	 */
	public const LOG_GROUNDED = 'grounded';

	/**
	 * The redaction log is empty although the document was redacted.
	 */
	public const LOG_EMPTY = 'empty';

	/**
	 * The redaction log has a passage without a ground.
	 */
	public const LOG_UNGROUNDED = 'ungrounded';

	/**
	 * The redaction log is missing or not a list.
	 */
	public const LOG_UNREADABLE = 'unreadable';

	/**
	 * Constructor.
	 *
	 * @param BatchPublicationWriter $writer Resolves a document reference to a file.
	 * @param ContainerInterface $container Resolves OpenRegister's redaction services.
	 * @param IL10N $l10n The officer-facing reasons.
	 * @param LoggerInterface $logger Failure diagnostics (never the document text).
	 * @param RedactionSetup|null $setup Whether OpenRegister can redact, its services, and the scan read; built from the container when not given.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public function __construct(
		private readonly BatchPublicationWriter $writer,
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private ?RedactionSetup $setup = null,
	) {
		$this->setup ??= new RedactionSetup(container: $container, l10n: $l10n, logger: $logger);

	}//end __construct()

	/**
	 * The redaction fields an assessment carries after an officer's decision.
	 *
	 * A partly public document is redacted and verified now. Any other
	 * assessment drops a redaction an earlier one left behind.
	 *
	 * @param array<string, mixed> $assessment The assessment, already carrying the new decision.
	 * @param string|null $batchId The batch, whose creator owns relative references.
	 * @param string $fallbackOwner The acting officer, when the batch names no creator.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function forAssessment(array $assessment, ?string $batchId, string $fallbackOwner): array {
		if ((string)($assessment['assessment'] ?? '') !== 'deels_openbaar') {
			return [
				'anonymizedDocument' => '',
				'anonymizedDocumentHash' => '',
				'redactionStatus' => '',
				'redactionMessage' => '',
				'redactionLog' => [],
				'redactionVerification' => [],
				'redactionOcr' => [],
				'redactionText' => [],
			];
		}

		return $this->redact(assessment: $assessment, owner: $this->ownerOf(batchId: $batchId, fallback: $fallbackOwner));
	}//end forAssessment()

	/**
	 * Every partly public document without a verified redacted version, with
	 * the reason, so the officer sees why it cannot be published yet.
	 *
	 * @param array<int, array<string, mixed>> $assessments The batch's assessments.
	 *
	 * @return array<int, array{fileName: string, reason: string}>
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function unredacted(array $assessments): array {
		$out = [];
		foreach ($assessments as $assessment) {
			if ((string)($assessment['assessment'] ?? '') !== 'deels_openbaar') {
				continue;
			}

			$reason = $this->unpublishableReason(assessment: $assessment);
			if ($reason === null) {
				continue;
			}

			$out[] = [
				'fileName' => (string)($assessment['fileName'] ?? ($assessment['documentReference'] ?? '')),
				'reason' => $reason,
			];
		}

		return $out;
	}//end unredacted()

	/**
	 * Why a partly public assessment cannot be published yet, or null when it can.
	 *
	 * A mechanically verified redaction still waits for a person to check it
	 * (woo-document-assessment-screen).
	 *
	 * @param array<string, mixed> $assessment The partly public assessment.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private function unpublishableReason(array $assessment): ?string {
		if ((string)($assessment['redactionStatus'] ?? '') !== self::VERIFIED) {
			$reason = (string)($assessment['redactionMessage'] ?? '');
			if ($reason === '') {
				return $this->l10n->t('No verified redacted version exists yet.');
			}

			return $reason;
		}

		if ((string)($assessment['redactionVerifiedBy'] ?? '') === '') {
			return $this->l10n->t('Redaction not checked by a person.');
		}

		return null;
	}//end unpublishableReason()

	/**
	 * Why the redaction of an assessment cannot be marked verified by a person,
	 * or null when it can: it must be partly public, mechanically verified, and
	 * its redacted file must still carry the recorded hash.
	 *
	 * @param array<string, mixed> $assessment The assessment.
	 * @param string|null $batchId The batch, whose creator owns relative references.
	 * @param string $fallbackOwner The acting officer, when the batch names no creator.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	public function verificationRefusal(array $assessment, ?string $batchId, string $fallbackOwner): ?string {
		$refusal = $this->statusRefusal(assessment: $assessment);
		if ($refusal !== null) {
			return $refusal;
		}

		$listing = [
			'document' => (string)($assessment['anonymizedDocument'] ?? ''),
			'original' => (string)($assessment['documentReference'] ?? ''),
			'redactionStatus' => self::VERIFIED,
			'redactionHash' => (string)($assessment['anonymizedDocumentHash'] ?? ''),
			'redactionVerdict' => (new RedactionVerdict(verification: ($assessment['redactionVerification'] ?? null)))->verdict(),
		];
		if ($this->isVerified(listing: $listing, owner: $this->ownerOf(batchId: $batchId, fallback: $fallbackOwner)) === false) {
			return $this->l10n->t('The redacted file no longer matches the version that was verified.');
		}

		return null;
	}//end verificationRefusal()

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
		if ($status === self::VERIFIED && (new RedactionVerdict(verification: ($assessment['redactionVerification'] ?? null)))->isClean() === false) {
			return $this->l10n->t('OpenRegister has not confirmed that the redacted values are gone from the redacted file.');
		}

		if ($status === self::VERIFIED) {
			return null;
		}

		if ($status === '') {
			$status = $this->l10n->t('none');
		}

		return $this->l10n->t('The redaction status is %s, not verified.', [$status]);
	}//end statusRefusal()

	/**
	 * Redact one assessed document and verify the result.
	 *
	 * A scan is read by OCR first, so detection has its words and their
	 * positions; a scan that cannot be read is not redacted (REQ-WRT-001).
	 * The findings are OpenRegister's: every detected entity on the file
	 * except the ones the officer rejected (`skip_anonymization`, set through
	 * `PATCH /api/entity-relations/{id}`). This is the selection the
	 * OpenRegister endpoint itself makes; nothing is accepted on the
	 * officer's behalf here.
	 *
	 * @param array<string, mixed> $assessment The document assessment.
	 * @param string $owner Whose files a relative reference lives in.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
	 */
	public function redact(array $assessment, string $owner): array {
		$original = $this->originalOrRefusal(assessment: $assessment, owner: $owner);
		if (is_array($original) === true) {
			return $original;
		}

		$run = $this->setup->run(original: $original);
		if ($run === null) {
			return $this->failed(reason: $this->l10n->t('Redaction is unavailable in OpenRegister.'));
		}

		$result = $this->failed(reason: $run->refusal);
		if ($run->refusal === '') {
			$result = $this->redactFindings(run: $run);
		}

		$result['redactionOcr'] = $run->ocr;

		return $result;
	}//end redact()

	/**
	 * The original document to redact, or the refusal when OpenRegister is
	 * not installed or the document cannot be found.
	 *
	 * @param array<string, mixed> $assessment The document assessment.
	 * @param string $owner Whose files a relative reference lives in.
	 *
	 * @return File|RedactionFields
	 */
	private function originalOrRefusal(array $assessment, string $owner): File|array {
		$unavailable = $this->setup->unavailable();
		if ($unavailable !== null) {
			return $this->failed(reason: $unavailable);
		}

		$original = $this->writer->resolve(reference: (string)($assessment['documentReference'] ?? ''), owner: $owner);
		if ($original === null) {
			return $this->failed(reason: $this->l10n->t('The original document cannot be found, so it cannot be redacted.'));
		}

		return $original;
	}//end originalOrRefusal()

	/**
	 * Redact the document's findings, refusing when they cannot be read or
	 * there are none.
	 *
	 * @param RedactionRun $run The redaction.
	 *
	 * @return RedactionFields
	 */
	private function redactFindings(RedactionRun $run): array {
		$entities = $this->findings(run: $run);
		if ($entities === null) {
			return $this->failed(reason: $this->l10n->t('The findings for this document cannot be read.'));
		}

		if ($entities === []) {
			return $this->failed(reason: $this->l10n->t('There are no findings to redact. Run text extraction and review the findings first.'));
		}

		return $this->anonymize(run: $run, entities: $entities);
	}//end redactFindings()

	/**
	 * The findings OpenRegister holds for the document, or null when they
	 * cannot be read.
	 *
	 * @param RedactionRun $run The redaction.
	 *
	 * @return array<int, array<string, string>>|null The entities to redact.
	 */
	private function findings(RedactionRun $run): ?array {
		try {
			return $this->entities(rows: $run->relations->findEntitiesForAnonymization($run->original->getId()));
		} catch (Throwable $e) {
			$this->logger->warning('[DocumentRedactor] findings unreadable for file ' . $run->original->getId() . ': ' . get_class($e));
			return null;
		}
	}//end findings()

	/**
	 * Have OpenRegister redact the findings, then verify its result.
	 *
	 * @param RedactionRun $run The redaction.
	 * @param array<int, array<string, string>> $entities The entities to redact.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	private function anonymize(RedactionRun $run, array $entities): array {
		try {
			$redacted = $run->files->anonymizeDocument(node: $run->original, entities: $entities);
			$residuals = $run->files->getLastResidualEntities();
			// An OpenRegister without the verifier reports no verdict, which no redaction passes.
			$verification = null;
			if (method_exists($run->files, 'getLastVerification') === true) {
				$verification = $run->files->getLastVerification();
			}
		} catch (Throwable $e) {
			// Log the class only: an exception message may quote the text
			// that was meant to be redacted.
			$this->logger->warning('[DocumentRedactor] redaction failed for file ' . $run->original->getId() . ': ' . get_class($e));
			if (is_a($e, self::REVIEW_REQUIRED) === true) {
				return $this->awaitingReview(message: $e->getMessage());
			}

			return $this->failed(reason: $this->l10n->t('Redaction failed in OpenRegister. The document stays unpublished.'));
		}

		$result = $this->verify(original: $run->original, redacted: $redacted, residuals: $residuals, verification: $verification);
		if (($redacted instanceof File) === true) {
			$run->redacted = $redacted;
		}

		return $this->withRedactionLog(run: $run, result: $result);
	}//end anonymize()

	/**
	 * A verified redaction with its log: what OpenRegister removed from the
	 * original, and on which grounds. A log that cannot be read leaves no
	 * verified version (fail closed).
	 *
	 * @param RedactionRun $run The redaction.
	 * @param array<string, mixed> $result The verification result.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	private function withRedactionLog(RedactionRun $run, array $result): array {
		if ($result['redactionStatus'] !== self::VERIFIED) {
			return $result;
		}

		try {
			$rows = $run->relations->findAnonymisedEntitiesWithBasesForFile($run->original->getId());
		} catch (Throwable $e) {
			$this->logger->warning('[DocumentRedactor] redaction log unreadable for file ' . $run->original->getId() . ': ' . get_class($e));
			return $this->failed(reason: $this->l10n->t('The redaction log cannot be read. The document stays unpublished.'));
		}

		$result['redactionLog'] = $this->redactionLog(rows: $rows);

		// The text layer of a scan, its second verdict and the text check (REQ-WRT-003).
		return $this->setup->finish(run: $run, result: $result);
	}//end withRedactionLog()

	/**
	 * OpenRegister's anonymised relation rows as redaction log entries.
	 *
	 * @param mixed $rows The rows of `findAnonymisedEntitiesWithBasesForFile`.
	 *
	 * @return array<int, array{relationId: int, entityType: string, positionStart: int, positionEnd: int, value: string, grounds: array<int, mixed>}>
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function redactionLog(mixed $rows): array {
		$log = [];
		foreach ((array)$rows as $row) {
			if (is_array($row) === false) {
				continue;
			}

			$bases = ($row['bases'] ?? null);
			$grounds = [];
			if (is_array($bases) === true) {
				$grounds = array_values(array_filter($bases, static fn (mixed $ground): bool => $ground !== null && $ground !== '' && $ground !== []));
			}

			$log[] = [
				'relationId' => (int)($row['relation_id'] ?? 0),
				'entityType' => (string)($row['entity_type'] ?? ''),
				'positionStart' => (int)($row['position_start'] ?? 0),
				'positionEnd' => (int)($row['position_end'] ?? 0),
				'value' => (string)($row['entity_value'] ?? ''),
				'grounds' => $grounds,
			];
		}

		return $log;
	}//end redactionLog()

	/**
	 * Whether a stored redaction log may carry a publish: it is a list, not
	 * empty, and every entry names a ground.
	 *
	 * @param mixed $log The assessment's `redactionLog`.
	 *
	 * @return string One of the LOG_* states.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public static function redactionLogState(mixed $log): string {
		if (is_array($log) === false || array_is_list($log) === false) {
			return self::LOG_UNREADABLE;
		}

		if ($log === []) {
			return self::LOG_EMPTY;
		}

		foreach ($log as $entry) {
			if (is_array($entry) === false || is_array($entry['grounds'] ?? null) === false || $entry['grounds'] === []) {
				return self::LOG_UNGROUNDED;
			}
		}

		return self::LOG_GROUNDED;
	}//end redactionLogState()

	/**
	 * Accept a redacted file only when it is a different file, with different
	 * bytes, OpenRegister reports nothing left readable, and its verifier's
	 * verdict is `clean`. Changed bytes alone are never enough.
	 *
	 * @param File $original The original document.
	 * @param mixed $redacted What OpenRegister returned.
	 * @param mixed $residuals Findings OpenRegister could not remove.
	 * @param mixed $verification OpenRegister's verdict on the redacted file (REQ-RRS-001).
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	public function verify(File $original, mixed $redacted, mixed $residuals, mixed $verification = null): array {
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

		$verdict = new RedactionVerdict(verification: $verification);
		$refusal = $verdict->refusal(l10n: $this->l10n);
		if ($refusal !== null) {
			$result = $this->failed(reason: $refusal);
			$result['redactionVerification'] = $verdict->summary();
			return $result;
		}

		return [
			'anonymizedDocument' => (string)$redacted->getId(),
			'anonymizedDocumentHash' => $hash,
			'redactionStatus' => self::VERIFIED,
			'redactionMessage' => '',
			'redactionLog' => [],
			'redactionVerification' => $verdict->summary(),
			'redactionOcr' => [],
			'redactionText' => [],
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
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function assertPublishable(array $listings, string $owner): void {
		[$unredacted, $unchecked, $unlogged, $unsearchable] = $this->publishBlocks(listings: $listings, owner: $owner);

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

		if ($unsearchable !== []) {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked: the redacted file of these partly public documents cannot be released: %s', [implode('; ', $unsearchable)])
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
	 * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>} The names,
	 *     unredacted, unchecked, unlogged, and unsearchable with the reason.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	private function publishBlocks(array $listings, string $owner): array {
		$unredacted = [];
		$unchecked = [];
		$unlogged = [];
		$unsearchable = [];
		foreach ($listings as $listing) {
			if ((string)($listing['assessment'] ?? '') !== 'deels_openbaar') {
				continue;
			}

			if ($this->isVerified(listing: $listing, owner: $owner) === false) {
				$unredacted[] = self::listingName(listing: $listing);
				continue;
			}

			if ((string)($listing['redactionVerifiedBy'] ?? '') === '') {
				$unchecked[] = self::listingName(listing: $listing);
			}

			if ((string)($listing['redactionLogState'] ?? self::LOG_UNREADABLE) !== self::LOG_GROUNDED) {
				$unlogged[] = self::listingName(listing: $listing);
			}

			$textRefusal = $this->textRefusal(text: ($listing['redactionText'] ?? null));
			if ($textRefusal !== null) {
				$unsearchable[] = self::listingName(listing: $listing) . ' (' . $textRefusal . ')';
			}
		}//end foreach

		return [$unredacted, $unchecked, $unlogged, $unsearchable];
	}//end publishBlocks()

	/**
	 * Why a verified redacted file may not be released for its text, or null
	 * when it may: its text must have been checked and be searchable on every
	 * page that had text, and a scan needs a clean verdict on the bytes with
	 * its text layer. A redaction from before this check has none, and must
	 * be assessed again.
	 *
	 * @param mixed $text The assessment's `redactionText`.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	private function textRefusal(mixed $text): ?string {
		if (is_array($text) === false || $text === []) {
			return $this->l10n->t('its searchable text was not checked; assess it again');
		}

		if (($text['layerRequired'] ?? false) === true && ($text['layerVerdict'] ?? '') !== RedactionVerdict::CLEAN) {
			return $this->l10n->t('no clean verdict on the scan with its text layer');
		}

		if (($text['searchable'] ?? false) === true) {
			return null;
		}

		$missing = array_map('intval', (array)($text['missingPages'] ?? []));
		if ($missing === []) {
			return $this->l10n->t('no searchable text');
		}

		return $this->l10n->t('no searchable text on pages %s', [implode(', ', $missing)]);
	}//end textRefusal()

	/**
	 * The name a refusal gives a listing: its title, else its original reference.
	 *
	 * @param array<string, mixed> $listing The listing.
	 *
	 * @return string
	 */
	private static function listingName(array $listing): string {
		$name = (string)($listing['title'] ?? '');
		if ($name === '') {
			$name = (string)($listing['original'] ?? '');
		}

		return $name;
	}//end listingName()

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
	 */
	private function isVerified(array $listing, string $owner): bool {
		$reference = (string)($listing['document'] ?? '');
		$expected = (string)($listing['redactionHash'] ?? '');
		// The original reached under its own reference, or under another
		// one, is caught by the file id comparison below.
		if ((string)($listing['redactionStatus'] ?? '') !== self::VERIFIED || $expected === '') {
			return false;
		}

		// Changed bytes are not enough: the engine's verdict must be clean (REQ-WRT-002).
		if ((string)($listing['redactionVerdict'] ?? '') !== RedactionVerdict::CLEAN) {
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
	 * OpenRegister's finding rows as the entity list `anonymizeDocument`
	 * takes, one per distinct value, exactly as its own endpoint builds it.
	 *
	 * @param mixed $rows The rows of `findEntitiesForAnonymization`.
	 *
	 * @return array<int, array{text: string, entityType: string, key: string}>
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function entities(mixed $rows): array {
		$entities = [];
		$seen = [];
		foreach ((array)$rows as $row) {
			$value = (string)($row['entity_value'] ?? '');
			if ($value === '' || isset($seen[$value]) === true) {
				continue;
			}

			$seen[$value] = true;
			$type = (string)($row['entity_type'] ?? '');
			$entities[] = [
				'text' => $value,
				'entityType' => $type,
				'key' => substr(md5($value . $type), 0, 8),
			];
		}

		return $entities;
	}//end entities()

	/**
	 * Whose files a relative document reference lives in: the batch's
	 * creator, the same owner the publish resolves against.
	 *
	 * @param string|null $batchId The batch uuid, when known.
	 * @param string $fallback The acting officer.
	 *
	 * @return string
	 */
	private function ownerOf(?string $batchId, string $fallback): string {
		if ((string)$batchId === '') {
			return $fallback;
		}

		try {
			$batch = $this->container->get('OCA\OpenRegister\Service\ObjectService')->find($batchId);
			if (is_object($batch) === true && method_exists($batch, 'jsonSerialize') === true) {
				$batch = $batch->jsonSerialize();
			}

			$owner = (string)($batch['createdBy'] ?? '');
		} catch (Throwable) {
			$owner = '';
		}

		if ($owner === '') {
			return $fallback;
		}

		return $owner;
	}//end ownerOf()

	/**
	 * The fields a failed redaction leaves on the assessment.
	 *
	 * @param string $reason Why the document cannot be published.
	 *
	 * @return RedactionFields
	 */
	private function failed(string $reason): array {
		return [
			'anonymizedDocument' => '',
			'anonymizedDocumentHash' => '',
			'redactionStatus' => self::FAILED,
			'redactionMessage' => $reason,
			'redactionLog' => [],
			'redactionVerification' => [],
			'redactionOcr' => [],
			'redactionText' => [],
		];

	}//end failed()

	/**
	 * The fields a review gate refusal leaves on the assessment: nothing was
	 * written, and OpenRegister's message says what a person must check.
	 *
	 * @param string $message OpenRegister's message (counts and the checker, never a finding).
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	private function awaitingReview(string $message): array {
		$result = $this->failed(reason: $message);
		$result['redactionStatus'] = self::AWAITING_REVIEW;

		return $result;
	}//end awaitingReview()
}//end class
