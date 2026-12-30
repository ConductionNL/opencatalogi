<?php

/**
 * The batch and assessment records of a disclosure batch.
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

namespace OCA\OpenCatalogi\Service\Disclosure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Service\ReadsObjectProperties;
use RuntimeException;
use OCA\OpenCatalogi\Service\WooService;

/**
 * Builds and stamps the records a disclosure batch stores: the new batch, an
 * assessment verdict, the published state and the stored inventory list. It
 * reads and writes nothing itself; {@see WooService} stores what it returns.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-batch-data-model
 */
final class BatchRecords {
	use ReadsObjectProperties;

	/**
	 * Whether a refusal ground matches the search needle by code or label.
	 *
	 * @param array  $ground The refusal ground
	 * @param string $needle The lower-cased search needle; empty matches every ground
	 *
	 * @return bool True when the ground is listed
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	public function groundMatches(array $ground, string $needle): bool {
		if ($needle === '') {
			return true;
		}

		$haystack = (string)$ground['code'] . ' ' . (string)($ground['label'] ?? '');

		return mb_strpos(mb_strtolower($haystack), $needle) !== false;
	}//end groundMatches()

	/**
	 * Write the assessment, its grounds and who assessed it when onto the stored assessment object.
	 *
	 * Changing to "openbaar" or back to "te beoordelen" clears the grounds; otherwise
	 * the selected grounds are stored, deduplicated. The codes just saved are dossiq's
	 * settled codes, marked so the repair step that maps earlier codes never shifts
	 * them (REQ-WVC-003).
	 *
	 * @param array<string,mixed>                                                      $data    The stored assessment object.
	 * @param array{assessment: string, grounds: array<int,string>, assessedBy: string} $verdict The new assessment enum value, the selected
	 *                                                                                           grounds and the user id it is recorded under.
	 *
	 * @return array<string,mixed> The object with the assessment applied.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function stampAssessment(array $data, array $verdict): array {
		$assessment = $verdict['assessment'];
		$data['assessment'] = $assessment;
		$data['weigeringsgronden'] = [];
		if ($assessment !== 'openbaar' && $assessment !== 'te_beoordelen') {
			$data['weigeringsgronden'] = array_values(array_unique(array_map('strval', $verdict['grounds'])));
		}

		$data['groundsListVersion'] = RefusalGrounds::SETTLED_LIST_VERSION;
		$data['unmappedGrounds'] = [];

		$data['assessedBy'] = $verdict['assessedBy'];
		$data['assessedAt'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);

		return $data;
	}//end stampAssessment()

	/**
	 * Clear a person's verification when the redaction it was given to changed.
	 *
	 * @param array<string, mixed> $before The assessment before this save's redaction.
	 * @param array<string, mixed> $after The assessment with this save's redaction.
	 *
	 * @return array<string, mixed> The assessment to store.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function withoutStaleVerification(array $before, array $after): array {
		foreach (['anonymizedDocument', 'anonymizedDocumentHash', 'redactionStatus'] as $field) {
			if ((string)($before[$field] ?? '') !== (string)($after[$field] ?? '')) {
				$after['redactionVerifiedBy'] = '';
				$after['redactionVerifiedAt'] = null;
				return $after;
			}
		}

		return $after;
	}//end withoutStaleVerification()

	/**
	 * A new batch object, in progress, for its saved assessments.
	 *
	 * @param array<int, array<string, mixed>> $assessmentRefs The saved assessment objects
	 * @param array<string, mixed> $batchContext The case reference, Deck board, Deck availability, creation time and
	 *                                           the user id the batch is recorded under
	 *
	 * @return array<string, mixed> The batch object data
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
	 */
	public function newBatch(array $assessmentRefs, array $batchContext): array {
		return [
			'caseReference' => $batchContext['caseReference'],
			'status' => 'in_progress',
			'deckBoardId' => $batchContext['boardId'],
			'deckAvailable' => $batchContext['deckAvailable'],
			'documents' => array_map(static fn (array $r): string => (string)($r['id'] ?? ($r['uuid'] ?? '')), $assessmentRefs),
			'decisionLetter' => '',
			'inventoryList' => '',
			'createdAt' => $batchContext['now'],
			'updatedAt' => $batchContext['now'],
			'createdBy' => $batchContext['createdBy'],
		] + $this->receivedDateField(batchContext: $batchContext);
	}//end newBatch()

