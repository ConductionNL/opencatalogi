<?php

/**
 * OpenCatalogi term refusals.
 *
 * The answers a request's statutory-term change gets when it is refused: no
 * reason given, no term to change, or a term engine that refused or is down.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec exclude Response builders for WooRequestController; the behaviour is specified there.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Service\Disclosure\TermEngineUnavailableException;
use OCA\OpenCatalogi\Service\Disclosure\TermRefusedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;

/**
 * Builds the refusals of a term change.
 *
 * @spec exclude Response builders for WooRequestController; the behaviour is specified there.
 */
final class TermRefusals {

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n The translator.
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The 400 answer to a term change that does not say why.
	 *
	 * @param string $error The error code.
	 * @param string $message The translated explanation.
	 *
	 * @return JSONResponse The refusal.
	 *
	 * @spec exclude Response builder; the behaviour is specified at WooRequestController.
	 */
	public function reasonRequired(string $error, string $message): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => $error,
				'message' => $message,
			],
			statusCode: Http::STATUS_BAD_REQUEST
		);
	}//end reasonRequired()

	/**
	 * The 409 answer to a term change on a request without a statutory term.
	 *
	 * @param string $operation extend, pause or resume.
	 *
	 * @return JSONResponse The refusal.
	 *
	 * @spec exclude Response builder; the behaviour is specified at WooRequestController.
	 */
	public function noTerm(string $operation): JSONResponse {
		if ($operation === 'extend') {
			return $this->noTermConflict(message: $this->l10n->t('This request has no statutory term, so there is nothing to extend.'));
		}

		return $this->noTermConflict(message: $this->l10n->t('This request has no statutory term, so there is nothing to pause.'));
	}//end noTerm()

	/**
	 * The answer to a term change the engine refused (409, with the engine's
	 * own message) or could not make (503).
	 *
	 * @param string $refusedError The error code of a refusal.
	 * @param TermRefusedException|TermEngineUnavailableException $exception What the engine threw.
	 *
	 * @return JSONResponse The refusal.
	 *
	 * @spec exclude Response builder; the behaviour is specified at WooRequestController.
	 */
	public function termFailure(string $refusedError, TermRefusedException|TermEngineUnavailableException $exception): JSONResponse {
		if ($exception instanceof TermRefusedException) {
			return new JSONResponse(
				data: ['error' => $refusedError, 'message' => $exception->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		return new JSONResponse(
			data: ['error' => 'term-engine-unavailable', 'message' => $exception->getMessage()],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);
	}//end termFailure()

	/**
	 * The 409 answer for a request without a statutory term.
	 *
	 * @param string $message The translated explanation.
	 *
	 * @return JSONResponse The refusal.
	 */
	private function noTermConflict(string $message): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'no-term',
				'message' => $message,
			],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end noTermConflict()
}//end class
