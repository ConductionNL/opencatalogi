<?php

/**
 * OpenCatalogi Service Catalogue Service.
 *
 * The public request catalogue: every service a resident or a company can ask
 * for, with what it costs, how long it takes, and the form binding that starts
 * it. The binding is resolved against the published case type definitions, and
 * an entry whose binding cannot be resolved is listed as unavailable rather
 * than dropped, because a hidden obligation is worse than a broken one.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\ServiceCatalogueServiceInterface;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use Psr\Log\LoggerInterface;

/**
 * Reads the public request catalogue and decides what each entry may claim.
 *
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md
 */
class ServiceCatalogueService implements ServiceCatalogueServiceInterface {
	use ReadsObjectProperties;

	/**
	 * The reason an entry carries no binding at all.
	 *
	 * @var string
	 */
	public const REASON_NO_BINDING = 'no-form-binding';

	/**
	 * The reason an entry's binding misses one of its three parts.
	 *
	 * @var string
	 */
	public const REASON_INCOMPLETE_BINDING = 'incomplete-form-binding';

	/**
	 * The reason an entry names a case type nothing answers to.
	 *
	 * @var string
	 */
	public const REASON_UNKNOWN_CASE_TYPE = 'unknown-case-type';

	/**
	 * The reason an entry names a case type that exists but is not published.
	 *
	 * @var string
	 */
	public const REASON_UNPUBLISHED_CASE_TYPE = 'unpublished-case-type';

	/**
	 * The group an entry is listed under when it names none.
	 *
	 * @var string
	 */
	public const UNGROUPED = 'ungrouped';

	/**
	 * Cached OpenRegister ObjectService instance.
	 *
	 * @var object|null
	 */
	private ?object $objectService = null;

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookup $openRegister Whether OpenRegister is installed, and its ObjectService.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * OpenRegister's ObjectService, or the refusal that the catalogue cannot be read without it.
	 *
	 * @return object The ObjectService.
	 *
	 * @throws CatalogueUnreadableException When OpenRegister is unavailable.
	 */
	private function resolvedObjectService(): object {
		try {
			return $this->openRegister->objectService();
		} catch (\Throwable $e) {
			$this->logger->error('[ServiceCatalogueService] OpenRegister is unavailable: ' . $e->getMessage());
			throw new CatalogueUnreadableException(
				message: 'The service catalogue cannot be read because OpenRegister is unavailable.',
				code: 0,
				previous: $e
			);
		}
	}//end resolvedObjectService()

	/**
	 * Resolve the OpenRegister ObjectService.
	 *
	 * There is no null return and no empty-list fallback. A catalogue we cannot
	 * read is unreadable, and saying "no services" to a resident who is owed a
	 * published catalogue is the failure this method refuses to commit.
	 *
	 * @return object The ObjectService.
	 *
	 * @throws CatalogueUnreadableException When OpenRegister cannot be reached.
	 *
	 * @spec exclude pure framework plumbing: resolves the consumed OR ObjectService.
	 */
	public function getObjectService(): object {
		if ($this->objectService !== null) {
			return $this->objectService;
		}

		// ADR-083 rule 1: the dependency is optional at runtime, so its presence
		// is established before it is asked for.
		if ($this->openRegister->isInstalled() === false) {
			throw new CatalogueUnreadableException(
				message: 'The service catalogue cannot be read because OpenRegister is not installed.'
			);
		}

		$this->objectService = $this->resolvedObjectService();

		return $this->objectService;
	}//end getObjectService()

	/**
	 * Inject an ObjectService, for the caller that already holds one.
	 *
	 * @param object $objectService The OpenRegister ObjectService.
	 *
	 * @return void
	 *
	 * @spec exclude test and caller seam for the consumed OR ObjectService.
	 */
	public function setObjectService(object $objectService): void {
		$this->objectService = $objectService;

	}//end setObjectService()

	/**
	 * Index the published case type definitions by their identifier.
	 *
	 * @param array<int, array<string, mixed>> $caseTypes The case type definitions as arrays.
	 *
	 * @return array<string, array<string, mixed>> The definitions keyed by identifier.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-a-public-catalogue-lists-everything-that-can-be-requested-req-psc-101
	 */
	public function indexCaseTypes(array $caseTypes): array {
		$indexed = [];
		foreach ($caseTypes as $caseType) {
			$identifier = (string)($caseType['identifier'] ?? '');
			if ($identifier === '') {
				continue;
			}

			$indexed[$identifier] = $caseType;
		}

		return $indexed;
	}//end indexCaseTypes()

