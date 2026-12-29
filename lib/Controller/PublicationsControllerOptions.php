<?php

/**
 * The optional collaborators of the publications controller.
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
 * @spec exclude Constructor plumbing: bundles the controller's optional collaborators; no behaviour of its own.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\DatasetViewServiceInterface;
use OCA\OpenCatalogi\Contract\PublishedTableServiceInterface;
use OCA\OpenCatalogi\Service\AppliedFilters;
use OCP\IAppConfig;

/**
 * The collaborators the publications controller works without.
 *
 * Each one may be absent: no app config means no CORS allowlist, no applied-filter
 * collector means no `appliedFilters` block, and no table or view service lists none.
 */
final class PublicationsControllerOptions {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig|null                     $appConfig      App config for the CORS allowlist.
	 * @param CorsSettings                        $cors           Allowed CORS methods, headers and max age.
	 * @param AppliedFilters|null                 $appliedFilters The request's collector of applied filters (REQ-ASF-001).
	 * @param PublishedTableServiceInterface|null $tables         The published tables listed on the publication answer (REQ-ODT-003).
	 * @param DatasetViewServiceInterface|null    $views          The views listed under each table on the publication answer (REQ-DSV-002).
	 */
	public function __construct(
		public readonly ?IAppConfig $appConfig = null,
		public readonly CorsSettings $cors = new CorsSettings(),
		public readonly ?AppliedFilters $appliedFilters = null,
		public readonly ?PublishedTableServiceInterface $tables = null,
		public readonly ?DatasetViewServiceInterface $views = null,
	) {

	}//end __construct()
}//end class
