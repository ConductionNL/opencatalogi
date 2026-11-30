<?php

/**
 * OpenCatalogi Publication State Controller.
 *
 * Publish now, withdraw with a reason, publish again, and withdraw one
 * document. Every write loads the publication by the id in the route, with
 * OpenRegister's RBAC on, and asks OpenRegister whether the caller may update
 * that object BEFORE anything is sent or saved.
 *
 * A withdrawal takes the publication down first and writes the letters to the
 * channels after, so a mistake is off the public API at once even when a
 * channel cannot be reached.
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
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDown;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRefused;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest;
use OCA\OpenCatalogi\Service\Publication\PublishRight;
use OCA\OpenCatalogi\Service\Publication\PublishRefusedException;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\Publication\SourceAbsence;
use OCA\OpenCatalogi\Service\Publication\WithdrawalReason;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The publication's visibility, and the three moves an editor makes on it.
 *
 * @SuppressWarnings(PHPMD.TooManyMethods) Each move is split into short private steps to stay under the unit size and complexity limits.
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */
class PublicationStateController extends Controller {
	use ReadsOpenRegisterResults;
	use ResolvesRegisterConfiguration;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IL10N $l10n Localisation.
	 * @param IUserSession $userSession The current session.
	 * @param PublicationRightsInterface $rights The update right on one publication, and the publish right.
	 * @param PublicationTransitions $registers The state per move, the withdrawals, a file's withdrawal, and the register pairs and ObjectService.
	 * @param PublishTransition $publisher Runs the lifecycle transition that publishes (REQ-PLC-003), says whether an embargo
	 *                                     holds (REQ-PSG-001) and counts the documents (REQ-PSG-004).
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly PublicationRightsInterface $rights,
		private readonly PublicationTransitions $registers,
		private readonly PublishTransition $publisher,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Whether the publication is a draft, scheduled, public, withdrawn or archived.
	 *
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse `{state, canPublish, canLiftEmbargo}`, plus `sourceAbsence` when its source no
	 *                      longer carries it, `archiveHotspot` (the subject's title) when an archive
	 *                      hotspot keeps it, and `documents` for a publisher before publishing; 404 when the caller cannot read it.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-the-server-tells-the-page-whether-a-publication-is-public-req-ppw-001
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-screen-offers-publish-actions-only-to-publishers-req-opr-002
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.2
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.2
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.2
	 */
	#[NoAdminRequired]
	public function visibility(string $id): JSONResponse {
		$denied = $this->requireUser();
		if ($denied !== null) {
			return $denied;
		}

		try {
			$publication = $this->load(id: $id);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		if ($publication === null) {
			return $this->notFound();
		}

		return new JSONResponse($this->visibilityAnswer(id: $id, publication: $publication));
	}//end visibility()

	/**
	 * The visibility answer of a publication the caller can read.
	 *
	 * @param string $id          The publication id.
	 * @param mixed  $publication The publication.
	 *
	 * @return array<string, mixed> `{state, canPublish, unlisted, canUpdate, canLiftEmbargo}` and the readers, plus
	 *                              `sourceAbsence`, `documents` and `archiveHotspot` where they apply.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function visibilityAnswer(string $id, mixed $publication): array {
		$properties = $this->asArray(object: $publication);

		$answer = array_merge(
			[
				'state' => $this->registers->stateOf(publication: $properties),
				'canPublish' => $this->rights->mayPublish(),
				'unlisted' => ($properties['unlisted'] ?? false) === true,
				'canUpdate' => $this->rights->mayUpdate(publication: $publication),
				'canLiftEmbargo' => $this->mayLiftEmbargo(publication: $publication),
			],
			self::readers(properties: $properties)
		);

		// A harvested publication its source no longer carries is flagged for
		// the editor (capability-rows-close-gaps 2.8). Absent for every other one.
		$absence = (new SourceAbsence())->summary(publication: $properties);
		if ($absence !== null) {
			$answer['sourceAbsence'] = $absence;
		}

		// The documents a publish would carry, shown before the editor publishes (REQ-PSG-004).
		$documents = $this->documentsBeforePublish(id: $id, publication: $publication, answer: $answer);
		if ($documents !== null) {
			$answer['documents'] = $documents;
		}

		// Kept permanently under an archive-hotspot subject (theme-archive-hotspot 3.2).
		$hotspot = $this->registers->archiveHotspotOf(publication: $properties);
		if ($hotspot !== null) {
			$answer['archiveHotspot'] = $hotspot;
		}

		return $answer;
	}//end visibilityAnswer()

	/**
	 * The number of documents a publish would carry, for a publisher looking at a
	 * publication it can still publish (not public, not archived); null otherwise,
	 * so a reader's page costs no count (REQ-PSG-004).
	 *
	 * @param string               $id          The publication id.
	 * @param object               $publication The publication.
	 * @param array<string, mixed> $answer      The visibility answer so far.
	 *
	 * @return int|null The count; an unreadable part counts as zero.
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.2
	 */
	private function documentsBeforePublish(string $id, object $publication, array $answer): ?int {
		if ($answer['canPublish'] !== true) {
			return null;
		}

		if (in_array($answer['state'], [PublicationStateServiceInterface::STATE_PUBLIC, PublicationStateServiceInterface::STATE_ARCHIVED], true) === true) {
			return null;
		}

		return $this->publisher->documentCount(id: $id, publication: $publication);
	}//end documentsBeforePublish()

	/**
	 * Whether the caller may lift an embargo on this publication: in a lift group and
	 * holding the update right, the same two checks `POST lift-embargo` makes (REQ-PSG-002).
	 *
	 * @param object $publication The publication.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.2
	 */
	private function mayLiftEmbargo(object $publication): bool {
		if ($this->publisher->mayLiftEmbargo(caller: $this->userSession->getUser()) === false) {
			return false;
		}

		return $this->rights->mayUpdate(publication: $publication);
	}//end mayLiftEmbargo()

	/**
	 * Who can read the publication (publications-for-signed-in-readers, REQ-PSR-001);
	 * anything the schema does not know reads as its default.
	 *
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return array{audience: string, minimumAssurance: string}
	 */
	private static function readers(array $properties): array {
		$audience = 'public';
		if (($properties['audience'] ?? null) === 'signedIn') {
			$audience = 'signedIn';
		}

		$minimumAssurance = 'substantial';
		if (($properties['minimumAssurance'] ?? null) === 'high') {
			$minimumAssurance = 'high';
		}

		return ['audience' => $audience, 'minimumAssurance' => $minimumAssurance];
	}//end readers()

	/**
	 * Unlist a publication: it stays readable at its own link and leaves search, feeds and sitemaps (REQ-PLC-006).
	 *
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse `{unlisted: true}`, 403 without the update right.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-public-publication-can-be-unlisted-and-put-back-req-plc-006
	 */
	#[NoAdminRequired]
	public function unlist(string $id): JSONResponse {
		return $this->setUnlisted(id: $id, unlisted: true);
	}//end unlist()

	/**
	 * Put an unlisted publication back on every surface (REQ-PLC-006).
	 *
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse `{unlisted: false}`, 403 without the update right.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-public-publication-can-be-unlisted-and-put-back-req-plc-006
	 */
	#[NoAdminRequired]
	public function relist(string $id): JSONResponse {
		return $this->setUnlisted(id: $id, unlisted: false);
	}//end relist()

	/**
	 * Store the unlisted flag only: no depublication, no withdrawal sent.
	 *
	 * @param string $id       The publication id.
	 * @param bool   $unlisted The flag.
	 *
	 * @return JSONResponse The flag, or the refusal.
	 */
	private function setUnlisted(string $id, bool $unlisted): JSONResponse {
		[$publication, $refusal] = $this->guardWrite(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		$record = $this->asArray(object: $publication);
		unset($record['@self']);
		$record['unlisted'] = $unlisted;
		try {
			$this->save(id: $id, record: $record);
		} catch (\Throwable $e) {
			return $this->refused(e: $e);
		}

		return new JSONResponse(['unlisted' => $unlisted]);
	}//end setUnlisted()

	/**
	 * Publish now, or publish again after a withdrawal.
	 *
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse `{state: public}`, 403 without the update right or the publish right, 409 when it is already public or archived,
	 *                      423 `embargo-holds` while its publication date lies ahead and the caller may not lift the embargo,
	 *                      409 `no-documents` when it carries no file or reference and the call does not carry `confirmNoDocuments: true`.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-publish-endpoints-refuse-a-caller-without-the-right-req-opr-003
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.2
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.1
	 */
	#[NoAdminRequired]
	public function publish(string $id): JSONResponse {
		[$publication, $refusal] = $this->guardPublish(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		$properties = $this->asArray(object: $publication);
		$state = $this->registers->stateOf(publication: $properties);
		if ($state === PublicationStateServiceInterface::STATE_PUBLIC || $state === PublicationStateServiceInterface::STATE_ARCHIVED) {
			return $this->conflict(state: $state);
		}

		$guard = ($this->embargoHolds(properties: $properties)
			?? $this->noDocuments(id: $id, publication: $publication)
			?? $this->unfreezeWithdrawn(state: $state, properties: $properties));
		if ($guard !== null) {
			return $guard;
		}

		try {
			$this->publishNow(id: $id, properties: $properties);
		} catch (PublishRefusedException $e) {
			return $this->transitionRefused(state: $e->state);
		} catch (\Throwable $e) {
			return $this->refused(e: $e);
		}

		return new JSONResponse(['state' => PublicationStateServiceInterface::STATE_PUBLIC]);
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

		$reason = trim((string)$this->request->getParam('reason', ''));
		if ($reason === '') {
			$reason = 'Published again';
		}

		$answer = $this->registers->liftWithdrawalFreeze(publication: $properties, reason: $reason);
		if ($answer['unfrozen'] === true) {
			return null;
		}

		return new JSONResponse(data: ['error' => 'frozen', 'detail' => $answer['unfrozenError'] ?? ''], statusCode: Http::STATUS_CONFLICT);
	}//end unfreezeWithdrawn()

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
		$record = $this->registers->publishedRecord(publication: $properties);
		$stored = PublishTransition::storedState(stored: (string)($properties['status'] ?? ''));
		if ($stored === 'published') {
			$this->save(id: $id, record: $record);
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
			record: $this->registers->publishedRecord(publication: $properties),
			caller: $this->userSession->getUser()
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

	/**
	 * Withdraw the publication with a reason, and tell every channel it reached.
	 *
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse The stored depublication and the channels still outstanding, 403 without the publish right.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-publish-endpoints-refuse-a-caller-without-the-right-req-opr-003
	 */
	#[NoAdminRequired]
	public function withdraw(string $id): JSONResponse {
		[$publication, $refusal] = $this->guardPublish(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		if ($this->reason() === '') {
			return $this->reasonMissing();
		}

		return $this->withdrawWithReason(id: $id, properties: $this->asArray(object: $publication));
	}//end withdraw()

	/**
	 * Take a public or scheduled publication down, then tell every channel it reached.
	 *
	 * @param string $id The publication id.
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return JSONResponse The stored depublication, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-2.1
	 */
	private function withdrawWithReason(string $id, array $properties): JSONResponse {
		// What the public tombstone says, as the officer chose it (REQ-PWA-002): a
		// public reason that is not empty, and Show the title when it is a yes. A
		// no, or a choice the request does not send, keeps the schema's default.
		$tombstone = [
			'publicReason' => trim((string)$this->request->getParam('publicReason', '')),
			'tombstoneShowsTitle' => filter_var($this->request->getParam('tombstoneShowsTitle', false), FILTER_VALIDATE_BOOLEAN),
		];

		try {
			$answer = $this->takeDowns()->withdraw(
				request: new PublicationTakeDownRequest(
					id: $id,
					properties: $properties,
					why: new WithdrawalReason(reason: $this->reason(), actor: $this->actor(), tombstone: $tombstone)
				)
			);
		} catch (PublicationTakeDownRefused $e) {
			return $this->takeDownRefusal(e: $e);
		}

		return new JSONResponse($answer);

	}//end withdrawWithReason()

	/**
	 * The withdraw button's path, shared with the completion of an agent's withdrawal task.
	 *
	 * @return PublicationTakeDown The take-down over this controller's registers.
	 */
	private function takeDowns(): PublicationTakeDown {
		return new PublicationTakeDown(registers: $this->registers);
	}//end takeDowns()

	/**
	 * The answer for a withdrawal the take-down stopped: 409 for the state, the save refusal, or 503 when unstored.
	 *
	 * @param PublicationTakeDownRefused $e Why it stopped.
	 *
	 * @return JSONResponse The answer.
	 */
	private function takeDownRefusal(PublicationTakeDownRefused $e): JSONResponse {
		if ($e->reason === PublicationTakeDownRefused::WRONG_STATE) {
			return $this->conflict(state: $e->state);
		}

		if ($e->reason === PublicationTakeDownRefused::NOT_SAVED) {
			return $this->refused(e: ($e->getPrevious() ?? $e));
		}

		return $this->unstored();
	}//end takeDownRefusal()

	/**
	 * The withdrawal reason from the request, trimmed.
	 *
	 * @return string The reason, empty when none was given.
	 */
	private function reason(): string {
		return trim((string)$this->request->getParam('reason', ''));
	}//end reason()

	/**
	 * Withdraw one document of a publication with a reason.
	 *
	 * The file loses its public share through OpenRegister's file service, so
	 * it leaves the public API and the DiWoo sitemap; the rest of the
	 * publication stays public.
	 *
	 * @param string $id The publication id.
	 * @param string $fileId The file id.
	 *
	 * @return JSONResponse The stored depublication naming the document.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 */
	#[NoAdminRequired]
	public function withdrawFile(string $id, string $fileId): JSONResponse {
		[$publication, $refusal] = $this->guardWrite(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		$reason = $this->reason();
		$refusal = $this->fileWithdrawalRefusal(publication: $publication, reason: $reason);
		if ($refusal !== null) {
			return $refusal;
		}

		$notTakenDown = $this->takeFileDown(publication: $publication, fileId: (int)$fileId, reason: $reason);
		if ($notTakenDown !== null) {
			return $notTakenDown;
		}

		// One document comes down; the publication stays open (REQ-PWA-003).
		$depublication = $this->registers->depublishDocument(
			withdrawal: [
				'publication' => ['id' => $id],
				'reason' => $reason,
				'depublishedBy' => $this->actor(),
			]
		);
		$depublication['file'] = $fileId;

		// The withdrawn file is no longer shared: a complete publication is incomplete again (REQ-PTS-002).
		$this->registers->reevaluateCompleteness(id: $id);

		return $this->record(depublication: $depublication);
	}//end withdrawFile()

	/**
	 * Why a document of this publication may not be withdrawn now: 409 while its documents are frozen, 400 without a reason.
	 *
	 * @param mixed  $publication The publication.
	 * @param string $reason      The reason given.
	 *
	 * @return JSONResponse|null The refusal, or null when the withdrawal may go ahead.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function fileWithdrawalRefusal(mixed $publication, string $reason): ?JSONResponse {
		$frozen = $this->registers->documentWriteRefusal(publication: $publication);
		if ($frozen !== null) {
			return new JSONResponse(data: ['error' => 'frozen', 'message' => $frozen], statusCode: Http::STATUS_CONFLICT);
		}

		if ($reason === '') {
			return $this->reasonMissing();
		}

		return null;
	}//end fileWithdrawalRefusal()

	/**
	 * Take one file down: remove its share, then keep the withdrawal on the file.
	 *
	 * The share removal resolves the file on THIS publication, so it runs
	 * first: only a file it found has its window ended.
	 *
	 * @param mixed  $publication The publication.
	 * @param int    $fileId      The file id.
	 * @param string $reason      Why the file is withdrawn.
	 *
	 * @return JSONResponse|null Null when the file is down, else the 404 or 500 that says which step failed.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function takeFileDown(mixed $publication, int $fileId, string $reason): ?JSONResponse {
		$notWithdrawn = $this->registers->unpublishFile(publication: $publication, fileId: $fileId);
		if ($notWithdrawn !== null) {
			return new JSONResponse(
				data: ['error' => 'file-not-withdrawn', 'message' => $notWithdrawn],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return $this->keepWithdrawalOnFile(fileId: $fileId, reason: $reason);
	}//end takeFileDown()

	/**
	 * Keep a withdrawal on the file itself: its own window ends now, so no
	 * automatic path shares it again, and its labels name the reason and the
	 * editor (REQ-ATT-103, REQ-ATT-104).
	 *
	 * @param int    $fileId The file id.
	 * @param string $reason Why the file is withdrawn.
	 *
	 * @return JSONResponse|null Null when both are kept, else the 500 that says which failed.
	 *
	 * @spec openspec/changes/attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	private function keepWithdrawalOnFile(int $fileId, string $reason): ?JSONResponse {
		$windowNotEnded = $this->registers->endFileWindow(fileId: $fileId);
		if ($windowNotEnded !== null) {
			return $this->fileStepFailed(error: 'file-window-not-ended', message: $windowNotEnded);
		}

		$notRecorded = $this->registers->recordFileWithdrawal(fileId: $fileId, reason: $reason, editor: $this->actor());
		if ($notRecorded !== null) {
			return $this->fileStepFailed(error: 'file-withdrawal-not-recorded', message: $notRecorded);
		}

		return null;
	}//end keepWithdrawalOnFile()

	/**
	 * The 500 for a step on a file that failed after its share already changed.
	 *
	 * @param string $error   The machine-readable error.
	 * @param string $message Why the step failed.
	 *
	 * @return JSONResponse The 500.
	 */
	private function fileStepFailed(string $error, string $message): JSONResponse {
		return new JSONResponse(
			data: ['error' => $error, 'message' => $message],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end fileStepFailed()

	/**
	 * Put a withdrawn document of a publication back, on purpose, with a reason.
	 *
	 * Only this action reopens a withdrawn file (REQ-ATT-104): the file is
	 * shared again through OpenRegister's file service (which finds it on THIS
	 * publication or refuses), its own window's end is cleared and the reason
	 * and editor are recorded as a depublication record marked `republished`.
	 *
	 * @param string $id     The publication id.
	 * @param string $fileId The file id.
	 *
	 * @return JSONResponse The recorded republication, or the refusal.
	 *
	 * @spec openspec/changes/attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	#[NoAdminRequired]
	public function republishFile(string $id, string $fileId): JSONResponse {
		[$publication, $refusal] = $this->guardWrite(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		$reason = $this->reason();
		if ($reason === '') {
			return new JSONResponse(
				data: ['error' => 'reason-missing', 'message' => $this->l10n->t('Say why it is being put back.')],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		$notPutBack = $this->putFileBack(publication: $publication, fileId: (int)$fileId);
		if ($notPutBack !== null) {
			return $notPutBack;
		}

		return $this->recordRepublication(
			republication: [
				// The depublication schema holds the publication as its uuid string; an
				// array here was refused by validation, so every put-back answered 503.
				'publication' => $id,
				'file' => $fileId,
				'reason' => $reason,
				'depublishedBy' => $this->actor(),
				'depublishedAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('c'),
				'withdrawals' => [],
				'republished' => true,
			]
		);
	}//end republishFile()

	/**
	 * Put one file back: share it again on THIS publication, reopen its window and clear its withdrawal.
	 *
	 * @param mixed $publication The publication.
	 * @param int   $fileId      The file id.
	 *
	 * @return JSONResponse|null Null when the file is back, else the 404 or 500 that says which step failed.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function putFileBack(mixed $publication, int $fileId): ?JSONResponse {
		$notShared = $this->registers->publishFile(publication: $publication, fileId: $fileId);
		if ($notShared !== null) {
			return new JSONResponse(
				data: ['error' => 'file-not-republished', 'message' => $notShared],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		$windowNotOpen = $this->registers->reopenFileWindow(fileId: $fileId);
		if ($windowNotOpen !== null) {
			return $this->fileStepFailed(error: 'file-window-not-reopened', message: $windowNotOpen);
		}

		$notCleared = $this->registers->clearFileWithdrawal(fileId: $fileId);
		if ($notCleared !== null) {
			return $this->fileStepFailed(error: 'file-withdrawal-not-cleared', message: $notCleared);
		}

		return null;
	}//end putFileBack()

	/**
	 * Store a republication, past RBAC after guardWrite(), owned by the system.
	 *
	 * @param array<string, mixed> $republication The record.
	 *
	 * @return JSONResponse The stored record, or 503 when it could not be stored.
	 *
	 * @spec openspec/changes/attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	private function recordRepublication(array $republication): JSONResponse {
		try {
			$configuration = $this->resolveRegisterConfiguration(
				registerKey: 'publication_register',
				schemaKey: 'depublication_schema'
			);
			$saved = $this->registers->getObjectService()->saveObject(
				object: $republication,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: $configuration['register'],
							schema: $configuration['schema']
						),
					actor: new SaveActor(unowned: true)
				),
				_rbac: false
			);
		} catch (\Throwable $e) {
			return new JSONResponse(
				data: [
					'error' => 'republication-unstored',
					'message' => $this->l10n->t('It was put back, but the record of why could not be stored.'),
				],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		}

		return new JSONResponse(['republication' => $this->asArray(object: $saved)]);
	}//end recordRepublication()

	/**
	 * Load the publication for a write, or the answer that refuses it.
	 *
	 * Refuses a caller without a session (401), a publication the caller
	 * cannot read (404) and one the caller may not update (403), in that
	 * order and before anything is sent or saved.
	 *
	 * @param string $id The publication id.
	 *
	 * @return array{0: object|null, 1: JSONResponse|null} The publication, or the refusal.
	 */
	private function guardWrite(string $id): array {
		$denied = $this->requireUser();
		if ($denied !== null) {
			return [null, $denied];
		}

		try {
			$publication = $this->load(id: $id);
		} catch (\Throwable $e) {
			return [null, $this->registerConfigErrorResponse(e: $e)];
		}

		if ($publication === null) {
			return [null, $this->notFound()];
		}

		if ($this->rights->mayUpdate(publication: $publication) === false) {
			return [null, $this->forbidden()];
		}

		return [$publication, null];
	}//end guardWrite()

	/**
	 * Load the publication for publishing or withdrawing, or the answer that refuses it.
	 *
	 * Every refusal of guardWrite() first, then 403 naming the publishers group
	 * for a caller who may edit but not publish, before anything is sent or saved.
	 *
	 * @param string $id The publication id.
	 *
	 * @return array{0: object|null, 1: JSONResponse|null} The publication, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-publish-endpoints-refuse-a-caller-without-the-right-req-opr-003
	 */
	private function guardPublish(string $id): array {
		[$publication, $refusal] = $this->guardWrite(id: $id);
		if ($refusal !== null) {
			return [null, $refusal];
		}

		if ($this->rights->mayPublish() === false) {
			return [null, $this->notAPublisher()];
		}

		return [$publication, null];
	}//end guardPublish()

	/**
	 * Store the depublication and answer it with the outstanding channels.
	 *
	 * The depublication schema is writable by administrators only. Callers reach
	 * this only after guardWrite() found the publication and the update right
	 * on it, so the save skips RBAC and stores this one depublication. The system
	 * owns the record, so the editor who wrote it cannot rewrite or delete it.
	 *
	 * @param array<string, mixed> $depublication The depublication.
	 *
	 * @return JSONResponse The stored depublication, or 503 when it could not be stored.
	 */
	private function record(array $depublication): JSONResponse {
		try {
			return new JSONResponse($this->takeDowns()->store(depublication: $depublication));
		} catch (PublicationTakeDownRefused) {
			return $this->unstored();
		}

	}//end record()

	/**
	 * The answer when a publication is down but the record of why could not be stored.
	 *
	 * @return JSONResponse 503.
	 */
	private function unstored(): JSONResponse {
		return new JSONResponse(
			data: [
				'state' => PublicationStateServiceInterface::STATE_WITHDRAWN,
				'error' => 'depublication-unstored',
				'message' => $this->l10n->t('It was taken down, but the record of why could not be stored.'),
			],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end unstored()

	/**
	 * Load a publication by id with RBAC on.
	 *
	 * @param string $id The publication id.
	 *
	 * @return object|null The publication, or null when the caller cannot read it.
	 */
	private function load(string $id): ?object {
		$configuration = $this->resolveRegisterConfiguration(
			registerKey: 'publication_register',
			schemaKey: 'publication_schema'
		);

		try {
			return $this->registers->getObjectService()->find(
				id: $id,
				options: new ObjectFindOptions(register: $configuration['register'], schema: $configuration['schema']),
				_rbac: true
			);
		} catch (\Throwable $e) {
			// Not there, or not readable by this caller: both answer 404, so
			// an id nobody may read does not confirm that it exists.
			if (str_ends_with(get_class($e), 'DoesNotExistException') === true || str_ends_with(get_class($e), 'NotAuthorizedException') === true) {
				return null;
			}

			throw $e;
		}

	}//end load()

	/**
	 * Save the publication's record, with RBAC on.
	 *
	 * @param string $id The publication id.
	 * @param array<string, mixed> $record The properties.
	 *
	 * @return void
	 */
	private function save(string $id, array $record): void {
		$this->takeDowns()->save(id: $id, record: $record);

	}//end save()

	/**
	 * Refuse a caller without a session.
	 *
	 * @return JSONResponse|null 401 without a user, null otherwise.
	 */
	private function requireUser(): ?JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['error' => 'not-logged-in'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return null;
	}//end requireUser()

	/**
	 * Who is acting, for the record.
	 *
	 * @return string The user id.
	 */
	private function actor(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return '';
		}

		return $user->getUID();
	}//end actor()

	/**
	 * The answer for a publication the caller may not update.
	 *
	 * @return JSONResponse 403.
	 */
	private function forbidden(): JSONResponse {
		return new JSONResponse(
			data: ['error' => 'forbidden', 'message' => $this->l10n->t('You may not change this publication.')],
			statusCode: Http::STATUS_FORBIDDEN
		);

	}//end forbidden()

	/**
	 * The answer for a caller who may edit the publication but not publish it.
	 *
	 * @return JSONResponse 403 naming the publishers group.
	 *
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-publish-endpoints-refuse-a-caller-without-the-right-req-opr-003
	 */
	private function notAPublisher(): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'not-a-publisher',
				'group' => PublishRight::GROUP,
				'message' => $this->l10n->t(
					'Only members of the group %s may publish or withdraw a publication.',
					[PublishRight::GROUP]
				),
			],
			statusCode: Http::STATUS_FORBIDDEN
		);

	}//end notAPublisher()

	/**
	 * The answer for a publication the caller cannot read.
	 *
	 * @return JSONResponse 404.
	 */
	private function notFound(): JSONResponse {
		return new JSONResponse(data: ['error' => 'not-found'], statusCode: Http::STATUS_NOT_FOUND);
	}//end notFound()

	/**
	 * The answer when the move does not apply to the current state.
	 *
	 * @param string $state The current state.
	 *
	 * @return JSONResponse 409 naming the state.
	 */
	private function conflict(string $state): JSONResponse {
		return new JSONResponse(data: ['error' => 'wrong-state', 'state' => $state], statusCode: Http::STATUS_CONFLICT);
	}//end conflict()

	/**
	 * The answer for a withdrawal without a reason.
	 *
	 * @return JSONResponse 400.
	 */
	private function reasonMissing(): JSONResponse {
		return new JSONResponse(
			data: ['error' => 'reason-missing', 'message' => $this->l10n->t('Say why it is being withdrawn.')],
			statusCode: Http::STATUS_BAD_REQUEST
		);

	}//end reasonMissing()

	/**
	 * The answer when OpenRegister refused the save.
	 *
	 * @param \Throwable $e What OpenRegister threw.
	 *
	 * @return JSONResponse 403 for a permission refusal, 400 otherwise.
	 */
	private function refused(\Throwable $e): JSONResponse {
		if (str_ends_with(get_class($e), 'NotAuthorizedException') === true) {
			return $this->forbidden();
		}

		return new JSONResponse(data: ['error' => 'not-saved', 'message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
	}//end refused()
}//end class
