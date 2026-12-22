<?php

/**
 * The gates a Woo batch passes on its way to publication.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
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

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\WooService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Before a batch is published: it must be approved, movable by the lifecycle
 * engine, and approved by the configured approval chain, all fail closed. While
 * it is published: a publication OpenRegister refuses becomes a refusal naming
 * what is missing.
 *
 * The chain, its steps and its decision history are OpenRegister approval-workflow
 * constructs (ADR-022); this only READS the recorded outcome.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-reading-room-publication
 */
final class BatchPublishGate {

	/**
	 * Constructor.
	 *
	 * @param WooService      $woo    The workflow whose approval chain, mapper and lifecycle engine are read.
	 * @param IL10N           $l10n   Translated refusal messages.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly WooService $woo,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Refuse to publish a batch that is not approved, that the lifecycle engine
	 * cannot move, or whose approval chain has not completed (all fail closed).
	 *
	 * @param array<string, mixed> $batch   The batch.
	 * @param string               $batchId The batch uuid.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the batch may not be published.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-reading-room-publication
	 */
	public function assertMayPublish(array $batch, string $batchId): void {
		// REQ-WRV-002: only an approved batch is published, whatever path calls this.
		if ((string)($batch['status'] ?? '') !== 'approved') {
			throw new RuntimeException('Batch must be approved before publishing');
		}

		// The status moves through the declared `publish` transition; without the
		// engine nothing is published (fail closed).
		if ($this->woo->getTransitionEngine() === null) {
			throw new RuntimeException('OpenRegister lifecycle engine unavailable: the batch cannot be published');
		}

		// The actual approval gate: status only says a review CAN start (fail closed).
		$this->assertApproved(batchId: $batchId);

	}//end assertMayPublish()

	/**
	 * Run the batch's publication; a publication OpenRegister refuses becomes a
	 * RuntimeException naming what the refusal names.
	 *
	 * @param callable(): mixed $publish Publishes the batch.
	 *
	 * @return mixed What $publish returns.
	 *
	 * @throws RuntimeException When OpenRegister refuses the publication.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	public function unlessRefused(callable $publish): mixed {
		try {
			return $publish();
		} catch (\OCA\OpenRegister\Exception\HookStoppedException $e) {
			throw new RuntimeException($this->refusedPublication(refusal: $e), 0, $e);
		}
	}//end unlessRefused()

	/**
	 * Evaluate the configured approval chain for a batch: the publish gate.
	 *
	 * Fail-closed policy on every branch. Publishing is refused when no chain is
	 * configured (the spec requires the ready_for_review -> published transition
	 * to be approval-gated and is silent on the unconfigured case), when the
	 * OpenRegister approval workflow cannot be consulted, and when the chain has
	 * not recorded a completed, approving sequence anchored on this batch.
	 *
	 * @param string $batchId The batch uuid the approval sequence is anchored on.
	 *
	 * @return void
	 *
	 * @throws RuntimeException Translated refusal naming what is missing.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function assertApproved(string $batchId): void {
		$chainId = $this->woo->getPublishApprovalChain();
		if ($chainId === null) {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked: no approval chain is configured (woo_publish_approval_chain).')
			);
		}

		// 'completed' is OpenRegister's release condition (every position approved);
		// running, rejected, terminated or absent sequences all refuse.
		$sequence = $this->newestSequence(batchId: $batchId, chainId: $chainId);
		if ($this->statusOf(sequence: $sequence) !== 'completed') {
			throw new RuntimeException(
				$this->l10n->t('Publishing is blocked: approval chain "%s" has not recorded a completed approval for this batch.', [$chainId])
			);
		}

	}//end assertApproved()

	/**
	 * The newest approval sequence of the chain anchored on the batch.
	 *
	 * @param string $batchId The batch uuid the approval sequence is anchored on.
	 * @param string $chainId The configured approval chain.
	 *
	 * @return mixed The sequence, or null when the chain recorded none.
	 *
	 * @throws RuntimeException When OpenRegister's approval workflow cannot be consulted.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function newestSequence(string $batchId, string $chainId): mixed {
		$mapper = $this->woo->getTaskSequenceMapper();
		if ($mapper === null || method_exists($mapper, 'findNewestForAnchor') === false) {
			throw $this->unverifiableChain(chainId: $chainId);
		}

		try {
			return $mapper->findNewestForAnchor(anchorObjectUuid: $batchId, templateId: $chainId);
		} catch (\Throwable $e) {
			$this->logger->warning('[WooService] approval chain lookup failed for batch ' . $batchId . ': ' . $e->getMessage());
			throw $this->unverifiableChain(chainId: $chainId);
		}

	}//end newestSequence()

	/**
	 * The refusal raised when an approval chain cannot be consulted.
	 *
	 * @param string $chainId The approval chain template id.
	 *
	 * @return RuntimeException The refusal.
	 */
	private function unverifiableChain(string $chainId): RuntimeException {
		return new RuntimeException(
			$this->l10n->t(
				'Publishing is blocked: the OpenRegister approval workflow is unavailable, so approval chain "%s" cannot be verified.',
				[$chainId]
			)
		);
	}//end unverifiableChain()

	/**
	 * A sequence's status, or an empty string when it has none.
	 *
	 * OpenRegister's TaskSequence is a Nextcloud Entity whose getters exist only
	 * through __call: method_exists() never sees getStatus(), is_callable() does.
	 *
	 * @param mixed $sequence The sequence, or null.
	 *
	 * @return string The status.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function statusOf($sequence): string {
		if (is_object($sequence) === true && is_callable([$sequence, 'getStatus']) === true) {
			return (string)$sequence->getStatus();
		}

		return '';

	}//end statusOf()

	/**
	 * Why the batch's publication was refused, naming the fields the refusal names.
	 *
	 * @param \OCA\OpenRegister\Exception\HookStoppedException $refusal The refused save.
	 *
	 * @return string The message.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	private function refusedPublication(\OCA\OpenRegister\Exception\HookStoppedException $refusal): string {
		$fields = array_keys((array)($refusal->getErrors()['fields'] ?? []));
		if ($fields === []) {
			return $this->l10n->t('The batch was not published: %s', [$refusal->getMessage()]);
		}

		return $this->l10n->t('The batch was not published. Its publication is missing: %s', [implode(', ', $fields)]);
	}//end refusedPublication()
}//end class
