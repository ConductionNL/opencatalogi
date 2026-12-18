<?php

/**
 * OpenCatalogi DCAT dataset checks.
 *
 * The DCAT-AP-NL mandatory properties a dataset of a catalog document lacks,
 * one violation per dataset, for the feed validation (DCAT-010).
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
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-admin-configuration-and-feed-validation-dcat-010
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\DcatServiceInterface;

/**
 * Finds the datasets of a DCAT document that lack a mandatory property.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-admin-configuration-and-feed-validation-dcat-010
 */
final class DcatDatasetChecks {

	/**
	 * Constructor.
	 *
	 * @param DcatSerializer $serializer Lists the nodes of a document's graph.
	 */
	public function __construct(
		private readonly DcatSerializer $serializer,
	) {
	}//end __construct()

	/**
	 * One violation per dataset in a document that lacks a mandatory property.
	 *
	 * @param array<string, mixed> $document The JSON-LD catalog document.
	 * @param array<string, string> $tag Keys every violation carries between its iri and what is missing.
	 *
	 * @return array<int, array<string, mixed>> The violations.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-admin-configuration-and-feed-validation-dcat-010
	 */
	public function datasetViolations(array $document, array $tag): array {
		$violations = [];
		foreach ($this->serializer->graphNodes($document) as $node) {
			$missing = [];
			if (($node['@type'] ?? '') === 'dcat:Dataset') {
				$missing = $this->mandatoryViolations(node: $node);
			}

			if ($missing !== []) {
				$violations[] = ['iri' => ($node['@id'] ?? '')] + $tag + ['missing' => $missing];
			}
		}

		return $violations;
	}//end datasetViolations()

	/**
	 * Determine the DCAT-AP-NL mandatory properties missing from a dataset node.
	 *
	 * @param array<string, mixed> $node The dataset node.
	 *
	 * @return array<int, string> The missing mandatory property CURIEs.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-admin-configuration-and-feed-validation-dcat-010
	 */
	public function mandatoryViolations(array $node): array {
		$missing = [];
		foreach (DcatServiceInterface::MANDATORY_DATASET_PROPERTIES as $property) {
			if (isset($node[$property]) === false || $node[$property] === '' || $node[$property] === []) {
				$missing[] = $property;
			}
		}

		return $missing;
	}//end mandatoryViolations()
}//end class
