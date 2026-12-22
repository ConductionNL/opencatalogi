<?php

/**
 * OpenCatalogi Publication Rules Controller.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin side of active publication: the rules that decide what publishes
 * and what an anonymous reader may read of it, the preview that shows both
 * halves before a rule is saved, the walked process around a publication, and
 * the zienswijze round.
 *
 * Depublication with its acknowledgements is DepublicationController, and what
 * is published outward (the collections, the official notice and the
 * verifiable stamp) is PublicationDisclosureController. Both moved out on
 * 2026-09-19 and this paragraph names them, because a docblock that still
 * advertises a surface is what stops the next person looking for it.
 *
 * The obligation overview is not here: it is ObligationController
 * (`GET /api/obligations`), which asks every registered source through
 * ObligationReadService. The harvest intake is not a source yet; it waits on
 * `harvest-feed-intake`.
 *
 * Every write here is admin-gated. The two public surfaces of this change live
 * in InspectionController (the inspection link) and in the public search
 * handler below, and both run the anonymous permission set at the read.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Service\Publication\UnreadableRuleException;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The admin surfaces of active publication, and the public search over it.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md
 */
class PublicationRulesController extends Controller {
	use AnswersCrossOriginRequests;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IAppConfig $config App configuration.
	 * @param IL10N $l10n Localisation.
	 * @param IUserSession $userSession The current session.
	 * @param PublicationRuleChecks $rules The rule evaluator and the decision type validation.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IAppConfig $config,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly PublicationRuleChecks $rules,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Answer a CORS preflight.
	 *
	 * @return Response The preflight response.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/cross-origin-api-access/spec.md#requirement-answer-cors-preflight-requests-on-public-api-controllers-cor-001
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		return $this->readWritePreflight();
	}//end preflightedCors()

	/**
	 * The preview of the rule on the sample, or the 400 answer when the rule is unreadable.
	 *
	 * @param array<array-key, mixed> $rule   The rule to preview.
	 * @param array<array-key, mixed> $sample The sample record.
	 *
	 * @return JSONResponse The preview, or the refusal.
	 */
	private function previewed(array $rule, array $sample): JSONResponse {
		try {
			$preview = $this->rules->preview(rule: $rule, sample: $sample);
		} catch (UnreadableRuleException $e) {
			return new JSONResponse(
				data: ['error' => 'unreadable-rule', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return new JSONResponse($preview);
	}//end previewed()

	/**
	 * Preview a rule before it is saved.
	 *
	 * The preview answers both halves: which records the rule would publish,
	 * and which properties it would expose. A rule that is too wide is the risk
	 * this exists for, and a preview that only counted records would not show
	 * it.
	 *
	 * @return JSONResponse The preview.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-a-record-type-is-readable-without-an-account-with-the-visible-parts-chosen-req-pin-101
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function previewRule(): JSONResponse {
		$rule = $this->request->getParam('rule', []);
		$sample = $this->request->getParam('sample', []);

		if (is_array($rule) === false || $rule === []) {
			return new JSONResponse(
				data: ['error' => 'missing-rule', 'message' => $this->l10n->t('Send the rule to preview.')],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		if (is_array($sample) === false) {
			$sample = [];
		}

		return $this->previewed(rule: $rule, sample: $sample);
	}//end previewRule()

	/**
	 * Validate a decision against its type before it is published.
	 *
	 * The refusal travels back to the case app as a refusal to publish, with
	 * the reason, so the caller learns what is missing rather than that
	 * something went wrong.
	 *
	 * @return JSONResponse The validation, or the refusal with its reasons.
	 *
	 * @NoAdminRequired
	 *
	 * @no-admin-idor-exempt the decision and its type arrive in the request body
	 * and are validated as given. Nothing is looked up by identifier, nothing is
	 * stored, and an unauthenticated caller is refused above, so there is no
	 * object reference to substitute.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-the-type-declares-publication-and-the-decision-types-rules-are-validated-req-pin-102
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function validateDecision(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['error' => 'not-logged-in'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$decision = $this->request->getParam('decision', []);
		$decisionType = $this->request->getParam('decisionType', []);

		if (is_array($decision) === false || is_array($decisionType) === false || $decisionType === []) {
			return new JSONResponse(
				data: ['error' => 'missing-parameters', 'message' => $this->l10n->t('Send the decision and its type.')],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return self::validationAnswer(validation: $this->rules->validateDecision(decision: $decision, decisionType: $decisionType));
	}//end validateDecision()

	/**
	 * The validation as an answer: 422 with the reasons when the decision is not publishable, else the validation.
	 *
	 * @param array<string, mixed> $validation The rules' validation.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function validationAnswer(array $validation): JSONResponse {
		if ($validation['publishable'] === false) {
			return new JSONResponse(
				data: ['error' => 'not-publishable', 'reasons' => $validation['reasons']],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		return new JSONResponse($validation);
	}//end validationAnswer()

	/**
	 * Search published information in plain words, without an account.
	 *
	 * The search runs over the anonymous projections, never over the records,
	 * so a word that occurs only in a withheld property cannot return the
	 * record. Every result names the dossier the document belongs to.
	 *
	 * Without posted `records` the search reads the stored records of every
	 * configured published collection, under that collection's conditions and
	 * anonymous set. Posted records and rules are searched as before.
	 *
	 * @return JSONResponse The results.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @no-admin-idor-exempt Takes no object id. It searches the anonymous projections of the configured published
	 *                       collections under their own conditions, or the records the caller posts; no record is
	 *                       looked up by a reference the caller supplies.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-the-public-searches-published-information-in-plain-words-req-pin-111
	 */
	#[AnonRateLimit(limit: 60, period: 60)]
	public function publicSearch(): JSONResponse {
		$records = $this->request->getParam('records', null);
		$rules = $this->request->getParam('rules', []);
		$terms = (string)$this->request->getParam('q', '');

		if (is_array($records ?? []) === false || is_array($rules) === false) {
			return new JSONResponse(data: ['error' => 'missing-parameters'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		try {
			$results = $this->rules->search(query: ['records' => $records, 'rules' => $rules, 'terms' => $terms]);
		} catch (UnreadableRuleException $e) {
			return $this->unreadableRule(e: $e);
		}

		return $this->searchAnswer(results: $results);
	}//end publicSearch()

	/**
	 * The refusal for a rule this app cannot evaluate.
	 *
	 * Answering the empty set would read as "nothing published matches", which is a claim nobody checked.
	 *
	 * @param UnreadableRuleException $e The refusal.
	 *
	 * @return JSONResponse The 503 answer.
	 */
	private function unreadableRule(UnreadableRuleException $e): JSONResponse {
		return new JSONResponse(
			data: ['error' => 'unreadable-rule', 'message' => $e->getMessage()],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end unreadableRule()

	/**
	 * The answer for a search, open to the allowed origins.
	 *
	 * @param array $results The matching records.
	 *
	 * @return JSONResponse The answer.
	 */
	private function searchAnswer(array $results): JSONResponse {
		$response = new JSONResponse(['results' => $results, 'total' => count($results)]);
		$this->addAllowedOriginHeaders(response: $response);

		return $response;
	}//end searchAnswer()
}//end class
