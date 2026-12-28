<?php

/**
 * The review of a Woo publication batch.
 *
 * The reviewer is the last person to see a batch before the public does, so
 * the review shows each document as the public will see it: the file that
 * will be published and the metadata the publication will carry. Approving
 * waits until the reviewer opened every one of those views. A rejection and a
 * single document's send-back go back with the reviewer's reason.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Review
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
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Review;

use OCA\OpenCatalogi\Contract\TransparencyWorkflowServiceInterface;
use OCA\OpenCatalogi\Contract\BatchReviewInterface;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * What the reviewer of a Woo batch sees and does.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md
 */
class BatchReview implements BatchReviewInterface {
	use ReadsObjectProperties;

	/**
	 * The approval chain on the batch's `approve` transition.
	 *
	 * @var string
	 */
	public const CHAIN = 'batchReview';

	/**
	 * The batch state in which a review happens.
	 *
	 * @var string
	 */
	public const IN_REVIEW = 'ready_for_review';

	/**
	 * Constructor.
	 *
	 * @param TransparencyWorkflowServiceInterface $woo         The batch, its OpenRegister wiring and its transitions.
	 * @param PublicView                           $publicView  Each document as the public will see it.
	 * @param IUserSession                         $userSession Who is reviewing.
	 * @param LoggerInterface                      $logger      The log.
	 */
	public function __construct(
		private readonly TransparencyWorkflowServiceInterface $woo,
		private readonly PublicView $publicView,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether an OpenRegister task sequence is the review chain of a Woo batch.
	 *
	 * @param string $sequenceUuid The sequence uuid a task carries.
	 *
	 * @return boolean False when the sequence cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
	 */
	public function isBatchReviewSequence(string $sequenceUuid): bool {
		$mapper = $this->woo->getTaskSequenceMapper();
		if ($sequenceUuid === '' || $mapper === null || method_exists($mapper, 'findByUuid') === false) {
			return false;
		}

		try {
			$sequence = $mapper->findByUuid($sequenceUuid);
		} catch (Throwable $e) {
			$this->logger->info('[BatchReview] task sequence ' . $sequenceUuid . ' not readable: ' . $e->getMessage());
			return false;
		}

		return (string)$sequence->getChainKey() === self::CHAIN;
	}//end isBatchReviewSequence()

	/**
	 * Run the batch's `reject` transition with the reviewer's reason.
	 *
	 * @param string $batchId The batch uuid.
	 * @param string $reason  Why the batch goes back.
	 *
	 * @return array<string, mixed> The batch after the rejection.
	 *
	 * @throws RuntimeException When the reason is empty or the engine refuses.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
	 */
	public function rejectBatch(string $batchId, string $reason): array {
		$reason = trim($reason);
		if ($reason === '') {
			throw new RuntimeException('A rejection needs a reason');
		}

		return $this->woo->runBatchTransition(batchId: $batchId, action: 'reject', data: ['reason' => $reason]);
	}//end rejectBatch()

	/**
	 * Run the batch's `approve` transition for the signed-in reviewer.
	 *
	 * The transition's guard checks the same again inside the engine; this
	 * check answers first so the refusal names the documents.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The batch after the transition.
	 *
	 * @throws RuntimeException Naming the documents whose public view was not opened, or what the engine refused.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public function approveBatch(string $batchId): array {
		$batch = $this->batchInReview(batchId: $batchId);
		$unseen = $this->unseenPreviews(batch: $batch, userId: $this->signedInUid());
		if ($unseen !== []) {
			throw new RuntimeException(self::unseenMessage(unseen: $unseen));
		}

		return $this->woo->runBatchTransition(batchId: $batchId, action: 'approve');
	}//end approveBatch()

	/**
	 * Each document of a batch as the public will see it.
	 *
	 * Per document: the assessment, a link to the file that will be published
	 * (the verified redacted file of a partly public document, the original of
	 * a public one, none for a withheld one) and the publication metadata as the
	 * public read returns it. The redaction log of a partly public document
	 * comes along for the reviewer; this answer is not public.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The batch id and status, the documents and what the reviewer has not opened yet.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function publicPreview(string $batchId): array {
		$batch = $this->woo->getBatch(batchId: $batchId);
		$uid = $this->signedInUid();
		$seen = $this->seenBy(batch: $batch, userId: $uid);

		$documents = [];
		foreach ($this->assessments(batch: $batch) as $documentId => $assessment) {
			$document = $this->publicView->document(documentId: $documentId, assessment: $assessment, batch: $batch);
			$document['seen'] = in_array($documentId, $seen, true);
			$documents[] = $document;
		}

		$unseen = $this->unseenPreviews(batch: $batch, userId: $uid);

		return ['batchId' => $batchId, 'status' => (string)($batch['status'] ?? ''), 'documents' => $documents, 'unseen' => $unseen];
	}//end publicPreview()

	/**
	 * Record that the signed-in reviewer opened the public view of one document.
	 *
	 * @param string $batchId    The batch uuid.
	 * @param string $documentId The assessment uuid of the document.
	 *
	 * @return array<string, mixed> The documents this reviewer opened and the ones still unseen.
	 *
	 * @throws RuntimeException When the document is not the batch's or OpenRegister is unavailable.
	 * @throws BatchNotInReviewException When the batch is not in review.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public function markPreviewSeen(string $batchId, string $documentId): array {
		$uid = $this->signedInUid();
		$batch = $this->batchInReview(batchId: $batchId);
		self::assertBatchDocument(batch: $batch, documentId: $documentId);

		$seen = self::including(seen: $this->seenBy(batch: $batch, userId: $uid), documentId: $documentId);
		$previewsSeen = self::previewsSeenOf(batch: $batch);
		$previewsSeen[$uid] = $seen;
		$batch['previewsSeen'] = $previewsSeen;
		unset($batch['documentSummary']);
		$this->save(schema: $this->woo->getBatchSchema(), data: $batch);

		$unseen = $this->unseenPreviews(batch: $batch, userId: $uid);

		return ['documentId' => $documentId, 'seen' => $seen, 'unseen' => $unseen];
	}//end markPreviewSeen()

	/**
	 * The documents a reviewer has opened, with one more when it is new to the list.
	 *
	 * @param array<int, string> $seen       The document ids already opened.
	 * @param string             $documentId The document opened now.
	 *
	 * @return array<int, string> The ids, the document last when it was added.
	 */
	private static function including(array $seen, string $documentId): array {
		if (in_array($documentId, $seen, true) === false) {
			$seen[] = $documentId;
		}

		return $seen;
	}//end including()

	/**
	 * The batch's record of which documents each reviewer opened; empty when it holds none or something else.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, mixed> The documents opened, by user id.
	 */
	private static function previewsSeenOf(array $batch): array {
		$previewsSeen = ($batch['previewsSeen'] ?? []);
		if (is_array($previewsSeen) === false) {
			return [];
		}

		return $previewsSeen;
	}//end previewsSeenOf()

	/**
	 * The published documents of a batch whose public view a user has not opened.
	 *
	 * A document that cannot be read counts as unseen: approving waits for it.
	 *
	 * @param array<string, mixed> $batch  The batch.
	 * @param string               $userId The reviewer.
	 *
	 * @return array<int, array{documentId: string, title: string}> Empty when every one was opened.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public function unseenPreviews(array $batch, string $userId): array {
		$seen = $this->seenBy(batch: $batch, userId: $userId);
		$assessments = $this->assessments(batch: $batch);

		$unseen = [];
		foreach (self::documentIds(batch: $batch) as $documentId) {
			$assessment = ($assessments[$documentId] ?? null);
			if (self::hiddenFromPublic(assessment: $assessment) === true || in_array($documentId, $seen, true) === true) {
				continue;
			}

			$unseen[] = ['documentId' => $documentId, 'title' => (string)($assessment['fileName'] ?? '')];
		}

		return $unseen;
	}//end unseenPreviews()

	/**
	 * Whether an assessment is of a kind the public never sees, so it needs no preview.
	 *
	 * @param array<string, mixed>|null $assessment The assessment, or null when the batch holds none.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	private static function hiddenFromPublic(?array $assessment): bool {
		return $assessment !== null && in_array((string)($assessment['assessment'] ?? ''), PublicView::PREVIEWED, true) === false;
	}//end hiddenFromPublic()

	/**
	 * Send one document of a batch in review back to assessment, with the reason.
	 *
	 * The assessment returns to `te_beoordelen` and keeps the reason, who sent
	 * it back and when as `sentBackReason`.
	 *
	 * @param string $batchId      The batch uuid.
	 * @param string $assessmentId The assessment uuid.
	 * @param string $reason       Why it goes back.
	 *
	 * @return array<string, mixed> The assessment after the send-back.
	 *
	 * @throws RuntimeException When the reason is empty or the document is not the batch's.
	 * @throws BatchNotInReviewException When the batch is not in review.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function sendBack(string $batchId, string $assessmentId, string $reason): array {
		$reason = trim($reason);
		if ($reason === '') {
			throw new RuntimeException('Sending a document back needs a reason');
		}

		return $this->sentBack(document: ['batchId' => $batchId, 'assessmentId' => $assessmentId], reason: $reason);
	}//end sendBack()

	/**
	 * Put one document of a batch in review back to `te_beoordelen`, with who sent it back, why and when.
	 *
	 * @param array{batchId: string, assessmentId: string} $document The batch uuid and the assessment uuid.
	 * @param string                                       $reason   Why it goes back, not empty.
	 *
	 * @return array<string, mixed> The assessment after the send-back.
	 *
	 * @throws RuntimeException When the document is not the batch's or its assessment is missing.
	 * @throws BatchNotInReviewException When the batch is not in review.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function sentBack(array $document, string $reason): array {
		$batchId = $document['batchId'];
		$assessmentId = $document['assessmentId'];
		$uid = $this->signedInUid();
		$batch = $this->batchInReview(batchId: $batchId);
		self::assertBatchDocument(batch: $batch, documentId: $assessmentId);

		$assessment = ($this->assessments(batch: ['documents' => [$assessmentId]])[$assessmentId] ?? null);
		if ($assessment === null) {
			throw new RuntimeException('Assessment not found: ' . $assessmentId);
		}

		return $this->saveSentBack(assessment: $assessment, sentBack: ['reason' => $reason, 'by' => $uid]);
	}//end sentBack()

	/**
	 * Put an assessment back to "te beoordelen" with who sent it back, why and when, and save it.
	 *
	 * @param array<string, mixed>              $assessment The assessment.
	 * @param array{reason: string, by: string} $sentBack   Why it was sent back and who sent it back.
	 *
	 * @return array<string, mixed> The saved assessment.
	 */
	private function saveSentBack(array $assessment, array $sentBack): array {
		$assessment['assessment'] = 'te_beoordelen';
		$assessment['sentBackReason'] = $sentBack + ['at' => gmdate(DATE_ATOM)];

		return $this->plainArray(object: $this->save(schema: $this->woo->getAssessmentSchema(), data: $assessment));
	}//end saveSentBack()

	/**
	 * The batch, refused unless it is in review.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The batch.
	 *
	 * @throws BatchNotInReviewException When the batch is not `ready_for_review`.
	 */
	private function batchInReview(string $batchId): array {
		$batch = $this->woo->getBatch(batchId: $batchId);
		if ((string)($batch['status'] ?? '') !== self::IN_REVIEW) {
			throw new BatchNotInReviewException('The batch is not in review');
		}

		return $batch;
	}//end batchInReview()

	/**
	 * Refuse a document id that is not one of the batch's.
	 *
	 * @param array<string, mixed> $batch      The batch.
	 * @param string               $documentId The assessment uuid.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the batch does not hold the document.
	 */
	private static function assertBatchDocument(array $batch, string $documentId): void {
		if ($documentId === '' || in_array($documentId, self::documentIds(batch: $batch), true) === false) {
			throw new RuntimeException('Assessment not found: ' . $documentId);
		}
	}//end assertBatchDocument()

	/**
	 * The assessment ids of a batch.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<int, string>
	 */
	private static function documentIds(array $batch): array {
		$refs = ($batch['documents'] ?? []);
		if (is_array($refs) === false) {
			return [];
		}

		return array_values(array_filter(array_map('strval', $refs), static fn (string $ref): bool => $ref !== ''));
	}//end documentIds()

	/**
	 * The documents a user opened the public view of.
	 *
	 * @param array<string, mixed> $batch  The batch.
	 * @param string               $userId The reviewer.
	 *
	 * @return array<int, string> Assessment ids.
	 */
	private function seenBy(array $batch, string $userId): array {
		$seen = ($batch['previewsSeen'][$userId] ?? []);
		if ($userId === '' || is_array($seen) === false) {
			return [];
		}

		return array_values(array_map('strval', $seen));
	}//end seenBy()

	/**
	 * The batch's assessments, keyed by id; one that cannot be read is left out.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function assessments(array $batch): array {
		$objectService = $this->woo->getObjectService();
		$out = [];
		if ($objectService === null) {
			return $out;
		}

		foreach (self::documentIds(batch: $batch) as $ref) {
			try {
				$out[$ref] = $this->plainArray(object: $objectService->find($ref));
			} catch (Throwable $e) {
				$this->logger->info('[BatchReview] assessment ' . $ref . ' not loadable: ' . $e->getMessage());
			}
		}

		return $out;
	}//end assessments()

	/**
	 * Save an object of the Woo register.
	 *
	 * @param string|null          $schema The schema id.
	 * @param array<string, mixed> $data   The object.
	 *
	 * @return mixed The saved object.
	 *
	 * @throws RuntimeException When OpenRegister is unavailable.
	 */
	private function save(?string $schema, array $data): mixed {
		$objectService = $this->woo->getObjectService();
		$register = $this->woo->getRegister();
		if ($objectService === null || $register === null || $schema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable');
		}

		$target = new ObjectFindTarget(register: $register, schema: $schema);
		$options = new ObjectSaveOptions(target: $target, uuid: (string)($data['id'] ?? ($data['uuid'] ?? '')));
		return $objectService->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);
	}//end save()

	/**
	 * The signed-in reviewer; a review needs a person.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When nobody is signed in.
	 */
	private function signedInUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new RuntimeException('Not logged in');
		}

		return $user->getUID();
	}//end signedInUid()

	/**
	 * The refusal that names the documents not opened.
	 *
	 * @param array<int, array{documentId: string, title: string}> $unseen The documents.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
	 */
	public static function unseenMessage(array $unseen): string {
		$names = [];
		foreach ($unseen as $doc) {
			$name = $doc['title'];
			if ($name === '') {
				$name = $doc['documentId'];
			}

			$names[] = $name;
		}

		return 'Approve refused: the public view of these documents was not opened: ' . implode(', ', $names);
	}//end unseenMessage()
}//end class