	/**
	 * Decide whether one entry's form binding resolves, and say why when it does not.
	 *
	 * The entry is returned either way, with `available` and, when it is false,
	 * `unavailableReason`. Nothing is removed from the list here: REQ-PSC-101
	 * says an entry with no resolvable form is listed as unavailable.
	 *
	 * @param array<string, mixed> $entry One catalogue entry.
	 * @param array<string, array<string, mixed>> $caseTypesById Published case types keyed by identifier.
	 *
	 * @return array<string, mixed> The entry with its availability decided.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-a-public-catalogue-lists-everything-that-can-be-requested-req-psc-101
	 */
	public function decideAvailability(array $entry, array $caseTypesById): array {
		$reason = $this->unavailableReason(binding: ($entry['formBinding'] ?? null), caseTypesById: $caseTypesById);
		if ($reason !== null) {
			return $this->markUnavailable(entry: $entry, reason: $reason);
		}

		$entry['available'] = true;
		unset($entry['unavailableReason']);

		return $entry;
	}//end decideAvailability()

	/**
	 * Why an entry with this form binding cannot be requested, if it cannot.
	 *
	 * @param mixed $binding The entry's form binding.
	 * @param array<string, array<string, mixed>> $caseTypesById Published case types keyed by identifier.
	 *
	 * @return string|null The reason constant, or null when it is available.
	 */
	private function unavailableReason(mixed $binding, array $caseTypesById): ?string {
		if (is_array($binding) === false || $binding === []) {
			return self::REASON_NO_BINDING;
		}

		if ($this->isIncompleteBinding(binding: $binding) === true) {
			return self::REASON_INCOMPLETE_BINDING;
		}

		return $this->caseTypeReason(caseType: trim((string)($binding['caseType'] ?? '')), caseTypesById: $caseTypesById);
	}//end unavailableReason()

	/**
	 * Whether a form binding lacks its case type, audience or form name.
	 *
	 * @param array<string, mixed> $binding The form binding.
	 *
	 * @return bool
	 */
	private function isIncompleteBinding(array $binding): bool {
		foreach (['caseType', 'audience', 'formName'] as $field) {
			if (trim((string)($binding[$field] ?? '')) === '') {
				return true;
			}
		}

		return false;
	}//end isIncompleteBinding()

	/**
	 * Why a bound case type cannot be requested: unknown, or not published.
	 *
	 * @param string $caseType The bound case type.
	 * @param array<string, array<string, mixed>> $caseTypesById Published case types keyed by identifier.
	 *
	 * @return string|null The reason constant, or null when it can be requested.
	 */
	private function caseTypeReason(string $caseType, array $caseTypesById): ?string {
		if (array_key_exists($caseType, $caseTypesById) === false) {
			return self::REASON_UNKNOWN_CASE_TYPE;
		}

		if (($caseTypesById[$caseType]['published'] ?? null) === false) {
			return self::REASON_UNPUBLISHED_CASE_TYPE;
		}

		return null;
	}//end caseTypeReason()

	/**
	 * Mark an entry unavailable with its reason.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @param string $reason The reason constant.
	 *
	 * @return array<string, mixed> The entry, listed and unavailable.
	 */
	private function markUnavailable(array $entry, string $reason): array {
		$entry['available'] = false;
		$entry['unavailableReason'] = $reason;

		return $entry;
	}//end markUnavailable()

	/**
	 * Decide availability for every entry and group them.
	 *
	 * @param array<int, array<string, mixed>> $entries The catalogue entries.
	 * @param array<int, array<string, mixed>> $caseTypes The published case type definitions.
	 *
	 * @return array{entries: array<int, array<string, mixed>>, groups: array<string, array<int, array<string, mixed>>>, unavailable: integer}
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-a-public-catalogue-lists-everything-that-can-be-requested-req-psc-101
	 */
	public function assemble(array $entries, array $caseTypes): array {
		$indexed = $this->indexCaseTypes(caseTypes: $caseTypes);

		$decided = [];
		foreach ($entries as $entry) {
			$decided[] = $this->decideAvailability(entry: $entry, caseTypesById: $indexed);
		}

		return [
			'entries' => $decided,
			'groups' => $this->grouped(decided: $decided),
			'unavailable' => count(array_filter($decided, static fn (array $e): bool => $e['available'] === false)),
		];

	}//end assemble()

	/**
	 * Group decided entries by their group name, groups sorted by name.
	 *
	 * @param array<int, array<string, mixed>> $decided The decided entries.
	 *
	 * @return array<string, array<int, array<string, mixed>>> The groups.
	 */
	private function grouped(array $decided): array {
		$groups = [];
		foreach ($decided as $decidedEntry) {
			$groups[$this->groupOf(entry: $decidedEntry)][] = $decidedEntry;
		}

		ksort($groups);

		return $groups;
	}//end grouped()

