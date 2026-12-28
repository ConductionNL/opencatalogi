<?php

/**
 * OpenCatalogi publish move.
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
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Service\Publication\PublishRefusedException;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Publish now, or publish again after a withdrawal, once the guards allow it.
 *
 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
 */
final class PublishMove {
	use ReadsOpenRegisterResults;

	/**
	 * Constructor.
	 *
	 * @param PublicationTransitions $registers The state per move and the withdrawals.
	 * @param PublishTransition $publisher Runs the lifecycle transition that publishes (REQ-PLC-003), says whether an embargo
	 *                                     holds (REQ-PSG-001) and counts the documents (REQ-PSG-004).
	 * @param PublicationGuard $guard Saves the publication, and the refusals.
	 * @param IRequest $request The request, for the confirmation and the reason.
	 */
	public function __construct(
		private readonly PublicationTransitions $registers,
		private readonly PublishTransition $publisher,
		private readonly PublicationGuard $guard,
		private readonly IRequest $request,
	) {
	}//end __construct()

	/**
	 * Publish now and answer the new state, or answer why it was refused.
	 *
	 * @param string               $id         The publication id.
	 * @param array<string, mixed> $properties The publication as stored, with its `@self`.
	 *
	 * @return JSONResponse The `public` state, or the refusal.
	 */
	private function publishedOrRefused(string $id, array $properties): JSONResponse {
		try {
			$this->publishNow(id: $id, properties: $properties);
		} catch (PublishRefusedException $e) {
			return $this->transitionRefused(state: $e->state);
		} catch (\Throwable $e) {
			return $this->guard->answers()->refused(e: $e);
		}

		return new JSONResponse(['state' => PublicationStateServiceInterface::STATE_PUBLIC]);
	}//end publishedOrRefused()

	/**
	 * Publish a publication the caller may publish.
	 *
	 * @param string $id          The publication id.
	 * @param object $publication The publication as loaded.
	 *
	 * @return JSONResponse `{state: public}`, 409 when it is already public or archived,
	 *                      423 `embargo-holds` while its publication date lies ahead and the caller may not lift the embargo,
	 *                      409 `no-documents` when it carries no file or reference and the call does not carry `confirmNoDocuments: true`.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.2
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.1
	 */
	public function publish(string $id, object $publication): JSONResponse {
		$properties = $this->asArray(object: $publication);
		$state = $this->registers->states()->stateOf(publication: $properties);
		if ($state === PublicationStateServiceInterface::STATE_PUBLIC || $state === PublicationStateServiceInterface::STATE_ARCHIVED) {
			return $this->guard->answers()->conflict(state: $state);
		}

		$guard = ($this->embargoHolds(properties: $properties)
			?? $this->noDocuments(id: $id, publication: $publication)
			?? $this->unfreezeWithdrawn(state: $state, properties: $properties));
		if ($guard !== null) {
			return $guard;
		}

		return $this->publishedOrRefused(id: $id, properties: $properties);
	}//end publish()

	/**
	 * Publish again lifts the freeze the withdrawal set (decision 25 Nov 2026), audited in
	 * OpenRegister with the editor and the reason; null when it may go ahead.
	 *
	 * @param string               $state      The publication's state.
	 * @param array<string, mixed> $properties The publication as stored, with its `@self`.
	 *
	 * @return JSONResponse|null 409 `frozen` with the reason when the freeze stays; null when not frozen or lifted.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
	 */
	private function unfreezeWithdrawn(string $state, array $properties): ?JSONResponse {
		if ($state !== PublicationStateServiceInterface::STATE_WITHDRAWN || empty($properties['@self']['frozen']) === true) {
			return null;
		}

		$answer = $this->registers->depublisher()->liftWithdrawalFreeze(publication: $properties, reason: $this->republishReason());
		if ($answer['unfrozen'] === true) {
			return null;
		}

		return new JSONResponse(data: ['error' => 'frozen', 'detail' => $answer['unfrozenError'] ?? ''], statusCode: Http::STATUS_CONFLICT);
	}//end unfreezeWithdrawn()

