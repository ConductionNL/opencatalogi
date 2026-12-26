<?php

/**
 * The information categories are data, and a local one publishes under a member.
 *
 * Covers REQ-WIC-001 (a new category needs no code), REQ-WIC-002 (a local category
 * that names no waardelijst member reaches no sitemap) and REQ-WIC-003 (a category
 * names the schemas its sitemap lists).
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Contract\VocabularyRegisterInterface;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\Vocabulary\OpenRegisterVocabulary;
use OCA\OpenCatalogi\Service\Vocabulary\TooiValueListGraph;
use OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenCatalogi\Service\Disclosure\StoredCategorySchemaSlugs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUserManager;
use OCP\IUserSession;
use Unit\Support\InstalledOpenRegister;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for WooCategoryRegistry.
 */
class WooCategoryRegistryTest extends TestCase {

	/**
	 * Double a class whose method set differs between this tree and CI.
	 *
	 * `Schema::getId()` is a magic `Entity` accessor in the real OpenRegister, so
	 * `createMock()` cannot configure it and PHPUnit raises
	 * MethodCannotBeConfiguredException. The local stub under tests/Stubs declares
	 * it as a real method, so the same call succeeds here and fails in CI. Splitting
	 * the list by `method_exists` at run time satisfies both: `onlyMethods` for what
	 * the class really declares, `addMethods` for what it resolves magically.
	 *
	 * Same helper as RegisterSchemaLinkServiceTest::environmentAwareDouble().
	 *
	 * @param class-string $class The class to double.
	 * @param array<int, string> $methods The methods to configure.
	 *
	 * @return MockObject The double.
	 */
	private function environmentAwareDouble(string $class, array $methods): MockObject {
		$existing = [];
		$absent = [];
		foreach ($methods as $method) {
			if (method_exists($class, $method) === true) {
				$existing[] = $method;
			} else {
				$absent[] = $method;
			}
		}

		$builder = $this->getMockBuilder($class)->disableOriginalConstructor();
		if ($existing !== []) {
			$builder->onlyMethods($existing);
		}

		if ($absent !== []) {
			$builder->addMethods($absent);
		}

		return $builder->getMock();
	}//end environmentAwareDouble()

	/**
	 * A registry that reads the given rows from OpenRegister.
	 *
	 * The rows are handed in where OpenRegister hands them in, through the object
	 * service, so the production read path and the production admission rules are
	 * both under test. An earlier revision of this file subclassed the registry and
	 * overrode the read instead, which left the whole storage read uncovered and
	 * untested: the schema lookup, the query and the fail-soft catch.
	 *
	 * @param array<int, array<string, mixed>> $stored The stored local categories.
	 *
	 * @return WooCategoryRegistry The registry.
	 */
	private function registry(array $stored = []): WooCategoryRegistry {
		$rows = array_map(
			function (array $row): ObjectEntity {
				$object = $this->createMock(ObjectEntity::class);
				$object->method('jsonSerialize')->willReturn($row);

				return $object;
			},
			$stored
		);

		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(['results' => $rows, 'total' => count($rows)]);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);

