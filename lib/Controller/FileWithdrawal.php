<?php

/**
 * OpenCatalogi file withdrawal.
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
 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * One document of a publication comes down with a reason, or goes back up on purpose.
 *
 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
 */
final class FileWithdrawal {
	use ReadsOpenRegisterResults;
	use ResolvesRegisterConfiguration;

	/**
	 * Constructor.
	 *
	 * @param PublicationTransitions $registers A file's withdrawal, the depublisher, the register pairs and the ObjectService.
	 * @param PublicationGuard $guard The depublication store, the actor and the refusals.
	 * @param IRequest $request The request, for the reason.
	 * @param IL10N $l10n Localisation.
	 */
	public function __construct(
		private readonly PublicationTransitions $registers,
		private readonly PublicationGuard $guard,
		private readonly IRequest $request,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Withdraw one document of a publication the caller may update, with a reason.
	 *
	 * The file loses its public share through OpenRegister's file service, so
	 * it leaves the public API and the DiWoo sitemap; the rest of the
	 * publication stays public.
	 *
	 * @param string $fileId The file id.
	 * @param array{id: string, publication: object} $loaded The publication id and the publication as loaded.
	 *
	 * @return JSONResponse The stored depublication naming the document.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 */
	public function withdraw(string $fileId, array $loaded): JSONResponse {
		['id' => $id, 'publication' => $publication] = $loaded;
		$frozen = $this->registers->depublisher()->documentWriteRefusal(publication: $publication);
		if ($frozen !== null) {
			return new JSONResponse(data: ['error' => 'frozen', 'message' => $frozen], statusCode: Http::STATUS_CONFLICT);
		}

		$reason = $this->reason();
		if ($reason === '') {
			return $this->guard->answers()->reasonMissing();
		}

		// The share removal resolves the file on THIS publication, so it runs
		// first: only a file it found has its window ended.
		$notWithdrawn = $this->registers->files()->unpublishFile(publication: $publication, fileId: (int)$fileId);
		if ($notWithdrawn !== null) {
			return new JSONResponse(
				data: ['error' => 'file-not-withdrawn', 'message' => $notWithdrawn],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		$notKept = $this->keepWithdrawalOnFile(fileId: (int)$fileId, reason: $reason);
		if ($notKept !== null) {
			return $notKept;
		}

		// One document comes down; the publication stays open (REQ-PWA-003).
		$depublication = $this->registers->depublishDocument(
			withdrawal: [
				'publication' => ['id' => $id],
				'reason' => $reason,
				'depublishedBy' => $this->guard->actor(),
			]
		);
		$depublication['file'] = $fileId;

		// The withdrawn file is no longer shared: a complete publication is incomplete again (REQ-PTS-002).
		$this->registers->reevaluateCompleteness(id: $id);

		return $this->guard->record(depublication: $depublication);
	}//end withdraw()

	/**
	 * Put a withdrawn document of a publication the caller may update back, on purpose, with a reason.
	 *
	 * Only this action reopens a withdrawn file (REQ-ATT-104): the file is
	 * shared again through OpenRegister's file service (which finds it on THIS
	 * publication or refuses), its own window's end is cleared and the reason
	 * and editor are recorded as a depublication record marked `republished`.
	 *
	 * @param string $fileId The file id.
	 * @param array{id: string, publication: object} $loaded The publication id and the publication as loaded.
	 *
	 * @return JSONResponse The recorded republication, or the refusal.
	 *
	 * @spec openspec/changes/attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	public function republish(string $fileId, array $loaded): JSONResponse {
		['id' => $id, 'publication' => $publication] = $loaded;
		$reason = $this->reason();
		if ($reason === '') {
			return new JSONResponse(
				data: ['error' => 'reason-missing', 'message' => $this->l10n->t('Say why it is being put back.')],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		$notShared = $this->registers->files()->publishFile(publication: $publication, fileId: (int)$fileId);
		if ($notShared !== null) {
			return new JSONResponse(
				data: ['error' => 'file-not-republished', 'message' => $notShared],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		$windowNotOpen = $this->registers->files()->reopenFileWindow(fileId: (int)$fileId);
		if ($windowNotOpen !== null) {
			return $this->fileStepFailed(error: 'file-window-not-reopened', message: $windowNotOpen);
		}

		$notCleared = $this->registers->files()->clearFileWithdrawal(fileId: (int)$fileId);
		if ($notCleared !== null) {
			return $this->fileStepFailed(error: 'file-withdrawal-not-cleared', message: $notCleared);
		}

		return $this->recordRepublication(
			republication: [
				// The depublication schema holds the publication as its uuid string; an
				// array here was refused by validation, so every put-back answered 503.
				'publication' => $id,
				'file' => $fileId,
				'reason' => $reason,
				'depublishedBy' => $this->guard->actor(),
				'depublishedAt' => gmdate('c'),
				'withdrawals' => [],
				'republished' => true,
			]
		);
	}//end republish()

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
		$windowNotEnded = $this->registers->files()->endFileWindow(fileId: $fileId);
		if ($windowNotEnded !== null) {
			return $this->fileStepFailed(error: 'file-window-not-ended', message: $windowNotEnded);
		}

		$notRecorded = $this->registers->files()->recordFileWithdrawal(fileId: $fileId, reason: $reason, editor: $this->guard->actor());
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
	 * Store a republication, past RBAC after the update right was checked, owned by the system.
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
			$asTheSystem = new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $configuration['register'], schema: $configuration['schema']),
				actor: new SaveActor(unowned: true)
			);
			$saved = $this->registers->getObjectService()->saveObject(object: $republication, options: $asTheSystem, _rbac: false);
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
	 * The reason from the request, trimmed.
	 *
	 * @return string The reason, empty when none was given.
	 */
	private function reason(): string {
		return trim((string)$this->request->getParam('reason', ''));
	}//end reason()
}//end class
