<?php

/**
 * The OpenRegister services the WOO batch workflow consumes.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Service
 * @package   OCA\OpenCatalogi\Service\Disclosure
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://github.com/ConductionNL/opencatalogi
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use OCA\OpenCatalogi\Service\RegisterBindings;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Resolves, once each, the deck leaf, the approval-outcome store and the lifecycle engine of OpenRegister.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */
final class BatchWorkflowLeaves {
	use ReadsObjectProperties;

	/**
	 * OpenRegister's lifecycle engine class.
	 */
	public const TRANSITION_ENGINE = 'OCA\OpenRegister\Service\Lifecycle\TransitionEngine';

	/**
	 * The resolved services by class name; a service that could not be resolved is not kept, so it is tried again.
	 *
	 * @var array<string, object>
	 */
	private array $resolved = [];

	/**
	 * Constructor.
	 *
	 * @param RegisterBindings $bindings The container lookups.
	 * @param LoggerInterface  $logger   The logger.
	 */
	public function __construct(
		private readonly RegisterBindings $bindings,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resolve the OpenRegister DeckCardService (the deck leaf).
	 *
	 * @return object|null The service, or null when the leaf is unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function deckCardService(): ?object {
		return $this->resolve(class: 'OCA\OpenRegister\Service\DeckCardService', label: 'DeckCardService');
	}//end deckCardService()

	/**
	 * Resolve the OpenRegister TaskSequenceMapper: the read surface for approval-chain outcomes.
	 *
	 * @return object|null The mapper, or null when unavailable.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function taskSequenceMapper(): ?object {
		return $this->resolve(class: 'OCA\OpenRegister\Db\TaskSequenceMapper', label: 'TaskSequenceMapper');
	}//end taskSequenceMapper()

	/**
	 * Resolve OpenRegister's TransitionEngine.
	 *
	 * @return object|null The engine, or null when OpenRegister is unavailable.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function transitionEngine(): ?object {
		return $this->resolve(class: self::TRANSITION_ENGINE, label: 'TransitionEngine');
	}//end transitionEngine()

	/**
	 * Run a declared `wooBatch` transition through OpenRegister's engine.
	 *
	 * @param string                                             $batchId    The batch uuid.
	 * @param array{action: string, data: array<string, mixed>} $transition `submit`, `approve`, `reject` or `publish`, and its inputs.
	 *
	 * @return array<string, mixed> The batch after the transition.
	 *
	 * @throws RuntimeException When the engine is unavailable; whatever the engine refuses propagates.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function runTransition(string $batchId, array $transition): array {
		$engine = $this->transitionEngine();
		if ($engine === null || method_exists($engine, 'transition') === false) {
			throw new RuntimeException('OpenRegister lifecycle engine unavailable: the batch cannot change state');
		}

		return $this->plainArray(object: $engine->transition($batchId, $transition['action'], $transition['data']));
	}//end runTransition()

	/**
	 * Resolve a service from the container once, or null when it is unavailable.
	 *
	 * @param string $class The service class.
	 * @param string $label The name used in the warning.
	 *
	 * @return object|null The service.
	 */
	private function resolve(string $class, string $label): ?object {
		if (isset($this->resolved[$class]) === true) {
			return $this->resolved[$class];
		}

		try {
			$this->resolved[$class] = $this->bindings->service($class);
		} catch (\Throwable $e) {
			$this->logger->warning('[WooService] OpenRegister ' . $label . ' unavailable: ' . $e->getMessage());
			return null;
		}

		return $this->resolved[$class];
	}//end resolve()
}//end class
