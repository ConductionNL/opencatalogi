<?php

/**
 * The set of Woo information categories a catalogue can publish under.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The categories used to be two PHP constants: a list of 17 codes in
 * `WooCategory` and a map of 17 sitemap file names in
 * `SitemapService::INFO_CAT`. An eighteenth category therefore needed a code
 * change, and the two constants could disagree. This registry replaces both.
 *
 * It has two sources, and keeps them apart on purpose:
 *
 * - The 18 members of the `scw_woo_informatiecategorieen` waardelijst, read from
 *   {@see TooiVocabularyService}. These are a controlled vocabulary owned by KOOP.
 *   They are not operator data and are not copied into storage, because a second
 *   copy of a controlled vocabulary is how one of the two goes stale.
 * - The categories an operator added, stored as objects of the
 *   `informationCategory` schema. Adding one needs no code.
 *
 * A locally added category MUST name the waardelijst member it publishes as. One
 * that does not is refused by {@see all()} and reported by {@see rejected()}: it
 * gets no sitemap file, so its publications reach no national index at all. That
 * is deliberate. A silent leak of a non-TOOI category into the national index is
 * worse than refusing to publish.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Contract\CategorySchemaDeclarationsInterface;
use OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use Psr\Log\LoggerInterface;

/**
 * The information categories a sitemap, a robots.txt and the editor are built from.
 *
 * Both mayDeclare() and mayDeclareAny() answer from the stored categories this class
 * already reads and memoises; a separate class would search them a second time per request.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
class WooCategoryRegistry implements InformationCategoryRegistryInterface, CategorySchemaDeclarationsInterface {

	/**
	 * The schema an operator adds a local information category to.
	 *
	 * @var string
	 */
	public const SCHEMA_SLUG = 'informationCategory';

	/**
	 * The register the information category schema belongs to.
	 *
	 * @var string
	 */
	public const REGISTER_SLUG = 'publication';

	/**
	 * The origin of a category that is a waardelijst member.
	 *
	 * @var string
	 */
	public const ORIGIN_VALUE_LIST = 'waardelijst';

	/**
	 * The origin of a category an operator added as data.
	 *
	 * @var string
	 */
	public const ORIGIN_LOCAL = 'lokaal';

	/**
	 * The fixed prefix of a category sitemap file name.
	 *
	 * The publicatievoorwaarden permit two sitemap variants and we use variant 2,
	 * one index per category. The national harvester matches the file name, so a
	 * name that departs from this convention is read by nobody.
	 *
	 * @var string
	 */
	public const SITEMAP_PREFIX = 'sitemapindex-diwoo-';

	/**
	 * The fixed suffix of a category sitemap file name.
	 *
	 * @var string
	 */
	public const SITEMAP_SUFFIX = '.xml';

	/**
	 * The shape a category code must have to get a sitemap file.
	 *
	 * Lowercase letters, digits and single hyphens. It is deliberately narrow: the
	 * code becomes part of a URL path and of a file name the harvester matches.
	 *
	 * @var string
	 */
	public const CODE_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,46}[a-z0-9])?$/';

	/**
	 * Per-request cache of the merged category set, keyed by nothing: one per request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $categories = null;

	/**
	 * Per-request record of the local categories this registry refused, code → reason.
	 *
	 * @var array<string, string>
	 */
	private array $refused = [];

	/**
	 * Per-request cache of the stored (local) category objects, as arrays.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $stored = null;

	/**
	 * Per-request cache of the schema slugs the stored categories name.
	 *
	 * @var array<int, string>|null
	 */
	private ?array $storedSlugs = null;

	/**
	 * The id of the category schema the stored categories were read from, once a search succeeded.
	 *
	 * @var string|null
	 */
	private ?string $storedSchemaId = null;

	/**
	 * Constructor for WooCategoryRegistry.
	 *
	 * @param TooiVocabularyService $tooiVocabulary The waardelijst resolver, which reads the 18 from the vocabulary register.
	 * @param SettingsService $settingsService The settings service, used to reach OpenRegister.
	 * @param LoggerInterface $logger The logger, which records every refused local category.
	 * @param LocalCategoryAdmission $admission The decision about one stored category.
	 * @param StoredCategorySchemaSlugs|null $slugCache Keeps the stored categories' schema slugs across requests; none keeps them per request only.
	 */
	public function __construct(
		private readonly TooiVocabularyService $tooiVocabulary,
		private readonly SettingsService $settingsService,
		private readonly LoggerInterface $logger,
		private readonly LocalCategoryAdmission $admission,
		private readonly ?StoredCategorySchemaSlugs $slugCache = null,
	) {

	}//end __construct()

	/**
	 * The sitemap file name a category code is served at.
	 *
	 * @param string $code The category code, e.g. `infocat012`.
	 *
	 * @return string The file name, e.g. `sitemapindex-diwoo-infocat012.xml`.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public static function sitemapFileFor(string $code): string {
		return self::SITEMAP_PREFIX . $code . self::SITEMAP_SUFFIX;
	}//end sitemapFileFor()

	/**
	 * The category code in a sitemap file name, or null when the name does not fit.
	 *
	 * @param string $sitemapFile The file name, e.g. `sitemapindex-diwoo-infocat012.xml`.
	 *
	 * @return string|null The code, e.g. `infocat012`, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public static function codeOf(string $sitemapFile): ?string {
		if (str_starts_with($sitemapFile, self::SITEMAP_PREFIX) === false
			|| str_ends_with($sitemapFile, self::SITEMAP_SUFFIX) === false
		) {
			return null;
		}

		$code = substr($sitemapFile, strlen(self::SITEMAP_PREFIX), -strlen(self::SITEMAP_SUFFIX));

		if (preg_match(self::CODE_PATTERN, $code) !== 1) {
			return null;
		}

		return $code;
	}//end codeOf()

	/**
	 * Every category a catalogue may publish under, keyed by code.
	 *
	 * Each record carries a `tooiUri`, always. A record without one never enters
	 * this list, which is what makes an unmapped local category unable to reach a
	 * sitemap: there is no record for it, so there is no sitemap file for it and no
	 * query that lists its publications.
	 *
	 * @return array<string, array<string, mixed>> The categories, each with `code`,
	 *                                             `label`, `labelEn`, `tooiUri`, `tooiLabel`, `mapsTo`, `origin`,
	 *                                             `sitemapFile` and `schemas`.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public function all(): array {
		if ($this->categories !== null) {
			return $this->categories;
		}

		$this->refused = [];
		$this->categories = $this->withStored(categories: $this->bundled());

		return $this->categories;
	}//end all()

	/**
	 * The bundled categories with every admitted stored category added; the refused ones are recorded.
	 *
	 * @param array<string, array<string, mixed>> $categories The bundled categories.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function withStored(array $categories): array {
		foreach ($this->storedCategories() as $stored) {
			$decision = $this->admission->admit(stored: $stored, bundled: $categories);
			if ($decision['record'] === null) {
				$this->refuse(code: $decision['code'], reason: (string)$decision['reason']);
				continue;
			}

			$categories[$decision['record']['code']] = $decision['record'];
		}

		return $categories;
	}//end withStored()

	/**
	 * The local categories this registry refused, code → reason.
	 *
	 * Resolved by {@see all()}, so call that first. A refusal is a configuration
	 * fault an operator must see, which is why it is reported rather than silently
	 * dropped.
	 *
	 * @return array<string, string> The refusals.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
	 */
	public function rejected(): array {
		$this->all();

		return $this->refused;
	}//end rejected()

	/**
	 * The sitemap file names and the title each index carries.
	 *
	 * The drop-in replacement for the former `SitemapService::INFO_CAT` constant.
	 *
	 * @return array<string, string> File name → category title.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public function sitemapFiles(): array {
		$files = [];
		foreach ($this->all() as $record) {
			$files[$record['sitemapFile']] = $record['label'];
		}

		return $files;
	}//end sitemapFiles()

	/**
	 * One category by its code.
	 *
	 * @param string $code The category code.
	 *
	 * @return array<string, mixed>|null The record, or null when the code is unknown.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public function find(string $code): ?array {
		return ($this->all()[$code] ?? null);
	}//end find()

	/**
	 * One category by the sitemap file name it is served at.
	 *
	 * @param string $sitemapFile The file name.
	 *
	 * @return array<string, mixed>|null The record, or null when nothing is served there.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public function findBySitemapFile(string $sitemapFile): ?array {
		$code = self::codeOf(sitemapFile: $sitemapFile);
		if ($code === null) {
			return null;
		}

		return $this->find(code: $code);
	}//end findBySitemapFile()

	/**
	 * The schema slugs a category restricts its sitemap to, if it names any.
	 *
	 * An empty list means the category does not restrict, so the catalogue's whole
	 * schema scope is searched as before.
	 *
	 * @param string $code The category code.
	 *
	 * @return array<int, string> The schema slugs.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function schemasFor(string $code): array {
		return (array)($this->find(code: $code)['schemas'] ?? []);
	}//end schemasFor()

	/**
	 * False when no stored category names the schema, so no category declares it.
	 *
	 * A waardelijst member declares no schema (bundled() gives each `schemas: []`), so
	 * only a stored category can. This reads the stored categories alone, not the
	 * vocabulary register: a publication create asks this for every new object.
	 *
	 * @param string $schemaSlug The schema slug.
	 *
	 * @return bool Whether a category may declare the schema.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-field-with-one-lawful-value-for-this-officer-fills-itself-req-wms-004
	 */
	public function mayDeclare(string $schemaSlug): bool {
		// The slugs are trimmed and non-empty, as the admission keeps them, so '' is never declared.
		return in_array($schemaSlug, $this->storedSchemaSlugs(), true) === true;
	}//end mayDeclare()

	/**
	 * False when no stored category names any schema, so no category declares one.
	 *
	 * The same reasoning as mayDeclare(), for every schema at once: only a stored
	 * category with a non-empty slug in its `schemas` can declare a schema.
	 *
	 * @return bool Whether some category may declare a schema.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function mayDeclareAny(): bool {
		return $this->storedSchemaSlugs() !== [];
	}//end mayDeclareAny()

	/**
	 * The trimmed, non-empty schema slugs the stored categories name.
	 *
	 * Kept across requests by StoredCategorySchemaSlugs, which a write to the
	 * category schema forgets: a publication create then searches no categories.
	 * Only a successful search is kept, so a register that cannot be read is asked again.
	 *
	 * @return array<int, string> The slugs.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	private function storedSchemaSlugs(): array {
		return $this->storedSlugs ??= ($this->slugCache?->get() ?? $this->searchedSchemaSlugs());
	}//end storedSchemaSlugs()

	/**
	 * The schema slugs the stored categories name, searched now and kept for later requests.
	 *
	 * @return array<int, string> The slugs.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	private function searchedSchemaSlugs(): array {
		$slugs = [];
		foreach ($this->storedCategories() as $stored) {
			foreach ((array)($stored['schemas'] ?? []) as $slug) {
				if (is_string($slug) === true && trim($slug) !== '') {
					$slugs[] = trim($slug);
				}
			}
		}

		// Only a successful search is kept; storedSchemaId stays null otherwise.
		$this->slugCache?->put(schemaId: $this->storedSchemaId, slugs: $slugs);

		return $slugs;
	}//end searchedSchemaSlugs()

	/**
	 * The waardelijst member a stored category value publishes as.
	 *
	 * Tries the waardelijst resolver first, so a code, a label, a bare `c_…` id and
	 * a full kern URI all keep resolving exactly as they did. Then tries a locally
	 * added category's own code and title, and returns the member that category maps
	 * onto. Returns null when the value maps to no member, which is the fail-closed
	 * path the renderer already takes: the axis is omitted, never emitted as free text.
	 *
	 * @param string|null $value The publication's stored category value.
	 *
	 * @return array{uri: string, label: string}|null The waardelijst member, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function resolveForDocument(?string $value): ?array {
		$member = $this->valueListMember(value: $value);
		if ($member !== null) {
			return $member;
		}

		$needle = $this->needleOf(value: $value);
		if ($needle === null) {
			return null;
		}

		return $this->localMember(needle: $needle);
	}//end resolveForDocument()

	/**
	 * The value trimmed and lower case, or null when it is absent or blank.
	 *
	 * @param string|null $value The value as stored on the document.
	 *
	 * @return string|null The needle, or null.
	 */
	private function needleOf(?string $value): ?string {
		if ($value === null || trim($value) === '') {
			return null;
		}

		return strtolower(trim($value));
	}//end needleOf()

	/**
	 * The waardelijst member of the local category whose code or label is the needle.
	 *
	 * @param string $needle The value, trimmed and lower case.
	 *
	 * @return array{uri: string, label: string}|null The waardelijst member, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
	 */
	private function localMember(string $needle): ?array {
		foreach ($this->all() as $record) {
			if ($record['origin'] !== self::ORIGIN_LOCAL) {
				continue;
			}

			if (in_array($needle, [strtolower($record['code']), strtolower($record['label'])], true) === true) {
				return ['uri' => $record['tooiUri'], 'label' => $record['tooiLabel']];
			}
		}

		return null;
	}//end localMember()

	/**
	 * The waardelijst member a value names, or null when it names none or the register cannot be read.
	 *
	 * Without the waardelijst no local category resolves either: the registry then holds none, as each maps onto a member.
	 *
	 * @param string|null $value The stored category value.
	 *
	 * @return array{uri: string, label: string}|null The member.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	private function valueListMember(?string $value): ?array {
		try {
			return $this->tooiVocabulary->resolveInformatiecategorie($value);
		} catch (\RuntimeException) {
			return null;
		}
	}//end valueListMember()

	/**
	 * Record and log one refusal.
	 *
	 * A refusal is a configuration fault an operator must see, so it is logged as a
	 * warning and reported by {@see rejected()}, never dropped.
	 *
	 * @param string $code The category code, or a placeholder when it had none.
	 * @param string $reason Why the category was refused.
	 *
	 * @return void
	 *
	 * @spec exclude Bookkeeping for the refusals LocalCategoryAdmission decides.
	 */
	private function refuse(string $code, string $reason): void {
		$this->refused[$code] = $reason;
		$this->logger->warning(
			'OpenCatalogi refused an information category, so it publishes to no sitemap: ' . $code . ': ' . $reason,
			['app' => 'opencatalogi']
		);
	}//end refuse()

	/**
	 * The waardelijst members the vocabulary register holds, as category records.
	 *
	 * The English name is the `l10n/` source string the value list carries beside
	 * each member; there is no second list of categories to fall out of step with.
	 *
	 * @return array<string, array<string, mixed>> The records, keyed by code; none when the register cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/tasks.md#task-2.3
	 */
	private function bundled(): array {
		$records = [];
		foreach ($this->vocabularyMembers() as $code => $member) {
			$records[$code] = $this->valueListRecord(code: $code, member: $member);
		}

		return $records;
	}//end bundled()

	/**
	 * The information categories the vocabulary register holds, or none when it cannot be read.
	 *
	 * @return array<string, array<string, mixed>> The members, keyed by code.
	 */
	private function vocabularyMembers(): array {
		try {
			return $this->tooiVocabulary->informatiecategorieList();
		} catch (\RuntimeException $e) {
			// No stale copy: without the register there are no waardelijst categories until it answers again.
			$this->logger->warning(
				'OpenCatalogi cannot read the information categories from the vocabulary register: ' . $e->getMessage(),
				['app' => 'opencatalogi', 'exception' => $e]
			);
			return [];
		}
	}//end vocabularyMembers()

	/**
	 * One waardelijst category record for a vocabulary member.
	 *
	 * @param string               $code   The category code.
	 * @param array<string, mixed> $member The vocabulary member.
	 *
	 * @return array<string, mixed> The record.
	 */
	private function valueListRecord(string $code, array $member): array {
		return [
			'code' => $code,
			'label' => $member['label'],
			'labelEn' => (string)($member['labelEn'] ?? $member['label']),
			'tooiUri' => $member['uri'],
			'tooiLabel' => $member['label'],
			'mapsTo' => $code,
			'origin' => self::ORIGIN_VALUE_LIST,
			'sitemapFile' => self::sitemapFileFor(code: $code),
			'schemas' => [],
		];
	}//end valueListRecord()

	/**
	 * The stored local information categories, or an empty list when there are none.
	 *
	 * Reads through OpenRegister. Anything that goes wrong, including OpenRegister
	 * not being installed and the schema not being imported yet, yields an empty
	 * list: the registry then serves the 18 waardelijst members, which is the
	 * behaviour the two constants had.
	 *
	 * @return array<int, array<string, mixed>> The stored objects as arrays.
	 *
	 * The search names the register as well as the schema: the schema's rows live
	 * in the register's own table, and a schema-only search reaches no table, so
	 * it answered no category however many an operator had added.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-woo-information-categories-are-audited-data-not-a-constant-req-wvc-005
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function storedCategories(): array {
		if ($this->stored !== null) {
			return $this->stored;
		}

		try {
			$found = $this->searchStoredCategories();
		} catch (\Throwable $e) {
			$this->logger->debug(
				'OpenCatalogi could not read the local information categories: ' . $e->getMessage(), ['app' => 'opencatalogi']
			);

			return $this->stored = [];
		}

		$this->stored = $this->asRows(results: ($found['results'] ?? []));

		return $this->stored;
	}//end storedCategories()

	/**
	 * Search the local information categories, or answer no results when OpenRegister is absent.
	 *
	 * No null guard on the schema: OpenRegister's SchemaMapper::find() returns a
	 * non-nullable Schema and throws DoesNotExistException when the schema has
	 * not been imported; the caller's catch answers that case.
	 *
	 * @return array<string, mixed> The search answer.
	 *
	 * @throws \Throwable When the schema or the objects cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function searchStoredCategories(): array {
		$objectService = $this->settingsService->getObjectService();
		$schemaMapper  = $this->settingsService->getSchemaMapper();
		if ($objectService === null || $schemaMapper === null) {
			return ['results' => []];
		}

		$schema = $schemaMapper->find(self::SCHEMA_SLUG, _rbac: false, _multitenancy: false);
		// The register by numeric id: handed the slug, OpenRegister's search resolves it
		// again and logs a warning on every publication create. The register mapper keeps
		// the register for the request, so this costs no extra query; the rows are the same.
		$registerMapper = $this->settingsService->getRegisterMapper();
		$register = ($registerMapper?->find(self::REGISTER_SLUG, _rbac: false, _multitenancy: false)->getId() ?? self::REGISTER_SLUG);

		$query = ['@self' => ['register' => $register, 'schema' => $schema->getId()], '_limit' => 500];
		$found = $objectService->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false);
		$this->storedSchemaId = (string)$schema->getId();

		return $found;
	}//end searchStoredCategories()

	/**
	 * The listed objects as plain arrays: an entity through jsonSerialize(), anything else cast.
	 *
	 * @param iterable<mixed> $results The listed objects.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function asRows(iterable $results): array {
		$rows = [];
		foreach ($results as $row) {
			if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
				$rows[] = (array)$row->jsonSerialize();
				continue;
			}

			$rows[] = (array)$row;
		}

		return $rows;
	}//end asRows()

}//end class
