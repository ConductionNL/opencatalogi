<?php
/**
 * Catalogue scope backfill.
 *
 * Fills the register and schema scope of the seeded catalogues once the
 * numeric ids are known, and records the slugs a later register event can
 * still complete. Split out of SettingsService, which stays within the
 * maintainability class-length bound.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenCatalogi.nl
 *
 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use Closure;
use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;

/**
 * Backfills the scope of the seeded catalogues.
 *
 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
 */
class CatalogScopeBackfiller {

	/**
	 * The seeded catalogues published once their scope resolves.
	 *
	 * @var CatalogSeedPublication
	 */
	private readonly CatalogSeedPublication $seeds;



	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config App configuration.
	 * @param string $appName The app id the settings are stored under.
	 * @param IAppManager $appManager App manager.
	 * @param ContainerInterface $container Container the object service is read from.
	 * @param Closure $registerMapper Returns the OpenRegister register mapper, or null.
	 * @param Closure $schemaMapper Returns the OpenRegister schema mapper, or null.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly string $appName,
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly Closure $registerMapper,
		private readonly Closure $schemaMapper,
	) {
		$this->seeds = new CatalogSeedPublication(config: $config, appName: $appName);
	}//end __construct()

	/**
	 * Ensure every local catalog has a non-empty registers/schemas scope.
	 *
	 * `PublicationService::getCatalogFilters()` derives its visibility scope by
	 * iterating every local catalog and unioning their `registers` + `schemas`
	 * arrays. A catalog with both arrays unset contributes nothing, and with
	 * only one such catalog the entire union is empty — no publications are
	 * ever visible to /search or the create-publication modal (surfaces as the
	 * WOO-527 "not configured" empty state).
	 *
	 * The default "Publications" catalog seeded via publication_register.json
	 * (see WOO-529) exhibits this because the numeric register/schema IDs are
	 * only resolved AFTER importFromApp() completes, so the seed cannot
	 * hard-code them. This method runs after updateObjectTypeConfiguration()
	 * has stored the resolved IDs, walks the catalog collection, and patches
	 * any catalog missing a scope with `[publication_register]` / `[publication_schema]`.
	 *
	 * Idempotent — a catalog that already has a non-empty array is skipped so
	 * admin-configured multi-register catalogs are never touched.
	 *
	 * Public because CatalogScopePendingListener runs it again when a register a
	 * seeded catalogue names by slug appears later (stackiq installed after
	 * OpenCatalogi).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
	 */
	public function run(): void {
		try {
			$run = $this->catalogScopeBackfillRun();
			if ($run === null) {
				return;
			}

			$this->backfillEachCatalog(run: $run);
			$this->recordPendingScopes(run: $run);
		} catch (\Exception) {
			// Never let backfill failure sink the settings import — the wizard
			// still needs to declare success so the app is at least usable.
			return;
		}//end try

	}//end run()

	/**
	 * Backfill the scope of every catalogue the run covers.
	 *
	 * @param CatalogScopeBackfill $run The backfill run
	 *
	 * @return void
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function backfillEachCatalog(CatalogScopeBackfill $run): void {
		foreach ($this->catalogsToBackfill(run: $run) as $catalog) {
			$catalogData = $this->catalogArray(catalog: $catalog);
			if ($catalogData !== null) {
				$this->backfillCatalogScope(run: $run, catalogData: $catalogData);
			}
		}
	}//end backfillEachCatalog()

	/**
	 * Store what a later register event can still complete (stackiq installed
	 * after OpenCatalogi). CatalogScopePendingListener reads this.
	 *
	 * @param CatalogScopeBackfill $run The backfill run
	 *
	 * @return void
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function recordPendingScopes(CatalogScopeBackfill $run): void {
		$this->config->setValueString(
			$this->appName,
			SettingsServiceInterface::CATALOG_SCOPE_PENDING_KEY,
			(string)json_encode(array_values(array_unique($run->pending)))
		);
	}//end recordPendingScopes()


	/**
	 * Start a backfill run, or null when there is nothing to backfill against.
	 *
	 * A config gap is surfaced by the setup wizard's reload-settings step.
	 *
	 * @return CatalogScopeBackfill|null
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
	 */
	private function catalogScopeBackfillRun(): ?CatalogScopeBackfill {
		$run = new CatalogScopeBackfill(config: $this->config, appName: $this->appName);
		if ($run->isConfigured() === false
			|| in_array('openregister', $this->appManager->getInstalledApps(), true) === false
		) {
			return null;
		}

		$run->objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		return $run;
	}//end catalogScopeBackfillRun()

	/**
	 * Every catalogue, published or not.
	 *
	 * This runs from the import and from register events, often without a user
	 * session, and an unpublished seeded catalogue still needs its scope resolved.
	 *
	 * @param CatalogScopeBackfill $run The backfill run.
	 *
	 * @return array<int, mixed>
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
	 */
	private function catalogsToBackfill(CatalogScopeBackfill $run): array {
		$catalogs = $run->objectService->searchObjects(
			query: $run->catalogQuery(),
			_rbac: false,
			_multitenancy: false
		);
		if (is_array($catalogs) === false) {
			return [];
		}

		return $catalogs;
	}//end catalogsToBackfill()

	/**
	 * A catalogue as an array, or null when it is neither an array nor serialises to one.
	 *
	 * @param mixed $catalog The catalogue as the search returned it.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec exclude Type-narrowing plumbing.
	 */
	private function catalogArray(mixed $catalog): ?array {
		if (is_object($catalog) === true && method_exists($catalog, 'jsonSerialize') === true) {
			$catalog = $catalog->jsonSerialize();
		}

		if (is_array($catalog) === false) {
			return null;
		}

		return $catalog;
	}//end catalogArray()

	/**
	 * Resolve one catalogue's scope slugs, patch a missing scope, and save it.
	 *
	 * A catalogue whose scope is already set, holds no slugs and is not due its
	 * one automatic publication is left alone. A failed save is skipped: the
	 * admin can retro-fit it via the catalog edit view.
	 *
	 * @param CatalogScopeBackfill $run The backfill run.
	 * @param array<string, mixed> $catalogData The catalogue as stored.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
	 */
	private function backfillCatalogScope(CatalogScopeBackfill $run, array $catalogData): void {
		$scope = $this->resolvedCatalogScope(run: $run, catalogData: $catalogData);
		$patch = $this->catalogScopePatch(run: $run, scope: $scope);
		if ($patch === null) {
			return;
		}

		try {
			$this->saveCatalogPatch(run: $run, patch: $patch);
		} catch (\Exception) {
			return;
		}

	}//end backfillCatalogScope()

	/**
	 * Save one catalogue patch and mark its seed published when it names a slug.
	 *
	 * @param CatalogScopeBackfill $run The backfill in progress.
	 * @param array $patch The patch from catalogScopePatch(): object, uuid and publishedSlug.
	 *
	 * @return void
	 *
	 * @throws \Exception When the save fails.
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
	 */
	private function saveCatalogPatch(CatalogScopeBackfill $run, array $patch): void {
		$run->objectService->saveObject(
			object: $patch['object'],
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $run->catalogRegister, schema: $run->catalogSchema),
				uuid: $patch['uuid']
			),
			_rbac: false,
			_multitenancy: false
		);
		if ($patch['publishedSlug'] !== null) {
			$this->seeds->markSeedPublished(slug: $patch['publishedSlug']);
		}
	}//end saveCatalogPatch()

	/**
	 * One catalogue with the slugs in its scope resolved to ids where they can be.
	 *
	 * A seeded catalogue names its scope by slug (the ids only exist after the
	 * import). Schema slugs resolve only inside the catalogue's own registers: a
	 * bare slug like `module` can name another app's schema. What cannot resolve
	 * yet is added to the run's pending list.
	 *
	 * @param CatalogScopeBackfill $run The backfill run.
	 * @param array<string, mixed> $catalogData The catalogue as stored.
	 *
	 * @return array{data: array<string, mixed>, registers: mixed, schemas: mixed, changed: bool}
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function resolvedCatalogScope(CatalogScopeBackfill $run, array $catalogData): array {
		$scope = [
			'data' => $catalogData,
			'registers' => ($catalogData['registers'] ?? null),
			'schemas' => ($catalogData['schemas'] ?? null),
			'changed' => false,
		];
		if (is_array($scope['registers']) === false || is_array($scope['schemas']) === false) {
			return $scope;
		}

		$resolved = $this->resolveScopeSlugs(registers: $scope['registers'], schemas: $scope['schemas']);
		$run->pending = array_merge($run->pending, $resolved['pending']);

		return $this->scopeFrom(resolved: $resolved, catalogData: $catalogData);
	}//end resolvedCatalogScope()

	/**
	 * The catalogue scope result of resolved slugs; the catalogue data carries them only when they changed.
	 *
	 * @param array $resolved    The resolved registers, schemas and whether they changed
	 * @param array $catalogData The catalogue as an array
	 *
	 * @return array The scope (data, registers, schemas, changed)
	 *
	 * @spec openspec/specs/admin-settings/spec.md
	 */
	private function scopeFrom(array $resolved, array $catalogData): array {
		if ($resolved['changed'] === true) {
			$catalogData['registers'] = $resolved['registers'];
			$catalogData['schemas'] = $resolved['schemas'];
		}

		return [
			'data' => $catalogData,
			'registers' => $resolved['registers'],
			'schemas' => $resolved['schemas'],
			'changed' => $resolved['changed'],
		];
	}//end scopeFrom()


	/**
	 * The object to save for one catalogue, or null when it needs no save.
	 *
	 * OpenRegister's saveObject re-validates against the full schema, so the
	 * patch is the whole current object (minus the server-owned `@self`) with
	 * an empty scope filled from the publication register and schema. A seeded
	 * catalogue due its one automatic publication gets a `published` date.
	 *
	 * @param CatalogScopeBackfill $run The backfill run.
	 * @param array{data: array<string, mixed>, registers: mixed, schemas: mixed, changed: bool} $scope The resolved catalogue.
	 *
	 * @return array{object: array<string, mixed>, uuid: string, publishedSlug: string|null}|null
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	private function catalogScopePatch(CatalogScopeBackfill $run, array $scope): ?array {
		$changes = $this->scopeFills(run: $run, scope: $scope) + $this->seeds->publicationStamp(scope: $scope);
		$catalogId = ($scope['data']['@self']['id'] ?? ($scope['data']['id'] ?? null));
		if (($changes === [] && $scope['changed'] === false) || $catalogId === null) {
			return null;
		}

		$merged = $scope['data'];
		unset($merged['@self']);

		return [
			'object' => $this->withIsoDateTimes(object: array_replace($merged, $changes)),
			'uuid' => (string)$catalogId,
			'publishedSlug' => $this->seeds->publishedSlugOf(catalog: $scope['data'], changes: $changes),
		];
	}//end catalogScopePatch()

	/**
	 * The publication register and schema for each empty scope list of a catalogue.
	 *
	 * @param CatalogScopeBackfill $run The backfill run.
	 * @param array{data: array<string, mixed>, registers: mixed, schemas: mixed, changed: bool} $scope The resolved catalogue.
	 *
	 * @return array<string, array<int, mixed>> The `registers` and `schemas` fills, each only when empty.
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	private function scopeFills(CatalogScopeBackfill $run, array $scope): array {
		$fills = [];
		if ($this->isEmptyScopeList(value: $scope['registers']) === true) {
			$fills['registers'] = [$run->publicationRegister];
		}

		if ($this->isEmptyScopeList(value: $scope['schemas']) === true) {
			$fills['schemas'] = [$run->publicationSchema];
		}

		return $fills;
	}//end scopeFills()



	/**
	 * Whether a scope list is missing or empty.
	 *
	 * @param mixed $value The registers or schemas of a scope.
	 *
	 * @return bool
	 *
	 * @spec exclude Type-narrowing plumbing.
	 */
	private function isEmptyScopeList(mixed $value): bool {
		return $value === null || (is_array($value) === true && count($value) === 0);
	}//end isEmptyScopeList()

	/**
	 * The object with every SQL-style "YYYY-MM-DD HH:MM:SS" string as full ISO 8601.
	 *
	 * Persisted date-time fields can come back in that shape, which fails the
	 * schema's ISO 8601 format validator on re-save. Other values are kept.
	 *
	 * @param array<string, mixed> $object The object to save.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
	 */
	private function withIsoDateTimes(array $object): array {
		foreach ($object as $key => $value) {
			if (is_string($value) === true
				&& preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1
			) {
				$object[$key] = str_replace(' ', 'T', $value) . '+00:00';
			}
		}

		return $object;
	}//end withIsoDateTimes()





	/**
	 * Resolve the slugs in one catalogue scope against OpenRegister.
	 *
	 * Registers resolve by slug. Schemas resolve only among the schemas those
	 * registers list (see CatalogScopeSlugResolver::resolveScope()). Lookups
	 * bypass RBAC and multitenancy: this runs from the import and from register
	 * events, where there is often no user session.
	 *
	 * @param array<int, mixed> $registers The scope's registers as stored.
	 * @param array<int, mixed> $schemas The scope's schemas as stored.
	 *
	 * @return array{registers: array<int, mixed>, schemas: array<int, mixed>, changed: bool, pending: list<string>}
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function resolveScopeSlugs(array $registers, array $schemas): array {
		$registerMapper = ($this->registerMapper)();
		$schemaMapper = ($this->schemaMapper)();

		return (new CatalogScopeSlugResolver())->resolveScope(
			registers: $registers,
			schemas: $schemas,
			lookups: new CatalogScopeLookups(
				findRegisterId: static fn (string $slug) => $registerMapper?->find($slug, _rbac: false, _multitenancy: false)?->getId(),
				schemaIdsOfRegister: static fn (int $registerId): array => (
					$registerMapper?->find($registerId, _rbac: false, _multitenancy: false)?->getSchemas() ?? []
				),
				schemaSlugOf: static fn (int $schemaId): ?string => $schemaMapper?->find($schemaId, _rbac: false, _multitenancy: false)?->getSlug()
			)
		);
	}//end resolveScopeSlugs()
}//end class
