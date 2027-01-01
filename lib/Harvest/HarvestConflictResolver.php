<?php

/**
 * Resolves a selection of harvest conflicts across sources.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use InvalidArgumentException;

/**
 * Takes the keys `GET /api/harvest/conflicts` hands out and resolves each one on its own.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class HarvestConflictResolver {

	/**
	 * The actions a selection may take; a merge is decided one conflict at a time.
	 *
	 * @var array<int, string>
	 */
	public const BULK_ACTIONS = ['keep-local', 'use-harvested', 'discard'];

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterReader $openRegister OpenRegister's resolver, reached through the container.
	 */
	public function __construct(private readonly OpenRegisterReader $openRegister) {
	}//end __construct()

	/**
	 * Resolve each key with the action; one failing key never stops the others.
	 *
	 * @param array<int, mixed> $keys   The conflict keys, `<sourceId>:<recordId>`.
	 * @param string            $action One of BULK_ACTIONS.
	 *
	 * @return array{settled: array<int, string>, failed: array<int, array{key: string, error: string}>}
	 *
	 * @throws InvalidArgumentException When the action is not a bulk action or no key is given.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function resolve(array $keys, string $action): array {
		if (in_array($action, self::BULK_ACTIONS, true) === false) {
			throw new InvalidArgumentException('The action must be one of: ' . implode(', ', self::BULK_ACTIONS));
		}

		$texts = array_map('strval', array_filter($keys, 'is_scalar'));
		$keys  = array_values(array_unique(array_filter($texts, static fn (string $key): bool => $key !== '')));
		if ($keys === []) {
			throw new InvalidArgumentException('Give the keys of the conflicts to resolve');
		}

		$outcome = ['settled' => [], 'failed' => []];
		foreach ($keys as $key) {
			$result = $this->resolveKey(key: $key, action: $action);
			if ($result['ok'] === true) {
				$outcome['settled'][] = $key;
				continue;
			}

			$outcome['failed'][] = ['key' => $key, 'error' => ($result['error'] ?? 'The resolution failed')];
		}

		return $outcome;
	}//end resolve()

	/**
	 * Resolve one key.
	 *
	 * @param string $key    The conflict key.
	 * @param string $action The action.
	 *
	 * @return array{ok: bool, error?: string}
	 */
	private function resolveKey(string $key, string $action): array {
		if (preg_match('/^(\d+):(\d+)$/', $key, $parts) !== 1) {
			return ['ok' => false, 'error' => 'Not a conflict key'];
		}

		return $this->openRegister->resolveRecord(sourceId: (int) $parts[1], recordId: (int) $parts[2], action: $action);
	}//end resolveKey()
}//end class
