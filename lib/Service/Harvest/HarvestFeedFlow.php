<?php

/**
 * A harvest feed's flow: how long it keeps its runs, and what its status shows of it.
 *
 * OpenRegister writes one flow per scheduled source. This class reads that
 * flow for the feed's status (its cron, the next firing, the latest run and
 * the summary it emitted) and writes the feed's run retention on it through
 * OpenRegister's flow service. The caller has already checked that the
 * source is one of this app's feeds and that an administrator asks.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Harvest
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
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/specs/harvest-observability/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Harvest;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use Throwable;

/**
 * Reads and writes a feed's flow in OpenRegister.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
 */
class HarvestFeedFlow {

	/**
	 * How long a feed's flow keeps its runs, in days (REQ-HOB-003).
	 */
	public const RUN_RETENTION_DAYS = 30;

	/**
	 * OpenRegister's flow writer, which keeps a flow's run-history retention.
	 */
	private const FLOW_SERVICE = 'OCA\OpenRegister\Service\Flow\FlowService';

	/**
	 * OpenRegister's flow table, read for a feed's status.
	 */
	private const FLOW_MAPPER = 'OCA\OpenRegister\Db\FlowMapper';

	/**
	 * OpenRegister's flow-run table, read for a feed's latest run.
	 */
	private const FLOW_RUN_MAPPER = 'OCA\OpenRegister\Db\FlowRunMapper';

	/**
	 * Who reads a flow's runs; a null requester reads them unscoped.
	 */
	private const FLOW_RUN_VIEWER = 'OCA\OpenRegister\Db\FlowRunViewer';

