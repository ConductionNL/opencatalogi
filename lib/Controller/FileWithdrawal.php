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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function withdraw(string $fileId, array $loaded): JSONResponse {
		$refusal = $this->withdrawRefusal(fileId: $fileId, loaded: $loaded);
		if ($refusal !== null) {
			return $refusal;
		}

		$id = $loaded['id'];
		$depublication = $this->depublishFile(id: $id, fileId: $fileId);

		// The withdrawn file is no longer shared: a complete publication is incomplete again (REQ-PTS-002).
		$this->registers->reevaluateCompleteness(id: $id);

		return $this->guard->record(depublication: $depublication);
	}//end withdraw()

	/**
	 * Take one document down while the publication stays open (REQ-PWA-003).
	 *
	 * @param string $id     The publication's id.
	 * @param string $fileId The file id.
	 *
	 * @return array<string, mixed> The depublication, naming the file.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
	 */
	private function depublishFile(string $id, string $fileId): array {
		$depublication = $this->registers->depublishDocument(
			withdrawal: [
				'publication' => ['id' => $id],
				'reason' => $this->reason(),
				'depublishedBy' => $this->guard->actor(),
			]
		);
		$depublication['file'] = $fileId;

		return $depublication;
	}//end depublishFile()

	/**
	 * Why a withdrawal cannot go ahead (frozen publication, no reason, file not taken down), or null when it can.
	 *
	 * @param string                                 $fileId The file id.
	 * @param array{id: string, publication: object} $loaded The publication id and the publication as loaded.
	 *
	 * @return JSONResponse|null The refusal, or null.
	 */
	private function withdrawRefusal(string $fileId, array $loaded): ?JSONResponse {
		$publication = $loaded['publication'];
		$frozen = $this->registers->depublisher()->documentWriteRefusal(publication: $publication);
		if ($frozen !== null) {
			return new JSONResponse(data: ['error' => 'frozen', 'message' => $frozen], statusCode: Http::STATUS_CONFLICT);
		}

		if ($this->reason() === '') {
			return $this->guard->answers()->reasonMissing();
		}

		return $this->takeFileDown(publication: $publication, fileId: (int)$fileId);
	}//end withdrawRefusal()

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
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function republish(string $fileId, array $loaded): JSONResponse {
		$refusal = $this->republishRefusal(fileId: $fileId, loaded: $loaded);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->recordRepublication(republication: $this->republicationOf(fileId: $fileId, id: $loaded['id']));
	}//end republish()

	/**
	 * Why a put-back cannot go ahead (no reason, file not put back), or null when it can.
	 *
	 * @param string                                 $fileId The file id.
	 * @param array{id: string, publication: object} $loaded The publication id and the publication as loaded.
	 *
	 * @return JSONResponse|null The refusal, or null.
	 */
	private function republishRefusal(string $fileId, array $loaded): ?JSONResponse {
		if ($this->reason() === '') {
			return new JSONResponse(
				data: ['error' => 'reason-missing', 'message' => $this->l10n->t('Say why it is being put back.')],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return $this->putFileBack(publication: $loaded['publication'], fileId: (int)$fileId);
	}//end republishRefusal()

	/**
	 * The depublication record that marks a document as put back.
	 *
	 * @param string $fileId The file id.
	 * @param string $id     The publication id.
	 *
	 * @return array<string,mixed> The record.
	 */
	private function republicationOf(string $fileId, string $id): array {
		return [
			// The depublication schema holds the publication as its uuid string; an
			// array here was refused by validation, so every put-back answered 503.
			'publication' => $id,
			'file' => $fileId,
			'reason' => $this->reason(),
			'depublishedBy' => $this->guard->actor(),
			'depublishedAt' => gmdate('c'),
			'withdrawals' => [],
			'republished' => true,
		];
	}//end republicationOf()

	/**
	 * Take one file of the publication down: its public share goes, then its
	 * window ends and its labels name the request's reason (REQ-ATT-103).
	 *
	 * The share removal resolves the file on THIS publication, so it runs
	 * first: only a file it found has its window ended.
	 *
	 * @param object $publication The publication as loaded.
	 * @param int    $fileId      The file id.
	 *
	 * @return JSONResponse|null Null when the file is down, else the 404 or 500 that says which step failed.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	private function takeFileDown(object $publication, int $fileId): ?JSONResponse {
		$notWithdrawn = $this->registers->files()->unpublishFile(publication: $publication, fileId: $fileId);
		if ($notWithdrawn !== null) {
			return new JSONResponse(
				data: ['error' => 'file-not-withdrawn', 'message' => $notWithdrawn],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return $this->keepWithdrawalOnFile(fileId: $fileId, reason: $this->reason());
	}//end takeFileDown()

	/**
	 * Put one withdrawn file of the publication back: shared again (only when
	 * found on THIS publication), then reopened (REQ-ATT-104).
	 *
	 * @param object $publication The publication as loaded.
	 * @param int    $fileId      The file id.
	 *
	 * @return JSONResponse|null Null when the file is back, else the 404 or 500 that says which step failed.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	private function putFileBack(object $publication, int $fileId): ?JSONResponse {
		$notShared = $this->registers->files()->publishFile(publication: $publication, fileId: $fileId);
		if ($notShared !== null) {
			return new JSONResponse(
				data: ['error' => 'file-not-republished', 'message' => $notShared],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return $this->reopenFile(fileId: $fileId);
	}//end putFileBack()

	/**
	 * Reopen a file that is shared again: its own window's end is cleared and
	 * its withdrawal labels go (REQ-ATT-104).
	 *
	 * @param int $fileId The file id.
	 *
	 * @return JSONResponse|null Null when both are done, else the 500 that says which failed.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	private function reopenFile(int $fileId): ?JSONResponse {
		$windowNotOpen = $this->registers->files()->reopenFileWindow(fileId: $fileId);
		if ($windowNotOpen !== null) {
			return $this->fileStepFailed(error: 'file-window-not-reopened', message: $windowNotOpen);
		}

		$notCleared = $this->registers->files()->clearFileWithdrawal(fileId: $fileId);
		if ($notCleared !== null) {
			return $this->fileStepFailed(error: 'file-withdrawal-not-cleared', message: $notCleared);
		}

		return null;
	}//end reopenFile()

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
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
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
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-stays-withdrawn-req-att-104
	 */
	private function recordRepublication(array $republication): JSONResponse {
		try {
			$configuration = $this->resolveRegisterConfiguration(registerKey: 'publication_register', schemaKey: 'depublication_schema');
			$target = new ObjectFindTarget(register: $configuration['register'], schema: $configuration['schema']);
			$asTheSystem = new ObjectSaveOptions(target: $target, actor: new SaveActor(unowned: true));
			$saved = $this->registers->getObjectService()->saveObject(object: $republication, options: $asTheSystem, _rbac: false);
		} catch (\Throwable $e) {
			$unstored = ['error' => 'republication-unstored', 'message' => $this->l10n->t('It was put back, but the record of why could not be stored.')];
			return new JSONResponse(data: $unstored, statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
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
