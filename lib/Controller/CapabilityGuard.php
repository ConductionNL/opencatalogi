<?php

/**
 * OpenCatalogi capability guard: answers 403 naming the right a caller lacks.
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
 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

/**
 * The first statement of every gated controller method (REQ-WAB-004).
 *
 * The using controller declares `CallerRights $caller`: the signed-in user
 * and the capability rights they hold. Without a user or without capability
 * rights, the guard refuses.
 */
trait CapabilityGuard {

	/**
	 * Require the right: null when the current user holds it, else a 403 naming it.
	 *
	 * The caller returns the refusal at once, so a method that calls this first is authorised by
	 * CapabilityRights::may() before it touches any object.
	 *
	 * @param string $verb The right, one of CapabilityRights::VERBS.
	 *
	 * @return JSONResponse|null The refusal, or null to go on.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function requireCapability(string $verb): ?JSONResponse {
		if ($this->caller->may(verb: $verb) === true) {
			return null;
		}

		return new JSONResponse(
			[
				'message' => 'This needs the right '.$verb.', which you do not have.',
				'right'   => $verb,
			],
			Http::STATUS_FORBIDDEN
		);

	}//end requireCapability()
}//end trait