	/**
	 * The group an entry is listed under, or the ungrouped bucket when it names none.
	 *
	 * @param array<string, mixed> $entry The decided catalogue entry.
	 *
	 * @return string The group name.
	 */
	private function groupOf(array $entry): string {
		$group = trim((string)($entry['group'] ?? ''));
		if ($group === '') {
			return self::UNGROUPED;
		}

		return $group;
	}//end groupOf()

	/**
	 * The entries an administrator has to repair, with the reason each one carries.
	 *
	 * @param array<int, array<string, mixed>> $entries The catalogue entries.
	 * @param array<int, array<string, mixed>> $caseTypes The published case type definitions.
	 *
	 * @return array<int, array<string, mixed>> The unavailable entries.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-a-public-catalogue-lists-everything-that-can-be-requested-req-psc-101
	 */
	public function unavailableEntries(array $entries, array $caseTypes): array {
		$assembled = $this->assemble(entries: $entries, caseTypes: $caseTypes);

		return array_values(
			array_filter(
				$assembled['entries'],
				static fn (array $entry): bool => $entry['available'] === false
			)
		);

	}//end unavailableEntries()

	/**
	 * Read the catalogue entries and the published case types from OpenRegister.
	 *
	 * @param array<string, string> $entryConfig The register and schema of the entries.
	 * @param array<string, string> $caseTypeConfig The register and schema of the case type definitions.
	 * @param array<string, mixed> $filters Extra search filters from the caller.
	 *
	 * @return array{
	 *     entries: array<int, array<string, mixed>>,
	 *     groups: array<string, array<int, array<string, mixed>>>,
	 *     unavailable: integer,
	 *     total: integer
	 * }
	 *
	 * @throws CatalogueUnreadableException When OpenRegister cannot be reached.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure static function.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-a-public-catalogue-lists-everything-that-can-be-requested-req-psc-101
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function readCatalogue(array $entryConfig, array $caseTypeConfig, array $filters = []): array {
		$objectService = $this->getObjectService();

		// The `@self` block below replaces the caller's; the top-level scope keys
		// (`_schemas`, `_registers`, …) have to go too, or OR's facet path follows
		// them (WOO-581 review round 3, see CallerScope::strip()).
		$entryQuery = CallerScope::strip(query: $filters);
		$entryQuery['@self'] = [
			'register' => $entryConfig['register'],
			'schema' => $entryConfig['schema'],
		];

		$entryResult = $objectService->searchObjectsPaginated($entryQuery, _rbac: true, _multitenancy: false);
		$entries = $this->toArrays(objects: ($entryResult['results'] ?? []));

		$caseTypes = $this->caseTypesIn(objectService: $objectService, caseTypeConfig: $caseTypeConfig);

		$assembled = $this->assemble(entries: $entries, caseTypes: $caseTypes);
		$assembled['total'] = (int)($entryResult['total'] ?? count($entries));

		return $assembled;
	}//end readCatalogue()

	/**
	 * The case type definitions in their configured register and schema, at most 1000.
	 *
	 * @param object                $objectService  OpenRegister's ObjectService.
	 * @param array<string, string> $caseTypeConfig The register and schema of the case type definitions.
	 *
	 * @return array<int, array<string, mixed>> The case type definitions as property arrays.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function caseTypesIn(object $objectService, array $caseTypeConfig): array {
		$caseTypeResult = $objectService->searchObjectsPaginated(
			[
				'@self' => [
					'register' => $caseTypeConfig['register'],
					'schema' => $caseTypeConfig['schema'],
				],
				'_limit' => 1000,
			],
			_rbac: true,
			_multitenancy: false
		);
		return $this->toArrays(objects: ($caseTypeResult['results'] ?? []));
	}//end caseTypesIn()

	/**
	 * Normalise OpenRegister results to plain arrays.
	 *
	 * An ObjectEntity serialises to `{id, ..., object: {...}}`; the properties
	 * this service reasons about live in `object`.
	 *
	 * @param array<int, mixed> $objects The raw results.
	 *
	 * @return array<int, array<string, mixed>> The property arrays, each keeping its id.
	 */
	private function toArrays(array $objects): array {
		$arrays = [];
		foreach ($objects as $object) {
			if (is_array($this->serialised(object: $object)) === true) {
				$arrays[] = $this->asArray(object: $object);
			}
		}

		return $arrays;
	}//end toArrays()
}//end class
