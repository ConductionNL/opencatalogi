<?php

/**
 * The retention evaluation: which publications expire, and what happens to them.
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
 * @spec exclude internal helper split out of RetentionService::evaluate().
 */

namespace OCA\OpenCatalogi\Service;

use Closure;
use Psr\Log\LoggerInterface;

/**
 * Decides the retention outcome of every candidate publication and applies it, or
 * only plans it on a dry run. The configured run and the warning window come from
 * the service that owns the configuration.
 */
final class RetentionEvaluator {

	use ReadsObjectProperties;

	/**
	 * Constructor.
	 *
	 * @param Closure $windowDays Returns the warning window in days.
	 * @param Closure $decide Appends an audited decision record to a publication: (data, decision, note) => data.
	 * @param RetentionHotspotHold $hotspots Names the archive hotspot keeping a publication.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly Closure $windowDays,
		private readonly Closure $decide,
		private readonly RetentionHotspotHold $hotspots,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Evaluate every candidate publication of the run.
	 *
	 * @param RetentionRun|null $run The configured run, or null when OpenRegister or its config is missing.
	 * @param bool $dryRun Report the planned actions without saving anything.
	 *
	 * @return array<string, mixed> Counts per outcome; plus `planned` on a dry run.
	 *
	 * @spec exclude internal helper split out of RetentionService::evaluate().
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The dry run is the command's safe default; the job keeps the plain call.
	 */
	public function evaluate(?RetentionRun $run, bool $dryRun): array {
		if ($run === null) {
			$this->logger->info('[RetentionService] register/schema unconfigured or OpenRegister unavailable; skipping evaluation');
			$counts = ['expiringSoon' => 0, 'reviewRequired' => 0, 'depublished' => 0, 'archived' => 0];
			return $this->evaluationResult(counts: $counts, planned: [], dryRun: $dryRun);
		}

		[$counts, $planned] = $this->evaluateCandidates(run: $run, dryRun: $dryRun);
		return $this->evaluationResult(counts: $counts, planned: $planned, dryRun: $dryRun);
	}//end evaluate()

	/**
	 * Evaluate every retention candidate of a run: count each outcome, act on it or, held or on a dry run, plan it.
	 *
	 * @param RetentionRun $run    The evaluation run.
	 * @param bool         $dryRun Report the planned actions without saving anything.
	 *
	 * @return array{0: array<string, int>, 1: array<int, array<string, string>>} The counts and the planned actions.
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-daily-retention-evaluation-job-ret-005
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Carries evaluate()'s dry run.
	 */
	private function evaluateCandidates(RetentionRun $run, bool $dryRun): array {
		$counts = ['expiringSoon' => 0, 'reviewRequired' => 0, 'depublished' => 0, 'archived' => 0];
		$planned = [];
		foreach (($this->retentionCandidates(run: $run) ?? []) as $object) {
			$step = $this->evaluateOne(run: $run, job: ['object' => $object, 'dryRun' => $dryRun]);
			if ($step === null) {
				continue;
			}

			$counts[$step['outcome']] = (($counts[$step['outcome']] ?? 0) + 1);
			if ($step['applied'] === false) {
				$planned[] = $step['entry'];
			}
		}

		return [$counts, $planned];
	}//end evaluateCandidates()

	/**
	 * Evaluate one candidate and, unless it is a dry run or held by a hotspot, apply its outcome.
	 *
	 * @param RetentionRun         $run The run.
	 * @param array<string, mixed> $job The candidate `object` and the run's `dryRun` flag.
	 *
	 * @return array{outcome: string, held: bool, entry: array<string, mixed>, applied: bool}|null The step, or null when nothing applies.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function evaluateOne(RetentionRun $run, array $job): ?array {
		$data = $this->plainArray(object: $job['object']);
		$step = $this->evaluationStep(run: $run, data: $data);
		if ($step === null) {
			return null;
		}

		$applied = ($step['held'] === false && $job['dryRun'] === false);
		if ($applied === true) {
			$this->applyOutcome(run: $run, data: $data, outcome: $step['outcome']);
		}

		return $step + ['applied' => $applied];
	}//end evaluateOne()

	/**
	 * What the evaluation does with one publication: nothing (null), or an outcome with its planned entry and whether a hotspot holds it.
	 *
	 * @param RetentionRun         $run  The evaluation run.
	 * @param array<string, mixed> $data The publication.
	 *
	 * @return array{outcome: string, held: bool, entry: array<string, string>}|null The step.
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-daily-retention-evaluation-job-ret-005
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.1
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function evaluationStep(RetentionRun $run, array $data): ?array {
		$outcome = $this->plannedOutcome(run: $run, data: $data);
		if ($outcome === null) {
			return null;
		}

		$hold = $this->hotspotHold(run: $run, data: $data, outcome: $outcome);
		if ($hold !== null) {
			$entry = self::plannedEntry(data: $data, outcome: $hold['outcome']) + array_intersect_key($hold, ['subject' => true]);
			return ['outcome' => $hold['outcome'], 'held' => true, 'entry' => $entry];
		}

		return ['outcome' => $outcome, 'held' => false, 'entry' => self::plannedEntry(data: $data, outcome: $outcome)];
	}//end evaluationStep()

	/**
	 * The hold of an archive hotspot on a publication about to be depublished or archived, or null (REQ-THA-003).
	 *
	 * A held publication gets no action and no evaluation stamp: nothing is written to it.
	 *
	 * @param RetentionRun $run The run.
	 * @param array<string, mixed> $data The publication.
	 * @param string $outcome The outcome the run planned.
	 *
	 * @return array{outcome: string, subject?: string}|null The hold.
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.1
	 */
	private function hotspotHold(RetentionRun $run, array $data, string $outcome): ?array {
		if ($outcome !== 'depublished' && $outcome !== 'archived') {
			return null;
		}

		return $this->hotspots->holdOf(objectService: $run->objectService, publication: $data);
	}//end hotspotHold()

