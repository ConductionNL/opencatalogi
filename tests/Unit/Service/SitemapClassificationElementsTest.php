<?php

/**
 * Unit tests for the informatiecategorie and documenthandeling elements of a DiWoo document.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapClassificationElements;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\Woo\LocalCategoryAdmission;
use OCA\OpenCatalogi\Service\Woo\WooCategoryRegistry;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for {@see SitemapClassificationElements}.
 *
 * @covers \OCA\OpenCatalogi\Service\SitemapClassificationElements
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 * @uses \OCA\OpenCatalogi\Service\Woo\WooCategoryRegistry
 * @uses \OCA\OpenCatalogi\Service\Woo\LocalCategoryAdmission
 * @uses \OCA\OpenCatalogi\Service\WooCategory
 */
class SitemapClassificationElementsTest extends TestCase {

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
	 * The elements builder with the given mapping rows in OpenRegister.
	 *
	 * @param array<int, mixed>          $rows The rows the mapping query answers.
	 * @param TooiVocabularyService|null $tooi The value lists; the recorded ones by default.
	 *
	 * @return SitemapClassificationElements
	 */
	private function elements(array $rows = [], ?TooiVocabularyService $tooi = null): SitemapClassificationElements {
		$objects = new class($rows, $this->queries) {
			/**
			 * @param array<int, mixed>                $rows    The rows.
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
				return new class {
					/** @return string */
					public function getSlug(): string {
						return 'publication';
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
		$recorded = \Unit\Support\RecordedTooiRegister::service();
		$categories = new WooCategoryRegistry(
			tooiVocabulary: $recorded,
			settingsService: $this->createMock(SettingsService::class),
			logger: $this->createMock(LoggerInterface::class),
			admission: new LocalCategoryAdmission(tooiVocabulary: $recorded)
		);

		return new SitemapClassificationElements(
			tooiVocabulary: ($tooi ?? $recorded),
			categories: $categories,
			openRegister: new OpenRegisterLookup($container, $apps)
		);
	}

	/**
	 * The member a category element names.
	 *
	 * @param array|null $element The classificatiecollectie element.
	 *
	 * @return string|null The member's uri.
	 */
	private static function categoryUri(?array $element): ?string {
		return ($element['diwoo:informatiecategorieen']['diwoo:informatiecategorie']['@resource'] ?? null);
	}

	/**
	 * A mapping row.
	 *
	 * @param array<string, mixed> $fields Overrides.
	 *
	 * @return array<string, mixed>
	 */
	private static function row(array $fields = []): array {
		return array_merge(['app' => 'opencatalogi', 'objectType' => 'publication', 'informatiecategorie' => self::KERN . 'c_db4862c3', 'active' => true], $fields);
	}

	/**
	 * The publication's own category resolves to a value-list member; one that names none gives no element.
	 *
	 * @return void
	 */
	public function testTheDeclaredCategoryResolvesOrIsOmitted(): void {
		$elements = $this->elements();

		$this->assertStringStartsWith(self::KERN, (string)self::categoryUri($elements->category(publication: ['category' => 'infocat014'])));
		$this->assertNull($elements->category(publication: ['category' => 'no such category']));
		$this->assertSame([], $this->queries, 'a declared category needs no type default');
	}

	/**
	 * Without a category of its own, the active mapping row of the schema gives it, read once per schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	public function testTheTypeDefaultIsReadOncePerSchema(): void {
		$elements = $this->elements([self::row(['active' => false]), new \ArrayObject(), self::row()]);
		$publication = ['@self' => ['schema' => 7]];

		$this->assertSame(self::KERN . 'c_db4862c3', self::categoryUri($elements->category(publication: $publication)));
		$this->assertSame(self::KERN . 'c_db4862c3', self::categoryUri($elements->category(publication: $publication)));
		$this->assertCount(1, $this->queries);
		$this->assertSame('publication', $this->queries[0]['objectType']);
		$this->assertNull($elements->category(publication: ['@self' => ['schema' => '']]), 'no schema, no default');
	}

	/**
	 * A row for another app or slug, or a row naming no member, gives no default.
	 *
	 * @return void
	 */
	public function testARowThatDoesNotMatchGivesNoDefault(): void {
		$publication = ['@self' => ['schema' => '7']];

		$this->assertNull($this->elements([self::row(['app' => 'other'])])->category(publication: $publication));
		$this->assertNull($this->elements([self::row(['objectType' => 'other'])])->category(publication: $publication));
		$this->assertNull($this->elements([self::row(['informatiecategorie' => 'nothing'])])->category(publication: $publication));
	}

	/**
	 * The handling type resolves to its member with the moment it was made public.
	 *
	 * @return void
	 */
	public function testTheHandlingElementCarriesItsMoment(): void {
		$element = $this->elements()->handling(publication: ['soortHandeling' => 'vaststelling'], handlingTime: '2026-01-01T00:00:00+00:00');

		$this->assertSame('2026-01-01T00:00:00+00:00', $element['diwoo:documenthandeling']['diwoo:atTime']);
		$this->assertArrayHasKey('@resource', $element['diwoo:documenthandeling']['diwoo:soortHandeling']);
		$this->assertNull($this->elements()->handling(publication: ['soortHandeling' => 'no such handling'], handlingTime: ''));
	}

	/**
	 * An unreadable vocabulary register resolves nothing: the axes are omitted, never guessed.
	 *
	 * @return void
	 */
	public function testAnUnreadableVocabularyResolvesNothing(): void {
		$tooi = $this->createMock(TooiVocabularyService::class);
		$tooi->method('resolveSoortHandeling')->willThrowException(new \RuntimeException('register unreadable'));
		$tooi->method('resolveInformatiecategorie')->willThrowException(new \RuntimeException('register unreadable'));
		$elements = $this->elements([self::row()], $tooi);

		$this->assertNull($elements->handling(publication: ['soortHandeling' => 'vaststelling'], handlingTime: ''));
		$this->assertNull($elements->category(publication: ['@self' => ['schema' => 7]]));
	}
}
