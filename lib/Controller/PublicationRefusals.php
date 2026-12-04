<?php

/**
 * OpenCatalogi publication state refusals.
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

use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Service\Publication\PublishRight;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;

/**
 * The answers that refuse a move on a publication.
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */
final class PublicationRefusals {

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Localisation.
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The answer for a publication the caller may not update.
	 *
	 * @return JSONResponse 403.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function forbidden(): JSONResponse {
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
	public function notAPublisher(): JSONResponse {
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
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function notFound(): JSONResponse {
		return new JSONResponse(data: ['error' => 'not-found'], statusCode: Http::STATUS_NOT_FOUND);
	}//end notFound()

	/**
	 * The answer when the move does not apply to the current state.
	 *
	 * @param string $state The current state.
	 *
	 * @return JSONResponse 409 naming the state.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function conflict(string $state): JSONResponse {
		return new JSONResponse(data: ['error' => 'wrong-state', 'state' => $state], statusCode: Http::STATUS_CONFLICT);
	}//end conflict()

	/**
	 * The answer for a withdrawal without a reason.
	 *
	 * @return JSONResponse 400.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function reasonMissing(): JSONResponse {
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
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function refused(\Throwable $e): JSONResponse {
		if (str_ends_with(get_class($e), 'NotAuthorizedException') === true) {
			return $this->forbidden();
		}

		return new JSONResponse(data: ['error' => 'not-saved', 'message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
	}//end refused()

	/**
	 * The answer when a publication is down but the record of why could not be stored.
	 *
	 * @return JSONResponse 503.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function unstored(): JSONResponse {
		return new JSONResponse(
			data: [
				'state' => PublicationStateServiceInterface::STATE_WITHDRAWN,
				'error' => 'depublication-unstored',
				'message' => $this->l10n->t('It was taken down, but the record of why could not be stored.'),
			],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end unstored()
}//end class
