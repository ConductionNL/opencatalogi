<?php

/**
 * Registers the middleware of OpenCatalogi.
 *
 * @category Middleware
 * @package  OCA\OpenCatalogi\Middleware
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Middleware;

use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Registers the app's middleware, in the order the framework runs them.
 * The hand-over middleware went with the Woo request routes
 * (woo-request-intake-hands-over-to-dossiq, REQ-WHD-006).
 *
 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md
 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-the-release-after-removes-opencatalogis-intake-req-whd-006
 */
class MiddlewareRegistrar {

	/**
	 * Register the middleware.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-the-release-after-removes-opencatalogis-intake-req-whd-006
	 */
	public function register(IRegistrationContext $context): void {
		// API-Version header and problem details on the JSON API (spec api-documentation).
		$context->registerMiddleware(ApiContractMiddleware::class);

		// Officer responses, and every response on a blocked install, carry noindex (REQ-WAB-003).
		$context->registerMiddleware(NoIndexMiddleware::class);

		// Staging closes every public route to anonymous callers (instance-staging-mode REQ-STG-003).
		$context->registerMiddleware(StagingMiddleware::class);
	}//end register()
}//end class
