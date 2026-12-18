<?php

/**
 * Where this directory's broadcasts to its federation peers stand.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\BroadcastStatusInterface;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * GET /api/federation/broadcasts: one line per peer from OpenRegister's delivery log, dead letters first.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */
class FederationBroadcastsController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param string                   $appName The app name.
	 * @param IRequest                 $request The request.
	 * @param BroadcastStatusInterface $webhook Reads the broadcast delivery log from OpenRegister.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly BroadcastStatusInterface $webhook,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Where each peer's latest broadcast stands.
	 *
	 * @return JSONResponse `{delegated, results}`: whether broadcasts go through OpenRegister, and one line per peer.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function index(): JSONResponse {
		$delegated = $this->webhook->available();
		$results   = [];
		if ($delegated === true) {
			$results = $this->webhook->status();
		}

		return new JSONResponse(data: ['delegated' => $delegated, 'results' => $results]);
	}//end index()
}//end class
