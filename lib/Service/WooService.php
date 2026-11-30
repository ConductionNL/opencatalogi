<?php

/**
 * Service for the WOO (Wet open overheid) transparency workflow.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Implements the WOO-specific domain logic described in
 * openspec/changes/woo-transparency. Per hydra ADR-022 this service builds NO
 * bespoke queue/board, NO bespoke state machine and NO bespoke audit store:
 *  - the document queue/board is the OpenRegister deck leaf (DeckCardService) —
 *    a disclosure batch is a Deck board, each document a Deck card linked to its
 *    assessment object;
 *  - the ready_for_review -> published gate is an OpenRegister approval-workflow
 *    role-gated chain (configured, not coded as an in-app state machine);
 *  - notifications / deadline reminders are workflow-integration (flow / n8n)
 *    triggers declared on the schema, not bespoke listeners;
 *  - every mutation persists through OpenRegister's saveObject, so the immutable
 *    audit trail captures the redaction / assessment decision log for free.
 *
 * The genuinely WOO-specific moving parts that have no leaf live here: the
 * weigeringsgronden (WOO Art. 5.1/5.2) catalogue, the batch + document-assessment
 * orchestration, the inventarislijst (PDF/A + CSV) generation, and the public
 * reading-room publish onto the existing Catalog/Publication infrastructure.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-transparency/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use OCA\OpenCatalogi\Contract\TransparencyWorkflowServiceInterface;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCA\OpenCatalogi\Service\Disclosure\RedactionNotVerifiableException;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGroundsUnavailableException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IL10N;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Drives the WOO transparency workflow.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength) Long workflow steps are split into small documented
 *   private methods; the docblocks of those steps push the class past the line threshold.
 */
class WooService implements TransparencyWorkflowServiceInterface {
	use ReadsObjectProperties;

	/**
	 * Config key holding the WOO batch register id/uuid.
	 *
	 * @var string
	 */
	public const CONFIG_BATCH_REGISTER = 'woo_register';

	/**
	 * Config key holding the WOO batch schema id/uuid.
	 *
	 * @var string
	 */
	public const CONFIG_BATCH_SCHEMA = 'woo_batch_schema';

	/**
	 * Config key holding the WOO document-assessment schema id/uuid.
	 *
	 * @var string
	 */
	public const CONFIG_ASSESSMENT_SCHEMA = 'woo_assessment_schema';

	/**
	 * Config key holding the approval-chain id that gates publication.
	 *
	 * @var string
	 */
	public const CONFIG_APPROVAL_CHAIN = 'woo_publish_approval_chain';

	/**
	 * The assessment stack vocabulary. The keys are the canonical stored enum
	 * values; the values are the Deck stack / human labels (also reused for the
	 * inventarislijst beoordeling column).
	 *
	 * @var array<string, string>
	 */
	public const ASSESSMENTS = [
		'te_beoordelen' => 'Te beoordelen',
		'openbaar' => 'Openbaar',
		'deels_openbaar' => 'Deels openbaar',
		'niet_openbaar' => 'Niet openbaar',
	];

	/**
	 * Valid overall batch statuses.
	 *
	 * @var array<int, string>
	 */
	public const BATCH_STATUSES = ['in_progress', 'ready_for_review', 'approved', 'published'];

	/**
	 * OpenRegister's lifecycle engine, which runs the declared `wooBatch`
	 * transitions (woo-review-surface REQ-WRV-002).
	 *
	 * @var string
	 */
	public const TRANSITION_ENGINE = 'OCA\OpenRegister\Service\Lifecycle\TransitionEngine';

	/**
	 * Cached OpenRegister ObjectService instance.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * Cached OpenRegister DeckCardService instance.
	 *
	 * @var object|null
	 */
	private ?object $deckCardService = null;

	/**
	 * Cached OpenRegister TaskSequenceMapper instance (approval-chain outcomes).
	 *
	 * @var object|null
	 */
	private ?object $taskSequenceMapper = null;

	/**
	 * Cached OpenRegister TransitionEngine instance.
	 *
	 * @var object|null
	 */
	private ?object $transitionEngine = null;

	/**
	 * The Woo refusal grounds: dossiq's list, or the vendored snapshot without dossiq.
	 *
	 * @var RefusalGrounds
	 */
	private readonly RefusalGrounds $refusalGrounds;

	/**
	 * Constructor.
	 *
	 * @param RegisterBindings $bindings The configured register ids and the OpenRegister services.
	 * @param IUserSession $userSession Current user session (decision attribution).
	 * @param LoggerInterface $logger Logger.
	 * @param IL10N $l10n Translated refusal messages for the publish gate.
	 * @param BatchPublicationWriter $publications Makes the batch's publication (woo-batch-creates-publications).
	 * @param DocumentRedactor $redactor Redacts a partly public document through OpenRegister (woo-redaction-pipeline).
	 * @param FileFacts|null $fileFacts Reads a document's type from its stored bytes (REQ-PFF-001).
	 * @param RefusalGrounds|null $refusalGrounds The Woo refusal grounds (dossiq's list or the vendored snapshot).
	 * @param PipelineIncidents|null $incidents Tells the incident group about a failure (REQ-WNO-004).
	 */
	public function __construct(
		private readonly RegisterBindings $bindings,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private readonly IL10N $l10n,
		private readonly BatchPublicationWriter $publications,
		private readonly DocumentRedactor $redactor,
		private readonly ?FileFacts $fileFacts = null,
		?RefusalGrounds $refusalGrounds = null,
		// Tells the incident group about a batch that failed to publish (REQ-WNO-004).
		private readonly ?PipelineIncidents $incidents = null,
	) {
		$this->refusalGrounds = ($refusalGrounds ?? new RefusalGrounds());
	}//end __construct()

	/**
	 * Resolve the OpenRegister ObjectService from the container.
	 *
	 * @return object|null The ObjectService, or null when OpenRegister is unavailable.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR ObjectService.
	 */
	public function getObjectService(): ?object {
		if ($this->objectService === null) {
			try {
				$this->objectService = $this->bindings->service('OCA\OpenRegister\Service\ObjectService');
			} catch (\Throwable $e) {
				$this->logger->warning('[WooService] OpenRegister ObjectService unavailable: ' . $e->getMessage());
				return null;
			}
		}

		return $this->objectService;
	}//end getObjectService()