		return $this->registryOver(settings: $settings);
	}

	/**
	 * A hidden category keeps its sitemap file and its robots.txt line; only the officer's list leaves it out.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-categories-that-do-not-apply-are-hidden-and-their-sitemap-stays-valid-req-wvl-004
	 */
	public function testAHiddenCategoryKeepsItsSitemapIndexAndRobotsLine(): void {
		$store = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore::class);
		$store->method('forScheme')->willReturn(
			[TooiVocabularyService::KERN_BASE . 'c_c76862ab' => ['hidden' => true, 'order' => null]]
		);
		$curated = new \OCA\OpenCatalogi\Service\ValueList\CuratedCategoryRegistry(registry: $this->registry(), choices: $store);

		$this->assertTrue(condition: $curated->all()['infocat007']['hidden']);
		$this->assertArrayHasKey(key: 'sitemapindex-diwoo-infocat007.xml', array: $curated->sitemapFiles());
		$this->assertSame(expected: 'infocat007', actual: $curated->findBySitemapFile(sitemapFile: 'sitemapindex-diwoo-infocat007.xml')['code'] ?? null);

		$catalog = new class {
			/**
			 * The catalogue slug.
			 *
			 * @return string
			 */
			public function getSlug(): string {
				return 'woo';
			}

			/**
			 * The catalogue publishes a Woo sitemap.
			 *
			 * @return array<string, bool>
			 */
			public function getObject(): array {
				return ['hasWooSitemap' => true];
			}
		};
		$directives = new \OCA\OpenCatalogi\Controller\SitemapDirectives(
			openRegister: $this->createMock(originalClassName: \OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface::class),
			categories: $curated
		);

		$this->assertStringContainsString(
			needle: "Sitemap: https://example.com/apps/opencatalogi/api/woo/sitemaps/sitemapindex-diwoo-infocat007.xml\n",
			haystack: $directives->sitemapLines(catalog: $catalog, baseUrl: 'https://example.com')
		);
	}//end testAHiddenCategoryKeepsItsSitemapIndexAndRobotsLine()

	/**
	 * REQ-WVC-005: the categories are the register's concepts, not a constant. A register
	 * holding two of the eighteen serves exactly those two, each with its English name.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/tasks.md#task-2.3
	 */
	public function testTheCategoriesComeFromTheRegisterNotTheConstant(): void {
		$register = new class implements \OCA\OpenCatalogi\Contract\VocabularyRegisterInterface {
			/**
			 * Two categories only: Adviezen and Convenanten.
			 *
			 * @param string $schemeUri The scheme.
			 *
			 * @return array<string, array{label: string, notation: string, deprecated: bool}>
			 */
			public function concepts(string $schemeUri): array {
				if ($schemeUri !== TooiVocabularyService::CATEGORIES_SCHEME) {
					return [];
				}

				return [
					TooiVocabularyService::KERN_BASE . 'c_99a836c7' => ['label' => 'advies', 'notation' => '', 'deprecated' => false],
					TooiVocabularyService::KERN_BASE . 'c_8fc2335c' => ['label' => 'convenant', 'notation' => '', 'deprecated' => false],
				];
			}

			/**
			 * Every concept is active.
			 *
			 * @param string $schemeUri The scheme.
			 *
			 * @return array<int, string>
			 */
			public function activeConceptUris(string $schemeUri): array {
				return array_keys($this->concepts(schemeUri: $schemeUri));
			}

			/**
			 * Not used.
			 *
			 * @param array<string, mixed> $jsonLd The document.
			 *
			 * @return array{scheme: string, created: int, updated: int, unchanged: int, deprecated: int}
			 */
			public function import(array $jsonLd): array {
				return ['scheme' => '', 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'deprecated' => 0];
			}
		};
		$tooi = new TooiVocabularyService(register: $register);
		$settings = $this->createMock(originalClassName: SettingsService::class);
		$registry = new WooCategoryRegistry(
			tooiVocabulary: $tooi,
			settingsService: $settings,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			admission: new LocalCategoryAdmission(tooiVocabulary: $tooi)
		);

		$this->assertSame(expected: ['infocat010', 'infocat011'], actual: array_keys($registry->all()));
		$this->assertSame(expected: 'Advice', actual: $registry->find(code: 'infocat010')['labelEn']);
		$this->assertSame(expected: 'Convenanten', actual: $registry->find(code: 'infocat011')['label']);
		$this->assertNull(actual: $registry->find(code: 'infocat001'));
		$this->assertFalse(condition: (new \ReflectionClass(\OCA\OpenCatalogi\Service\WooCategory::class))->hasConstant('ALL'));
	}//end testTheCategoriesComeFromTheRegisterNotTheConstant()

	/**
	 * A registry over a given settings service.
	 *
	 * @param SettingsService $settings The settings service.
	 *
	 * @return WooCategoryRegistry The registry.
	 */
	private function registryOver(SettingsService $settings): WooCategoryRegistry {
		$tooi = \Unit\Support\RecordedTooiRegister::service();

		return new WooCategoryRegistry(
			$tooi,
			$settings,
			$this->createMock(LoggerInterface::class),
			new LocalCategoryAdmission($tooi),
		);
	}

	/**
	 * REQ-WVC-001: without a readable vocabulary register no category is served from a copy:
	 * the waardelijst members are gone, a local category is refused, a document resolves to nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testAnUnreadableRegisterServesNoCategory(): void {
		$row = $this->createMock(originalClassName: ObjectEntity::class);
		$row->method('jsonSerialize')->willReturn(['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat018']);
		$schema = $this->environmentAwareDouble(class: Schema::class, methods: ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(originalClassName: SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(['results' => [$row], 'total' => 1]);
		$settings = $this->createMock(originalClassName: SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->atLeastOnce())->method('warning');
		$tooi = \Unit\Support\RecordedTooiRegister::unreadableService();
		$registry = new WooCategoryRegistry($tooi, $settings, $logger, new LocalCategoryAdmission($tooi));

		$this->assertSame(expected: [], actual: $registry->all());
		$this->assertStringContainsString(needle: 'cannot be read', haystack: $registry->rejected()['aanbestedingen']);
		$this->assertNull(actual: $registry->resolveForDocument('infocat012'));
		$this->assertNull(actual: $registry->resolveForDocument('aanbestedingen'));
	}

	public function testTheEighteenWaardelijstMembersNeedNoStoredRow(): void {
		$all = $this->registry()->all();

		$this->assertCount(18, $all);
		$this->assertSame('Inspanningsverplichting art 3.1 Woo', $all['infocat018']['label']);
		$this->assertSame(
			'https://identifier.overheid.nl/tooi/def/thes/kern/c_816e508d',
			$all['infocat018']['tooiUri']
		);
		$this->assertSame(WooCategoryRegistry::ORIGIN_VALUE_LIST, $all['infocat018']['origin']);
	}

	/**
	 * Each of the codes infocat001 to infocat017 maps to its category, with its own sitemap file and value-list member.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-every-woo-category-code-is-resolvable
	 *
	 * @return void
	 */
	public function testEveryMandatoryCategoryCodeIsResolvable(): void {
		$registry = $this->registry();
		$all = $registry->all();

		for ($number = 1; $number <= 17; $number++) {
			$code = sprintf('infocat%03d', $number);
			$this->assertArrayHasKey(key: $code, array: $all);
			$this->assertSame(expected: $code, actual: $all[$code]['code']);
			$this->assertSame(expected: 'sitemapindex-diwoo-' . $code . '.xml', actual: $all[$code]['sitemapFile']);
			$this->assertStringStartsWith(prefix: 'https://identifier.overheid.nl/tooi/def/thes/kern/', string: $all[$code]['tooiUri']);
			$this->assertNotNull(actual: $registry->resolveForDocument($code), message: $code . ' resolves for a document');
		}

		$codes = array_map(static fn (int $n): string => sprintf('infocat%03d', $n), range(1, 17));
		$uris  = array_map(static fn (string $code): string => $all[$code]['tooiUri'], $codes);
		$this->assertCount(expectedCount: 17, haystack: array_unique($uris), message: 'each code has its own value-list member');
	}

	public function testAWaardelijstRecordMapsToItsOwnCodeAndSitemap(): void {
		$record = $this->registry()->all()['infocat018'];

		$this->assertSame('infocat018', $record['code']);
		$this->assertSame('infocat018', $record['mapsTo']);
		$this->assertSame($record['label'], $record['tooiLabel']);
		$this->assertSame(WooCategoryRegistry::sitemapFileFor(code: 'infocat018'), $record['sitemapFile']);
		$this->assertSame([], $record['schemas']);
		$this->assertIsString($record['labelEn']);
	}

	public function testALocalCategoryNeedsNoCode(): void {
		$all = $this->registry(
			[['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat018']]
		)->all();

		$this->assertCount(19, $all);
		$this->assertSame('Aanbestedingen', $all['aanbestedingen']['label']);
		$this->assertSame(WooCategoryRegistry::ORIGIN_LOCAL, $all['aanbestedingen']['origin']);
		$this->assertSame('sitemapindex-diwoo-aanbestedingen.xml', $all['aanbestedingen']['sitemapFile']);
	}

	public function testALocalCategoryCarriesTheWaardelijstUriItPublishesUnder(): void {
		$all = $this->registry(
			[['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'inspanningsverplichting art 3.1 Woo']]
		)->all();

		$this->assertSame(
			'https://identifier.overheid.nl/tooi/def/thes/kern/c_816e508d',
			$all['aanbestedingen']['tooiUri']
		);
		$this->assertSame('infocat018', $all['aanbestedingen']['mapsTo']);
	}

	public function testEveryCategoryTheRegistryServesCarriesAWaardelijstUri(): void {
		// This is the guarantee: the sitemap is built from all(), and nothing in
		// all() lacks a URI, so no sitemap can carry a category the index refuses.
		$all = $this->registry(
			[
				['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat018'],
				['code' => 'verzonnen', 'title' => 'Verzonnen', 'mapsTo' => 'iets anders'],
				['code' => 'leeg', 'title' => 'Leeg'],
			]
		)->all();

		foreach ($all as $code => $record) {
			$this->assertNotSame('', $record['tooiUri'], "Category $code has no waardelijst URI.");
			$this->assertStringStartsWith(TooiVocabularyService::KERN_BASE, $record['tooiUri']);
		}
	}

	public function testALocalCategoryWithAnUnresolvableMapsToGetsNoSitemap(): void {
		$registry = $this->registry(
			[['code' => 'verzonnen', 'title' => 'Verzonnen', 'mapsTo' => 'iets anders']]
		);

		$this->assertArrayNotHasKey('verzonnen', $registry->all());
		$this->assertArrayNotHasKey('sitemapindex-diwoo-verzonnen.xml', $registry->sitemapFiles());
		$this->assertNull($registry->findBySitemapFile(sitemapFile: 'sitemapindex-diwoo-verzonnen.xml'));
		$this->assertArrayHasKey('verzonnen', $registry->rejected());
	}

	public function testALocalCategoryWithoutAMapsToGetsNoSitemap(): void {
		$registry = $this->registry([['code' => 'leeg', 'title' => 'Leeg']]);

		$this->assertArrayNotHasKey('leeg', $registry->all());
		$this->assertArrayHasKey('leeg', $registry->rejected());
	}

	public function testALocalCategoryCannotShadowAWaardelijstMember(): void {
		$registry = $this->registry(
			[['code' => 'infocat012', 'title' => 'Mijn jaarverslagen', 'mapsTo' => 'infocat010']]
		);

		$this->assertSame('Jaarplannen en jaarverslagen', $registry->all()['infocat012']['label']);
		$this->assertArrayHasKey('infocat012', $registry->rejected());
	}

	public function testACodeThatCannotBeAFileNameIsRefused(): void {
		$registry = $this->registry(
			[['code' => 'mijn/categorie.xml', 'title' => 'Mijn categorie', 'mapsTo' => 'infocat010']]
		);

		$this->assertCount(18, $registry->all());
		$this->assertCount(1, $registry->rejected());
	}

	public function testARefusedCategoryResolvesToNoMemberForADocument(): void {
		$registry = $this->registry(
			[['code' => 'verzonnen', 'title' => 'Verzonnen', 'mapsTo' => 'iets anders']]
		);

		// The renderer omits the axis on null, so a publication filed under a refused
		// category never emits a free-text @resource.
		$this->assertNull($registry->resolveForDocument('verzonnen'));
	}

	public function testAnAdmittedLocalCategoryResolvesToItsWaardelijstMemberForADocument(): void {
		$registry = $this->registry(
			[['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat018']]
		);

		$member = $registry->resolveForDocument('aanbestedingen');
		$this->assertNotNull($member);
		$this->assertSame('https://identifier.overheid.nl/tooi/def/thes/kern/c_816e508d', $member['uri']);
		// The label is the waardelijst label, not the local name: the index reads the
		// value list, so the text beside the URI must be that list's own wording.
		$this->assertSame('Inspanningsverplichting art 3.1 Woo', $member['label']);
	}

	public function testAWaardelijstCodeStillResolvesForADocument(): void {
		$member = $this->registry()->resolveForDocument('infocat012');

		$this->assertNotNull($member);
		$this->assertSame('Jaarplannen en jaarverslagen', $member['label']);
	}

	public function testACategoryNamesTheSchemasItsSitemapLists(): void {
		$registry = $this->registry(
			[
				[
					'code' => 'aanbestedingen',
					'title' => 'Aanbestedingen',
					'mapsTo' => 'infocat018',
					'schemas' => ['tender', '', 'tender', 'award'],
				],
			]
		);

		$this->assertSame(['tender', 'award'], $registry->schemasFor(code: 'aanbestedingen'));
		$this->assertSame([], $registry->schemasFor(code: 'infocat012'));
		$this->assertSame([], $registry->schemasFor(code: 'nonexistent'));
	}

	/**
	 * Whether a category may declare a schema is read from the stored categories alone:
	 * the vocabulary register is not read, and the stored categories are searched once.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-field-with-one-lawful-value-for-this-officer-fills-itself-req-wms-004
	 */
	public function testMayDeclareReadsOnlyTheStoredCategories(): void {
		$row = $this->createMock(ObjectEntity::class);
		$row->method('jsonSerialize')->willReturn(['code' => 'aanbestedingen', 'mapsTo' => 'infocat018', 'schemas' => ['tender', ' award ', '']]);
		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjectsPaginated')->willReturn(['results' => [$row], 'total' => 1]);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);
		// An unreadable vocabulary register logs a warning when it is read; it must not be.
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$tooi = \Unit\Support\RecordedTooiRegister::unreadableService();
		$registry = new WooCategoryRegistry($tooi, $settings, $logger, new LocalCategoryAdmission($tooi));

		$this->assertTrue($registry->mayDeclare(schemaSlug: 'tender'));
		$this->assertTrue($registry->mayDeclare(schemaSlug: 'award'));
		$this->assertFalse($registry->mayDeclare(schemaSlug: 'publication'));
		$this->assertFalse($registry->mayDeclare(schemaSlug: ''));
		$this->assertTrue($registry->mayDeclareAny());
	}

	/**
	 * The stored categories are searched by the publication register's numeric id, so
	 * OpenRegister's search does not resolve the slug again on every publication create.
	 *
	 * @return void
	 *
	 * @spec exclude Lookup detail: the same rows, searched by register id.
	 */
	public function testStoredCategoriesAreSearchedByRegisterId(): void {
		$row = $this->createMock(ObjectEntity::class);
		$row->method('jsonSerialize')->willReturn(['code' => 'aanbestedingen', 'mapsTo' => 'infocat018', 'schemas' => ['tender']]);
		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$register = $this->environmentAwareDouble(Register::class, ['getId']);
		$register->method('getId')->willReturn(28);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->once())->method('find')
			->with(WooCategoryRegistry::REGISTER_SLUG, false, false)
			->willReturn($register);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjectsPaginated')
			->with(['@self' => ['register' => 28, 'schema' => 42], '_limit' => 500], false, false)
			->willReturn(['results' => [$row], 'total' => 1]);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);
		$settings->method('getRegisterMapper')->willReturn($registerMapper);

		$this->assertTrue($this->registryOver(settings: $settings)->mayDeclare(schemaSlug: 'tender'));
	}

	/**
	 * mayDeclareAny is false when no stored category names a schema, without reading
	 * the vocabulary register.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testMayDeclareAnyIsFalseWhenNoStoredCategoryNamesASchema(): void {
		$row = $this->createMock(ObjectEntity::class);
		$row->method('jsonSerialize')->willReturn(['code' => 'aanbestedingen', 'mapsTo' => 'infocat018', 'schemas' => ['', '  ']]);
		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjectsPaginated')->willReturn(['results' => [$row], 'total' => 1]);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$tooi = \Unit\Support\RecordedTooiRegister::unreadableService();
		$registry = new WooCategoryRegistry($tooi, $settings, $logger, new LocalCategoryAdmission($tooi));

		$this->assertFalse($registry->mayDeclareAny());
		// The stored categories are read once per request.
		$this->assertFalse($registry->mayDeclareAny());
	}

	/**
	 * A kept answer from an earlier request means mayDeclare() searches no stored category.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testKeptSchemaSlugsAnswerWithoutASearch(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->never())->method('searchObjectsPaginated');
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$kept = $this->createMock(StoredCategorySchemaSlugs::class);
		$kept->expects($this->once())->method('get')->willReturn(['tender']);
		$kept->expects($this->never())->method('put');
		$tooi = \Unit\Support\RecordedTooiRegister::service();
		$registry = new WooCategoryRegistry($tooi, $settings, $this->createMock(LoggerInterface::class), new LocalCategoryAdmission($tooi), $kept);

		$this->assertTrue($registry->mayDeclare(schemaSlug: 'tender'));
		$this->assertFalse($registry->mayDeclare(schemaSlug: 'publication'));
		$this->assertTrue($registry->mayDeclareAny());
	}

	/**
	 * Without a kept answer the stored categories are searched once and their slugs kept
	 * under the id of the schema they were read from.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testSearchedSchemaSlugsAreKeptWithTheirSchemaId(): void {
		$row = $this->createMock(ObjectEntity::class);
		$row->method('jsonSerialize')->willReturn(['code' => 'aanbestedingen', 'mapsTo' => 'infocat018', 'schemas' => [' tender ', '']]);
		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjectsPaginated')->willReturn(['results' => [$row], 'total' => 1]);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);
		$kept = $this->createMock(StoredCategorySchemaSlugs::class);
		$kept->method('get')->willReturn(null);
		$kept->expects($this->once())->method('put')->with('42', ['tender']);
		$tooi = \Unit\Support\RecordedTooiRegister::service();
		$registry = new WooCategoryRegistry($tooi, $settings, $this->createMock(LoggerInterface::class), new LocalCategoryAdmission($tooi), $kept);

		$this->assertTrue($registry->mayDeclare(schemaSlug: 'tender'));
		$this->assertTrue($registry->mayDeclareAny());
	}

	/**
	 * A search that fails is not kept, so the next request asks the register again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testAFailedSearchIsNotKept(): void {
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willThrowException(new \RuntimeException('no schema'));
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);
		$kept = $this->createMock(StoredCategorySchemaSlugs::class);
		$kept->method('get')->willReturn(null);
		// No schema id: the cache keeps nothing (StoredCategorySchemaSlugsTest).
		$kept->expects($this->once())->method('put')->with(null, []);
		$tooi = \Unit\Support\RecordedTooiRegister::service();
		$registry = new WooCategoryRegistry($tooi, $settings, $this->createMock(LoggerInterface::class), new LocalCategoryAdmission($tooi), $kept);

		$this->assertFalse($registry->mayDeclareAny());
	}

	/**
	 * mayDeclare never says no where schemasFor names the schema, and the stored
	 * categories it read are not searched again when the whole set is built.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-a-field-with-one-lawful-value-for-this-officer-fills-itself-req-wms-004
	 */
	public function testMayDeclareAgreesWithTheCategorySet(): void {
		$registry = $this->registry(
			[
				['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat018', 'schemas' => ['tender']],
				['code' => 'infocat012', 'title' => 'Shadow', 'mapsTo' => 'infocat012', 'schemas' => ['shadowed']],
			]
		);

		$this->assertTrue($registry->mayDeclare(schemaSlug: 'tender'));
		$this->assertFalse($registry->mayDeclare(schemaSlug: 'publication'));
		// A refused category may name a schema; true then only sends the caller to the set.
		$this->assertTrue($registry->mayDeclare(schemaSlug: 'shadowed'));
		$this->assertSame(['tender'], $registry->schemasFor(code: 'aanbestedingen'));
		$this->assertSame([], $registry->schemasFor(code: 'infocat012'));
		// Building the set changes nothing: only a stored category names a schema.
		$this->assertFalse($registry->mayDeclare(schemaSlug: 'publication'));
		$this->assertTrue($registry->mayDeclareAny());
	}

	public function testALocalCategoryAlsoResolvesByItsOwnNameForADocument(): void {
		// A record written before the code existed can hold the category's name
		// rather than its code, so the name resolves too.
		$registry = $this->registry(
			[['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat010']]
		);

		$member = $registry->resolveForDocument('Aanbestedingen');
		$this->assertNotNull($member);
		$this->assertSame('Adviezen', $member['label']);
	}

	/**
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
	 */
	public function testALocalCategoryResolvesByANameThatDiffersFromItsCode(): void {
		$registry = $this->registry(
			[['code' => 'aanbest', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat010']]
		);

		$member = $registry->resolveForDocument('aanbestedingen');
		$this->assertNotNull($member);
		$this->assertSame('Adviezen', $member['label']);
	}

	public function testALaterLocalCategoryResolvesPastAnEarlierOneThatDoesNotMatch(): void {
		$registry = $this->registry(
			[
				['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat018'],
				['code' => 'adviesraad', 'title' => 'Adviesraad', 'mapsTo' => 'infocat010'],
			]
		);

		$member = $registry->resolveForDocument('  ADVIESRAAD ');
		$this->assertNotNull($member);
		$this->assertSame('Adviezen', $member['label']);
		$this->assertNull($registry->resolveForDocument('onbekend'));
	}

	public function testAStoredRowThatIsAPlainArrayIsReadToo(): void {
		// OpenRegister hands back entities, but a caller that already serialised them
		// must not silently lose its categories.
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(
			['results' => [['code' => 'aanbestedingen', 'title' => 'Aanbestedingen', 'mapsTo' => 'infocat010']]]
		);

		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);

		$this->assertArrayHasKey('aanbestedingen', $this->registryOver(settings: $settings)->all());
	}

	public function testAnInstanceWithoutTheSchemaServesTheWaardelijstMembersOnly(): void {
		// The real SchemaMapper::find() returns a non-nullable Schema and THROWS when
		// the schema is absent. Only the local stub widens that to ?Schema, so a test
		// that returns null here asserts a path production cannot take, and CI refuses
		// it outright: "Method find may not return value of type null".
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willThrowException(
			new \OCP\AppFramework\Db\DoesNotExistException('schema not imported')
		);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);

		$registry = $this->registryOver(settings: $settings);
		$this->assertCount(18, $registry->all());
		$this->assertSame([], $registry->rejected());
	}

	public function testAnInstanceWithoutOpenRegisterServesTheWaardelijstMembersOnly(): void {
		// The mock answers null for both accessors, which is what an instance without
		// OpenRegister looks like to this service.
		$this->assertCount(18, $this->registryOver(settings: $this->createMock(SettingsService::class))->all());
	}

	public function testAFailingStorageReadLeavesTheWaardelijstMembersStanding(): void {
		// Fail soft, not closed: the 18 statutory categories must keep publishing
		// when the lookup for the local extras throws.
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
		$settings->method('getSchemaMapper')->willThrowException(new \RuntimeException('SchemaMapper is not available.'));

		$registry = $this->registryOver(settings: $settings);
		$this->assertCount(18, $registry->all());
		$this->assertArrayHasKey('sitemapindex-diwoo-infocat001.xml', $registry->sitemapFiles());
	}

	/**
	 * The stored categories are searched in their register as well as their
	 * schema: the rows live in the register's own table, and a schema-only
	 * search answered none of them.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-woo-information-categories-are-audited-data-not-a-constant-req-wvc-005
	 */
	public function testTheStoredCategoriesAreSearchedInTheirRegister(): void {
		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->expects($this->once())
			->method('searchObjectsPaginated')
			->with(
				$this->callback(
					callback: static fn (array $query): bool => ($query['@self'] ?? null) === ['register' => 'publication', 'schema' => 42]
				)
			)
			->willReturn(['results' => []]);

		$schema = $this->environmentAwareDouble(class: Schema::class, methods: ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(originalClassName: SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$settings = $this->createMock(originalClassName: SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);

		$this->assertCount(expectedCount: 18, haystack: $this->registryOver(settings: $settings)->all());
	}

	public function testTheMergedSetIsReadOncePerRequest(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->once())->method('searchObjectsPaginated')->willReturn(['results' => []]);

		$schema = $this->environmentAwareDouble(Schema::class, ['getId']);
		$schema->method('getId')->willReturn(42);
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($objectService);
		$settings->method('getSchemaMapper')->willReturn($schemaMapper);

		$registry = $this->registryOver(settings: $settings);
		$registry->all();
		$registry->sitemapFiles();
		$registry->find(code: 'infocat001');
	}

	public function testTheShippedDemoCategoriesAreOnesThisAppAdmits(): void {
		// Demo data the app's own admission rules refuse would publish nothing on a
		// fresh install, and the walkthrough that loads it would look like it worked.
		$register = json_decode(
			(string)file_get_contents(__DIR__ . '/../../../../lib/Settings/opencatalogi_mock_register.json'),
			true
		);
		$demo = array_values(
			array_filter(
				($register['components']['objects'] ?? []),
				static fn (array $row): bool => (($row['@self']['schema'] ?? null) === WooCategoryRegistry::SCHEMA_SLUG)
			)
		);

		$this->assertNotSame([], $demo, 'The demo register ships no information category.');

		$registry = $this->registry($demo);
		$this->assertSame([], $registry->rejected(), 'A shipped demo category is refused by this app.');
		foreach ($demo as $row) {
			$record = $registry->find(code: $row['code']);
			$this->assertNotNull($record, 'Demo category ' . $row['code'] . ' is absent from the registry.');
			$this->assertSame(WooCategoryRegistry::ORIGIN_LOCAL, $record['origin']);
			$this->assertStringStartsWith(TooiVocabularyService::KERN_BASE, $record['tooiUri']);
		}
	}

	public function testASitemapFileNameOutsideTheConventionResolvesToNothing(): void {
		$this->assertNull(WooCategoryRegistry::codeOf(sitemapFile: 'sitemap.xml'));
		$this->assertNull(WooCategoryRegistry::codeOf(sitemapFile: 'sitemapindex-diwoo-.xml'));
		$this->assertNull(WooCategoryRegistry::codeOf(sitemapFile: 'sitemapindex-diwoo-infocat001.xml.bak'));
		$this->assertNull(WooCategoryRegistry::codeOf(sitemapFile: 'sitemapindex-diwoo-Infocat001.xml'));
		$this->assertSame('infocat001', WooCategoryRegistry::codeOf(sitemapFile: 'sitemapindex-diwoo-infocat001.xml'));
	}

	/**
	 * An administrator who adds, edits and removes a local information category
	 * leaves one audit trail row per change, naming the administrator, the time,
	 * and the values before and after (REQ-WVC-005). The rows are read back
	 * through OpenRegister's own AuditTrailMapper on an installed instance, and
	 * the registry serves the category while it exists.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-woo-information-categories-are-audited-data-not-a-constant-req-wvc-005
	 */
	public function testAnOperatorCategoryEditIsAudited(): void {
		$server = InstalledOpenRegister::container(test: $this);
		$vocabulary = self::holdTheInformationCategories(server: $server);
		$audit = $server->get(InstalledOpenRegister::AUDIT_MAPPER);
		$objects = $server->get(ObjectService::class);
		$schema = $server->get(SchemaMapper::class)->find(WooCategoryRegistry::SCHEMA_SLUG, _rbac: false, _multitenancy: false);
		$target = new ObjectFindTarget(register: 'publication', schema: $schema->getId());

		$session = $server->get(IUserSession::class);
		$admin = $server->get(IUserManager::class)->get('admin');
		$this->assertNotNull(actual: $admin, message: 'The instance has its admin user.');
		$previous = $session->getUser();
		$session->setUser($admin);

		$code = 'audit-' . bin2hex(random_bytes(4));
		$started = new \DateTimeImmutable('-1 second');
		$uuid = null;
		try {
			$created = $objects->saveObject(
				object: ['code' => $code, 'title' => 'Auditproef', 'titleEn' => 'Audit probe', 'mapsTo' => 'infocat013', 'schemas' => []],
				options: new ObjectSaveOptions(target: $target),
			);
			$uuid = (string)$created->getUuid();

			$registry = self::freshRegistry(server: $server);
			$served = $registry->find(code: $code);
			// Refused names why the admission said no; a category that is in neither list was never read back.
			$this->assertNotNull(
				actual: $served,
				message: 'The registry serves the category the administrator added. Vocabulary: ' . $vocabulary
					. '. Served: ' . implode(', ', array_keys($registry->all()))
					. '. Refused: ' . (string)json_encode($registry->rejected())
			);

			$objects->saveObject(
				object: array_merge((array)$created->getObject(), ['title' => 'Auditproef hernoemd']),
				options: new ObjectSaveOptions(target: $target, uuid: $uuid),
			);
			$objects->deleteObject(new ObjectDeletion(uuid: $uuid, target: $target));
			$rows = $audit->findAll(filters: ['object_uuid' => $uuid], sort: ['id' => 'ASC']);
		} finally {
			$session->setUser($previous);
		}

		$writes = array_values(
			array_filter($rows, static fn (object $row): bool => in_array($row->getAction(), ['create', 'update', 'delete'], true))
		);
		$this->assertSame(
			expected: ['create', 'update', 'delete'],
			actual: array_map(static fn (object $row): string => $row->getAction(), $writes),
			message: 'Each change leaves one row.'
		);

		foreach ($writes as $row) {
			$this->assertSame(expected: 'admin', actual: $row->getUser(), message: 'The ' . $row->getAction() . ' row names the administrator.');
			$this->assertGreaterThanOrEqual(expected: $started->getTimestamp(), actual: $row->getCreated()->getTimestamp());
		}

		$this->assertSame(expected: ['old' => null, 'new' => 'Auditproef'], actual: ($writes[0]->getChanged()['title'] ?? null));
		$this->assertSame(expected: ['old' => 'Auditproef', 'new' => 'Auditproef hernoemd'], actual: ($writes[1]->getChanged()['title'] ?? null));
		// A delete row records every value the object held as a change to null, so
		// the entry still says what was deleted once the row is purged (OpenRegister
		// AuditTrailMapper, #4299). The title it held is the edited one.
		$this->assertSame(expected: ['old' => 'Auditproef hernoemd', 'new' => null], actual: ($writes[2]->getChanged()['title'] ?? null));
		$this->assertSame(expected: 'Auditproef hernoemd', actual: ($writes[1]->getChanged()['title']['new'] ?? null));
	}

	/**
	 * Give the installed vocabulary register the informatiecategorieën, as the daily refresh would, when it does not
	 * hold them yet.
	 *
	 * A local category is admitted only under a member of that list. A fresh instance holds just OpenRegister's
	 * bundled seed, which stores the concepts under the bare kern scheme instead of `wooInformatiecategorieen`, so no
	 * member resolves until the first refresh ran. The recorded TOOI download is what that refresh imports. An
	 * instance that already holds the list is left as it is.
	 *
	 * @param ContainerInterface $server The installed server.
	 *
	 * @return string What was done, for a failure message: "held" or the import's counts.
	 */
	private static function holdTheInformationCategories(ContainerInterface $server): string {
		$vocabulary = $server->getRegisteredAppContainer('opencatalogi')->get(VocabularyRegisterInterface::class);
		$held = $vocabulary->concepts(schemeUri: TooiVocabularyService::CATEGORIES_SCHEME);
		if (isset($held[TooiVocabularyService::KERN_BASE . 'c_cf268088']) === true) {
			return 'held';
		}

		$download = json_decode((string)file_get_contents(__DIR__ . '/../../../fixtures/tooi/scw_woo_informatiecategorieen_4.json'), true);
		$built = (new TooiValueListGraph())->build(decoded: $download, schemeUri: TooiVocabularyService::CATEGORIES_SCHEME);
		$report = $vocabulary->import(jsonLd: $built['jsonLd']);

		// The check above left the empty scheme in OpenRegister's per-request concept cache, which the import does
		// not clear: without this the registry would still read the scheme as empty.
		self::forgetConcepts(server: $server);

		return 'imported ' . (string)json_encode($report);
	}

	/**
	 * Drop what OpenRegister's concept repository read this request, so the next read asks the register again.
	 *
	 * @param ContainerInterface $server The installed server.
	 *
	 * @return void
	 */
	private static function forgetConcepts(ContainerInterface $server): void {
		$server->get(OpenRegisterVocabulary::CONCEPTS)->clearCache();
	}

	/**
	 * A registry built fresh on the installed register: the shared services keep what they read earlier in this
	 * request, the empty scheme of a fresh instance included.
	 *
	 * @param ContainerInterface $server The installed server.
	 *
	 * @return WooCategoryRegistry The registry.
	 */
	private static function freshRegistry(ContainerInterface $server): WooCategoryRegistry {
		self::forgetConcepts(server: $server);
		$app = $server->getRegisteredAppContainer('opencatalogi');
		$tooi = new TooiVocabularyService(register: $app->get(VocabularyRegisterInterface::class));

		return new WooCategoryRegistry(
			tooiVocabulary: $tooi,
			settingsService: $app->get(SettingsService::class),
			logger: $app->get(LoggerInterface::class),
			admission: new LocalCategoryAdmission(tooiVocabulary: $tooi)
		);
	}

	/**
	 * No value, or a blank one, resolves to no category.
	 *
	 * @return void
	 */
	public function testNoValueResolvesToNoCategory(): void {
		$registry = $this->registry();

		$this->assertNull(actual: $registry->resolveForDocument(null));
		$this->assertNull(actual: $registry->resolveForDocument('   '));
	}

	/**
	 * A sitemap file name gives its category code; any other name gives none.
	 *
	 * @return void
	 */
	public function testCodeOfReadsTheCodeBetweenPrefixAndSuffix(): void {
		$this->assertSame(expected: 'c-3baed2d1', actual: WooCategoryRegistry::codeOf('sitemapindex-diwoo-c-3baed2d1.xml'));
		$this->assertSame(expected: 'a', actual: WooCategoryRegistry::codeOf('sitemapindex-diwoo-a.xml'));
		$this->assertNull(actual: WooCategoryRegistry::codeOf('sitemapindex-diwoo-C-UPPER.xml'));
		$this->assertNull(actual: WooCategoryRegistry::codeOf('sitemapindex-diwoo-c-1.json'));
		$this->assertNull(actual: WooCategoryRegistry::codeOf('sitemap-c-1.xml'));
		$this->assertNull(actual: WooCategoryRegistry::codeOf('sitemapindex-diwoo-.xml'));
	}
}
