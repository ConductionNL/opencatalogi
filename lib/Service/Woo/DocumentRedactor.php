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
 * @package  OCA\OpenCatalogi\Service\Woo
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

namespace OCA\OpenCatalogi\Service\Woo;

use OCA\OpenCatalogi\Service\Redaction\RedactionLogs;
use OCA\OpenCatalogi\Service\Redaction\RedactionVerification;
use OCP\App\IAppManager;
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
 *     redactionLog: array<int, array<string, mixed>>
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
	 * @param IAppManager|null $appManager Whether OpenRegister is installed.
	 */
	public function __construct(
		private readonly BatchPublicationWriter $writer,
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly ?IAppManager $appManager = null,
	) {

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
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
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
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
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
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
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
		];
		if ($this->verification()->isVerified(listing: $listing, owner: $this->ownerOf(batchId: $batchId, fallback: $fallbackOwner)) === false) {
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
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private function statusRefusal(array $assessment): ?string {
		if ((string)($assessment['assessment'] ?? '') !== 'deels_openbaar') {
			return $this->l10n->t('Only a partly public document has a redaction to verify.');
		}

		$status = (string)($assessment['redactionStatus'] ?? '');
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
	 */
	public function redact(array $assessment, string $owner): array {
		$original = $this->originalOrRefusal(assessment: $assessment, owner: $owner);
		if (is_array($original) === true) {
			return $original;
		}

		$run = $this->redactionRun(original: $original);
		if ($run === null) {
			return $this->verification()->failed(reason: $this->l10n->t('Redaction is unavailable in OpenRegister.'));
		}

		return $this->redactFindings(run: $run);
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
		if ($this->appManager !== null && $this->appManager->isInstalled('openregister') === false) {
			return $this->verification()->failed(reason: $this->l10n->t('Redaction is unavailable because OpenRegister is not installed.'));
		}

		$original = $this->writer->resolve(reference: (string)($assessment['documentReference'] ?? ''), owner: $owner);
		if ($original === null) {
			return $this->verification()->failed(reason: $this->l10n->t('The original document cannot be found, so it cannot be redacted.'));
		}

		return $original;
	}//end originalOrRefusal()

	/**
	 * The redaction of a document with OpenRegister's services, or null when
	 * OpenRegister cannot provide them.
	 *
	 * @param File $original The original document.
	 *
	 * @return RedactionRun|null The run.
	 */
	private function redactionRun(File $original): ?RedactionRun {
		try {
			$files = $this->container->get('OCA\OpenRegister\Service\FileService');
			$relations = $this->container->get('OCA\OpenRegister\Db\EntityRelationMapper');
		} catch (Throwable $e) {
			$this->logger->warning('[DocumentRedactor] OpenRegister redaction unavailable: ' . get_class($e));
			return null;
		}

		$run = new RedactionRun();
		$run->original = $original;
		$run->files = $files;
		$run->relations = $relations;

		return $run;
	}//end redactionRun()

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
			return $this->verification()->failed(reason: $this->l10n->t('The findings for this document cannot be read.'));
		}

		if ($entities === []) {
			$reason = $this->l10n->t('There are no findings to redact. Run text extraction and review the findings first.');
			return $this->verification()->failed(reason: $reason);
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
			return $this->logs()->entities(rows: $run->relations->findEntitiesForAnonymization($run->original->getId()));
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
	 */
	private function anonymize(RedactionRun $run, array $entities): array {
		try {
			$redacted = $run->files->anonymizeDocument(node: $run->original, entities: $entities);
			$residuals = $run->files->getLastResidualEntities();
		} catch (Throwable $e) {
			// Log the class only: an exception message may quote the text
			// that was meant to be redacted.
			$this->logger->warning('[DocumentRedactor] redaction failed for file ' . $run->original->getId() . ': ' . get_class($e));
			return $this->verification()->failed(reason: $this->l10n->t('Redaction failed in OpenRegister. The document stays unpublished.'));
		}

		$verified = $this->verification()->verify(original: $run->original, redacted: $redacted, residuals: $residuals);
		return $this->withRedactionLog(run: $run, result: $verified);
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
	 * @spec openspec/changes/woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	private function withRedactionLog(RedactionRun $run, array $result): array {
		if ($result['redactionStatus'] !== self::VERIFIED) {
			return $result;
		}

		try {
			$rows = $run->relations->findAnonymisedEntitiesWithBasesForFile($run->original->getId());
		} catch (Throwable $e) {
			$this->logger->warning('[DocumentRedactor] redaction log unreadable for file ' . $run->original->getId() . ': ' . get_class($e));
			return $this->verification()->failed(reason: $this->l10n->t('The redaction log cannot be read. The document stays unpublished.'));
		}

		$result['redactionLog'] = $this->logs()->redactionLog(rows: $rows);

		return $result;
	}//end withRedactionLog()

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
	 * The reader of redaction findings and logs.
	 *
	 * @return RedactionLogs The helper.
	 */
	private function logs(): RedactionLogs {
		return new RedactionLogs();
	}//end logs()

	/**
	 * The verification of a redaction and the publish guard.
	 *
	 * @return RedactionVerification The helper.
	 */
	private function verification(): RedactionVerification {
		return new RedactionVerification(l10n: $this->l10n, writer: $this->writer);
	}//end verification()

	/**
	 * Refuse to publish a batch while a partly public document lacks a verified, grounded redaction.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $owner The batch's creator.
	 *
	 * @return void
	 *
	 * @throws RuntimeException Naming every document that blocks the publish.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function assertPublishable(array $listings, string $owner): void {
		$this->verification()->assertPublishable(listings: $listings, owner: $owner);
	}//end assertPublishable()
}//end class
