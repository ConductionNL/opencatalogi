<?php

/**
 * OpenCatalogi handling types controller.
 *
 * Serves the DiWoo kinds of handling (documenthandelingen) a publication's
 * soortHandeling is chosen from, as the organisation curated them (REQ-WVL-002).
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
 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\CuratedHandlingTypesInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The DiWoo kinds of handling, curated.
 *
 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */
class HandlingTypesController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                        $appName       The app name.
	 * @param IRequest                      $request       The request.
	 * @param IL10N                         $l10n          The localization service.
	 * @param IUserSession                  $userSession   The current user session.
	 * @param CuratedHandlingTypesInterface $handlingTypes The kinds of handling as the organisation curated them.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly CuratedHandlingTypesInterface $handlingTypes,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Return the kinds of handling a publication's soortHandeling is chosen from.
	 *
	 * Read-only; authenticated, with the same posture as the document types. Each
	 * row carries the code the publication stores, the label and the resource
	 * URI, in the administrator's order, under the organisation's own label where
	 * it set one, without the kinds it hid, so the publication form's picker
	 * (`x-options-from`) offers them as curated (REQ-WVL-002).
	 *
	 * A list the vocabulary register cannot answer is a 503 `value-list-unavailable`.
	 *
	 * @return JSONResponse The kinds of handling and their count.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 *
	 * @no-admin-idor-exempt Returns the national documenthandelingen value list from the
	 *   vocabulary register, curated by the organisation, the same rows for every caller. The endpoint takes no
	 *   parameter, so there is no object id to scope.
	 */
	public function index(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['error' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$rows = $this->handlingTypes->visible();
		} catch (\RuntimeException) {
			// The list lives in OpenRegister's vocabulary register; no copy stands in for it.
			return new JSONResponse(data: ['error' => 'value-list-unavailable'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		return new JSONResponse(data: ['results' => $rows, 'total' => count($rows)]);
	}//end index()
}//end class