	/**
	 * The `caseReceivedDate` a new batch stores: the day its request was received, or nothing when unknown.
	 *
	 * @param array<string, mixed> $batchContext The batch context, with `caseReceivedDate` when known.
	 *
	 * @return array<string, string> One entry, or none.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#scenario-publication-includes-woo-specific-metadata
	 */
	private function receivedDateField(array $batchContext): array {
		$received = (string)($batchContext['caseReceivedDate'] ?? '');
		if ($received === '') {
			return [];
		}

		return ['caseReceivedDate' => $received];
	}//end receivedDateField()

	/**
	 * The first unpublished batch of the case among the search results.
	 *
	 * @param iterable<mixed> $found         The search results
	 * @param string          $caseReference The Procest WOO case reference
	 *
	 * @return array<string, mixed>|null The open batch, or null when there is none
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	public function unpublishedBatchOf(iterable $found, string $caseReference): ?array {
		foreach ($found as $item) {
			$batch = $this->plainArray(object: $item);
			// The search filters on the reference; the check here keeps a loose match out.
			if ((string)($batch['caseReference'] ?? '') === $caseReference && ($batch['status'] ?? '') !== 'published') {
				return $batch;
			}
		}

		return null;
	}//end unpublishedBatchOf()

	/**
	 * How many assessments sit in each assessment status; unknown statuses are not counted.
	 *
	 * @param array $assessments The batch's document assessments.
	 *
	 * @return array The count per known status.
	 *
	 * @psalm-param   array<int, array<string, mixed>> $assessments
	 * @phpstan-param array<int, array<string, mixed>> $assessments
	 * @psalm-return   array<string, int>
	 * @phpstan-return array<string, int>
	 *
	 * @spec openspec/changes/archive/2026-10-07-woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 */
	public function assessmentCounts(array $assessments): array {
		$counts = array_fill_keys(array_keys(WooService::ASSESSMENTS), 0);
		foreach ($assessments as $assessment) {
			$status = (string)($assessment['assessment'] ?? 'te_beoordelen');
			if (array_key_exists($status, $counts) === true) {
				$counts[$status]++;
			}
		}

		return $counts;
	}//end assessmentCounts()

	/**
	 * The batch stamped as published: when, how many documents, and its WOO publication facts.
	 *
	 * @param array<string, mixed> $batch The batch
	 * @param string               $now   The publication time (ATOM)
	 * @param array<string, mixed> $meta  The WOO publication facts
	 *
	 * @return array<string, mixed> The batch to store
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	public function stampedPublished(array $batch, string $now, array $meta): array {
		$batch['publishedAt'] = $now;
		$batch['publishedCount'] = (int)$meta['publishedCount'];
		$batch['updatedAt'] = $now;
		$batch['wooPublication'] = $meta;
		unset($batch['documentSummary']);

		return $batch;
	}//end stampedPublished()

	/**
	 * What a published batch records about its publication: the decision date, the
	 * publication and its reading-room URL, the attached documents and the counts.
	 *
	 * The reading-room URL is derived from the existing catalog website route (the
	 * catalog id is the public, shareable, permanent slug); a batch without a
	 * reading-room catalog uses its own id.
	 *
	 * @param array<string, mixed> $batch     The batch record, with its `id`.
	 * @param array<string, mixed> $published The `publication`, its `listings` and the moment it was published (`at`, ATOM).
	 *
	 * @return array<string, mixed> The batch's `wooPublication`.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function publicationMeta(array $batch, array $published): array {
		$publication = $published['publication'];

		return $this->requestDateOf(batch: $batch) + [
			'wooDecisionDate' => substr((string)$published['at'], 0, 10),
			'wooRequestReference' => (string)($batch['caseReference'] ?? ''),
			'wooCategory' => $publication['wooCategory'],
			'publication' => $publication['id'],
			'publicationUrl' => $publication['url'],
			'attached' => $publication['attached'],
			// What was written into each attached copy, by file name (published-file-carries-its-facts, REQ-PFF-002).
			'embeddedTitles' => ($publication['embeddedTitles'] ?? []),
		] + $this->batchFacts(batch: $batch, listings: $published['listings']);
	}//end publicationMeta()

	/**
	 * The `wooRequestDate` of a batch's publication: the day its request was received, or nothing when unknown.
	 *
	 * @param array<string, mixed> $batch The batch, with its `caseReceivedDate` when known.
	 *
	 * @return array<string, string> One entry, or none.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#scenario-publication-includes-woo-specific-metadata
	 */
	private function requestDateOf(array $batch): array {
		$received = substr((string)($batch['caseReceivedDate'] ?? ''), 0, 10);
		if ($received === '') {
			return [];
		}

		return ['wooRequestDate' => $received];
	}//end requestDateOf()

