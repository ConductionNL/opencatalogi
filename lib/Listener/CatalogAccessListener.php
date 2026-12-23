<?php

/**
 * OpenCatalogi Catalog Access Listener.
 *
 * Guards a catalogue's staff access before it is written, and turns it into
 * OpenRegister rules after: only an administrator may change who sees and
 * edits a catalogue's publications, and every catalogue save or delete
 * recomputes the rules of the schemas it covered and covers. Because every
 * catalogue covering a schema feeds that schema's rules, a change to a
 * catalogue's schemas or filters, and creating or deleting a catalogue, is
 * guarded the same way when it touches a schema a restricted catalogue covers.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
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
 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\CatalogAccessServiceInterface;
use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectDeletingEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Before a catalogue is written: refuse a staff access change by anyone but
 * an administrator. After: recompute the covered schemas' rules.
 *
 * The coupling is the five OpenRegister object events it guards and
 * recomputes on, plus the session, group and catalogue lookups the guard needs.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) one cohesive class; the units are already small (opencatalogi main-green 2026-12-23)
 */
class CatalogAccessListener implements IEventListener {

	/**
	 * The refusal a non-administrator gets.
	 */
	public const REFUSAL = 'Only an administrator may change who can see and edit the publications of a catalogue.';

	/**
	 * A save that changes the catalogue's staff access.
	 */
	private const CHANGE_ACCESS = 'access';

	/**
	 * A save that changes the catalogue's schemas or filters, not its staff access.
	 */
	private const CHANGE_SCOPE = 'scope';

	/**
	 * Constructor.
	 *
	 * @param CatalogAccessServiceInterface $access Writes the rules.
	 * @param IAppConfig $config App configuration.
	 * @param IUserSession $userSession The session.
	 * @param IGroupManager $groupManager For the administrator check.
	 * @param CatalogiServiceInterface $catalogi Resolves schema slugs and UUIDs the way the save will.
	 * @param LoggerInterface $logger Reports a recompute that could not finish.
	 */
	public function __construct(
		private readonly CatalogAccessServiceInterface $access,
		private readonly IAppConfig $config,
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly CatalogiServiceInterface $catalogi,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Guard before a catalogue write, recompute after one.
	 *
	 * The post-save recompute stays in the request on purpose (ADR-078 rule 3).
	 * It reads the catalogues once for every covered schema and never throws.
	 *
	 * @param Event $event The OpenRegister object event.
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @listener-placement inline correctness — deferred, a just-restricted catalogue stays open to every signed-in user until the job runs
	 *
	 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectCreatingEvent === true) {
			$this->guard(event: $event, versions: ['new' => $event->getObject(), 'old' => null]);
			return;
		}

		if ($event instanceof ObjectUpdatingEvent === true) {
			$this->guard(event: $event, versions: ['new' => $event->getNewObject(), 'old' => $event->getOldObject()]);
			return;
		}

		if ($event instanceof ObjectDeletingEvent === true) {
			$this->guard(event: $event, versions: ['new' => null, 'old' => $event->getObject()]);
			return;
		}