	/**
	 * Resolve the OpenRegister DeckCardService (the deck leaf) from the container.
	 *
	 * @return object|null The DeckCardService, or null when the leaf is unavailable.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR deck leaf.
	 */
	public function getDeckCardService(): ?object {
		if ($this->deckCardService === null) {
			try {
				$this->deckCardService = $this->bindings->service('OCA\OpenRegister\Service\DeckCardService');
			} catch (\Throwable $e) {
				$this->logger->warning('[WooService] OpenRegister DeckCardService unavailable: ' . $e->getMessage());
				return null;
			}
		}

		return $this->deckCardService;
	}//end getDeckCardService()

	/**
	 * Resolve the OpenRegister TaskSequenceMapper: the read surface for
	 * approval-chain outcomes. OpenCatalogi only reads the recorded outcome
	 * (ADR-022); provisioning, decisions and the audit trail are OpenRegister's.
	 *
	 * @return object|null The TaskSequenceMapper, or null when unavailable.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR approval-outcome store.
	 */
	public function getTaskSequenceMapper(): ?object {
		if ($this->taskSequenceMapper === null) {
			try {
				$this->taskSequenceMapper = $this->bindings->service('OCA\OpenRegister\Db\TaskSequenceMapper');
			} catch (\Throwable $e) {
				$this->logger->warning('[WooService] OpenRegister TaskSequenceMapper unavailable: ' . $e->getMessage());
				return null;
			}
		}

		return $this->taskSequenceMapper;
	}//end getTaskSequenceMapper()

	/**
	 * Resolve OpenRegister's TransitionEngine from the container.
	 *
	 * @return object|null The engine, or null when OpenRegister is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function getTransitionEngine(): ?object {
		if ($this->transitionEngine === null) {
			try {
				$this->transitionEngine = $this->bindings->service(self::TRANSITION_ENGINE);
			} catch (\Throwable $e) {
				$this->logger->warning('[WooService] OpenRegister TransitionEngine unavailable: ' . $e->getMessage());
				return null;
			}
		}

		return $this->transitionEngine;
	}//end getTransitionEngine()

	/**
	 * Run a declared `wooBatch` transition through OpenRegister's engine,
	 * which checks the batch's state, the approval chain and the inputs.
	 *
	 * @param string               $batchId The batch uuid.
	 * @param string               $action  `submit`, `approve`, `reject` or `publish`.
	 * @param array<string, mixed> $data    The transition's inputs.
	 *
	 * @return array<string, mixed> The batch after the transition.
	 *
	 * @throws RuntimeException When the engine is unavailable; whatever the engine refuses propagates.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function runBatchTransition(string $batchId, string $action, array $data = []): array {
		$engine = $this->getTransitionEngine();
		if ($engine === null || method_exists($engine, 'transition') === false) {
			throw new RuntimeException('OpenRegister lifecycle engine unavailable: the batch cannot change state');
		}

		return $this->plainArray(object: $engine->transition($batchId, $action, $data));
	}//end runBatchTransition()

	/**
	 * The configured WOO register id/uuid (shared by batch + assessment objects).
	 *
	 * @return string|null The register id/uuid, or null when unconfigured.
	 *
	 * @spec exclude pure config plumbing — reads the configured WOO register id.
	 */
	public function getRegister(): ?string {
		return $this->bindings->configuredId(self::CONFIG_BATCH_REGISTER);
	}//end getRegister()

	/**
	 * The configured WOO batch schema id/uuid.
	 *
	 * @return string|null The schema id/uuid, or null when unconfigured.
	 *
	 * @spec exclude pure config plumbing — reads the configured WOO batch schema id.
	 */
	public function getBatchSchema(): ?string {
		return $this->bindings->configuredId(self::CONFIG_BATCH_SCHEMA);
	}//end getBatchSchema()

	/**
	 * The configured WOO document-assessment schema id/uuid.
	 *
	 * @return string|null The schema id/uuid, or null when unconfigured.
	 *
	 * @spec exclude pure config plumbing — reads the configured WOO assessment schema id.
	 */
	public function getAssessmentSchema(): ?string {
		return $this->bindings->configuredId(self::CONFIG_ASSESSMENT_SCHEMA);
	}//end getAssessmentSchema()

	/**
	 * Return the WOO weigeringsgronden catalogue, optionally filtered by a search
	 * term (matched against the code and label, case-insensitive).
	 *
	 * The grounds are dossiq's list, or the vendored snapshot without dossiq
	 * (REQ-WVC-003); only citable grounds are offered.
	 *
	 * @param string|null $search Optional filter term.
	 *
	 * @return array<int, array{article: string, description: string}> The grounds, each with `article` (the code) and `description` (the label).
	 *
	 * @throws RefusalGroundsUnavailableException When the grounds cannot be read.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-weigeringsgronden-refusal-grounds
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-refusal-grounds-come-from-dossiq-with-a-read-only-snapshot-for-redaction-only-req-wvc-003
	 */
	public function getWeigeringsgronden(?string $search = null): array {
		$needle = '';
		if ($search !== null) {
			$needle = mb_strtolower(trim($search));
		}

		$rows = [];
		foreach ($this->refusalGrounds->citable() as $ground) {
			$code = (string)$ground['code'];
			$label = (string)($ground['label'] ?? '');
			if ($needle !== ''
				&& mb_strpos(mb_strtolower($code . ' ' . $label), $needle) === false
			) {
				continue;
			}

			// `article` and `description` stay the keys the assessment form
			// reads; the rest is dossiq's shape, with where the row came from.
			$rows[] = array_merge(
				$ground,
				[
					'article' => $code,
					'description' => $label,
				]
			);
		}

		return $rows;
	}//end getWeigeringsgronden()