	/**
	 * The cron reader OpenRegister schedules its flows with.
	 */
	private const CRON_EXPRESSION = 'Cron\CronExpression';

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookup $openRegister OpenRegister's services.
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
	) {
	}//end __construct()

	/**
	 * A source's flow, the flow's next firing and its latest run, for the feed's status.
	 *
	 * @param object $source The feed's source.
	 *
	 * @return array{flow: array<string, mixed>|null, nextRun: string|null, latestRun: array<string, mixed>|null} The flow part of the status.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function statusOf(object $source): array {
		$status = ['flow' => null, 'nextRun' => null, 'latestRun' => null];
		$flow   = $this->flowOf(source: $source);
		if ($flow === null) {
			return $status;
		}

		$cron = trim((string) $flow->getCron());
		$status['flow'] = $this->flowView(flow: $flow, cron: $cron);
		if ($flow->getEnabled() !== false) {
			$status['nextRun'] = $this->nextRun(cron: $cron);
		}

		$status['latestRun'] = $this->latestRun(flowId: (string) $flow->getUuid());

		return $status;
	}//end statusOf()

	/**
	 * The flow as the source's status shows it: id, whether it runs, its schedule and retention.
	 *
	 * @param object $flow The flow.
	 * @param string $cron Its trimmed cron expression.
	 *
	 * @return array{id: string, enabled: bool, cron: string, retentionDays: mixed} The flow.
	 */
	private function flowView(object $flow, string $cron): array {
		return [
			'id' => (string) $flow->getUuid(),
			'enabled' => ($flow->getEnabled() !== false),
			'cron' => $cron,
			'retentionDays' => $flow->getRetentionDays(),
		];
	}//end flowView()

	/**
	 * Keep the stored feed's flow runs for RUN_RETENTION_DAYS, through OpenRegister's flow service.
	 *
	 * A feed without a flow (no schedule) has nothing to keep. A refusal (the
	 * flow belongs to another administrator) leaves the instance default in
	 * place rather than failing a save that OpenRegister already stored.
	 *
	 * @param object $source The stored source.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-3.1
	 */
	public function keepRuns(object $source): void {
		$flowId = $this->flowIdOf(source: $source);
		if ($flowId === null) {
			return;
		}

		try {
			$this->openRegister->installedService(serviceId: self::FLOW_SERVICE, unavailable: 'OpenRegister is not installed.')
				->save(['retentionDays' => self::RUN_RETENTION_DAYS], $flowId);
		} catch (Throwable) {
			return;
		}
	}//end keepRuns()

	/**
	 * The flow a source runs on, or null when it has none (no schedule, or it is gone).
	 *
	 * @param object $source The source.
	 *
	 * @return object|null The flow.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	private function flowOf(object $source): ?object {
		$flowId = $this->flowIdOf(source: $source);
		if ($flowId === null) {
			return null;
		}

		try {
			return $this->openRegister->installedService(serviceId: self::FLOW_MAPPER, unavailable: 'OpenRegister is not installed.')->findByUuid($flowId);
		} catch (Throwable) {
			return null;
		}
	}//end flowOf()

	/**
	 * The uuid of the flow a stored source names, or null.
	 *
	 * OpenRegister's Source is a Nextcloud Entity, whose getters are answered
	 * by __call: method_exists() is false for them, is_callable() is not.
	 *
	 * @param object $source The source.
	 *
	 * @return string|null The flow uuid.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-3.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
	 */
	private function flowIdOf(object $source): ?string {
		if (is_callable([$source, 'getFlowId']) === false) {
			return null;
		}

		$flowId = trim((string) $source->getFlowId());
		if ($flowId === '') {
			return null;
		}

		return $flowId;
	}//end flowIdOf()

	/**
	 * The next firing of a cron expression, as ISO 8601, or null when it cannot be read.
	 *
	 * @param string $cron The flow's cron expression.
	 *
	 * @return string|null The next run.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	private function nextRun(string $cron): ?string {
		$reader = self::CRON_EXPRESSION;
		if ($cron === '' || class_exists($reader) === false) {
			return null;
		}

		try {
			return (new $reader($cron))->getNextRunDate(new DateTimeImmutable())->format(DateTimeInterface::ATOM);
		} catch (Throwable) {
			return null;
		}
	}//end nextRun()

	/**
	 * The flow's newest run with the harvest summary it emitted and the reason it stopped, or null when it never ran.
	 *
	 * @param string $flowId The flow uuid.
	 *
	 * @return array<string, mixed>|null The run.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function latestRun(string $flowId): ?array {
		$read = $this->readLatest(flowId: $flowId);
		if ($read === null) {
			return null;
		}

		$json = $read['run']->jsonSerialize();
		$item = ($this->itemsOf(mapper: $read['mapper'], viewer: $read['viewer'], json: $json)[0] ?? null);

		return self::runRow(json: $json, summary: $this->summaryOf(item: $item));
	}//end latestRun()

	/**
	 * Read a flow's newest run with the mapper and viewer that read it, or null when it never ran or cannot be read.
	 *
	 * @param string $flowId The flow uuid.
	 *
	 * @return array{mapper: object, viewer: object, run: object}|null The run and what read it.
	 */
	private function readLatest(string $flowId): ?array {
		$viewerClass = self::FLOW_RUN_VIEWER;
		try {
			$mapper = $this->openRegister->installedService(serviceId: self::FLOW_RUN_MAPPER, unavailable: 'OpenRegister is not installed.');
			$viewer = new $viewerClass(null, []);
			$runs   = $mapper->latestRunsByFlow([$flowId], $viewer);
		} catch (Throwable) {
			return null;
		}

		$run = (array_values($runs)[0] ?? null);
		if (is_object($run) === false) {
			return null;
		}

		return ['mapper' => $mapper, 'viewer' => $viewer, 'run' => $run];
	}//end readLatest()

	/**
	 * The run as the status page shows it.
	 *
	 * @param array<string, mixed>      $json    The run's JSON.
	 * @param array<string, mixed>|null $summary The harvest summary of its first item.
	 *
	 * @return array<string, mixed> The run.
	 */
	private static function runRow(array $json, ?array $summary): array {
		return [
			'id' => ($json['uuid'] ?? null),
			'status' => ($json['status'] ?? null),
			'created' => ($json['created'] ?? null),
			'updated' => ($json['updated'] ?? null),
			'error' => ($json['error'] ?? null),
			'summary' => $summary,
		];
	}//end runRow()

	/**
	 * The harvest summary a run's first item carries, or null when it carries none.
	 *
	 * OpenRegister carries a run's items as {json, binary, pairedItem}; a bare
	 * summary is read as it is.
	 *
	 * @param mixed $item The run's first item.
	 *
	 * @return array<string, mixed>|null The summary.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function summaryOf($item): ?array {
		if (is_array($item) === true && is_array($item['json'] ?? null) === true) {
			return $item['json'];
		}

		if (is_array($item) === false) {
			return null;
		}

		return $item;
	}//end summaryOf()

	/**
	 * The items of a run. latestRunsByFlow() answers summary rows without
	 * them, so the run itself is read when its row carries none.
	 *
	 * @param object               $mapper The flow run mapper.
	 * @param object               $viewer Who reads.
	 * @param array<string, mixed> $json   The run's summary row.
	 *
	 * @return array<int, mixed> The items.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function itemsOf(object $mapper, object $viewer, array $json): array {
		$items = ($json['items'] ?? []);
		if (is_array($items) === true && $items !== []) {
			return array_values($items);
		}

		return $this->storedItems(reader: ['mapper' => $mapper, 'viewer' => $viewer], uuid: trim((string) ($json['uuid'] ?? '')));
	}//end itemsOf()

	/**
	 * The items of the stored run, read as the viewer; none when the run is unknown or unreadable.
	 *
	 * @param array{mapper: object, viewer: object} $reader The flow run mapper and who reads.
	 * @param string                                $uuid   The run's uuid, or ''.
	 *
	 * @return array<int, mixed> The items.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function storedItems(array $reader, string $uuid): array {
		if ($uuid === '') {
			return [];
		}

		$full = $this->visibleFlow(reader: $reader, uuid: $uuid);
		if (is_object($full) === false) {
			return [];
		}

		$items = ($full->jsonSerialize()['items'] ?? []);
		if (is_array($items) === false) {
			return [];
		}

		return array_values($items);
	}//end storedItems()

	/**
	 * The stored flow the viewer may see, or null when it cannot be read.
	 *
	 * @param array  $reader The mapper and the viewer.
	 * @param string $uuid   The flow uuid.
	 *
	 * @return mixed The flow entity, or null.
	 */
	private function visibleFlow(array $reader, string $uuid): mixed {
		try {
			return $reader['mapper']->findByUuidVisibleTo($uuid, $reader['viewer']);
		} catch (Throwable) {
			return null;
		}
	}//end visibleFlow()
}//end class