		$this->recomputeAfterSave(objects: $this->savedObjects(event: $event));

	}//end handle()

	/**
	 * Recompute the staff access rules of every schema the saved catalogues cover.
	 *
	 * Never throws: a schema whose rules could not be written is logged and keeps
	 * its previous rules until the next catalogue save or repair run.
	 *
	 * @param array<int, ObjectEntity> $objects The saved objects of the event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/catalogue-staff-access/specs/catalogs/spec.md#requirement-staff-access-becomes-openregister-rules-on-the-covered-schemas-req-csa-002
	 */
	private function recomputeAfterSave(array $objects): void {
		if ($objects === [] || $this->isCatalog(object: $objects[0]) === false) {
			return;
		}

		$schemaIds = [];
		foreach ($objects as $object) {
			$schemaIds = array_merge($schemaIds, $this->access->schemaIdsOf(catalog: ($object->getObject() ?? [])));
		}

		$this->reportUnwritten(failed: $this->access->recomputeMany(schemaIds: $schemaIds)['failed']);
	}//end recomputeAfterSave()

	/**
	 * Log the schemas a catalogue save could not write the staff access onto.
	 *
	 * The catalogue is saved but these schemas still carry their old rules, so what
	 * the catalogue shows and what OpenRegister enforces differ until the next
	 * catalogue save or `occ maintenance:repair` recomputes them.
	 *
	 * @param array<int, mixed> $failed The schema ids the recompute failed on.
	 *
	 * @return void
	 */
	private function reportUnwritten(array $failed): void {
		if ($failed === []) {
			return;
		}

		$this->logger->error(
			'[CatalogAccessListener] staff access not written onto schema(s) ' . implode(', ', $failed)
			. ' after a catalogue save; they keep their previous rules until the next save or repair run'
		);
	}//end reportUnwritten()

	/**
	 * Refuse the write when someone other than an administrator changes who may
	 * see and edit a restricted catalogue's publications.
	 *
	 * That is a change to the staff access itself, or a change to the schemas or
	 * filters (creating and deleting a catalogue included) whose old or new
	 * schemas include one a restricted catalogue covers. When the catalogues
	 * cannot be read, a scope change is refused: fail closed.
	 *
	 * A write without a session (a background job, an import) is the system's own.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent|ObjectDeletingEvent $event    The pre-save event.
	 * @param array{new: ObjectEntity|null, old: ObjectEntity|null}       $versions The object as it would be written (`new`,
	 *                                                                              null on delete) and as stored (`old`, null on create).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function guard(ObjectCreatingEvent|ObjectUpdatingEvent|ObjectDeletingEvent $event, array $versions): void {
		['new' => $new, 'old' => $old] = $versions;
		if ($this->isCatalogSave(new: $new, old: $old) === false) {
			return;
		}

		// A soft-deleted catalogue no longer counts (the recompute's search leaves
		// it out), so soft-deleting is guarded as a delete and restoring as a create.
		$before = $this->liveData(object: $old);
		$after = $this->liveData(object: $new);
		if ($this->isRefused(before: $before, after: $after) === false) {
			return;
		}

		$event->setErrors(['message' => self::REFUSAL]);
		$event->stopPropagation();

	}//end guard()

	/**
	 * Whether the change from the live data before to the live data after must be refused.
	 *
	 * A change that moves no access, or one made by an administrator or the system, is let through;
	 * a change to the covered schemas only counts when it touches a schema a restricted catalogue covers.
	 *
	 * @param array<string, mixed> $before The catalogue's live data as stored.
	 * @param array<string, mixed> $after  The catalogue's live data as it would be written.
	 *
	 * @return bool
	 */
	private function isRefused(array $before, array $after): bool {
		$change = $this->changeOf(before: $before, after: $after);
		if ($change === null || $this->actsAsAdministratorOrSystem() === true) {
			return false;
		}

		return $change !== self::CHANGE_SCOPE || $this->touchesARestrictedSchema(before: $before, after: $after) === true;
	}//end isRefused()

	/**
	 * Whether the save is one of a catalogue (the object as written, else as stored).
	 *
	 * @param ObjectEntity|null $new The object as it would be written; null on delete.
	 * @param ObjectEntity|null $old The object as stored; null on create.
	 *
	 * @return bool True for a catalogue.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function isCatalogSave(?ObjectEntity $new, ?ObjectEntity $old): bool {
		$subject = ($new ?? $old);
		return ($subject !== null && $this->isCatalog(object: $subject) === true);
	}//end isCatalogSave()

	/**
	 * What a catalogue save changes that the guard cares about: its staff access,
	 * else its scope (schemas or filters), else nothing.
	 *
	 * @param array<string, mixed> $before The catalogue as stored.
	 * @param array<string, mixed> $after  The catalogue as it would be written.
	 *
	 * @return string|null CHANGE_ACCESS, CHANGE_SCOPE, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function changeOf(array $before, array $after): ?string {
		if ($this->normalise(access: ($before['staffAccess'] ?? null)) !== $this->normalise(access: ($after['staffAccess'] ?? null))) {
			return self::CHANGE_ACCESS;
		}

		if ($this->scope(catalog: $before) !== $this->scope(catalog: $after)) {
			return self::CHANGE_SCOPE;
		}

		return null;
	}//end changeOf()

	/**
	 * Whether the write is an administrator's, or the system's own (no session).
	 *
	 * @return bool True for an administrator or a write without a session.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	private function actsAsAdministratorOrSystem(): bool {
		$user = $this->userSession->getUser();
		return ($user === null || $this->groupManager->isAdmin($user->getUID()) === true);
	}//end actsAsAdministratorOrSystem()

	/**
	 * Whether the old or new schemas of a catalogue include one a restricted catalogue covers.
	 *
	 * @param array<string, mixed> $before The catalogue as stored.
	 * @param array<string, mixed> $after The catalogue as it would be written.
	 *
	 * @return bool True when it does, or when the catalogues cannot be read.
	 */
	private function touchesARestrictedSchema(array $before, array $after): bool {
		$beforeIds = $this->resolvedSchemaIds(catalog: $before);
		$afterIds = $this->resolvedSchemaIds(catalog: $after);
		if ($beforeIds === null || $afterIds === null) {
			return true;
		}

		$touched = array_merge($beforeIds, $afterIds);
		if ($touched === []) {
			return false;
		}

		$restricted = $this->access->restrictedSchemaIds();

		return $restricted === null || array_intersect($touched, $restricted) !== [];
	}//end touchesARestrictedSchema()

	/**
	 * The schema ids a catalogue covers once its slugs and UUIDs are resolved.
	 *
	 * CatalogSchemaEventListener rewrites slug and UUID entries to numeric ids on
	 * the same save, so the guard resolves them the same way before deciding.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 *
	 * @return array<int, int>|null The ids; null when an entry cannot be resolved.
	 */
	private function resolvedSchemaIds(array $catalog): ?array {
		if (is_array($catalog['schemas'] ?? null) === false || $catalog['schemas'] === []) {
			return [];
		}

		try {
			$rewritten = $this->catalogi->computeRewrittenRegistersAndSchemas($catalog);
		} catch (\Throwable $e) {
			return null;
		}

		return $this->access->schemaIdsOf(catalog: array_merge($catalog, $rewritten));
	}//end resolvedSchemaIds()

	/**
	 * A catalogue's data, or none when it is absent or soft-deleted.
	 *
	 * @param ObjectEntity|null $object The catalogue.
	 *
	 * @return array<string, mixed> Its data.
	 */
	private function liveData(?ObjectEntity $object): array {
		if ($object === null) {
			return [];
		}

		$deleted = $object->getDeleted();
		if (is_array($deleted) === true && $deleted !== []) {
			return [];
		}

		return ($object->getObject() ?? []);
	}//end liveData()

	/**
	 * A catalogue's scope in one comparable shape: its schemas and its filters.
	 *
	 * @param array<string, mixed> $catalog The catalogue.
	 *
	 * @return array<string, mixed> The shape.
	 */
	private function scope(array $catalog): array {
		$schemas = [];
		if (is_array($catalog['schemas'] ?? null) === true) {
			$schemas = array_map(static fn (mixed $entry): string => (string)json_encode($entry), $catalog['schemas']);
			sort($schemas);
		}

		$filters = [];
		if (is_array($catalog['filters'] ?? null) === true) {
			$filters = $catalog['filters'];
		}

		return ['schemas' => array_values(array_unique($schemas)), 'filters' => $filters];
	}//end scope()

	/**
	 * Effective staff access in one comparable shape; absent and every unrestricted value are equal.
	 *
	 * @param mixed $access The stored staff access.
	 *
	 * @return array<string, mixed> The shape.
	 */
	private function normalise(mixed $access): array {
		if (is_array($access) === false) {
			$access = [];
		}

		// Only effective access counts: the edit page keeps the groups when
		// "restricted" is switched off, and unrestricted groups grant nothing.
		if (($access['restricted'] ?? false) !== true) {
			return ['restricted' => false, 'readGroups' => [], 'editGroups' => []];
		}

		return [
			'restricted' => true,
			'readGroups' => $this->sortedGroups(value: $access['readGroups'] ?? []),
			'editGroups' => $this->sortedGroups(value: $access['editGroups'] ?? []),
		];

	}//end normalise()

	/**
	 * A group list as sorted strings; anything that is not a list is empty.
	 *
	 * @param mixed $value The stored group list.
	 *
	 * @return array<int, string> The sorted group ids.
	 */
	private function sortedGroups(mixed $value): array {
		if (is_array($value) === false) {
			return [];
		}

		$list = array_map('strval', $value);
		sort($list);
		return $list;
	}//end sortedGroups()

	/**
	 * The catalogue versions a post-save event carries: the new and the old one.
	 *
	 * @param Event $event The event.
	 *
	 * @return array<int, ObjectEntity> The objects; none for another event.
	 *
	 * @psalm-suppress TypeDoesNotContainType OpenRegister events extend OCP Event.
	 */
	private function savedObjects(Event $event): array {
		if ($event instanceof ObjectCreatedEvent === true || $event instanceof ObjectDeletedEvent === true) {
			return [$event->getObject()];
		}

		if ($event instanceof ObjectUpdatedEvent === true) {
			return array_values(array_filter([$event->getNewObject(), $event->getOldObject()]));
		}

		return [];
	}//end savedObjects()

	/**
	 * Whether an object is a catalogue.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return bool True for a catalogue.
	 */
	private function isCatalog(ObjectEntity $object): bool {
		return (string)$object->getSchema() === $this->config->getValueString('opencatalogi', 'catalog_schema', '')
			&& (string)$object->getRegister() === $this->config->getValueString('opencatalogi', 'catalog_register', '');

	}//end isCatalog()
}//end class
