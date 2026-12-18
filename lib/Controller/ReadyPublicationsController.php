<?php

/**
 * Ready publications controller
 *
 * `GET /api/publications/ready`: the publications in state `approved` that the
 * signed-in caller may read, filterable by `since`, `caseReference` and
 * `sourceIdentifier` (publication-lifecycle-on-or REQ-PLC-005,
 * publication-relations-place-and-source-ids REQ-PRS-003). Authenticated only.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\OpenCatalogi\Service\Publication\ReadyPublicationsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Lists the publications ready to publish.
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
 */
class ReadyPublicationsController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param string                   $appName     The app name.
	 * @param IRequest                 $request     The request.
	 * @param ReadyPublicationsService $ready       The approved publications the caller may read.
	 * @param IUserSession             $userSession The signed-in caller.
	 * @param IL10N                    $l10n        Translations.
	 * @param LoggerInterface          $logger      Records a failed read.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly ReadyPublicationsService $ready,
		private readonly IUserSession $userSession,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * `{results: [{id, title, catalog, caseReference, approvedAt, updated}], total, since}`; 401 without a session.
	 *
	 * `sourceIdentifier=<system>:<identifier>` matches an entry of
	 * `sourceIdentifiers`, public or not; a value that is not of that form is a 400.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
	 * @spec openspec/changes/publication-relations-place-and-source-ids/tasks.md#task-2.3
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 *
	 * @no-admin-idor-exempt Takes no object id: the list is read through OpenRegister's object
	 *   service with RBAC on (ReadyPublicationsService::ready()), so each caller sees only the
	 *   publications its own read rights reach.
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(
				data: ['error' => $this->l10n->t('Sign in to list the publications ready to publish.')],
				statusCode: Http::STATUS_UNAUTHORIZED
			);
		}

		$sinceParam = $this->param(key: 'since');
		$since      = self::moment(value: $sinceParam);
		if ($sinceParam !== '' && $since === null) {
			return new JSONResponse(data: ['error' => $this->l10n->t('Give since as an ISO 8601 date and time.')], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return $this->readyAnswer(since: $since);
	}//end index()

	/**
	 * The ready list for the request's case reference and source identifier,
	 * or the 400 for a malformed source identifier, or the 503 when the list
	 * cannot be read.
	 *
	 * @param DateTimeImmutable|null $since Only publications approved since then; null for all.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-caller-lists-exactly-the-publications-ready-to-publish-req-plc-005
	 */
	private function readyAnswer(?DateTimeImmutable $since): JSONResponse {
		$caseReference    = $this->param(key: 'caseReference');
		$source           = $this->param(key: 'sourceIdentifier');
		try {
			return new JSONResponse(data: $this->ready->ready(since: $since, caseReference: $caseReference, sourceIdentifier: $source));
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(data: ['error' => $this->l10n->t('Give sourceIdentifier as <system>:<identifier>.')], statusCode: 400);
		} catch (\Throwable $e) {
			$this->logger->error('[ReadyPublicationsController] Listing the ready publications failed', ['exception' => $e]);
			return new JSONResponse(
				data: ['error' => $this->l10n->t('The publications ready to publish could not be listed.')],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		}
	}//end readyAnswer()

	/**
	 * A request parameter as a trimmed string, empty when absent.
	 *
	 * @param string $key The parameter.
	 *
	 * @return string The trimmed value.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function param(string $key): string {
		return trim((string)$this->request->getParam($key, ''));
	}//end param()

	/**
	 * The `since` moment, or null when it is empty or not an ISO 8601 date-time.
	 *
	 * @param string $value The parameter.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function moment(string $value): ?DateTimeImmutable {
		if ($value === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (\Exception $e) {
			return null;
		}
	}//end moment()
}//end class
