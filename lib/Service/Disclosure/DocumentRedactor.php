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

use OCA\OpenCatalogi\Service\Redaction\RedactionLogs;
use OCA\OpenCatalogi\Service\Redaction\RedactionPublishGate;
use OCA\OpenCatalogi\Service\Redaction\RedactionSetup;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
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
	 * The publish gate for partly public documents, and the check it holds a redacted copy to.
	 *
	 * @var RedactionPublishGate
	 */
	private readonly RedactionPublishGate $gate;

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
		$this->gate = new RedactionPublishGate(writer: $writer, container: $container, l10n: $l10n);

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

		return $this->redact(assessment: $assessment, owner: $this->gate->copies()->ownerOf(batchId: $batchId, fallback: $fallbackOwner));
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
		return $this->gate->unredacted(assessments: $assessments);
	}//end unredacted()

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
		$copies = $this->gate->copies();

		return $copies->refusal(assessment: $assessment, owner: $copies->ownerOf(batchId: $batchId, fallback: $fallbackOwner));
	}//end verificationRefusal()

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

		$result = $this->outcomeOf(run: $run);
		$result['redactionOcr'] = $run->ocr;

		return $result;
	}//end redact()

	/**
	 * What the run produced: the redaction of its findings, or the refusal it ended with.
	 *
	 * @param RedactionRun $run The set-up run.
	 *
	 * @return array The outcome.
	 */
	private function outcomeOf(RedactionRun $run): array {
		if ($run->refusal !== '') {
			return $this->failed(reason: $run->refusal);
		}

		return $this->redactFindings(run: $run);
	}//end outcomeOf()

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
			$verification = $this->lastVerification(run: $run);
		} catch (Throwable $e) {
			return $this->engineFailure(run: $run, error: $e);
		}

		$result = $this->verify(original: $run->original, redacted: $redacted, residuals: $residuals, verification: $verification);
		if (($redacted instanceof File) === true) {
			$run->redacted = $redacted;
		}

		return $this->withRedactionLog(run: $run, result: $result);
	}//end anonymize()

	/**
	 * What a failed OpenRegister redaction leaves: awaiting review when the
	 * engine asked for a person, failed otherwise. Logs the class only: an
	 * exception message may quote the text that was meant to be redacted.
	 *
	 * @param RedactionRun $run   The redaction.
	 * @param Throwable    $error What OpenRegister threw.
	 *
	 * @return RedactionFields
	 */
	private function engineFailure(RedactionRun $run, Throwable $error): array {
		$this->logger->warning('[DocumentRedactor] redaction failed for file ' . $run->original->getId() . ': ' . get_class($error));
		if (is_a($error, self::REVIEW_REQUIRED) === true) {
			return $this->awaitingReview(message: $error->getMessage());
		}

		return $this->failed(reason: $this->l10n->t('Redaction failed in OpenRegister. The document stays unpublished.'));
	}//end engineFailure()

	/**
	 * OpenRegister's verdict on its last redaction. An OpenRegister without
	 * the verifier reports none, which no redaction passes.
	 *
	 * @param RedactionRun $run The redaction, with OpenRegister's file service.
	 *
	 * @return mixed The verdict, or null.
	 */
	private function lastVerification(RedactionRun $run): mixed {
		if (method_exists($run->files, 'getLastVerification') === false) {
			return null;
		}

		return $run->files->getLastVerification();
	}//end lastVerification()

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
		return (new RedactionLogs())->entries(rows: $rows);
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
		return (new RedactionLogs())->state(log: $log);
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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function verify(File $original, mixed $redacted, mixed $residuals, mixed $verification = null): array {
		$accepted = $this->gate->copies()->acceptance(
			original: $original,
			redaction: ['file' => $redacted, 'residuals' => $residuals, 'verification' => $verification]
		);
		if ($accepted['refusal'] !== null || ($redacted instanceof File) === false) {
			$result = $this->failed(reason: (string)$accepted['refusal']);
			$result['redactionVerification'] = $accepted['verification'];
			return $result;
		}

		return self::verified(redacted: $redacted, accepted: $accepted);

	}//end verify()

	/**
	 * The redaction fields of a redacted copy the engine verified.
	 *
	 * @param File                 $redacted The verified redacted copy.
	 * @param array<string, mixed> $accepted The copy's hash and OpenRegister's verdict.
	 *
	 * @return RedactionFields
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function verified(File $redacted, array $accepted): array {
		return [
			'anonymizedDocument' => (string)$redacted->getId(),
			'anonymizedDocumentHash' => $accepted['hash'],
			'redactionStatus' => self::VERIFIED,
			'redactionMessage' => '',
			'redactionLog' => [],
			'redactionVerification' => $accepted['verification'],
			'redactionOcr' => [],
			'redactionText' => [],
		];
	}//end verified()

	/**
	 * Refuse the publish while a partly public document has no verified
	 * redacted version (fail closed).
	 *
	 * A `deels_openbaar` document passes only when its redaction was verified,
	 * its redacted file still exists, is not the original, and still has the
	 * bytes that were verified, and a person marked it verified. A verified
	 * one also needs a redaction log that lists what was removed with a ground
	 * for each passage. Anything else names the document and stops the publish
	 * before anything is written: RedactionPublishGate::assertPublishable() throws a RuntimeException naming them.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $owner The batch's creator.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function assertPublishable(array $listings, string $owner): void {
		$this->gate->assertPublishable(listings: $listings, owner: $owner);

	}//end assertPublishable()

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
			$entities[] = $this->entity(value: $value, type: (string)($row['entity_type'] ?? ''));
		}

		return $entities;
	}//end entities()

	/**
	 * One entity as `anonymizeDocument` takes it, keyed as OpenRegister's own
	 * endpoint keys it.
	 *
	 * @param string $value The text to redact.
	 * @param string $type  Its entity type.
	 *
	 * @return array{text: string, entityType: string, key: string}
	 */
	private function entity(string $value, string $type): array {
		return [
			'text' => $value,
			'entityType' => $type,
			'key' => substr(md5($value . $type), 0, 8),
		];
	}//end entity()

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
