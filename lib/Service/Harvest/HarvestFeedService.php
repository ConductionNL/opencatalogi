<?php

/**
 * Harvest feeds: OpenRegister sources owned by OpenCatalogi.
 *
 * A feed is an OpenRegister `Source` of one of this app's fetcher types
 * (`opencatalogi.dcat-jsonld` unless the feed names another),
 * written through OpenRegister's `SourceService` (never the mapper). This
 * service is not a pass-through: it is admin only, it lists only this app's
 * sources, it works out the register and schema from the catalogue (refusing a
 * schema outside it), and it writes the fields that keep a harvested dataset a
 * draft that names its source on every save.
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
 * @spec openspec/changes/harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-a-harvest-feed-is-an-openregister-source-owned-by-opencatalogi-req-hfi-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Harvest;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\HarvestFeedServiceInterface;
use OCA\OpenCatalogi\Harvest\RegisterSourceFetchersListener;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCP\IGroupManager;
use OCP\IUserSession;
use Throwable;

/**
 * Lists, saves and deletes this app's harvest feeds.
 *
 * @spec openspec/changes/harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-a-harvest-feed-is-an-openregister-source-owned-by-opencatalogi-req-hfi-002
 */
class HarvestFeedService implements HarvestFeedServiceInterface {

	/**
	 * The application every feed is owned by.
	 */
	public const APPLICATION = 'opencatalogi';

	/**
	 * The fetcher a feed runs when it names none.
	 */
	public const TYPE = 'opencatalogi.dcat-jsonld';

	/**
	 * The publication fields a harvest never writes, so a harvested dataset
	 * stays a draft until an editor publishes it (REQ-HFI-004).
	 *
	 * @var array<int, string>
	 */
	public const PROTECTED_FIELDS = ['publicationDate', 'depublicationDate', 'status'];

	/**
	 * Where OpenRegister writes the dataset's `@id` and the source's uuid (REQ-HFI-005).
	 *
	 * @var array<string, string>
	 */
	public const PROVENANCE = ['externalIdProperty' => 'source', 'sourceProperty' => 'derivedFrom'];

	/**
	 * The fields an administrator sets on a feed.
	 *
	 * @var array<int, string>
	 */
	private const EDITABLE = ['title', 'description', 'config', 'mappingId', 'schedule', 'runAs', 'syncEnabled', 'maxItemsPerRun'];

	/**
	 * OpenRegister's source writer.
	 */
	private const SOURCE_SERVICE = 'OCA\OpenRegister\Service\Sync\SourceService';

