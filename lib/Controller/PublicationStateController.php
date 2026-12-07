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

use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The publication's visibility, and the three moves an editor makes on it.
 *
 * Each endpoint loads the publication through the guard and hands the move to
 * its own class: PublicationVisibility, PublishMove, WithdrawMove and FileWithdrawal.
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */
class PublicationStateController extends Controller {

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
		$guard = $this->guard();
		[$publication, $refusal] = $guard->forRead(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		return (new PublicationVisibility(registers: $this->registers, publisher: $this->publisher, rights: $this->rights, guard: $guard))
			->answer(id: $id, publication: $publication);
	}//end visibility()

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
		return $this->guard()->setUnlisted(id: $id, unlisted: true);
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
		return $this->guard()->setUnlisted(id: $id, unlisted: false);
	}//end relist()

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
		$guard = $this->guard();
		[$publication, $refusal] = $guard->forPublish(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		return (new PublishMove(registers: $this->registers, publisher: $this->publisher, guard: $guard, request: $this->request))
			->publish(id: $id, publication: $publication);
	}//end publish()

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
		$guard = $this->guard();
		[$publication, $refusal] = $guard->forPublish(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		return (new WithdrawMove(guard: $guard, request: $this->request))->withdraw(id: $id, publication: $publication);
	}//end withdraw()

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
		$guard = $this->guard();
		[$publication, $refusal] = $guard->forWrite(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->files(guard: $guard)->withdraw(fileId: $fileId, loaded: ['id' => $id, 'publication' => $publication]);
	}//end withdrawFile()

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
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	#[NoAdminRequired]
	public function republishFile(string $id, string $fileId): JSONResponse {
		$guard = $this->guard();
		[$publication, $refusal] = $guard->forWrite(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->files(guard: $guard)->republish(fileId: $fileId, loaded: ['id' => $id, 'publication' => $publication]);
	}//end republishFile()

	/**
	 * The guard that loads a publication for a move, or refuses it.
	 *
	 * @return PublicationGuard The guard.
	 */
	private function guard(): PublicationGuard {
		return new PublicationGuard(userSession: $this->userSession, rights: $this->rights, registers: $this->registers, l10n: $this->l10n);
	}//end guard()

	/**
	 * The withdrawal and the putting back of one document.
	 *
	 * @param PublicationGuard $guard The guard that loaded the publication.
	 *
	 * @return FileWithdrawal The file moves.
	 */
	private function files(PublicationGuard $guard): FileWithdrawal {
		return new FileWithdrawal(registers: $this->registers, guard: $guard, request: $this->request, l10n: $this->l10n);
	}//end files()
}//end class