	/**
	 * Create a WOO disclosure batch and provision its Deck board + cards.
	 *
	 * The batch object is stored through OpenRegister (ADR-022 audit for free); a
	 * Deck board is provisioned via the deck leaf and one card is created+linked
	 * per document. Each document also becomes a document-assessment object in the
	 * "te_beoordelen" status. NO bespoke queue table is created.
	 *
	 * @param string $caseReference The Procest WOO case reference.
	 * @param array<int, array<string,mixed>> $documents The collected documents.
	 * @param int|null $boardId Existing Deck board id, when re-using one.
	 *
	 * @return array<string, mixed> The created batch (incl. deck board reference + assessments).
	 *
	 * @throws RuntimeException When OpenRegister or required configuration is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function createBatch(string $caseReference, array $documents, ?int $boardId = null): array {
		[$objectService, $register, $batchSchema, $assessmentSchema] = $this->requireBatchStore();
		$this->assertNoOpenBatch(caseReference: $caseReference);

		$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);

		// First persist the assessment objects so we have their ids for the cards.
		$assessmentRefs = [];
		foreach ($documents as $document) {
			$assessmentRefs[] = $this->plainArray(
				object: $this->save(
					objectService: $objectService,
					register: $register,
					schema: $assessmentSchema,
					data: $this->newAssessment(document: $document, caseReference: $caseReference)
				)
			);
		}

		// Provision (or re-use) the Deck board via the deck leaf, then link a card
		// per assessment object into the "Te beoordelen" stack.
		$batchContext = [
			'caseReference' => $caseReference,
			'register' => $register,
			'boardId' => $boardId,
			'deckAvailable' => $this->isDeckAvailable(),
			'now' => $now,
		];
		$deckLinks = [];
		if ($batchContext['deckAvailable'] === true && $boardId !== null) {
			$deckLinks = $this->linkAssessmentCards(assessmentRefs: $assessmentRefs, batchContext: $batchContext);
		}

		$batch = $this->newBatch(assessmentRefs: $assessmentRefs, batchContext: $batchContext);
		$savedBatch = $this->plainArray(object: $this->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $batch));

		$savedBatch['assessments'] = $assessmentRefs;
		$savedBatch['deckLinks'] = $deckLinks;
		if ($batchContext['deckAvailable'] === false) {
			$savedBatch['deckWarning'] = 'Deck integration required for the WOO queue';
		}

		return $savedBatch;
	}//end createBatch()

	/**
	 * The object service, register and the batch and assessment schemas a batch is stored with.
	 *
	 * @return array{0: object, 1: string, 2: string, 3: string} Object service, register, batch schema, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable or unconfigured.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function requireBatchStore(): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$batchSchema = $this->getBatchSchema();
		$assessmentSchema = $this->getAssessmentSchema();
		if ($objectService === null || $register === null || $batchSchema === null || $assessmentSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable or unconfigured');
		}

		return [$objectService, $register, $batchSchema, $assessmentSchema];
	}//end requireBatchStore()

	/**
	 * Refuse a second open batch for one Woo request (REQ-CVS-004).
	 *
	 * @param string $caseReference The case reference of the Woo request.
	 *
	 * @return void
	 *
	 * @throws DomainException When the request already has an open batch.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function assertNoOpenBatch(string $caseReference): void {
		$open = $this->openBatchFor(caseReference: $caseReference);
		if ($open === null) {
			return;
		}

		throw new DomainException(
			sprintf(
				'Woo request %s already has an open batch (%s). Continue in that batch instead of adding another.',
				$caseReference,
				(string)($open['id'] ?? ($open['uuid'] ?? ''))
			)
		);
	}//end assertNoOpenBatch()

	/**
	 * The open batch of a Woo request: one for the case reference that is not published yet.
	 *
	 * @param string $caseReference The case reference of the Woo request.
	 *
	 * @return array<string, mixed>|null The open batch, or null when the request has none.
	 *
	 * @throws RuntimeException When OpenRegister or the Woo batch schema is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/woo-transparency/spec.md#requirement-opening-a-batch-gathers-the-documents-of-the-woo-request-req-cvs-004
	 */
	public function openBatchFor(string $caseReference): ?array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$batchSchema = $this->getBatchSchema();
		if ($objectService === null || $register === null || $batchSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable or unconfigured');
		}

		$found = $objectService->searchObjects(
			query: ['@self' => ['register' => $register, 'schema' => $batchSchema], 'caseReference' => $caseReference],
			_rbac: false,
			_multitenancy: false
		);
		if (is_iterable($found) === false) {
			return null;
		}

		foreach ($found as $item) {
			$batch = $this->plainArray(object: $item);
			// The search filters on the reference; the check here keeps a loose match out.
			if ((string)($batch['caseReference'] ?? '') === $caseReference && ($batch['status'] ?? '') !== 'published') {
				return $batch;
			}
		}