	/**
	 * OpenRegister's source table, read for the list.
	 */
	private const SOURCE_MAPPER = 'OCA\OpenRegister\Db\SourceMapper';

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
	 * How long a feed's flow keeps its runs, in days (REQ-HOB-003).
	 */
	public const RUN_RETENTION_DAYS = 30;

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookup    $openRegister OpenRegister's services.
	 * @param HarvestFeedCatalogues $catalogues   The register and schema of a feed's catalogue.
	 * @param IUserSession          $session      The caller.
	 * @param IGroupManager         $groups       Whether the caller is an administrator.
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
		private readonly HarvestFeedCatalogues $catalogues,
		private readonly IUserSession $session,
		private readonly IGroupManager $groups,
	) {
	}//end __construct()

	/**
	 * This app's feeds.
	 *
	 * @return array<int, array<string, mixed>> The feeds, as OpenRegister serialises its sources.
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator.
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-2.1
	 */
	public function list(): array {
		$this->assertAdmin();

		$sources = $this->sourceMapper()->findAll(null, null, ['application' => self::APPLICATION]);

		$feeds = [];
		foreach ($sources as $source) {
			if ($source->getApplication() === self::APPLICATION) {
				$feeds[] = $source->jsonSerialize();
			}
		}

		return $feeds;
	}//end list()

	/**
	 * Save a new feed.
	 *
	 * @param array<string, mixed> $data The feed's fields; `targetSchema` is the schema picked in the catalogue.
	 *
	 * @return array<string, mixed> The stored feed.
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator, or a field is refused.
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-2.1
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function create(array $data): array {
		$this->assertAdmin();

		$fields = array_merge(
			$this->editableFields(data: $data),
			$this->target(config: ($data['config'] ?? null), schema: ($data['targetSchema'] ?? null)),
			['conflictStrategy' => 'manual', 'syncEnabled' => (bool) ($data['syncEnabled'] ?? true)],
			['type' => $this->typeOf(type: ($data['type'] ?? self::TYPE))],
			$this->fixedFields()
		);

		return $this->write(write: static fn (object $sources): object => $sources->create(data: $fields));
	}//end create()

	/**
	 * Change a feed. A save that touches neither the source nor the schema
	 * (Switch off, a new schedule) keeps the stored target.
	 *
	 * @param int                  $id   The feed's source id.
	 * @param array<string, mixed> $data The changed fields.
	 *
	 * @return array<string, mixed> The stored feed.
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator, the feed is not this app's, or a field is refused.
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-2.1
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function update(int $id, array $data): array {
		$this->assertAdmin();
		$current = $this->ownSource(id: $id);

		$fields = $this->editableFields(data: $data);
		if (array_key_exists('config', $data) === true || array_key_exists('targetSchema', $data) === true) {
			$fields = array_merge(
				$fields,
				$this->target(
					config: ($data['config'] ?? $current->getConfig()),
					schema: ($data['targetSchema'] ?? $current->getTargetSchema())
				)
			);
		}

		if (array_key_exists('type', $data) === true) {
			$fields['type'] = $this->typeOf(type: $data['type']);
		}

		$fields = array_merge($fields, $this->fixedFields());

		return $this->write(write: static fn (object $sources): object => $sources->update(id: $id, data: $fields));
	}//end update()

	/**
	 * Delete a feed and its flow; OpenRegister keeps its sync records as history.
	 *
	 * @param int $id The feed's source id.
	 *
	 * @return void
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator, or the feed is not this app's.
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-2.1
	 */
	public function delete(int $id): void {
		$this->assertAdmin();
		$this->ownSource(id: $id);

		$this->sourceService()->delete(id: $id);
	}//end delete()

	/**
	 * One feed's status: the source, its flow, the flow's next firing and its latest run.
	 *
	 * The browser reads runs and sync records through OpenRegister itself; this
	 * read exists because it cannot work out the flow's next firing time.
	 *
	 * @param int $id The feed's source id.
	 *
	 * @return array{feed: array<string, mixed>, flow: array<string, mixed>|null, nextRun: string|null, latestRun: array<string, mixed>|null} The status.
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator, or the feed is not this app's.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-2.1
	 */
	public function status(int $id): array {
		$this->assertAdmin();
		$source = $this->ownSource(id: $id);

		$flow   = $this->flowOf(source: $source);
		$status = [
			'feed' => $source->jsonSerialize(),
			'flow' => null,
			'nextRun' => null,
			'latestRun' => null,
		];
		if ($flow === null) {
			return $status;
		}

		$cron = trim((string) $flow->getCron());
		$status['flow'] = [
			'id' => (string) $flow->getUuid(),
			'enabled' => ($flow->getEnabled() !== false),
			'cron' => $cron,
			'retentionDays' => $flow->getRetentionDays(),
		];
		if ($flow->getEnabled() !== false) {
			$status['nextRun'] = $this->nextRun(cron: $cron);
		}

		$status['latestRun'] = $this->latestRun(flowId: (string) $flow->getUuid());

		return $status;
	}//end status()

	/**
	 * The flow a source runs on, or null when it has none (no schedule, or it is gone).
	 *
	 * @param object $source The source.
	 *
	 * @return object|null The flow.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-2.1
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
	 * @param object $source The source.
	 *
	 * @return string|null The flow uuid.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-3.1
	 */
	private function flowIdOf(object $source): ?string {
		if (method_exists($source, 'getFlowId') === false) {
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
	 * @spec openspec/changes/harvest-observability/tasks.md#task-2.1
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
	 * The flow's newest run with the harvest summary it emitted, or null when it never ran.
	 *
	 * @param string $flowId The flow uuid.
	 *
	 * @return array<string, mixed>|null The run.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-2.1
	 */
	private function latestRun(string $flowId): ?array {
		$viewer = self::FLOW_RUN_VIEWER;
		try {
			$runs = $this->openRegister->installedService(serviceId: self::FLOW_RUN_MAPPER, unavailable: 'OpenRegister is not installed.')
				->latestRunsByFlow([$flowId], new $viewer(null, []));
		} catch (Throwable) {
			return null;
		}

		$run = (array_values($runs)[0] ?? null);
		if (is_object($run) === false) {
			return null;
		}

		$json    = $run->jsonSerialize();
		$summary = (($json['items'] ?? [])[0] ?? null);
		if (is_array($summary) === false) {
			$summary = null;
		}

		return [
			'id' => ($json['uuid'] ?? null),
			'status' => ($json['status'] ?? null),
			'created' => ($json['created'] ?? null),
			'updated' => ($json['updated'] ?? null),
			'summary' => $summary,
		];
	}//end latestRun()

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
	 * @spec openspec/changes/harvest-observability/tasks.md#task-3.1
	 */
	private function keepRuns(object $source): void {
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
	 * The fetcher types a feed may run: one per fetcher this app registers.
	 *
	 * @return array<int, string> The types.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public static function types(): array {
		return array_map(static fn (string $fetcher): string => $fetcher::TYPE, RegisterSourceFetchersListener::FETCHERS);
	}//end types()

	/**
	 * A requested type, when it is one of this app's.
	 *
	 * @param mixed $type The requested type.
	 *
	 * @return string The type.
	 *
	 * @throws HarvestFeedRefused When it is not one of this app's types.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	private function typeOf(mixed $type): string {
		if (is_string($type) === false || in_array($type, self::types(), true) === false) {
			throw new HarvestFeedRefused(status: 422, field: 'type', message: 'A harvest feed runs one of these types: ' . implode(', ', self::types()) . '.');
		}

		return $type;
	}//end typeOf()

	/**
	 * The fields every feed carries on every save, whatever the request says.
	 *
	 * The type is not among them: it is set on create and kept on update
	 * unless the request names another of this app's types.
	 *
	 * @return array<string, mixed> The fields.
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-2.1
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	public function fixedFields(): array {
		return [
			'application' => self::APPLICATION,
			'protectedFields' => self::PROTECTED_FIELDS,
			'provenance' => self::PROVENANCE,
			'identityProperty' => 'source',
			'deleteStrategy' => 'flag',
		];
	}//end fixedFields()

	/**
	 * The fields of the request an administrator may set.
	 *
	 * @param array<string, mixed> $data The request.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private function editableFields(array $data): array {
		return array_intersect_key($data, array_flip(self::EDITABLE));
	}//end editableFields()

	/**
	 * The register and schema of the feed's catalogue.
	 *
	 * @param mixed $config The feed config, with `targetCatalog`.
	 * @param mixed $schema The schema picked.
	 *
	 * @return array{targetRegister: string, targetSchema: string} The target.
	 *
	 * @throws HarvestFeedRefused When the catalogue or schema is missing or refused.
	 */
	private function target(mixed $config, mixed $schema): array {
		$catalogId = null;
		if (is_array($config) === true) {
			$catalogId = ($config['targetCatalog'] ?? null);
		}

		if (is_string($catalogId) === false || $catalogId === '') {
			throw new HarvestFeedRefused(status: 422, field: 'targetCatalog', message: 'A harvest feed needs a catalogue.');
		}

		if ((is_string($schema) === false && is_int($schema) === false) || $schema === '') {
			throw new HarvestFeedRefused(status: 422, field: 'targetSchema', message: 'A harvest feed needs a schema of its catalogue.');
		}

		return $this->catalogues->target(catalogId: $catalogId, schemaId: $schema);
	}//end target()

	/**
	 * Run a write on OpenRegister's source service, showing its refusal on the field it names.
	 *
	 * @param callable(object): object $write The write.
	 *
	 * @return array<string, mixed> The stored feed.
	 *
	 * @throws HarvestFeedRefused When OpenRegister refuses a field.
	 *
	 * @spec openspec/changes/harvest-observability/tasks.md#task-3.1
	 */
	private function write(callable $write): array {
		try {
			$stored = $write($this->sourceService());
		} catch (InvalidArgumentException $e) {
			// OpenRegister's SourceRefused names the refused field in its public `field`.
			$field = (string) (get_object_vars($e)['field'] ?? 'config');

			throw new HarvestFeedRefused(status: 422, field: $field, message: $e->getMessage());
		}

		$this->keepRuns(source: $stored);

		return $stored->jsonSerialize();
	}//end write()

	/**
	 * The source, when it is one of this app's feeds.
	 *
	 * @param int $id The source id.
	 *
	 * @return object The source.
	 *
	 * @throws HarvestFeedRefused When it does not exist or is not this app's.
	 */
	private function ownSource(int $id): object {
		try {
			$source = $this->sourceMapper()->find($id);
		} catch (Throwable) {
			throw new HarvestFeedRefused(status: 404, message: 'Harvest feed ' . $id . ' does not exist.');
		}

		if ($source->getApplication() !== self::APPLICATION) {
			throw new HarvestFeedRefused(status: 404, message: 'Harvest feed ' . $id . ' does not exist.');
		}

		return $source;
	}//end ownSource()

	/**
	 * Refuse anyone but an administrator.
	 *
	 * @return void
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator.
	 */
	private function assertAdmin(): void {
		$user = $this->session->getUser();
		if ($user === null || $this->groups->isAdmin($user->getUID()) === false) {
			throw new HarvestFeedRefused(status: 403, message: 'Only an administrator can manage harvest feeds.');
		}
	}//end assertAdmin()

	/**
	 * OpenRegister's source writer.
	 *
	 * @return object The service.
	 */
	private function sourceService(): object {
		return $this->openRegister->installedService(serviceId: self::SOURCE_SERVICE, unavailable: 'OpenRegister is not installed.');
	}//end sourceService()

	/**
	 * OpenRegister's source table.
	 *
	 * @return object The mapper.
	 */
	private function sourceMapper(): object {
		return $this->openRegister->installedService(serviceId: self::SOURCE_MAPPER, unavailable: 'OpenRegister is not installed.');
	}//end sourceMapper()
}//end class
