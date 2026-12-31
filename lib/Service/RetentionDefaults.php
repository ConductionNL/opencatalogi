<?php

/**
 * Fills a publication's retention fields from a catalog's decision table.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec exclude internal helper split out of RetentionService::applyDefaults().
 */

namespace OCA\OpenCatalogi\Service;

use Closure;
use Psr\Log\LoggerInterface;

/**
 * Evaluates a catalog's retention decision table for a category and writes the
 * outputs (term, action, expiry) onto a publication that has not set them.
 */
final class RetentionDefaults {

	/**
	 * Constructor.
	 *
	 * @param Closure $evaluator Returns the OpenRegister decision-table evaluator, or null when unavailable.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly Closure $evaluator,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The decision table's outputs for a category, or null when none apply.
	 *
	 * @param array<string, mixed> $decisionTable The catalog's decision table.
	 * @param string $category The retention category.
	 *
	 * @return array<string, mixed>|null The outputs.
	 *
	 * @spec exclude internal helper split out of RetentionService::applyDefaults().
	 */
	public function outputs(array $decisionTable, string $category): ?array {
		$evaluator = ($this->evaluator)();
		if ($evaluator === null) {
			return null;
		}

		try {
			$outputs = ($evaluator->evaluate($decisionTable, ['category' => $category])['outputs'] ?? []);
		} catch (\Throwable $e) {
			$this->logFailure(error: $e);
			return null;
		}

		return $this->arrayOrNull(value: $outputs);
	}//end outputs()

	/**
	 * The publication with the outputs written onto the fields it has not set.
	 *
	 * @param array<string, mixed> $publication The publication data.
	 * @param array<string, mixed> $outputs The decision table outputs.
	 *
	 * @return array<string, mixed> The publication.
	 *
	 * @spec exclude internal helper split out of RetentionService::applyDefaults().
	 */
	public function applied(array $publication, array $outputs): array {
		if (empty($publication['retentionTermMonths']) === true && isset($outputs['termMonths']) === true) {
			$publication['retentionTermMonths'] = (int)$outputs['termMonths'];
		}

		if (empty($publication['retentionAction']) === true && $this->hasKnownAction(outputs: $outputs) === true) {
			$publication['retentionAction'] = (string)$outputs['action'];
		}

		return $this->withComputedExpiry(publication: $publication);
	}//end applied()

	/**
	 * The value when it is an array, else null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return array<string, mixed>|null The array.
	 */
	private function arrayOrNull(mixed $value): ?array {
		if (is_array($value) === false) {
			return null;
		}

		return $value;
	}//end arrayOrNull()

	/**
	 * Whether the outputs name one of the known retention actions.
	 *
	 * @param array<string, mixed> $outputs The outputs.
	 *
	 * @return bool True when the action is known.
	 */
	private function hasKnownAction(array $outputs): bool {
		return isset($outputs['action']) === true && in_array($outputs['action'], RetentionService::ACTIONS, true) === true;
	}//end hasKnownAction()

	/**
	 * The publication with its expiry computed from the date and term, when not set.
	 *
	 * @param array<string, mixed> $publication The publication data.
	 *
	 * @return array<string, mixed> The publication.
	 */
	private function withComputedExpiry(array $publication): array {
		if (empty($publication['retentionExpiresAt']) === false) {
			return $publication;
		}

		$termMonths = null;
		if (isset($publication['retentionTermMonths']) === true) {
			$termMonths = (int)$publication['retentionTermMonths'];
		}

		$computed = (new RetentionRules())->expiry(publicationDate: ($publication['publicationDate'] ?? null), termMonths: $termMonths);
		if ($computed !== null) {
			$publication['retentionExpiresAt'] = $computed;
		}

		return $publication;
	}//end withComputedExpiry()

	/**
	 * Log an evaluation failure, except for "no rule matched", which is normal.
	 *
	 * @param \Throwable $error The failure.
	 *
	 * @return void
	 */
	private function logFailure(\Throwable $error): void {
		if (method_exists($error, 'getErrorCode') === true && $error->getErrorCode() === 'no_rule_matched') {
			return;
		}

		$this->logger->warning('[RetentionService] retention decision-table evaluation failed: ' . $error->getMessage());
	}//end logFailure()

}//end class
