<?php

/**
 * OpenCatalogi readiness sections.
 *
 * The optional collaborators the readiness report adds a section for: where
 * the index fields come from, what the request hand-over left, the reads
 * logged under the fallback activity, and who hears of a failure. Each one
 * absent leaves its section out.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec exclude Parameter object of WooReadinessService; its behaviour is specified there.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Handover\HandoverState;
use OCA\OpenCatalogi\Service\Woo\PipelineIncidents;
use OCA\OpenCatalogi\Service\Woo\WooIndexFieldMapper;

/**
 * The optional sections of the readiness report.
 *
 * @spec exclude Parameter object of WooReadinessService; its behaviour is specified there.
 */
final class ReadinessSections {

	/**
	 * Constructor.
	 *
	 * @param WooIndexFieldMapper|null $fieldMapper Where the Woo-index fields come from (REQ-WIM-004).
	 * @param HandoverState|null $handover What the hand-over of the Woo requests to dossiq left; null reports nothing.
	 * @param WooReadAttribution|null $readAttribution Counts the reads logged under the fallback activity.
	 * @param PipelineIncidents|null $incidents Tells the incident group about a failure (REQ-WNO-004).
	 */
	public function __construct(
		public readonly ?WooIndexFieldMapper $fieldMapper = null,
		public readonly ?HandoverState $handover = null,
		public readonly ?WooReadAttribution $readAttribution = null,
		public readonly ?PipelineIncidents $incidents = null,
	) {
	}//end __construct()
}//end class
