<?php

/**
 * OpenCatalogi WOO (Wet open overheid) Controller.
 *
 * Admin-facing endpoints for the WOO transparency workflow: create a disclosure
 * batch (provisioning a Deck board via the consumed deck leaf), assess a document
 * (moving its Deck card), read batch status + progress, list the weigeringsgronden
 * catalogue, generate the inventarislijst (CSV / archival HTML), mark a batch
 * ready for review, and publish it to a public reading room.
 *
 * Every write surface acts on arbitrary object ids through the consumed
 * OpenRegister ObjectService, so it is admin-gated: no @NoAdminRequired means the
 * Nextcloud SecurityMiddleware enforces the admin gate by default, and the
 * mutating endpoints additionally carry #[AuthorizedAdminSetting] for delegated-
 * admin auditability. Per hydra ADR-022 the controller holds no policy — it
 * delegates to WooService, which consumes the OpenRegister abstractions (deck leaf,
 * approval-workflow, workflow-integration, immutable audit trail).
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-transparency/spec.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface;
use OCA\OpenCatalogi\Contract\TransparencyWorkflowServiceInterface;
use OCA\OpenCatalogi\Service\Disclosure\CaseDocuments;
use OCA\OpenCatalogi\Service\Disclosure\RedactionNotVerifiableException;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Controller for WOO transparency workflow operations.
 *
 * @spec openspec/specs/woo-transparency/spec.md
 */
class WooController extends Controller {