		return null;
	}//end openBatchFor()

	/**
	 * A new assessment object for one collected document, waiting to be assessed.
	 *
	 * @param array<string, mixed> $document The collected document
	 * @param string $caseReference The case the batch belongs to
	 *
	 * @return array<string, mixed> The assessment object data
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	private function newAssessment(array $document, string $caseReference): array {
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

	}//end newAssessment()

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

		$owner = (string)$this->userSession->getUser()?->getUID();
		$file = $this->publications->resolve(reference: $reference, owner: $owner);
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

	/**
	 * A new batch object, in progress, for its saved assessments.
	 *
	 * @param array<int, array<string, mixed>> $assessmentRefs The saved assessment objects
	 * @param array<string, mixed> $batchContext The case reference, Deck board, Deck availability and creation time
	 *
	 * @return array<string, mixed> The batch object data
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	private function newBatch(array $assessmentRefs, array $batchContext): array {
		$createdBy = 'system';
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$createdBy = $user->getUID();
		}

		return [
			'caseReference' => $batchContext['caseReference'],
			'status' => 'in_progress',
			'deckBoardId' => $batchContext['boardId'],
			'deckAvailable' => $batchContext['deckAvailable'],
			'documents' => array_map(static fn (array $r): string => (string)($r['id'] ?? ($r['uuid'] ?? '')), $assessmentRefs),
			'decisionLetter' => '',
			'inventoryList' => '',
			'createdAt' => $batchContext['now'],
			'updatedAt' => $batchContext['now'],
			'createdBy' => $createdBy,
		];

	}//end newBatch()

	/**
	 * Link a Deck card to each saved assessment, through the deck leaf.
	 *
	 * A card that cannot be linked is logged and left out; the others still link.
	 *
	 * @param array<int, array<string, mixed>> $assessmentRefs The saved assessment objects
	 * @param array<string, mixed> $batchContext The case reference, register and Deck board
	 *
	 * @return array<int, array<string, mixed>> The deck links that were made
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	private function linkAssessmentCards(array $assessmentRefs, array $batchContext): array {
		$deck = $this->getDeckCardService();
		$boardId = (int)$batchContext['boardId'];
		$registerId = 0;
		if (is_numeric($batchContext['register']) === true) {
			$registerId = (int)$batchContext['register'];
		}

		$deckLinks = [];
		foreach ($assessmentRefs as $ref) {
			$uuid = (string)($ref['id'] ?? ($ref['uuid'] ?? ''));
			if ($uuid === '') {
				continue;
			}

			try {
				$link = $deck->linkOrCreateCard(
					objectUuid: $uuid,
					registerId: $registerId,
					data: [
						'boardId' => $boardId,
						'stackId' => $this->resolveStackId(boardId: $boardId, assessment: 'te_beoordelen'),
						'title' => $this->assessmentCardTitle(assessmentRef: $ref),
						'description' => 'WOO document — ' . $batchContext['caseReference'],
					]
				);

				$deckLink = ['objectUuid' => $uuid];
				if (method_exists($link, 'jsonSerialize') === true) {
					$deckLink = $link->jsonSerialize();
				}

				$deckLinks[] = $deckLink;
			} catch (\Throwable $e) {
				$this->logger->warning('[WooService] deck card link failed for ' . $uuid . ': ' . $e->getMessage());
			}//end try
		}//end foreach

		return $deckLinks;
	}//end linkAssessmentCards()

	/**
	 * The title of an assessment's Deck card: its file name, or "Document".
	 *
	 * @param array<string, mixed> $assessmentRef The saved assessment object
	 *
	 * @return string The card title
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	private function assessmentCardTitle(array $assessmentRef): string {
		if ((string)($assessmentRef['fileName'] ?? '') !== '') {
			return (string)$assessmentRef['fileName'];
		}

		return 'Document';
	}//end assessmentCardTitle()

	/**
	 * Whether the consumed deck leaf reports the Deck app available at runtime.
	 *
	 * When false, the queue/board cannot be provided (ADR-022 — no bespoke
	 * fallback); callers surface a clear "Deck integration required" message.
	 *
	 * @return bool True when the Deck app is enabled.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function isDeckAvailable(): bool {
		$deck = $this->getDeckCardService();
		if ($deck === null) {
			return false;
		}

		try {
			return (bool)$deck->isDeckAvailable();
		} catch (\Throwable $e) {
			return false;
		}

	}//end isDeckAvailable()

	/**
	 * Resolve a Deck stack id for an assessment status on a board. Best-effort:
	 * the deck leaf owns stack semantics; when it cannot resolve a stack we fall
	 * back to 0 so the leaf decides. WOO only contributes the status vocabulary.
	 *
	 * @param int $boardId The Deck board id.
	 * @param string $assessment The assessment enum value.
	 *
	 * @return int The resolved stack id (0 = leaf default).
	 *
	 * @psalm-suppress UnusedParam Stub — stack mapping delegated to the deck leaf.
	 *
	 * @spec exclude deck-leaf plumbing — stack mapping is the leaf's concern.
	 */
	private function resolveStackId(int $boardId, string $assessment): int {
		// Stack provisioning/mapping is owned by the deck leaf + board template.
		// We pass 0 to let the leaf place the card; assessment-to-stack mapping is
		// re-applied on updateAssessment via the leaf's move semantics.
		return 0;
	}//end resolveStackId()

	/**
	 * Update a document's assessment and move its linked Deck card to the matching
	 * stack via the deck leaf. NO parallel queue-state store is maintained — the
	 * status lives on the assessment object and the leaf's deck links.
	 *
	 * @param string $assessmentId The document-assessment object uuid.
	 * @param string $assessment The new assessment enum value.
	 * @param array<int,string> $weigeringsgronden Selected grounds (required for niet_openbaar).
	 * @param string|null $batchId The batch the document belongs to (whose creator owns relative references).
	 *
	 * @return array<string, mixed> The updated assessment object.
	 *
	 * @throws RuntimeException When inputs are invalid or OpenRegister is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function updateAssessment(string $assessmentId, string $assessment, array $weigeringsgronden = [], ?string $batchId = null): array {
		$this->assertValidAssessment(assessment: $assessment, weigeringsgronden: $weigeringsgronden);
		[$objectService, $register, $assessmentSchema] = $this->requireAssessmentStore();

		try {
			$object = $objectService->find($assessmentId);
		} catch (\Throwable $e) {
			throw new RuntimeException('Assessment not found: ' . $assessmentId);
		}

		$data = $this->stampAssessment(data: $this->plainArray(object: $object), assessment: $assessment, weigeringsgronden: $weigeringsgronden);

		// A partly public document is published only as its verified redacted version (woo-redaction-pipeline).
		$before = $data;
		$data = array_merge($data, $this->redactor->forAssessment(assessment: $data, batchId: $batchId, fallbackOwner: $data['assessedBy']));
		$data = self::withoutStaleVerification(before: $before, after: $data);

		$saved = $this->plainArray(object: $this->save(objectService: $objectService, register: $register, schema: $assessmentSchema, data: $data));

		// Move the linked Deck card to the matching stack via the leaf (best
		// effort; the leaf owns the move + stack-driven status sync).
		$this->moveCardToStack(assessmentId: $assessmentId, assessment: $assessment);

		return $saved;
	}//end updateAssessment()

	/**
	 * Refuse an unknown assessment, a "niet openbaar" without grounds, and grounds outside the refusal grounds list.
	 *
	 * @param string            $assessment        The assessment enum value.
	 * @param array<int,string> $weigeringsgronden The selected grounds.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the assessment or a ground is not accepted.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function assertValidAssessment(string $assessment, array $weigeringsgronden): void {
		if (array_key_exists($assessment, self::ASSESSMENTS) === false) {
			throw new RuntimeException('Unknown assessment: ' . $assessment);
		}

		if ($assessment === 'niet_openbaar' && count($weigeringsgronden) === 0) {
			throw new RuntimeException('At least one weigeringsgrond is required for "Niet openbaar"');
		}

		$this->assertCitableGrounds(weigeringsgronden: $weigeringsgronden);
	}//end assertValidAssessment()

	/**
	 * Reject grounds outside the refusal grounds list. With dossiq installed but
	 * unreadable the save is refused with the reason, and the snapshot is not used
	 * in its place (REQ-WVC-003).
	 *
	 * @param array<int,string> $weigeringsgronden The selected grounds.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the list cannot be read or a ground is not on it.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function assertCitableGrounds(array $weigeringsgronden): void {
		if (count($weigeringsgronden) === 0) {
			return;
		}

		try {
			$citable = $this->refusalGrounds->citableCodes();
		} catch (RefusalGroundsUnavailableException $e) {
			throw new RuntimeException('The refusal grounds cannot be read: ' . $e->getMessage(), 0, $e);
		}

		foreach ($weigeringsgronden as $ground) {
			if (in_array((string)$ground, $citable, true) === false) {
				throw new RuntimeException('Unknown weigeringsgrond: ' . $ground);
			}
		}
	}//end assertCitableGrounds()

	/**
	 * The object service, register and assessment schema an assessment is stored with.
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function requireAssessmentStore(): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$assessmentSchema = $this->getAssessmentSchema();
		if ($objectService === null || $register === null || $assessmentSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable');
		}

		return [$objectService, $register, $assessmentSchema];
	}//end requireAssessmentStore()

	/**
	 * Write the assessment, its grounds and who assessed it when onto the stored assessment object.
	 *
	 * Changing to "openbaar" or back to "te beoordelen" clears the grounds; otherwise
	 * the selected grounds are stored, deduplicated. The codes just saved are dossiq's
	 * settled codes, marked so the repair step that maps earlier codes never shifts
	 * them (REQ-WVC-003).
	 *
	 * @param array<string,mixed> $data              The stored assessment object.
	 * @param string              $assessment        The new assessment enum value.
	 * @param array<int,string>   $weigeringsgronden The selected grounds.
	 *
	 * @return array<string,mixed> The object with the assessment applied.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function stampAssessment(array $data, string $assessment, array $weigeringsgronden): array {
		$data['assessment'] = $assessment;
		$data['weigeringsgronden'] = [];
		if ($assessment !== 'openbaar' && $assessment !== 'te_beoordelen') {
			$data['weigeringsgronden'] = array_values(array_unique(array_map('strval', $weigeringsgronden)));
		}

		$data['groundsListVersion'] = RefusalGrounds::SETTLED_LIST_VERSION;
		$data['unmappedGrounds'] = [];

		$user = $this->userSession->getUser();
		$data['assessedBy'] = 'system';
		if ($user !== null) {
			$data['assessedBy'] = $user->getUID();
		}

		$data['assessedAt'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);

		return $data;
	}//end stampAssessment()

	/**
	 * Clear a person's verification when the redaction it was given to changed.
	 *
	 * @param array<string, mixed> $before The assessment before this save's redaction.
	 * @param array<string, mixed> $after The assessment with this save's redaction.
	 *
	 * @return array<string, mixed> The assessment to store.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private static function withoutStaleVerification(array $before, array $after): array {
		foreach (['anonymizedDocument', 'anonymizedDocumentHash', 'redactionStatus'] as $field) {
			if ((string)($before[$field] ?? '') !== (string)($after[$field] ?? '')) {
				$after['redactionVerifiedBy'] = '';
				$after['redactionVerifiedAt'] = null;
				return $after;
			}
		}

		return $after;
	}//end withoutStaleVerification()

	/**
	 * Record that a person checked the redacted version of a partly public
	 * document of this batch.
	 *
	 * Refused unless the redaction is mechanically verified and its redacted
	 * file still carries the recorded hash; nothing is stored then.
	 *
	 * @param string $batchId The batch the document belongs to.
	 * @param string $assessmentId The document-assessment object uuid.
	 *
	 * @return array<string, mixed> The updated assessment object.
	 *
	 * @throws RedactionNotVerifiableException When the redaction cannot be marked verified.
	 * @throws RuntimeException When the batch or assessment is missing or OpenRegister is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function verifyRedaction(string $batchId, string $assessmentId): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$assessmentSchema = $this->getAssessmentSchema();
		if ($objectService === null || $register === null || $assessmentSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable');
		}

		$data = $this->batchAssessment(objectService: $objectService, batchId: $batchId, assessmentId: $assessmentId);
		$uid = $this->signedInUid();

		$refusal = $this->redactor->verificationRefusal(assessment: $data, batchId: $batchId, fallbackOwner: $uid);
		if ($refusal !== null) {
			throw new RedactionNotVerifiableException(message: $refusal);
		}

		$data['redactionVerifiedBy'] = $uid;
		$data['redactionVerifiedAt'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);

		return $this->plainArray(object: $this->save(objectService: $objectService, register: $register, schema: $assessmentSchema, data: $data));
	}//end verifyRedaction()

	/**
	 * An assessment of this batch, so a path cannot reach another batch's document.
	 *
	 * @param object $objectService The OR ObjectService.
	 * @param string $batchId The batch uuid.
	 * @param string $assessmentId The assessment uuid.
	 *
	 * @return array<string, mixed> The assessment.
	 *
	 * @throws RuntimeException When either is missing, or the assessment is not the batch's.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private function batchAssessment(object $objectService, string $batchId, string $assessmentId): array {
		try {
			$batch = $this->plainArray(object: $objectService->find($batchId));
			$data = $this->plainArray(object: $objectService->find($assessmentId));
		} catch (\Throwable $e) {
			throw new RuntimeException('Assessment not found: ' . $assessmentId);
		}

		if (in_array($assessmentId, array_map('strval', (array)($batch['documents'] ?? [])), true) === false) {
			throw new RuntimeException('Assessment not found: ' . $assessmentId);
		}

		return $data;
	}//end batchAssessment()

	/**
	 * The signed-in officer's user id; a person's check needs a person.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When nobody is signed in.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private function signedInUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new RuntimeException('Not logged in');
		}

		return $user->getUID();
	}//end signedInUid()

	/**
	 * Ask the deck leaf to move the card(s) linked to an assessment object into
	 * the stack matching the new assessment. The leaf owns card mechanics; this is
	 * a thin delegation, best-effort when Deck is unavailable.
	 *
	 * @param string $assessmentId The assessment object uuid.
	 * @param string $assessment The target assessment enum value.
	 *
	 * @return void
	 *
	 * @psalm-suppress UnusedParam $assessment reserved for future stack-routing by the leaf.
	 *
	 * @spec exclude deck-leaf plumbing — card move is the leaf's concern.
	 */
	private function moveCardToStack(string $assessmentId, string $assessment): void {
		$deck = $this->getDeckCardService();
		if ($deck === null || $this->isDeckAvailable() === false) {
			return;
		}

		try {
			// Surface existing links; the leaf reflects stack-driven status. The
			// concrete stack move is performed by the deck widget on the board.
			$deck->getCardsForObject($assessmentId);
		} catch (\Throwable $e) {
			$this->logger->info('[WooService] deck card move skipped for ' . $assessmentId . ': ' . $e->getMessage());
		}

	}//end moveCardToStack()

	/**
	 * Return a batch with a derived per-status document summary (progress).
	 *
	 * @param string $batchId The batch object uuid.
	 *
	 * @return array<string, mixed> The batch with a documentSummary block.
	 *
	 * @throws RuntimeException When OpenRegister is unavailable or the batch is missing.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-api-endpoints
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 */
	public function getBatch(string $batchId): array {
		$objectService = $this->getObjectService();
		if ($objectService === null) {
			throw new RuntimeException('OpenRegister unavailable');
		}

		try {
			$batch = $this->plainArray(object: $objectService->find($batchId));
		} catch (\Throwable $e) {
			throw new RuntimeException('Batch not found: ' . $batchId);
		}

		$assessments = $this->loadAssessments(batch: $batch);
		$counts = array_fill_keys(array_keys(self::ASSESSMENTS), 0);
		foreach ($assessments as $assessment) {
			$status = (string)($assessment['assessment'] ?? 'te_beoordelen');
			if (array_key_exists($status, $counts) === true) {
				$counts[$status]++;
			}
		}

		$total = array_sum($counts);
		$assessed = ($total - $counts['te_beoordelen']);

		$batch['documentSummary'] = [
			'counts' => $counts,
			'total' => $total,
			'assessed' => $assessed,
			'progressLabel' => $assessed . '/' . $total,
			'unredacted' => $this->redactor->unredacted(assessments: $assessments),
		];

		return $batch;
	}//end getBatch()

	/**
	 * Load the document-assessment objects referenced by a batch.
	 *
	 * @param array<string, mixed> $batch The batch object.
	 *
	 * @return array<int, array<string, mixed>> The assessment objects.
	 *
	 * @spec exclude internal helper — object hydration via the consumed OR ObjectService.
	 */
	private function loadAssessments(array $batch): array {
		$objectService = $this->getObjectService();
		$refs = ($batch['documents'] ?? []);
		$out = [];
		if ($objectService === null || is_array($refs) === false) {
			return $out;
		}

		foreach ($refs as $ref) {
			try {
				$out[] = $this->plainArray(object: $objectService->find((string)$ref));
			} catch (\Throwable $e) {
				$this->logger->info('[WooService] assessment ' . $ref . ' not loadable: ' . $e->getMessage());
			}
		}

		return $out;
	}//end loadAssessments()

	/**
	 * Generate inventarislijst rows for a batch (all documents, every category).
	 *
	 * @param string $batchId The batch object uuid.
	 *
	 * @return array<int, array<string, string>> The inventory rows.
	 *
	 * @throws RuntimeException When the batch cannot be loaded.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function buildInventarislijst(string $batchId): array {
		$batch = $this->getBatch(batchId: $batchId);
		$assessments = $this->loadAssessments(batch: $batch);
		$rows = [];
		$sequenceNumber = 1;
		foreach ($assessments as $assessment) {
			$assessmentValue = (string)($assessment['assessment'] ?? 'te_beoordelen');
			$grounds = ($assessment['weigeringsgronden'] ?? []);
			if (is_array($grounds) === false) {
				$grounds = [];
			}

			$rows[] = [
				'volgnummer' => (string)$sequenceNumber,
				'document' => (string)($assessment['fileName'] ?? ($assessment['documentReference'] ?? '')),
				'datum' => substr((string)($assessment['assessedAt'] ?? ''), 0, 10),
				'beoordeling' => (self::ASSESSMENTS[$assessmentValue] ?? $assessmentValue),
				'weigeringsgronden' => implode('; ', array_map('strval', $grounds)),
			];
			$sequenceNumber++;
		}

		return $rows;
	}//end buildInventarislijst()

	/**
	 * Render the inventarislijst as CSV (UTF-8 with BOM; municipal column names).
	 *
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The CSV payload.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstCsv(array $rows): string {
		$columns = [
			'volgnummer' => 'Volgnummer',
			'document' => 'Document',
			'datum' => 'Datum',
			'beoordeling' => 'Beoordeling',
			'weigeringsgronden' => 'Weigeringsgronden',
		];
		return (new BomCsv(columns: $columns))->render(rows: $rows);
	}//end renderInventarislijstCsv()

	/**
	 * Render the inventarislijst as a minimal, archival-oriented HTML document,
	 * the source of the PDF/A export.
	 *
	 * @param string $batchId The batch uuid (for the header).
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The HTML payload.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstHtml(string $batchId, array $rows): string {
		$generatedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
		$count = count($rows);

		$body = '';
		foreach ($rows as $row) {
			$body .= '<tr>'
				. '<td>' . htmlspecialchars((string)($row['volgnummer'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['document'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['datum'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['beoordeling'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['weigeringsgronden'] ?? '')) . '</td>'
				. '</tr>';
		}

		return '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8">'
			. '<title>Inventarislijst ' . htmlspecialchars($batchId) . '</title></head><body>'
			. '<h1>Inventarislijst WOO-verzoek</h1>'
			. '<p>Batch: ' . htmlspecialchars($batchId) . '</p>'
			. '<table border="1"><thead><tr>'
			. '<th>Nr.</th><th>Document</th><th>Datum</th><th>Beoordeling</th><th>Weigeringsgrond(en)</th>'
			. '</tr></thead><tbody>' . $body . '</tbody></table>'
			. '<footer><p>Gegenereerd op ' . $generatedAt . ' — ' . $count . ' documenten</p></footer>'
			. '</body></html>';

	}//end renderInventarislijstHtml()

	/**
	 * Render the inventarislijst as a PDF/A document.
	 *
	 * @param string $batchId The batch uuid (for the header).
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The PDF bytes.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstPdf(string $batchId, array $rows): string {
		$mpdf = new Mpdf(config: ['tempDir' => sys_get_temp_dir() . '/mpdf']);
		$mpdf->PDFA = true;
		$mpdf->PDFAauto = true;
		$mpdf->WriteHTML(html: $this->renderInventarislijstHtml(batchId: $batchId, rows: $rows));

		return $mpdf->Output(name: '', dest: Destination::STRING_RETURN);

	}//end renderInventarislijstPdf()

	/**
	 * Whether a batch is eligible to move to "ready_for_review": every document
	 * must be assessed (none left in "te_beoordelen").
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return bool True when all documents are assessed.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	public function canMarkReadyForReview(string $batchId): bool {
		$batch = $this->getBatch(batchId: $batchId);
		$counts = ($batch['documentSummary']['counts'] ?? []);
		return (int)($counts['te_beoordelen'] ?? 0) === 0 && (int)($batch['documentSummary']['total'] ?? 0) > 0;
	}//end canMarkReadyForReview()

	/**
	 * Move a batch to "ready_for_review". The "ready_for_review -> published"
	 * transition itself is NOT performed here: it is gated by the configured
	 * OpenRegister approval-workflow chain (ADR-022). This method only opens the
	 * gate by flipping the batch into the reviewable state once assessments are
	 * complete.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The updated batch.
	 *
	 * @throws RuntimeException When not all documents are assessed.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	public function markReadyForReview(string $batchId): array {
		if ($this->canMarkReadyForReview(batchId: $batchId) === false) {
			throw new RuntimeException('All documents must be assessed before review');
		}

		// The declared `submit` transition moves in_progress to ready_for_review (REQ-WRV-002).
		return $this->runBatchTransition(batchId: $batchId, action: 'submit');
	}//end markReadyForReview()

	/**
	 * The approval-chain id that gates the publication transition. The chain is an
	 * OpenRegister approval-workflow construct; OpenCatalogi only references it.
	 * Evaluated by {@see assertPublishApproved()} on every publish.
	 *
	 * @return string|null The configured chain id, or null when unconfigured.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	public function getPublishApprovalChain(): ?string {
		return $this->bindings->configuredId(self::CONFIG_APPROVAL_CHAIN);
	}//end getPublishApprovalChain()

	/**
	 * Evaluate the configured approval chain for a batch: the publish gate.
	 *
	 * Fail-closed policy on every branch. Publishing is refused when no chain is
	 * configured (the spec requires the ready_for_review -> published transition
	 * to be approval-gated and is silent on the unconfigured case), when the
	 * OpenRegister approval workflow cannot be consulted, and when the chain has
	 * not recorded a completed, approving sequence anchored on this batch. This
	 * method only READS the recorded outcome; the chain, its steps and its
	 * decision history are OpenRegister approval-workflow constructs (ADR-022),
	 * so OpenCatalogi implements no approval-step machinery of its own.
	 *
	 * @param string $batchId The batch uuid the approval sequence is anchored on.
	 *
	 * @return void
	 *
	 * @throws RuntimeException Translated refusal naming what is missing.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	private function assertPublishApproved(string $batchId): void {
		$chainId = $this->getPublishApprovalChain();
		if ($chainId === null) {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked: no approval chain is configured (woo_publish_approval_chain).')
			);
		}

		$unverifiable = $this->l10n->t(
			'Publishing is blocked: the OpenRegister approval workflow is unavailable, so approval chain "%s" cannot be verified.',
			[$chainId]
		);
		$mapper = $this->getTaskSequenceMapper();
		if ($mapper === null || method_exists($mapper, 'findNewestForAnchor') === false) {
			throw new RuntimeException($unverifiable);
		}

		try {
			$sequence = $mapper->findNewestForAnchor(anchorObjectUuid: $batchId, templateId: $chainId);
		} catch (\Throwable $e) {
			$this->logger->warning('[WooService] approval chain lookup failed for batch ' . $batchId . ': ' . $e->getMessage());
			throw new RuntimeException($unverifiable);
		}

		// OpenRegister's TaskSequence is a Nextcloud Entity whose getters exist only
		// through __call: method_exists() never sees getStatus(), is_callable() does.
		$status = '';
		if (is_object($sequence) === true && is_callable([$sequence, 'getStatus']) === true) {
			$status = (string)$sequence->getStatus();
		}

		// 'completed' is OpenRegister's release condition (every position approved);
		// running, rejected, terminated or absent sequences all refuse.
		if ($status !== 'completed') {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked: approval chain "%s" has not recorded a completed approval for this batch.', [$chainId])
			);
		}

	}//end assertPublishApproved()

	/**
	 * Refuse to publish a batch that is not approved, that the lifecycle engine
	 * cannot move, or whose approval chain has not completed (all fail closed).
	 *
	 * @param array<string, mixed> $batch   The batch.
	 * @param string               $batchId The batch uuid.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the batch may not be published.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-reading-room-publication
	 */
	private function assertMayPublish(array $batch, string $batchId): void {
		// REQ-WRV-002: only an approved batch is published, whatever path calls this.
		if ((string)($batch['status'] ?? '') !== 'approved') {
			throw new RuntimeException('Batch must be approved before publishing');
		}

		// The status moves through the declared `publish` transition; without the
		// engine nothing is published (fail closed).
		if ($this->getTransitionEngine() === null) {
			throw new RuntimeException('OpenRegister lifecycle engine unavailable: the batch cannot be published');
		}

		// The actual approval gate: status only says a review CAN start (fail closed).
		$this->assertPublishApproved(batchId: $batchId);

	}//end assertMayPublish()

	/**
	 * Publish a completed WOO batch to a public reading room.
	 *
	 * The reading room is built on the existing Catalog/Publication infrastructure
	 * (ADR-022 — not a bespoke CMS). Only openbaar + deels_openbaar (anonymized)
	 * documents are published; niet_openbaar documents are excluded. The
	 * ready_for_review -> published transition is gated by the configured
	 * approval-workflow chain: the batch MUST be in "ready_for_review" AND the
	 * chain MUST have recorded a completed approval for this batch (evaluated
	 * fail-closed by {@see assertPublishApproved()}).
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The publication + the public reading-room URL.
	 *
	 * @throws RuntimeException When the batch is not ready or OpenRegister is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-reading-room-publication
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 */
	public function publishBatch(string $batchId): array {
		$this->publishStore();

		$batch = $this->getBatch(batchId: $batchId);
		$this->assertMayPublish(batch: $batch, batchId: $batchId);

		$assessments = $this->loadAssessments(batch: $batch);
		$listings = $this->publications->listings(assessments: $assessments);
		$this->redactor->assertPublishable(listings: $listings, owner: (string)($batch['createdBy'] ?? ''));

		try {
			return $this->publishApprovedBatch(batchId: $batchId, batch: $batch, listings: $listings);
		} catch (\Throwable $e) {
			// The gates above refuse an editor; a failure past them is the pipeline's (REQ-WNO-004).
			$message = 'Publishing Woo batch ' . $batchId . ' failed: ' . $e->getMessage();
			$this->incidents?->raise(kind: 'batch-publish', subject: $batchId, message: $message);
			throw $e;
		}
	}//end publishBatch()

	/**
	 * The object service, register and batch schema a batch is published with.
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, batch schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function publishStore(): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$batchSchema = $this->getBatchSchema();
		if ($objectService === null || $register === null || $batchSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable');
		}

		return [$objectService, $register, $batchSchema];
	}//end publishStore()

	/**
	 * Publish a batch that passed the approval and redaction gates.
	 *
	 * @param string $batchId The batch.
	 * @param array<string, mixed> $batch The batch record.
	 * @param array<int, array<string, mixed>> $listings The documents to publish.
	 *
	 * @return array<string, mixed> The published batch.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function publishApprovedBatch(string $batchId, array $batch, array $listings): array {
		[$objectService, $register, $batchSchema] = $this->publishStore();
		$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);

		// The batch becomes a real publication with its documents attached (woo-batch-creates-publications).
		// A publication OpenRegister refuses (its DiWoo metadata is incomplete, REQ-DWP-003)
		// leaves the batch unpublished, with the missing fields named.
		$publication = $this->unlessRefused(
			publish: fn (): mixed => $this->publications->publishDocuments(
				batch: $batch,
				listings: $listings,
				now: $now,
				keepProgress: fn (array $progress): mixed => $this->save(
					objectService: $objectService,
					register: $register,
					schema: $batchSchema,
					data: $progress
				)
			)
		);

		$publishedCount = count($listings);
		$publicationMeta = [
			'wooDecisionDate' => substr($now, 0, 10),
			'wooRequestReference' => (string)($batch['caseReference'] ?? ''),
			'wooCategory' => $publication['wooCategory'],
			'publication' => $publication['id'],
			'publicationUrl' => $publication['url'],
			'attached' => $publication['attached'],
			// What was written into each attached copy, by file name (published-file-carries-its-facts, REQ-PFF-002).
			'embeddedTitles' => ($publication['embeddedTitles'] ?? []),
			'documentCount' => (int)($batch['documentSummary']['total'] ?? 0),
			'publishedCount' => $publishedCount,
			'decisionLetter' => (string)($batch['decisionLetter'] ?? ''),
			'inventoryList' => (string)($batch['inventoryList'] ?? ''),
			'listings' => $listings,
			'catalogType' => 'woo_reading_room',
		];

		// The reading-room URL is derived from the existing catalog website route
		// (the catalog id is the public, shareable, permanent slug).
		$readingRoomCatalog = (string)($batch['readingRoomCatalog'] ?? $batchId);
		$publicationMeta['readingRoomUrl'] = '/index.php/apps/opencatalogi/' . $readingRoomCatalog;

		$batch['publishedAt'] = $now;
		$batch['publishedCount'] = $publishedCount;
		$batch['updatedAt'] = $now;
		$batch['wooPublication'] = $publicationMeta;
		unset($batch['documentSummary']);

		$this->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $batch);
		$saved = $this->runBatchTransition(batchId: $batchId, action: 'publish');
		$saved['wooPublication'] = $publicationMeta;

		return $saved;
	}//end publishApprovedBatch()

	/**
	 * Run the batch's publication; a publication OpenRegister refuses becomes a
	 * RuntimeException naming what the refusal names.
	 *
	 * @param callable(): mixed $publish Publishes the batch.
	 *
	 * @return mixed What $publish returns.
	 *
	 * @throws RuntimeException When OpenRegister refuses the publication.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	private function unlessRefused(callable $publish): mixed {
		try {
			return $publish();
		} catch (\OCA\OpenRegister\Exception\HookStoppedException $e) {
			throw new RuntimeException($this->refusedPublication(refusal: $e), 0, $e);
		}
	}//end unlessRefused()

	/**
	 * Why the batch's publication was refused, naming the fields the refusal names.
	 *
	 * @param \OCA\OpenRegister\Exception\HookStoppedException $refusal The refused save.
	 *
	 * @return string The message.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	private function refusedPublication(\OCA\OpenRegister\Exception\HookStoppedException $refusal): string {
		$fields = array_keys((array)($refusal->getErrors()['fields'] ?? []));
		if ($fields === []) {
			return $this->l10n->t('The batch was not published: %s', [$refusal->getMessage()]);
		}

		return $this->l10n->t('The batch was not published. Its publication is missing: %s', [implode(', ', $fields)]);
	}//end refusedPublication()

	/**
	 * Persist an object through the consumed OpenRegister ObjectService.
	 *
	 * RBAC/audit are owned by OpenRegister; the immutable audit trail captures the
	 * decision/assessment log on every save (ADR-022).
	 *
	 * @param object $objectService The OR ObjectService.
	 * @param string $register The register id/uuid.
	 * @param string $schema The schema id/uuid.
	 * @param array<string, mixed> $data The object payload.
	 *
	 * @return mixed The saved ObjectEntity (normalise at the call site).
	 *
	 * @spec exclude pure framework plumbing — delegates to OR saveObject.
	 */
	private function save(object $objectService, string $register, string $schema, array $data): mixed {
		return $objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $register, schema: $schema),
				uuid: (string)($data['id'] ?? ($data['uuid'] ?? ''))
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end save()
}//end class
