<?php

/**
 * Unit tests for the type-level Woo category default (woo-category-mapping-intake):
 * a publication with no category of its own falls back to the active mapping row
 * for its schema, its own category always wins, and a row naming no value-list
 * member is never emitted. Also pins the seeded mapping rows.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\InstanceSettings;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use OCA\OpenCatalogi\Service\SitemapService;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenCatalogi\Tests\Unit\Service\Support\FileFactsByExtension;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/Support/FileFactsByExtension.php';

/**
 * Tests for the per-type category fallback of the DiWoo document mapping.
 *
 * @covers \OCA\OpenCatalogi\Service\SitemapDocumentMapper
 * @uses \OCA\OpenCatalogi\Service\SitemapService
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\InstanceSettings
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 * @uses \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry
 * @uses \OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission
 * @uses \OCA\OpenCatalogi\Service\WooCategory
 * @uses \OCA\OpenCatalogi\Service\FileFacts
 * @uses \OCA\OpenCatalogi\Service\SitemapDocumentFields
 * @uses \OCA\OpenCatalogi\Service\DiwooXsdValidator
 * @uses \OCA\OpenCatalogi\Service\Publication\PublisherIdentity
 * @uses \OCA\OpenCatalogi\Service\SitemapClassificationElements
 * @uses \OCA\OpenCatalogi\Service\SitemapOrganisationElements
 */
class SitemapCategoryMappingTest extends TestCase {

	/**
	 * The TOOI base of the kern thesaurus.
	 *
	 * @var string
	 */
	private const KERN = 'https://identifier.overheid.nl/tooi/def/thes/kern/';

