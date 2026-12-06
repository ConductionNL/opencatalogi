<?php

/**
 * OpenCatalogi caller rights: the signed-in user of a request and the capability rights they hold.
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Service\CapabilityRights;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Who calls, and whether they hold a capability (REQ-WAB-004).
 *
 * A gated controller takes this one collaborator instead of the user session
 * and the capability rights side by side. Without a session the caller is
 * anonymous; without capability rights every capability is refused, so the
 * guard still fails closed.
 */
class CallerRights {

	/**
	 * Constructor.
	 *
	 * @param IUserSession|null     $userSession  The session of the request, null when there is none.
	 * @param CapabilityRights|null $capabilities The capability rights, null to refuse every capability.
	 */
	public function __construct(
		private readonly ?IUserSession $userSession=null,
		private readonly ?CapabilityRights $capabilities=null,
	) {

	}//end __construct()

	/**
	 * The signed-in user, null for an anonymous caller.
	 *
	 * @return IUser|null The user.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function user(): ?IUser {
		return $this->userSession?->getUser();

	}//end user()

	/**
	 * Whether the caller holds the capability; false without capability rights.
	 *
	 * @param string $verb One of CapabilityRights::VERBS.
	 *
	 * @return bool True when the caller may.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md#requirement-capabilities-are-rights-granted-per-group-req-wab-004
	 */
	public function may(string $verb): bool {
		if ($this->capabilities === null) {
			return false;
		}

		return $this->capabilities->may(verb: $verb, userId: $this->user()?->getUID());

	}//end may()
}//end class
