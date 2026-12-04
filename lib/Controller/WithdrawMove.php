<?php

/**
 * OpenCatalogi withdraw move.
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
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRefused;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRequest;
use OCA\OpenCatalogi\Service\Publication\WithdrawalReason;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Withdraw a publication with a reason, and tell every channel it reached.
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */
final class WithdrawMove {
	use ReadsOpenRegisterResults;

	/**
	 * Constructor.
	 *
	 * @param PublicationGuard $guard The take-down, the actor and the refusals.
	 * @param IRequest $request The request, for the reason and the tombstone choice.
	 */
	public function __construct(
		private readonly PublicationGuard $guard,
		private readonly IRequest $request,
	) {
	}//end __construct()

	/**
	 * Withdraw a publication the caller may withdraw, when the request says why.
	 *
	 * @param string $id          The publication id.
	 * @param object $publication The publication as loaded.
	 *
	 * @return JSONResponse The stored depublication and the channels still outstanding, or the refusal.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function withdraw(string $id, object $publication): JSONResponse {
		if ($this->reason() === '') {
			return $this->guard->answers()->reasonMissing();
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
			$answer = $this->guard->takeDowns()->withdraw(
				request: new PublicationTakeDownRequest(
					id: $id,
					properties: $properties,
					why: new WithdrawalReason(reason: $this->reason(), actor: $this->guard->actor(), tombstone: $tombstone)
				)
			);
		} catch (PublicationTakeDownRefused $e) {
			return $this->takeDownRefusal(e: $e);
		}

		return new JSONResponse($answer);

	}//end withdrawWithReason()

	/**
	 * The answer for a withdrawal the take-down stopped: 409 for the state, the save refusal, or 503 when unstored.
	 *
	 * @param PublicationTakeDownRefused $e Why it stopped.
	 *
	 * @return JSONResponse The answer.
	 */
	private function takeDownRefusal(PublicationTakeDownRefused $e): JSONResponse {
		if ($e->reason === PublicationTakeDownRefused::WRONG_STATE) {
			return $this->guard->answers()->conflict(state: $e->state);
		}

		if ($e->reason === PublicationTakeDownRefused::NOT_SAVED) {
			return $this->guard->answers()->refused(e: ($e->getPrevious() ?? $e));
		}

		return $this->guard->answers()->unstored();
	}//end takeDownRefusal()

	/**
	 * The withdrawal reason from the request, trimmed.
	 *
	 * @return string The reason, empty when none was given.
	 */
	private function reason(): string {
		return trim((string)$this->request->getParam('reason', ''));
	}//end reason()
}//end class