	/**
	 * The mapping queries the object service received.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $queries = [];

	/**
	 * Map one publication's file through the service, with the given mapping rows in OpenRegister.
	 *
	 * @param array<string, mixed>             $publication The publication.
	 * @param array<int, array<string, mixed>> $rows        The mapping rows the query answers.
	 * @param \OCA\OpenCatalogi\Service\TooiVocabularyService|null $tooi The mapper's value lists; the recorded ones by default.
	 *
	 * @return array{document: array<string, mixed>, violations: array<int, array<string, string>>}
	 */
	private function map(array $publication, array $rows, ?\OCA\OpenCatalogi\Service\TooiVocabularyService $tooi = null): array {
		$objects = new class($rows, $this->queries) {
			/**
			 * @param array<int, array<string, mixed>> $rows    The rows.
			 * @param array<int, array<string, mixed>> $queries Collects the queries.
			 */
			public function __construct(private array $rows, private array &$queries) {
			}

			/**
			 * @param array<string, mixed> $query The query.
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
				$this->queries[] = $query;
				return ['results' => $this->rows];
			}
		};
		$schemas = new class {
			/**
			 * @param string $id The schema id.
			 * @return object
			 */
			public function find(string $id): object {
				return new class($id === '7' ? 'publication' : 'other') {
					/** @param string $slug The slug. */
					public function __construct(private string $slug) {
					}

					/** @return string */
					public function getSlug(): string {
						return $this->slug;
					}
				};
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => ($id === 'OCA\OpenRegister\Db\SchemaMapper' ? $schemas : $objects)
		);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(['openregister']);
		$settings = $this->createMock(SettingsService::class);
		$lookup = new OpenRegisterLookup($container, $apps);
		$categories = new WooCategoryRegistry(
			tooiVocabulary: \Unit\Support\RecordedTooiRegister::service(),
			settingsService: $settings,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			admission: new LocalCategoryAdmission(tooiVocabulary: \Unit\Support\RecordedTooiRegister::service())
		);
		$service = new SitemapService(
			$lookup,
			$settings,
			new InstanceSettings($this->createMock(IURLGenerator::class), $this->createMock(IAppConfig::class)),
			new SitemapDocumentMapper(
				($tooi ?? \Unit\Support\RecordedTooiRegister::service()),
				$categories,
				$lookup,
				FileFactsByExtension::make($this)
			),
			$this->createMock(PublicationQueryService::class),
			$categories
		);

		$method = new \ReflectionMethod(SitemapService::class, 'mapDiwooDocument');
		$violations = [];
		$document = $method->invokeArgs($service, [$publication, ['downloadUrl' => 'https://example.org/d/1', 'title' => 'Besluit.pdf', 'extension' => 'pdf', 'size' => 1024, 'mimeType' => 'application/pdf'], &$violations]);

		return ['document' => $document, 'violations' => $violations];
	}

	/**
	 * A publication of schema 7 (`publication`) with the given extra fields.
	 *
	 * @param array<string, mixed> $fields The fields.
	 *
	 * @return array<string, mixed>
	 */
	private static function publication(array $fields = []): array {
		return array_merge(['title' => 'Raadsbesluit', '@self' => ['id' => 'pub-1', 'schema' => 7, 'register' => 3, 'published' => '2026-01-01T00:00:00+00:00']], $fields);
	}

	/**
	 * A mapping row.
	 *
	 * @param array<string, mixed> $fields Overrides.
	 *
	 * @return array<string, mixed>
	 */
	private static function row(array $fields = []): array {
		return array_merge(['app' => 'opencatalogi', 'objectType' => 'publication', 'informatiecategorie' => self::KERN . 'c_db4862c3', 'informatiecategorieLabel' => 'Vergaderstukken decentrale overheden', 'active' => true], $fields);
	}

	/**
	 * The emitted informatiecategorie, or null when the axis is omitted.
	 *
	 * @param array<string, mixed> $document The mapped document.
	 *
	 * @return array<string, string>|null
	 */
	private static function category(array $document): ?array {
		$json = (string)json_encode($document);
		if (preg_match('/"diwoo:informatiecategorie":(\{[^}]*\})/', $json, $match) !== 1) {
			return null;
		}

		return json_decode($match[1], true);
	}

	/**
	 * Whether the informatiecategorie axis was reported unresolved.
	 *
	 * @param array<int, array<string, string>> $violations The violations.
	 *
	 * @return bool
	 */
	private static function categoryReported(array $violations): bool {
		return in_array('informatiecategorie', array_column($violations, 'axis'), true);
	}

	/**
	 * No category of its own and an active mapping for its schema: the mapping's category is emitted (3.1).
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-publication-with-no-declared-category-falls-back-to-the-type-level-default
	 *
	 * @return void
	 */
	public function testAPublicationWithoutACategoryFallsBackToTheMapping(): void {
		$result = $this->map(self::publication(), [self::row()]);

		$this->assertSame(['#text' => 'Vergaderstukken decentrale overheden', '@resource' => self::KERN . 'c_db4862c3'], self::category($result['document']));
		$this->assertFalse(self::categoryReported($result['violations']));
		$this->assertSame(
			['@self' => ['register' => 'publication', 'schema' => 'wooCategoryMapping'], 'app' => 'opencatalogi', 'objectType' => 'publication', '_limit' => 10],
			$this->queries[0]
		);
	}

	/**
	 * No category and no mapping, or only another app's, an inactive or another type's row: the axis stays unresolved (3.2).
	 *
	 * @return void
	 */
	public function testWithoutAMatchingActiveMappingTheAxisIsReported(): void {
		foreach ([[], [self::row(['app' => 'decidesk'])], [self::row(['active' => false])], [self::row(['objectType' => 'other'])]] as $rows) {
			$result = $this->map(self::publication(), $rows);
			$this->assertNull(self::category($result['document']));
			$this->assertTrue(self::categoryReported($result['violations']));
		}
	}

	/**
	 * REQ-WVC-001: when the mapper cannot read the vocabulary register, the mapping's category and the handling type are omitted and reported.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testAnUnreadableRegisterOmitsTheMappedCategoryAndTheHandling(): void {
		$result = $this->map(
			publication: self::publication(fields: ['soortHandeling' => 'vaststelling']),
			rows: [self::row()],
			tooi: \Unit\Support\RecordedTooiRegister::unreadableService()
		);

		$this->assertNull(actual: self::category(document: $result['document']));
		$this->assertTrue(condition: self::categoryReported(violations: $result['violations']));
		$this->assertStringNotContainsString(needle: 'diwoo:soortHandeling', haystack: (string)json_encode($result['document']));

		// With the register read, the same publication carries both.
		$readable = $this->map(publication: self::publication(fields: ['soortHandeling' => 'vaststelling']), rows: [self::row()]);
		$this->assertNotNull(actual: self::category(document: $readable['document']));
		$this->assertStringContainsString(needle: 'diwoo:soortHandeling', haystack: (string)json_encode($readable['document']));
	}

	/**
	 * A publication's own category wins and the mapping is not consulted (3.3).
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-a-publications-own-category-still-wins-over-the-type-level-default
	 *
	 * @return void
	 */
	public function testAPublicationsOwnCategoryWins(): void {
		$result = $this->map(self::publication(['category' => 'infocat014']), [self::row()]);

		$this->assertSame(self::KERN . 'c_3baef532', self::category($result['document'])['@resource']);
		$this->assertSame([], $this->queries);
	}

	/**
	 * A category of the value list is emitted as its official TOOI URI with its canonical label.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-mapped-category-emits-the-official-tooi-uri
	 *
	 * @return void
	 */
	public function testAMappedCategoryEmitsTheOfficialTooiUriAndLabel(): void {
		$result = $this->map(self::publication(['category' => 'infocat014']), []);

		$this->assertSame(['#text' => 'Woo-verzoeken en -besluiten', '@resource' => self::KERN . 'c_3baef532'], self::category($result['document']));
		$this->assertFalse(self::categoryReported($result['violations']));
	}

	/**
	 * A category value the value list does not know, with no mapping row, is omitted and reported, never written out.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-unresolved-category-is-not-leaked-as-a-literal
	 *
	 * @return void
	 */
	public function testAnUnresolvedCategoryIsNotLeakedAsALiteral(): void {
		$result = $this->map(self::publication(['category' => 'parkeerbeleid']), []);

		$this->assertNull(self::category($result['document']));
		$this->assertStringNotContainsString('parkeerbeleid', (string)json_encode($result['document']));
		$this->assertTrue(self::categoryReported($result['violations']));
	}

	/**
	 * A mapping row whose category is no value-list member is never emitted (3.4, WOO-CAT-002).
	 *
	 * @return void
	 */
	public function testAMappingOutsideTheValueListIsNeverUsed(): void {
		$result = $this->map(self::publication(), [self::row(['informatiecategorie' => self::KERN . 'c_PLACEHOLDER_x'])]);

		$this->assertNull(self::category($result['document']));
		$this->assertTrue(self::categoryReported($result['violations']));
	}

	/**
	 * The seeded rows resolve to value-list members with their exact labels, carry no placeholder,
	 * and are unique per (app, objectType) (4.1, 4.2).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-category-mapping/spec.md
	 */
	public function testTheSeededRowsResolveAndAreUnique(): void {
		$fragment = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/woo-category-mapping-intake.json'), true);
		$rows = $fragment['components']['objects'];
		$members = [];
		foreach ((\Unit\Support\RecordedTooiRegister::service())->informatiecategorieList() as $member) {
			$members[$member['uri']] = $member['label'];
		}

		$this->assertCount(8, $rows);
		$keys = [];
		foreach ($rows as $row) {
			$this->assertSame('wooCategoryMapping', $row['@self']['schema']);
			$this->assertStringNotContainsString('PLACEHOLDER', $row['informatiecategorie']);
			$this->assertArrayHasKey($row['informatiecategorie'], $members, $row['objectType']);
			$this->assertSame($members[$row['informatiecategorie']], $row['informatiecategorieLabel'], $row['objectType']);
			$this->assertMatchesRegularExpression('#' . $fragment['components']['schemas']['wooCategoryMapping']['properties']['informatiecategorie']['pattern'] . '#', $row['informatiecategorie']);
			$keys[] = $row['app'] . '|' . $row['objectType'];
		}

		$this->assertSame($keys, array_values(array_unique($keys)));
	}

	/**
	 * The mapping schema holds public configuration only: no property that could carry a secret.
	 *
	 * @return void
	 */
	public function testTheMappingSchemaHasNoCredentialShapedProperty(): void {
		$fragment = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/woo-category-mapping-intake.json'), true);
		$properties = array_keys($fragment['components']['schemas']['wooCategoryMapping']['properties']);

		$this->assertSame(['app', 'objectType', 'informatiecategorie', 'informatiecategorieLabel', 'active', 'notes'], $properties);
		foreach ($properties as $name) {
			$this->assertDoesNotMatchRegularExpression('/secret|token|password|passwd|credential|apikey|api_key|connection/i', $name);
		}
	}

	/**
	 * A row for an object type whose schema is not installed yet is plain data: the schema constrains
	 * the type to a string only, so importing the row cannot fail on the missing schema.
	 *
	 * @return void
	 */
	public function testARowForAnUninstalledSchemaIsInertDataTheImportAccepts(): void {
		$fragment = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/woo-category-mapping-intake.json'), true);
		$schema = $fragment['components']['schemas']['wooCategoryMapping'];
		$type = $schema['properties']['objectType'];

		$this->assertSame('string', $type['type']);
		$this->assertArrayNotHasKey('enum', $type);
		$this->assertArrayNotHasKey('$ref', $type);

		$row = self::row(['objectType' => 'motion']);
		foreach ($schema['required'] as $required) {
			$this->assertArrayHasKey($required, $row);
		}

		$result = $this->map(self::publication(), [$row]);
		$this->assertNull(self::category($result['document']), 'the unmatched row supplies nothing');
	}
}