	/**
	 * A dry run's planned action for one publication.
	 *
	 * @param array<string, mixed> $data    The publication.
	 * @param string               $outcome The action it would get.
	 *
	 * @return array{id: string, title: string, action: string}
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	private static function plannedEntry(array $data, string $outcome): array {
		return [
			'id' => (string)($data['id'] ?? ($data['uuid'] ?? '')),
			'title' => (string)($data['title'] ?? ''),
			'action' => $outcome,
		];
	}//end plannedEntry()

	/**
	 * The evaluation's answer: the counts, and on a dry run the planned actions.
	 *
	 * @param array<string, int> $counts The counts.
	 * @param array<int, array<string, string>> $planned The planned actions.
	 * @param bool $dryRun Whether this was a dry run.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-20-integration-maintenance-commands/specs/maintenance-commands/spec.md
	 */
	private function evaluationResult(array $counts, array $planned, bool $dryRun): array {
		if ($dryRun === true) {
			$counts['planned'] = $planned;
		}

		return $counts;
	}//end evaluationResult()

	/**
	 * The publications whose retentionExpiresAt lies at or before the end of the warning window.
	 *
	 * Covers both expiring-soon and already-expired publications, in one plain object search.
	 *
	 * @param RetentionRun $run The evaluation run.
	 *
	 * @return array<int, mixed>|null The rows, or null when the search failed (logged).
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-daily-retention-evaluation-job-ret-005
	 */
	private function retentionCandidates(RetentionRun $run): ?array {
		$query = (new RetentionQueue(now: $run->now))->query(
			scope: ['register' => $run->register, 'schema' => $run->schema],
			windowDays: ($this->windowDays)()
		);

		try {
			$result = $run->objectService->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false);
		} catch (\Throwable $e) {
			$this->logger->error('[RetentionService] retention search failed: ' . $e->getMessage());
			return null;
		}

		return ($result['results'] ?? []);
	}//end retentionCandidates()

	/**
	 * Decide, without saving, what the evaluation does with one publication: skip it,
	 * flag it as expiring soon or for review, or act on its expiry.
	 *
	 * A publication without a parseable expiry, or already evaluated today, is skipped.
	 *
	 * @param RetentionRun $run The evaluation run.
	 * @param array<string, mixed> $data The publication.
	 *
	 * @return string|null The count it adds to, or null when skipped.
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-daily-retention-evaluation-job-ret-005
	 */
	private function plannedOutcome(RetentionRun $run, array $data): ?string {
		if ($run->evaluatedToday(data: $data) === true) {
			return null;
		}

		$expiry = (new RetentionRules())->parseDate(value: ($data['retentionExpiresAt'] ?? null));
		if ($expiry === null) {
			return null;
		}

		if ($expiry > $run->now) {
			return 'expiringSoon';
		}

		$counted = ['depublish' => 'depublished', 'archive' => 'archived'];
		return ($counted[(string)($data['retentionAction'] ?? 'review')] ?? 'reviewRequired');
	}//end plannedOutcome()

	/**
	 * Carry out a planned outcome: stamp a flag-only outcome, act on an expiry.
	 *
	 * @param RetentionRun $run The evaluation run.
	 * @param array<string, mixed> $data The publication.
	 * @param string $outcome The outcome {@see plannedOutcome()} chose.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-daily-retention-evaluation-job-ret-005
	 */
	private function applyOutcome(RetentionRun $run, array $data, string $outcome): void {
		if ($outcome === 'expiringSoon' || $outcome === 'reviewRequired') {
			$run->stampEvaluated(data: $data);
			return;
		}

		$this->actOnExpiry(run: $run, data: $data);
	}//end applyOutcome()

	/**
	 * Act on an expired publication per its retentionAction.
	 *
	 * `depublish` sets depublicationDate; `archive` also requests the archived
	 * lifecycle status, which removes it from public surfaces (RET-006). Both record
	 * the decision. Any other action only flags it for review: visibility unchanged.
	 *
	 * @param RetentionRun $run The evaluation run.
	 * @param array<string, mixed> $data The publication.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-daily-retention-evaluation-job-ret-005
	 */
	private function actOnExpiry(RetentionRun $run, array $data): void {
		$action = (string)($data['retentionAction'] ?? 'review');
		$counted = ['depublish' => 'depublished', 'archive' => 'archived'];
		if (isset($counted[$action]) === false) {
			$run->stampEvaluated(data: $data);
			return;
		}

		$data = (new RetentionRules(now: $run->now))->expiredWithdrawal(data: $data, action: $action);
		$run->save(data: ($this->decide)(data: $data, decision: 'auto-' . $action, note: 'retention term expired'));
	}//end actOnExpiry()
}//end class
