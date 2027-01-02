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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-a-harvest-feed-is-an-openregister-source-owned-by-opencatalogi-req-hfi-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Harvest;

use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\HarvestFeedServiceInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCP\IGroupManager;
use OCP\IUserSession;
use Throwable;

/**
 * Lists, saves and deletes this app's harvest feeds.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-a-harvest-feed-is-an-openregister-source-owned-by-opencatalogi-req-hfi-002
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
	 * OpenRegister's listing parameter object, named as text so an older OpenRegister without it still loads.
	 */
	private const LIST_QUERY = 'OCA\OpenRegister\Kernel\Contracts\ListQuery';

	/**
	 * The feed's flow: its retention and what its status shows.
	 *
	 * @var HarvestFeedFlow
	 */
	private readonly HarvestFeedFlow $flows;

	/**
	 * The type, policy and overrides fields a save writes.
	 *
	 * @var HarvestFeedFields
	 */
	private readonly HarvestFeedFields $fields;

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
		$this->flows     = new HarvestFeedFlow(openRegister: $openRegister);
		$this->fields    = new HarvestFeedFields();
	}//end __construct()

	/**
	 * This app's feeds.
	 *
	 * @return array<int, array<string, mixed>> The feeds, as OpenRegister serialises its sources.
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
	 */
	public function list(): array {
		$this->assertAdmin();

		$sources = $this->listSources(mapper: $this->sourceMapper());

		$feeds = [];
		foreach ($sources as $source) {
			if ($source->getApplication() === self::APPLICATION) {
				$feeds[] = $this->fields->describe(feed: $source->jsonSerialize());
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
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
	 */
	public function create(array $data): array {
		$this->assertAdmin();

		$fields = array_merge(
			$this->editableFields(data: $data),
			$this->target(config: ($data['config'] ?? null), schema: ($data['targetSchema'] ?? null)),
			['syncEnabled' => (bool) ($data['syncEnabled'] ?? true)],
			$this->fields->conflictFields(data: $data, storedRules: null, alwaysStrategy: true),
			$this->fields->typeFields(data: $data, default: self::TYPE),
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
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
	 */
	public function update(int $id, array $data): array {
		$this->assertAdmin();
		$current = $this->ownSource(id: $id);

		$fields = array_merge($this->editableFields(data: $data), $this->changedTarget(data: $data, current: $current));
		$fields = array_merge($fields, $this->fields->typeFields(data: $data, default: null));
		$storedRules = self::storedConflictRules(current: $current);
		$fields = array_merge($fields, $this->fields->conflictFields(data: $data, storedRules: $storedRules, alwaysStrategy: false));

		$fields = array_merge($fields, $this->fixedFields());

		return $this->write(write: static fn (object $sources): object => $sources->update(id: $id, data: $fields));
	}//end update()

	/**
	 * The target fields when the update changes the config or the target schema; none otherwise.
	 *
	 * @param array<string, mixed> $data    The update.
	 * @param object               $current The stored source.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 */
	private function changedTarget(array $data, object $current): array {
		if (array_key_exists('config', $data) === false && array_key_exists('targetSchema', $data) === false) {
			return [];
		}

		return $this->target(
			config: ($data['config'] ?? $current->getConfig()),
			schema: ($data['targetSchema'] ?? $current->getTargetSchema())
		);
	}//end changedTarget()

	/**
	 * The conflict rules stored on the source, or null when it has none.
	 *
	 * OpenRegister's Source answers getConflictRules() through Entity::__call, which method_exists() does not see.
	 *
	 * @param object $current The stored source.
	 *
	 * @return mixed
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.1
	 */
	private static function storedConflictRules(object $current): mixed {
		if (is_callable([$current, 'getConflictRules']) === true) {
			return $current->getConflictRules();
		}

		return null;
	}//end storedConflictRules()

	/**
	 * Delete a feed and its flow; OpenRegister keeps its sync records as history.
	 *
	 * @param int $id The feed's source id.
	 *
	 * @return void
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator, or the feed is not this app's.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 */
	public function delete(int $id): void {
		$this->assertAdmin();
		$this->ownSource(id: $id);

		$this->sourceService()->delete(id: $id);
	}//end delete()

	/**
	 * One feed's status: the source, its flow, the flow's next firing and its latest run.
	 *
	 * @param int $id The feed's source id.
	 *
	 * @return array{feed: array<string, mixed>, flow: array<string, mixed>|null, nextRun: string|null, latestRun: array<string, mixed>|null} The status.
	 *
	 * @throws HarvestFeedRefused When the caller is not an administrator, or the feed is not this app's.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.1
	 */
	public function status(int $id): array {
		$this->assertAdmin();
		$source = $this->ownSource(id: $id);

		return array_merge(['feed' => $source->jsonSerialize()], $this->flows->statusOf(source: $source));
	}//end status()

	/**
	 * The fields every feed carries on every save, whatever the request says.
	 *
	 * The type is not among them: it is set on create and kept on update
	 * unless the request names another of this app's types.
	 *
	 * @return array<string, mixed> The fields.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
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
		$catalogId = self::targetCatalogId(config: $config);
		if ($catalogId === '') {
			throw new HarvestFeedRefused(status: 422, field: 'targetCatalog', message: 'A harvest feed needs a catalogue.');
		}

		if (self::isSchemaId(schema: $schema) === false) {
			throw new HarvestFeedRefused(status: 422, field: 'targetSchema', message: 'A harvest feed needs a schema of its catalogue.');
		}

		return $this->catalogues->target(catalogId: $catalogId, schemaId: $schema);
	}//end target()

	/**
	 * The catalogue the feed config targets, or an empty string when none is named.
	 *
	 * @param mixed $config The feed config, with `targetCatalog`.
	 *
	 * @return string The catalogue uuid.
	 */
	private static function targetCatalogId(mixed $config): string {
		$catalogId = null;
		if (is_array($config) === true) {
			$catalogId = ($config['targetCatalog'] ?? null);
		}

		if (is_string($catalogId) === false) {
			return '';
		}

		return $catalogId;
	}//end targetCatalogId()

	/**
	 * Whether a schema pick is a non-empty string or an integer id.
	 *
	 * @param mixed $schema The schema picked.
	 *
	 * @return bool True for a usable schema id.
	 */
	private static function isSchemaId(mixed $schema): bool {
		if (is_int($schema) === true) {
			return true;
		}

		return is_string($schema) === true && $schema !== '';
	}//end isSchemaId()

	/**
	 * Run a write on OpenRegister's source service, showing its refusal on the field it names.
	 *
	 * @param callable(object): object $write The write.
	 *
	 * @return array<string, mixed> The stored feed.
	 *
	 * @throws HarvestFeedRefused When OpenRegister refuses a field.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-3.1
	 */
	private function write(callable $write): array {
		try {
			$stored = $write($this->sourceService());
		} catch (InvalidArgumentException $e) {
			// OpenRegister's SourceRefused names the refused field in its public `field`.
			$field = (string) (get_object_vars($e)['field'] ?? 'config');

			throw new HarvestFeedRefused(status: 422, field: $field, message: $e->getMessage());
		}

		$this->flows->keepRuns(source: $stored);

		return $this->fields->describe(feed: $stored->jsonSerialize());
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
	 * The sources of this app, without a limit: through findList on the current OpenRegister, findAll on an older one.
	 *
	 * @param object $mapper OpenRegister's source mapper.
	 *
	 * @return array<int, object> The sources.
	 */
	private function listSources(object $mapper): array {
		$filters = ['application' => self::APPLICATION];

		if (method_exists(object_or_class: $mapper, method: 'findList') === true) {
			$query = self::LIST_QUERY;
			return array_values((array) $mapper->findList($query::unbounded(filters: $filters)));
		}

		return array_values((array) $mapper->findAll(null, null, $filters));
	}//end listSources()

	/**
	 * OpenRegister's source table.
	 *
	 * @return object The mapper.
	 */
	private function sourceMapper(): object {
		return $this->openRegister->installedService(serviceId: self::SOURCE_MAPPER, unavailable: 'OpenRegister is not installed.');
	}//end sourceMapper()
}//end class