	/**
	 * The reason the request gives for publishing again, or `Published again` when it gives none.
	 *
	 * @return string
	 */
	private function republishReason(): string {
		$reason = trim((string)$this->request->getParam('reason', ''));
		if ($reason === '') {
			return 'Published again';
		}

		return $reason;
	}//end republishReason()

	/**
	 * Publish now: a stored `published` publication (scheduled or withdrawn) gets today's date; any other runs
	 * the publish transition with that date in the same call, so a refused move writes no date (REQ-PLC-003).
	 *
	 * @param string               $id         The publication id.
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return void
	 *
	 * @throws PublishRefusedException When the lifecycle allows no publish from the stored state.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-publication-is-public-only-in-the-published-state-and-every-publish-path-moves-the-lifecycle-req-plc-003
	 * @SuppressWarnings(PHPMD.StaticAccess) PublishTransition::storedState() is a pure state helper.
	 */
	private function publishNow(string $id, array $properties): void {
		$record = $this->registers->states()->publishedRecord(publication: $properties);
		$stored = PublishTransition::storedState(stored: (string)($properties['status'] ?? ''));
		if ($stored === 'published') {
			$this->guard->save(id: $id, record: $record);
			return;
		}

		$this->publisher->publish(id: $id, stored: $stored, publicationDate: (string)$record['publicationDate']);
	}//end publishNow()

	/**
	 * The 423 for a publish now that would release a publication under embargo early, or null when it may go ahead.
	 *
	 * Publish now stores today's date; the guard judges that write against the stored date
	 * with the caller's lift right, so the answer names the embargo before anything is saved.
	 *
	 * @param array<string, mixed> $properties The publication's stored properties.
	 *
	 * @return JSONResponse|null 423 with `error: embargo-holds`, the property and `embargoUntil`; null when allowed.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.2
	 */
	private function embargoHolds(array $properties): ?JSONResponse {
		$veto = $this->publisher->embargoVeto(
			stored: $properties,
			record: $this->registers->states()->publishedRecord(publication: $properties),
			caller: $this->guard->session()->getUser()
		);
		if ($veto === null) {
			return null;
		}

		return new JSONResponse(
			data: ['error' => $veto['code'], 'property' => $veto['property'], 'embargoUntil' => $veto['embargoUntil']],
			statusCode: Http::STATUS_LOCKED
		);
	}//end embargoHolds()

	/**
	 * The 409 for a publish now of a publication with no documents, unless the caller confirmed it.
	 *
	 * The count is the publication's files plus the document references pointing at it; a count
	 * that cannot be read is zero, so an unreadable record asks for the confirmation too.
	 *
	 * @param string $id          The publication id.
	 * @param object $publication The publication as loaded.
	 *
	 * @return JSONResponse|null 409 with `error: no-documents` and `documents: 0`; null when it may go ahead.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.1
	 */
	private function noDocuments(string $id, object $publication): ?JSONResponse {
		$confirmed = filter_var($this->request->getParam('confirmNoDocuments', false), FILTER_VALIDATE_BOOLEAN);
		if ($confirmed === true || $this->publisher->documentCount(id: $id, publication: $publication) > 0) {
			return null;
		}

		return new JSONResponse(data: ['error' => 'no-documents', 'documents' => 0], statusCode: Http::STATUS_CONFLICT);
	}//end noDocuments()

	/**
	 * The 422 for a publish the lifecycle does not allow, naming the transition and the state.
	 *
	 * @param string $state The stored state.
	 *
	 * @return JSONResponse 422.
	 */
	private function transitionRefused(string $state): JSONResponse {
		return new JSONResponse(
			data: ['error' => 'transition-not-allowed', 'action' => PublishTransition::PUBLISH, 'state' => $state],
			statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}//end transitionRefused()
}//end class