	/**
	 * The batch side of the WOO publication facts: counts, letter, inventory, listings and reading room.
	 *
	 * A batch without a reading-room catalog uses its own id in the reading-room URL.
	 *
	 * @param array<string, mixed>            $batch    The batch, with its `id`
	 * @param array<int, array<string,mixed>> $listings The published listings
	 *
	 * @return array<string, mixed> The facts
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	private function batchFacts(array $batch, array $listings): array {
		$readingRoomCatalog = (string)($batch['readingRoomCatalog'] ?? $batch['id']);

		return [
			'documentCount' => (int)($batch['documentSummary']['total'] ?? 0),
			'publishedCount' => count($listings),
			'decisionLetter' => (string)($batch['decisionLetter'] ?? ''),
			'inventoryList' => (string)($batch['inventoryList'] ?? ''),
			'listings' => $listings,
			'catalogType' => 'woo_reading_room',
			'readingRoomUrl' => '/index.php/apps/opencatalogi/' . $readingRoomCatalog,
		];
	}//end batchFacts()

	/**
	 * The version number the next inventory list gets.
	 *
	 * @param array<string, mixed>|null $stored The stored list, if any.
	 *
	 * @return int 1 for the first list, else one more than the stored version.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	public function nextInventoryVersion(?array $stored): int {
		if ($stored === null) {
			return 1;
		}

		return ((int)($stored['version'] ?? 0) + 1);
	}//end nextInventoryVersion()

	/**
	 * The inventory list stored on a batch, decoded.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, mixed>|null The stored list, or null when none is stored.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md
	 */
	public function storedInventory(array $batch): ?array {
		// OpenRegister may hand a stored JSON string back decoded.
		$stored = ($batch['inventoryList'] ?? null);
		if (is_string($stored) === true) {
			$stored = json_decode($stored, true);
		}

		if (is_array($stored) === true) {
			return $stored;
		}

		return null;
	}//end storedInventory()

	/**
	 * The id of the batch that lists a document-assessment.
	 *
	 * @param array<int, mixed> $batchStore    The object service, register and batch schema, as the store gives them.
	 * @param string            $assessmentId  The document-assessment object uuid.
	 *
	 * @return string The batch uuid.
	 *
	 * @throws RuntimeException When no batch lists the document.
	 *
	 * @spec openspec/changes/declarative-pages-own-gap/specs/woo-transparency/spec.md
	 */
	public function batchIdOf(array $batchStore, string $assessmentId): string {
		[$objectService, $register, $batchSchema] = $batchStore;
		$found = $objectService->searchObjects(
			query: ['@self' => ['register' => $register, 'schema' => $batchSchema]],
			_rbac: false,
			_multitenancy: false
		);
		foreach ($found as $item) {
			$batch = $this->plainArray(object: $item);
			if (in_array($assessmentId, array_map('strval', (array)($batch['documents'] ?? [])), true) === true) {
				return (string)($batch['id'] ?? ($batch['uuid'] ?? ''));
			}
		}

		throw new RuntimeException('Assessment not found: ' . $assessmentId);
	}//end batchIdOf()
}//end class
