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
use OCA\OpenCatalogi\Contract\TransparencyWorkflowServiceInterface;
use OCA\OpenCatalogi\Service\Disclosure\AssessmentCards;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublishGate;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCA\OpenCatalogi\Service\Disclosure\RedactionNotVerifiableException;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGroundsUnavailableException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\Defaults;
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
 * @SuppressWarnings(PHPMD.TooManyMethods) one cohesive class; splitting it is its own change (opencatalogi main-green 2026-12-23)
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
			if ($this->groundMatches(ground: $ground, needle: $needle) === false) {
				continue;
			}

			// `article` and `description` stay the keys the assessment form
			// reads; the rest is dossiq's shape, with where the row came from.
			$rows[] = array_merge($ground, ['article' => (string)$ground['code'], 'description' => (string)($ground['label'] ?? '')]);
		}

		return $rows;
	}//end getWeigeringsgronden()

	/**
	 * Whether a refusal ground matches the search needle by code or label.
	 *
	 * @param array  $ground The refusal ground
	 * @param string $needle The lower-cased search needle; empty matches every ground
	 *
	 * @return bool True when the ground is listed
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private function groundMatches(array $ground, string $needle): bool {
		if ($needle === '') {
			return true;
		}

		$haystack = (string)$ground['code'] . ' ' . (string)($ground['label'] ?? '');

		return mb_strpos(mb_strtolower($haystack), $needle) !== false;
	}//end groundMatches()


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

		// First persist the assessment objects so we have their ids for the cards.
		$assessmentRefs = $this->saveAssessments(
			store: [$objectService, $register, $assessmentSchema],
			documents: $documents,
			caseReference: $caseReference
		);

		$batchContext = $this->batchContextFor(caseReference: $caseReference, register: $register, boardId: $boardId);

		return $this->storedBatch(
			store: [$objectService, $register, $batchSchema],
			assessmentRefs: $assessmentRefs,
			batchContext: $batchContext
		);
	}//end createBatch()

	/**
	 * The context a batch and its Deck cards are created with.
	 *
	 * @param string   $caseReference The Procest WOO case reference.
	 * @param string   $register      The register the batch is stored in.
	 * @param int|null $boardId       Existing Deck board id, when re-using one.
	 *
	 * @return array<string,mixed> The batch context (caseReference, register, boardId, deckAvailable, now).
	 */
	private function batchContextFor(string $caseReference, string $register, ?int $boardId): array {
		return [
			'caseReference' => $caseReference,
			'register' => $register,
			'boardId' => $boardId,
			'deckAvailable' => $this->isDeckAvailable(),
			'now' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
		];
	}//end batchContextFor()

	/**
	 * Save the batch object and report its assessments, deck links and any Deck warning.
	 *
	 * @param array{0: object, 1: string, 2: string} $store          Object service, register, batch schema.
	 * @param array<int, array<string,mixed>>        $assessmentRefs The saved assessments.
	 * @param array<string,mixed>                    $batchContext   Batch context (deckAvailable, ...).
	 *
	 * @return array<string, mixed> The saved batch.
	 */
	private function storedBatch(array $store, array $assessmentRefs, array $batchContext): array {
		[$objectService, $register, $batchSchema] = $store;
		// Provision (or re-use) the Deck board via the deck leaf, then link a card
		// per assessment object into the "Te beoordelen" stack.
		$deckLinks = $this->deckLinksFor(assessmentRefs: $assessmentRefs, batchContext: $batchContext);
		$batch = $this->newBatch(assessmentRefs: $assessmentRefs, batchContext: $batchContext);
		$savedBatch = $this->plainArray(object: $this->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $batch));

		$savedBatch['assessments'] = $assessmentRefs;
		$savedBatch['deckLinks'] = $deckLinks;
		if ($batchContext['deckAvailable'] === false) {
			$savedBatch['deckWarning'] = 'Deck integration required for the WOO queue';
		}

		return $savedBatch;
	}//end storedBatch()

	/**
	 * Link one Deck card per assessment, when Deck is available and a board was given.
	 *
	 * @param array<int, array<string,mixed>> $assessmentRefs The saved assessments.
	 * @param array<string,mixed>             $batchContext   Batch context (deckAvailable, boardId, ...).
	 *
	 * @return array<int, array<string,mixed>> The deck links; empty when no cards were created.
	 */
	private function deckLinksFor(array $assessmentRefs, array $batchContext): array {
		if ($batchContext['deckAvailable'] !== true || $batchContext['boardId'] === null) {
			return [];
		}

		$cards = new AssessmentCards(deck: $this->getDeckCardService(), logger: $this->logger);
		return $cards->link(assessmentRefs: $assessmentRefs, batchContext: $batchContext);
	}//end deckLinksFor()

	/**
	 * Persist one assessment object per document.
	 *
	 * @param array{0: object, 1: string, 2: string} $store         Object service, register, assessment schema.
	 * @param array<int, array<string,mixed>>        $documents     The collected documents.
	 * @param string                                 $caseReference The Procest WOO case reference.
	 *
	 * @return array<int, array<string,mixed>> The saved assessments.
	 */
	private function saveAssessments(array $store, array $documents, string $caseReference): array {
		[$objectService, $register, $assessmentSchema] = $store;
		$refs = [];
		foreach ($documents as $document) {
			$refs[] = $this->plainArray(
				object: $this->save(
					objectService: $objectService,
					register: $register,
					schema: $assessmentSchema,
					data: $this->newAssessment(document: $document, caseReference: $caseReference)
				)
			);
		}

		return $refs;
	}//end saveAssessments()

	/**
	 * The object service, register and the batch and assessment schemas a batch is stored with.
	 *
	 * @return array{0: object, 1: string, 2: string, 3: string} Object service, register, batch schema, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable or unconfigured.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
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
		[$objectService, $register, $batchSchema] = $this->publishStore(unavailable: 'OpenRegister WOO register/schema unavailable or unconfigured');
		$found = $objectService->searchObjects(
			query: ['@self' => ['register' => $register, 'schema' => $batchSchema], 'caseReference' => $caseReference],
			_rbac: false,
			_multitenancy: false
		);
		if (is_iterable($found) === false) {
			return null;
		}

		return $this->unpublishedBatchOf(found: $found, caseReference: $caseReference);
	}//end openBatchFor()

	/**
	 * The first unpublished batch of the case among the search results.
	 *
	 * @param iterable<mixed> $found         The search results
	 * @param string          $caseReference The Procest WOO case reference
	 *
	 * @return array<string, mixed>|null The open batch, or null when there is none
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private function unpublishedBatchOf(iterable $found, string $caseReference): ?array {
		foreach ($found as $item) {
			$batch = $this->plainArray(object: $item);
			// The search filters on the reference; the check here keeps a loose match out.
			if ((string)($batch['caseReference'] ?? '') === $caseReference && ($batch['status'] ?? '') !== 'published') {
				return $batch;
			}
		}

		return null;
	}//end unpublishedBatchOf()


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

		$file = $this->publications->resolve(reference: $reference, owner: (string)$this->userSession->getUser()?->getUID());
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
		$createdBy = $this->currentUserId();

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
	 * The signed-in user's id, 'system' when nobody is signed in.
	 *
	 * @return string The user id
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	private function currentUserId(): string {
		$user = $this->userSession->getUser();
		if ($user !== null) {
			return $user->getUID();
		}

		return 'system';

	}//end currentUserId()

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
		return (new AssessmentCards(deck: $this->getDeckCardService(), logger: $this->logger))->available();
	}//end isDeckAvailable()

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

		$data = $this->stampAssessment(data: $this->plainArray(object: $object), verdict: ['assessment' => $assessment, 'grounds' => $weigeringsgronden]);

		// A partly public document is published only as its verified redacted version (woo-redaction-pipeline).
		$redacted = array_merge($data, $this->redactor->forAssessment(assessment: $data, batchId: $batchId, fallbackOwner: $data['assessedBy']));
		$data = self::withoutStaleVerification(before: $data, after: $redacted);

		$saved = $this->plainArray(object: $this->save(objectService: $objectService, register: $register, schema: $assessmentSchema, data: $data));

		// Move the linked Deck card to the matching stack via the leaf (best
		// effort; the leaf owns the move + stack-driven status sync).
		(new AssessmentCards(deck: $this->getDeckCardService(), logger: $this->logger))->moveToStack(assessmentId: $assessmentId);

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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function assertValidAssessment(string $assessment, array $weigeringsgronden): void {
		if (array_key_exists($assessment, self::ASSESSMENTS) === false) {
			throw new RuntimeException('Unknown assessment: ' . $assessment);
		}

		if ($assessment === 'niet_openbaar' && count($weigeringsgronden) === 0) {
			throw new RuntimeException('At least one weigeringsgrond is required for "Niet openbaar"');
		}

		$this->refusalGrounds->assertCitable(codes: $weigeringsgronden);
	}//end assertValidAssessment()

	/**
	 * The object service, register and assessment schema an assessment is stored with.
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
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
	 * @param array<string,mixed>                                  $data    The stored assessment object.
	 * @param array{assessment: string, grounds: array<int,string>} $verdict The new assessment enum value and the selected grounds.
	 *
	 * @return array<string,mixed> The object with the assessment applied.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function stampAssessment(array $data, array $verdict): array {
		$assessment = $verdict['assessment'];
		$data['assessment'] = $assessment;
		$data['weigeringsgronden'] = [];
		if ($assessment !== 'openbaar' && $assessment !== 'te_beoordelen') {
			$data['weigeringsgronden'] = array_values(array_unique(array_map('strval', $verdict['grounds'])));
		}

		$data['groundsListVersion'] = RefusalGrounds::SETTLED_LIST_VERSION;
		$data['unmappedGrounds'] = [];

		$data['assessedBy'] = ($this->userSession->getUser()?->getUID() ?? 'system');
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
	 * The object service, register and assessment schema a redaction is verified against.
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, assessment schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private function assessmentStore(): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$assessmentSchema = $this->getAssessmentSchema();
		if ($objectService === null || $register === null || $assessmentSchema === null) {
			throw new RuntimeException('OpenRegister WOO register/schema unavailable');
		}

		return [$objectService, $register, $assessmentSchema];
	}//end assessmentStore()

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
		[$objectService, $register, $assessmentSchema] = $this->assessmentStore();
		$data = $this->batchAssessment(objectService: $objectService, ids: ['batch' => $batchId, 'assessment' => $assessmentId]);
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
	 * @param object                                     $objectService The OR ObjectService.
	 * @param array{batch: string, assessment: string} $ids           The batch uuid and the assessment uuid.
	 *
	 * @return array<string, mixed> The assessment.
	 *
	 * @throws RuntimeException When either is missing, or the assessment is not the batch's.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function batchAssessment(object $objectService, array $ids): array {
		['batch' => $batchId, 'assessment' => $assessmentId] = $ids;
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

		$batch = $this->findBatch(objectService: $objectService, batchId: $batchId);

		$batch['documentSummary'] = $this->documentSummary(assessments: $this->loadAssessments(batch: $batch));

		return $batch;
	}//end getBatch()

	/**
	 * The assessment counts, progress and unredacted documents of a batch.
	 *
	 * @param array $assessments The batch's document assessments.
	 *
	 * @return array The counts, total, assessed, progressLabel and unredacted entries.
	 *
	 * @psalm-param   array<int, array<string, mixed>> $assessments
	 * @phpstan-param array<int, array<string, mixed>> $assessments
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 */
	private function documentSummary(array $assessments): array {
		$counts = $this->assessmentCounts(assessments: $assessments);
		$total = array_sum($counts);
		$assessed = ($total - $counts['te_beoordelen']);

		return [
			'counts' => $counts,
			'total' => $total,
			'assessed' => $assessed,
			'progressLabel' => $assessed . '/' . $total,
			'unredacted' => $this->redactor->unredacted(assessments: $assessments),
		];
	}//end documentSummary()

	/**
	 * How many assessments sit in each assessment status; unknown statuses are not counted.
	 *
	 * @param array $assessments The batch's document assessments.
	 *
	 * @return array The count per known status.
	 *
	 * @psalm-param   array<int, array<string, mixed>> $assessments
	 * @phpstan-param array<int, array<string, mixed>> $assessments
	 * @psalm-return   array<string, int>
	 * @phpstan-return array<string, int>
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 */
	private function assessmentCounts(array $assessments): array {
		$counts = array_fill_keys(array_keys(self::ASSESSMENTS), 0);
		foreach ($assessments as $assessment) {
			$status = (string)($assessment['assessment'] ?? 'te_beoordelen');
			if (array_key_exists($status, $counts) === true) {
				$counts[$status]++;
			}
		}

		return $counts;
	}//end assessmentCounts()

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
	 * Evaluated by {@see BatchPublishGate::assertMayPublish()} on every publish.
	 *
	 * @return string|null The configured chain id, or null when unconfigured.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	public function getPublishApprovalChain(): ?string {
		return $this->bindings->configuredId(self::CONFIG_APPROVAL_CHAIN);
	}//end getPublishApprovalChain()

	/**
	 * Publish a completed WOO batch to a public reading room.
	 *
	 * The reading room is built on the existing Catalog/Publication infrastructure
	 * (ADR-022 — not a bespoke CMS). Only openbaar + deels_openbaar (anonymized)
	 * documents are published; niet_openbaar documents are excluded. The
	 * ready_for_review -> published transition is gated by the configured
	 * approval-workflow chain: the batch MUST be in "ready_for_review" AND the
	 * chain MUST have recorded a completed approval for this batch (evaluated
	 * fail-closed by {@see BatchPublishGate::assertMayPublish()}).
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
		(new BatchPublishGate(woo: $this, l10n: $this->l10n, logger: $this->logger))->assertMayPublish(batch: $batch, batchId: $batchId);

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
	 * @param string $unavailable The message of the exception thrown when one of them is unavailable
	 *
	 * @return array{0: object, 1: string, 2: string} Object service, register, batch schema.
	 *
	 * @throws RuntimeException When OpenRegister or one of them is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function publishStore(string $unavailable = 'OpenRegister WOO register/schema unavailable'): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegister();
		$batchSchema = $this->getBatchSchema();
		if ($objectService === null || $register === null || $batchSchema === null) {
			throw new RuntimeException($unavailable);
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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function publishApprovedBatch(string $batchId, array $batch, array $listings): array {
		[$objectService, $register, $batchSchema] = $this->publishStore();
		$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);

		$publication = $this->publishDocuments(store: [$objectService, $register, $batchSchema], batch: $batch, listings: $listings, now: $now);
		$published = ['publication' => $publication, 'listings' => $listings, 'at' => $now];
		$publicationMeta = self::wooPublicationMeta(batch: ['id' => $batchId] + $batch, published: $published);

		$batch = $this->stampedPublished(batch: $batch, now: $now, meta: $publicationMeta);
		$this->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $batch);
		$saved = $this->runBatchTransition(batchId: $batchId, action: 'publish');
		$saved['wooPublication'] = $publicationMeta;

		return $saved;
	}//end publishApprovedBatch()

	/**
	 * The batch stamped as published: when, how many documents, and its WOO publication facts.
	 *
	 * @param array<string, mixed> $batch The batch
	 * @param string               $now   The publication time (ATOM)
	 * @param array<string, mixed> $meta  The WOO publication facts
	 *
	 * @return array<string, mixed> The batch to store
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private function stampedPublished(array $batch, string $now, array $meta): array {
		$batch['publishedAt'] = $now;
		$batch['publishedCount'] = (int)$meta['publishedCount'];
		$batch['updatedAt'] = $now;
		$batch['wooPublication'] = $meta;
		unset($batch['documentSummary']);

		return $batch;
	}//end stampedPublished()


	/**
	 * Turn the batch into a publication with its documents attached.
	 *
	 * @param array{0: object, 1: string, 2: string} $store    Object service, register, batch schema.
	 * @param array<string, mixed>                   $batch    The batch.
	 * @param array<int, array<string, mixed>>       $listings The listings to publish.
	 * @param string                                 $now      The publish time.
	 *
	 * @return mixed The publication.
	 */
	private function publishDocuments(array $store, array $batch, array $listings, string $now): mixed {
		[$objectService, $register, $batchSchema] = $store;
		// The batch becomes a real publication with its documents attached (woo-batch-creates-publications).
		// A publication OpenRegister refuses (its DiWoo metadata is incomplete, REQ-DWP-003)
		// leaves the batch unpublished, with the missing fields named.
		$publication = (new BatchPublishGate(woo: $this, l10n: $this->l10n, logger: $this->logger))->unlessRefused(
			publish: fn (): mixed => $this->publications->publishDocuments(
				batch: $batch,
				listings: $listings,
				now: $now,
				keepProgress: fn (array $step): mixed => $this->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $step)
			)
		);

		return $publication;
	}//end publishDocuments()

	/**
	 * What a published batch records about its publication: the decision date, the
	 * publication and its reading-room URL, the attached documents and the counts.
	 *
	 * The reading-room URL is derived from the existing catalog website route (the
	 * catalog id is the public, shareable, permanent slug); a batch without a
	 * reading-room catalog uses its own id.
	 *
	 * @param array<string, mixed> $batch     The batch record, with its `id`.
	 * @param array<string, mixed> $published The `publication`, its `listings` and the moment it was published (`at`, ATOM).
	 *
	 * @return array<string, mixed> The batch's `wooPublication`.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function wooPublicationMeta(array $batch, array $published): array {
		$publication = $published['publication'];
		$readingRoomCatalog = (string)($batch['readingRoomCatalog'] ?? $batch['id']);

		return [
			'wooDecisionDate' => substr((string)$published['at'], 0, 10),
			'wooRequestReference' => (string)($batch['caseReference'] ?? ''),
			'wooCategory' => $publication['wooCategory'],
			'publication' => $publication['id'],
			'publicationUrl' => $publication['url'],
			'attached' => $publication['attached'],
			// What was written into each attached copy, by file name (published-file-carries-its-facts, REQ-PFF-002).
			'embeddedTitles' => ($publication['embeddedTitles'] ?? []),
		] + self::wooBatchFacts(batch: $batch, listings: $published['listings'], readingRoomCatalog: $readingRoomCatalog);
	}//end wooPublicationMeta()

	/**
	 * The batch side of the WOO publication facts: counts, letter, inventory, listings and reading room.
	 *
	 * @param array<string, mixed>            $batch              The batch
	 * @param array<int, array<string,mixed>> $listings           The published listings
	 * @param string                          $readingRoomCatalog The reading room catalogue slug or id
	 *
	 * @return array<string, mixed> The facts
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private static function wooBatchFacts(array $batch, array $listings, string $readingRoomCatalog): array {
		return [
			'documentCount' => (int)($batch['documentSummary']['total'] ?? 0),
			'publishedCount' => count($listings),
			'decisionLetter' => (string)($batch['decisionLetter'] ?? ''),
			'inventoryList' => (string)($batch['inventoryList'] ?? ''),
			'listings' => $listings,
			'catalogType' => 'woo_reading_room',
			'readingRoomUrl' => '/index.php/apps/opencatalogi/' . $readingRoomCatalog,
		];
	}//end wooBatchFacts()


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

	/**
	 * The inventarislijst of a batch, built from this service's batch and assessments.
	 *
	 * @return Inventarislijst The inventarislijst.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function getInventarislijst(): Inventarislijst {
		return new Inventarislijst(
			batch: $this->getBatch(...),
			assessments: $this->loadAssessments(...),
			// The bestuursorgaan in the header is the instance's theming name.
			bestuursorgaan: $this->instanceName(...),
			store: $this->storeInventoryList(...)
		);
	}//end getInventarislijst()

	/**
	 * The instance's theming name; empty when the theming defaults are unavailable.
	 *
	 * @return string The bestuursorgaan name
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private function instanceName(): string {
		try {
			$defaults = $this->bindings->service(Defaults::class);
		} catch (\Throwable $e) {
			return '';
		}

		if (($defaults instanceof Defaults) === false) {
			return '';
		}

		return (string)$defaults->getName();
	}//end instanceName()


	/**
	 * Read one batch from the object service.
	 *
	 * @param object $objectService The OpenRegister object service.
	 * @param string $batchId       The batch id.
	 *
	 * @return array<string, mixed> The batch.
	 *
	 * @throws RuntimeException When the batch cannot be read.
	 */
	private function findBatch(object $objectService, string $batchId): array {
		try {
			return $this->plainArray(object: $objectService->find($batchId));
		} catch (\Throwable $e) {
			throw new RuntimeException('Batch not found: ' . $batchId);
		}
	}//end findBatch()

	/**
	 * The version number the next inventory list gets.
	 *
	 * @param array<string, mixed>|null $stored The stored list, if any.
	 *
	 * @return int 1 for the first list, else one more than the stored version.
	 */
	private function nextInventoryVersion(?array $stored): int {
		if ($stored === null) {
			return 1;
		}

		return ((int)($stored['version'] ?? 0) + 1);
	}//end nextInventoryVersion()

	/**
	 * The inventory list stored on a batch, decoded.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, mixed>|null The stored list, or null when none is stored.
	 */
	private function storedInventory(array $batch): ?array {
		// OpenRegister may hand a stored JSON string back decoded.
		$stored = ($batch['inventoryList'] ?? null);
		if (is_string($stored) === true) {
			$stored = json_decode($stored, true);
		}

		if (is_array($stored) === true) {
			return $stored;
		}

		return null;
	}//end storedInventory()

	/**
	 * Store a generated inventarislijst on its batch (`inventoryList`, JSON).
	 *
	 * Rows equal to the stored list keep its version and write nothing; changed rows
	 * are saved as the next version, and the batch's earlier state, with the earlier
	 * list, stays in OpenRegister's audit trail of the batch.
	 *
	 * @param string $batchId The batch uuid.
	 * @param array<string, mixed> $payload The generated list: generatedAt, documentCount, rows.
	 *
	 * @return array<string, mixed> The stored list, with its version.
	 *
	 * @throws RuntimeException When OpenRegister or the batch is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	private function storeInventoryList(string $batchId, array $payload): array {
		[$objectService, $register, $batchSchema] = $this->publishStore();
		$batch = $this->findBatch(objectService: $objectService, batchId: $batchId);

		$stored = $this->storedInventory(batch: $batch);
		if ($stored !== null && ($stored['rows'] ?? null) === $payload['rows']) {
			return $stored;
		}

		$list = ['version' => $this->nextInventoryVersion(stored: $stored)] + $payload;
		$batch['inventoryList'] = (string)json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$batch['updatedAt'] = (string)$payload['generatedAt'];
		unset($batch['documentSummary']);
		$this->save(objectService: $objectService, register: $register, schema: $batchSchema, data: $batch);

		return $list;
	}//end storeInventoryList()
}//end class