	use CapabilityGuard;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param TransparencyWorkflowServiceInterface $wooService The WOO workflow service.
	 * @param IL10N $l10n The localization service.
	 * @param CallerRights $caller The signed-in user and the capability rights they hold (REQ-WAB-004).
	 * @param InformationCategoryRegistryInterface $categories The information categories, bundled plus local.
	 * @param CaseDocuments|null $caseDocuments The documents delivered for a case (REQ-CVS-004).
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly TransparencyWorkflowServiceInterface $wooService,
		private readonly IL10N $l10n,
		private readonly CallerRights $caller,
		private readonly InformationCategoryRegistryInterface $categories,
		private readonly ?CaseDocuments $caseDocuments = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Return the WOO weigeringsgronden (refusal grounds) catalogue.
	 *
	 * Read-only; authenticated. The grounds are a static legal catalogue (WOO Art.
	 * 5.1/5.2) carrying no per-user data, so an authenticated read is sufficient.
	 *
	 * @return JSONResponse The (optionally filtered) grounds.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-weigeringsgronden-refusal-grounds
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 *
	 * @no-admin-idor-exempt Returns the WOO Art. 5.1/5.2 refusal-grounds catalogue: dossiq's
	 *   list, or the vendored snapshot of it (`Service\Disclosure\RefusalGrounds`) — published
	 *   Dutch statute, the same rows for every caller. The only parameter is a `search`
	 *   substring filter over that list, so there is no caller-supplied object id and
	 *   nothing to scope. Verifiable by reading `WooService::getWeigeringsgronden()`.
	 */
	public function weigeringsgronden(): JSONResponse {
		if ($this->caller->user() === null) {
			return new JSONResponse(data: ['error' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$search = $this->request->getParam('search', null);
		if ($search !== null) {
			$search = (string)$search;
		}

		$grounds = $this->wooService->getWeigeringsgronden(search: $search);
		return new JSONResponse(['results' => $grounds, 'total' => count($grounds)]);
	}//end weigeringsgronden()

	/**
	 * Return the Woo information categories a publication can be filed under.
	 *
	 * Read-only; authenticated. Each row carries the code `wooCategory` stores, the
	 * Dutch and English name, the waardelijst URI it publishes under, and whether it
	 * is a waardelijst member or a category this instance added as data. An operator
	 * who adds one gets it here without a code change (REQ-WIC-001).
	 *
	 * @return JSONResponse The categories and their count.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-editor-is-offered-the-17-categories-req-wpc-003
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-categories-that-do-not-apply-are-hidden-and-their-sitemap-stays-valid-req-wvl-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 *
	 * @no-admin-idor-exempt Returns the information categories, the same rows for
	 *   every caller: a controlled vocabulary plus this instance's own additions,
	 *   which are public configuration. The endpoint takes no parameter, so there is
	 *   no object id to scope.
	 */
	public function categories(): JSONResponse {
		if ($this->caller->user() === null) {
			return new JSONResponse(data: ['error' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$rows = [];
		foreach ($this->categories->all() as $code => $category) {
			if (($category['hidden'] ?? false) !== true) {
				$rows[] = $this->categoryRow(code: $code, category: $category);
			}
		}

		return new JSONResponse(['results' => $rows, 'total' => count($rows)]);
	}//end categories()

	/**
	 * One information category as the list shows it, with its label in the user's language.
	 *
	 * @param int|string $code The category code.
	 * @param array<string, mixed> $category The category.
	 *
	 * @return array<string, mixed>
	 */
	private function categoryRow(int|string $code, array $category): array {
		return [
			'code' => $code,
			'nl' => $category['label'],
			'en' => $category['labelEn'],
			'label' => $this->l10n->t($category['labelEn']),
			'uri' => $category['tooiUri'],
			'mapsTo' => $category['mapsTo'],
			'origin' => $category['origin'],
			'sitemap' => $category['sitemapFile'],
		];
	}//end categoryRow()

	/**
	 * Create a WOO disclosure batch and provision its Deck board + cards.
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default). Acts on the
	 * consumed OpenRegister ObjectService + deck leaf; the admin gate is the guard.
	 *
	 * @return JSONResponse The created batch (incl. deck board reference).
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-api-endpoints
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[NoAdminRequired]
	public function createBatch(): JSONResponse {
		$refusal = $this->requireCapability(verb: 'processWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			return $this->createdBatch();
		} catch (\DomainException $e) {
			// REQ-CVS-004: a Woo request that already has an open batch gets no second one,
			// and a case reference no Woo request carries opens none.
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}//end try

	}//end createBatch()

	/**
	 * Create the batch the request names: its case reference, its documents and its board.
	 *
	 * @return JSONResponse The created batch (201), or 400 without a case reference.
	 *
	 * @throws \DomainException When the case already has an open batch, or no Woo request carries it.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function createdBatch(): JSONResponse {
		$caseReference = (string)$this->request->getParam('caseReference', '');
		$boardId = $this->boardIdParam();
		if ($caseReference === '') {
			return new JSONResponse(data: ['error' => $this->l10n->t('caseReference is required')], statusCode: Http::STATUS_BAD_REQUEST);
		}

		$batch = $this->wooService->createBatch(
			caseReference: $caseReference,
			documents: $this->batchDocuments(caseReference: $caseReference),
			boardId: $boardId
		);
		return new JSONResponse($batch, Http::STATUS_CREATED);
	}//end createdBatch()

	/**
	 * The documents a new batch starts with: those the request lists, else the
	 * documents delivered for the case (REQ-CVS-004: Add on the Woo batches page
	 * sends only the case reference).
	 *
	 * @param string $caseReference The case reference.
	 *
	 * @return array<int, mixed> The documents.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function batchDocuments(string $caseReference): array {
		$documents = (array)$this->request->getParam('documents', []);
		if ($documents === [] && $this->caseDocuments !== null) {
			return $this->caseDocuments->forCase(caseReference: $caseReference);
		}

		return $documents;
	}//end batchDocuments()

	/**
	 * The posted board id as a number, or null when none is posted.
	 *
	 * @return int|null
	 */
	private function boardIdParam(): ?int {
		$boardId = $this->request->getParam('boardId', null);
		if ($boardId === null) {
			return null;
		}

		return (int)$boardId;
	}//end boardIdParam()

	/**
	 * Get a WOO batch with its derived per-status document summary (progress).
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default).
	 *
	 * @param string $batchId The batch object uuid.
	 *
	 * @return JSONResponse The batch with documentSummary.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-api-endpoints
	 */
	#[NoAdminRequired]
	public function getBatch(string $batchId): JSONResponse {
		$refusal = $this->requireCapability(verb: 'processWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			return new JSONResponse($this->wooService->getBatch($batchId));
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_NOT_FOUND);
		}

	}//end getBatch()

	/**
	 * Update a document assessment and move its linked Deck card via the leaf.
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default). Acts on an
	 * arbitrary assessment id through the consumed ObjectService; the admin gate is
	 * the guard. Weigeringsgronden are required for a "niet_openbaar" assessment
	 * (enforced in the service).
	 *
	 * @param string $batchId The batch uuid (path scoping).
	 * @param string $docId The document-assessment object uuid.
	 *
	 * @return JSONResponse The updated assessment.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-api-endpoints
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	#[NoAdminRequired]
	public function updateAssessment(string $batchId, string $docId): JSONResponse {
		$refusal = $this->requireCapability(verb: 'processWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$assessment = (string)$this->request->getParam('assessment', '');
			$grounds = (array)$this->request->getParam('weigeringsgronden', []);
			$result = $this->wooService->updateAssessment(assessmentId: $docId, assessment: $assessment, weigeringsgronden: $grounds, batchId: $batchId);
			return new JSONResponse($result);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

	}//end updateAssessment()

	/**
	 * Record that the officer checked the redacted version of a partly public document.
	 *
	 * Admin-only, the same right as updateAssessment(). Answers 409 with the
	 * reason when the redaction is not mechanically verified or its file
	 * changed, and stores nothing then.
	 *
	 * @param string $batchId The batch uuid.
	 * @param string $docId The document-assessment object uuid.
	 *
	 * @return JSONResponse The updated assessment, or the refusal.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function verifyRedaction(string $batchId, string $docId): JSONResponse {
		try {
			return new JSONResponse($this->wooService->verifyRedaction(batchId: $batchId, assessmentId: $docId));
		} catch (\DomainException $e) {
			// A RedactionNotVerifiableException: the redaction is in no state to be verified.
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

	}//end verifyRedaction()

	/**
	 * Record that the officer checked a redacted document, named by the document alone.
	 *
	 * The batch is the one that lists the document; refusals answer as verifyRedaction().
	 *
	 * @param string $docId The document-assessment object uuid.
	 *
	 * @return JSONResponse The updated assessment, or the refusal.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/declarative-pages-own-gap/specs/woo-transparency/spec.md
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function verifyDocumentRedaction(string $docId): JSONResponse {
		try {
			return new JSONResponse($this->wooService->verifyRedactionOfDocument(assessmentId: $docId));
		} catch (\DomainException $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

	}//end verifyDocumentRedaction()

	/**
	 * Mark a batch ready for review (only when all documents are assessed).
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default). This opens
	 * the approval gate; the ready_for_review → published transition itself is
	 * gated by the configured OpenRegister approval-workflow chain (ADR-022).
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return JSONResponse The updated batch.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 */
	#[NoAdminRequired]
	public function markReadyForReview(string $batchId): JSONResponse {
		$refusal = $this->requireCapability(verb: 'processWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			return new JSONResponse($this->wooService->markReadyForReview($batchId));
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

	}//end markReadyForReview()

	/**
	 * The inventory list as the download the request's `format` names: csv (default), pdf or html.
	 *
	 * @param string $batchId The batch uuid.
	 * @param array  $rows    The rows of the list.
	 *
	 * @return DataDownloadResponse The download.
	 */
	private function inventarislijstDownload(string $batchId, array $rows): DataDownloadResponse {
		$format = (string)$this->request->getParam('format', 'csv');
		if ($format === 'pdf') {
			$pdf = $this->wooService->getInventarislijst()->renderInventarislijstPdf($batchId, $rows);
			return new DataDownloadResponse($pdf, 'inventarislijst.pdf', 'application/pdf');
		}

		if ($format === 'html') {
			$html = $this->wooService->getInventarislijst()->renderInventarislijstHtml($batchId, $rows);
			return new DataDownloadResponse($html, 'inventarislijst.html', 'text/html');
		}

		$csv = $this->wooService->getInventarislijst()->renderInventarislijstCsv($rows);
		return new DataDownloadResponse($csv, 'inventarislijst.csv', 'text/csv');
	}//end inventarislijstDownload()

	/**
	 * Generate the inventarislijst for a batch and return it as a download.
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default). A read-only
	 * GET reached through a plain link, so it carries no CSRF token. CSV (UTF-8
	 * with BOM) by default; `format=pdf` returns PDF/A and `format=html` its source.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return DataDownloadResponse|JSONResponse The download, or an error.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	#[NoAdminRequired]
	public function inventarislijst(string $batchId): DataDownloadResponse|JSONResponse {
		$refusal = $this->requireCapability(verb: 'processWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$rows = $this->wooService->getInventarislijst()->buildInventarislijst($batchId);
			return $this->inventarislijstDownload(batchId: $batchId, rows: $rows);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

	}//end inventarislijst()

	/**
	 * Generate and store the inventarislijst of a batch (POST).
	 *
	 * The list is stored on the batch; rows that changed since the last list become
	 * a new version, and the earlier one stays in the batch's version history. The
	 * response names the version and the download links.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return JSONResponse The stored list's version, counts and download links, or an error.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-api-endpoints
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	#[NoAdminRequired]
	public function generateInventarislijst(string $batchId): JSONResponse {
		$refusal = $this->requireCapability(verb: 'processWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$stored = $this->wooService->getInventarislijst()->storeInventarislijst($batchId);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return $this->storedInventarislijstAnswer(batchId: $batchId, stored: $stored);
	}//end generateInventarislijst()

	/**
	 * The 201 answer that names a stored inventory list's version, counts and download links.
	 *
	 * @param string               $batchId The batch uuid.
	 * @param array<string, mixed> $stored  The stored list's record.
	 *
	 * @return JSONResponse The version, counts and download links.
	 */
	private function storedInventarislijstAnswer(string $batchId, array $stored): JSONResponse {
		$download = '/index.php/apps/opencatalogi/api/woo/batches/' . rawurlencode($batchId) . '/inventarislijst';

		return new JSONResponse(
			data: [
				'version' => (int)($stored['version'] ?? 0),
				'generatedAt' => (string)($stored['generatedAt'] ?? ''),
				'documentCount' => (int)($stored['documentCount'] ?? 0),
				'download' => [
					'csv' => $download,
					'pdf' => $download . '?format=pdf',
				],
			],
			statusCode: Http::STATUS_CREATED
		);
	}//end storedInventarislijstAnswer()

	/**
	 * Publish a completed WOO batch to a public reading room.
	 *
	 * Admin-only (no @NoAdminRequired → NC SecurityMiddleware default). The batch
	 * must be in "ready_for_review" (i.e. have passed the approval-workflow gate);
	 * the service rejects otherwise. Only openbaar + deels_openbaar documents are
	 * published; the response includes the public reading-room URL.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return JSONResponse The publication + the public reading-room URL.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-reading-room-publication
	 */
	#[NoAdminRequired]
	public function publishBatch(string $batchId): JSONResponse {
		$refusal = $this->requireCapability(verb: 'publishWooBatch');
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			return new JSONResponse($this->wooService->publishBatch($batchId));
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

	}//end publishBatch()
}//end class
