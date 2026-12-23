<?php

/**
 * OpenCatalogi Embargo Lift Controller.
 *
 * `POST /api/publications/{id}/lift-embargo`: a user in a lift group publishes a
 * publication under embargo before its date, with a reason, and the lift is logged.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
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
 * @spec openspec/changes/publication-schedule-guards/specs/publications/spec.md#requirement-lifting-an-embargo-takes-a-named-right-and-a-reason-and-is-logged-req-psg-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Service\Publication\PublishRefusedException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Throwable;

/**
 * Lifts the embargo on one publication.
 *
 * @spec openspec/changes/publication-schedule-guards/specs/publications/spec.md#requirement-lifting-an-embargo-takes-a-named-right-and-a-reason-and-is-logged-req-psg-002
 */
class EmbargoLiftController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest     $request     The request.
	 * @param IUserSession $userSession The lifting user.
	 * @param EmbargoLifts $lifts       Finds, checks the right, publishes and logs.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly EmbargoLifts $lifts,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Lift the embargo: publish at the given moment or now, with a reason, and log it.
	 *
	 * Refuses, in this order and before anything is written: no session (401), a publication the
	 * caller cannot read (404), a caller outside the lift groups or without the update right (403),
	 * no reason or an unreadable `publicationDate` (422).
	 *
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse `{publicationDate, previousPublicationDate}`; 500 `lift-not-logged` when the
	 *                      publication was published but the audit entry could not be written.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.1
	 */
	#[NoAdminRequired]
	public function lift(string $id): JSONResponse {
		$caller = $this->userSession->getUser();
		if ($caller === null) {
			return self::error(error: 'not-logged-in', status: Http::STATUS_UNAUTHORIZED);
		}

		$publication = $this->liftable(id: $id, caller: $caller);
		if ($publication instanceof JSONResponse) {
			return $publication;
		}

		return $this->liftWithReason(target: ['id' => $id, 'publication' => $publication], caller: $caller);
	}//end lift()

	/**
	 * The publication the caller may lift the embargo of, or the answer that refuses.
	 *
	 * @param string $id     The publication id.
	 * @param IUser  $caller The lifting user.
	 *
	 * @return object|JSONResponse The publication, or the 503, 404 or 403.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.1
	 */
	private function liftable(string $id, IUser $caller): object {
		try {
			$publication = $this->lifts->find(id: $id);
		} catch (Throwable $e) {
			return self::error(error: 'register-unavailable', status: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		if ($publication === null) {
			return self::error(error: 'not-found', status: Http::STATUS_NOT_FOUND);
		}

		if ($this->lifts->mayLift(publication: $publication, caller: $caller) === false) {
			return self::error(error: 'not-allowed-to-lift', status: Http::STATUS_FORBIDDEN);
		}

		return $publication;
	}//end liftable()

	/**
	 * Read the reason and the moment, then lift and log.
	 *
	 * @param array{id: string, publication: object} $target The publication id and the publication.
	 * @param IUser                                  $caller The lifting user.
	 *
	 * @return JSONResponse The outcome.
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function liftWithReason(array $target, IUser $caller): JSONResponse {
		$input = $this->liftInput();
		if ($input instanceof JSONResponse) {
			return $input;
		}

		$lifted = $this->attemptLift(target: $target, moment: $input['moment']);
		if ($lifted instanceof JSONResponse) {
			return $lifted;
		}

		return $this->loggedLift(lifted: $lifted, context: $this->liftContext(target: $target, input: $input + ['user' => $caller->getUID()]));
	}//end liftWithReason()

	/**
	 * What the audit entry of a lift records: who, why, and both publication dates.
	 *
	 * @param array{id: string, publication: object}                    $target The publication id and the publication.
	 * @param array{reason: string, moment: mixed, user: string}        $input  The request input and the lifting user.
	 *
	 * @return array<string, mixed> The log context.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function liftContext(array $target, array $input): array {
		return [
			'user' => $input['user'],
			'reason' => $input['reason'],
			'previousPublicationDate' => ($this->lifts->properties(publication: $target['publication'])['publicationDate'] ?? null),
			'publicationDate' => $input['moment'],
		];
	}//end liftContext()

	/**
	 * The reason and the new publication moment of the request, or the 422 that refuses them.
	 *
	 * @return array{reason: string, moment: mixed}|JSONResponse The input, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function liftInput(): array|JSONResponse {
		$reason = trim((string)$this->request->getParam('reason', ''));
		if ($reason === '') {
			return self::error(error: 'reason-missing', status: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		$moment = $this->lifts->moment(value: $this->request->getParam('publicationDate'));
		if ($moment === null) {
			return self::error(error: 'invalid-date', status: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return ['reason' => $reason, 'moment' => $moment];
	}//end liftInput()

	/**
	 * Lift the embargo, or answer why it was refused or not saved.
	 *
	 * @param array{id: string, publication: object} $target The publication id and the publication.
	 * @param mixed                                  $moment The new publication moment.
	 *
	 * @return mixed|JSONResponse The lifted publication, or the 422 or 400.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function attemptLift(array $target, mixed $moment): mixed {
		try {
			return $this->lifts->lift(id: $target['id'], publication: $target['publication'], moment: $moment);
		} catch (PublishRefusedException $e) {
			return new JSONResponse(data: ['error' => 'transition-not-allowed', 'state' => $e->state], statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (Throwable $e) {
			return self::error(error: 'not-saved', status: Http::STATUS_BAD_REQUEST);
		}
	}//end attemptLift()

	/**
	 * Log the lift and answer the new and the previous publication date; a lift that cannot be logged answers 500.
	 *
	 * @param mixed                $lifted  The lifted publication.
	 * @param array<string, mixed> $context Who lifted it, why, and both dates.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function loggedLift($lifted, array $context): JSONResponse {
		$answer = ['publicationDate' => $context['publicationDate'], 'previousPublicationDate' => $context['previousPublicationDate']];
		try {
			$this->lifts->log(after: $lifted, context: $context);
		} catch (Throwable $e) {
			return new JSONResponse(data: ['error' => 'lift-not-logged'] + $answer, statusCode: Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse(data: $answer);
	}//end loggedLift()

	/**
	 * An error answer carrying only its code.
	 *
	 * @param string $error  The code.
	 * @param int    $status The HTTP status.
	 *
	 * @return JSONResponse
	 */
	private static function error(string $error, int $status): JSONResponse {
		return new JSONResponse(data: ['error' => $error], statusCode: $status);
	}//end error()
}//end class
