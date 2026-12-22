<?php

/**
 * The Deck cards of a Woo batch's documents, through OpenRegister's deck leaf.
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

use Psr\Log\LoggerInterface;

/**
 * Links a Deck card to each document assessment of a batch and surfaces a card's
 * links when its assessment changes. The deck leaf owns the card mechanics
 * (ADR-022); this only delegates, best-effort: a card that cannot be linked is
 * logged and left out.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */
final class AssessmentCards {

	/**
	 * Constructor.
	 *
	 * @param object|null     $deck   OpenRegister's DeckCardService, or null when OpenRegister is unavailable.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly ?object $deck,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether the deck leaf reports the Deck app available at runtime.
	 *
	 * When false, the queue/board cannot be provided (ADR-022 — no bespoke
	 * fallback); callers surface a clear "Deck integration required" message.
	 *
	 * @return bool True when the Deck app is enabled.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function available(): bool {
		if ($this->deck === null) {
			return false;
		}

		try {
			return (bool)$this->deck->isDeckAvailable();
		} catch (\Throwable $e) {
			return false;
		}

	}//end available()

	/**
	 * Link a Deck card to each saved assessment, through the deck leaf.
	 *
	 * A card that cannot be linked is logged and left out; the others still link.
	 *
	 * @param array<int, array<string, mixed>> $assessmentRefs The saved assessment objects
	 * @param array<string, mixed> $batchContext The case reference, register and Deck board
	 *
	 * @return array<int, array<string, mixed>> The deck links that were made
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function link(array $assessmentRefs, array $batchContext): array {
		$deckLinks = [];
		foreach ($assessmentRefs as $ref) {
			$deckLink = $this->linkCard(ref: $ref, batchContext: $batchContext);
			if ($deckLink !== null) {
				$deckLinks[] = $deckLink;
			}
		}

		return $deckLinks;
	}//end link()

	/**
	 * Link or create the deck card of one assessment.
	 *
	 * @param array<string, mixed> $ref          The assessment reference (`id` or `uuid`, and its file name).
	 * @param array<string, mixed> $batchContext The batch's `boardId`, `register` and `caseReference`.
	 *
	 * @return array<string, mixed>|null The card link, or null when the reference has no id or the deck failed (logged).
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function linkCard(array $ref, array $batchContext): ?array {
		$uuid = (string)($ref['id'] ?? ($ref['uuid'] ?? ''));
		if ($uuid === '') {
			return null;
		}

		try {
			$data = $this->cardData(ref: $ref, batchContext: $batchContext);
			$link = $this->deck->linkOrCreateCard(objectUuid: $uuid, registerId: self::registerIdOf(batchContext: $batchContext), data: $data);
			return self::serialisedLink(link: $link, uuid: $uuid);
		} catch (\Throwable $e) {
			$this->logger->warning('[WooService] deck card link failed for ' . $uuid . ': ' . $e->getMessage());
			return null;
		}
	}//end linkCard()

	/**
	 * The card a deck leaf creates for one assessment.
	 *
	 * @param array<string, mixed> $ref          The assessment reference.
	 * @param array<string, mixed> $batchContext The batch's `boardId` and `caseReference`.
	 *
	 * @return array<string, mixed> The card data.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function cardData(array $ref, array $batchContext): array {
		return [
			'boardId' => (int)$batchContext['boardId'],
			// Stack provisioning/mapping is owned by the deck leaf + board template:
			// 0 lets the leaf place the card. WOO only contributes the status vocabulary.
			'stackId' => 0,
			'title' => $this->cardTitle(assessmentRef: $ref),
			'description' => 'WOO document — ' . $batchContext['caseReference'],
		];
	}//end cardData()

	/**
	 * The batch's register id, 0 when it is not numeric.
	 *
	 * @param array<string, mixed> $batchContext The batch's `register`.
	 *
	 * @return int The register id.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function registerIdOf(array $batchContext): int {
		if (is_numeric($batchContext['register']) === true) {
			return (int)$batchContext['register'];
		}

		return 0;
	}//end registerIdOf()

	/**
	 * A card link as an array: its own serialisation, else just the object it links.
	 *
	 * @param mixed  $link The deck leaf's answer.
	 * @param string $uuid The assessment's id.
	 *
	 * @return array<string, mixed> The link.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function serialisedLink(mixed $link, string $uuid): array {
		if (method_exists($link, 'jsonSerialize') === true) {
			return $link->jsonSerialize();
		}

		return ['objectUuid' => $uuid];
	}//end serialisedLink()

	/**
	 * Ask the deck leaf for the card(s) linked to an assessment object, after its
	 * assessment changed. The leaf reflects stack-driven status; the concrete stack
	 * move is performed by the deck widget on the board. Best-effort when Deck is
	 * unavailable.
	 *
	 * @param string $assessmentId The assessment object uuid.
	 *
	 * @return void
	 *
	 * @spec exclude deck-leaf plumbing — card move is the leaf's concern.
	 */
	public function moveToStack(string $assessmentId): void {
		if ($this->deck === null || $this->available() === false) {
			return;
		}

		try {
			$this->deck->getCardsForObject($assessmentId);
		} catch (\Throwable $e) {
			$this->logger->info('[WooService] deck card move skipped for ' . $assessmentId . ': ' . $e->getMessage());
		}

	}//end moveToStack()

	/**
	 * The title of an assessment's Deck card: its file name, or "Document".
	 *
	 * @param array<string, mixed> $assessmentRef The saved assessment object
	 *
	 * @return string The card title
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	private function cardTitle(array $assessmentRef): string {
		if ((string)($assessmentRef['fileName'] ?? '') !== '') {
			return (string)$assessmentRef['fileName'];
		}

		return 'Document';
	}//end cardTitle()
}//end class
