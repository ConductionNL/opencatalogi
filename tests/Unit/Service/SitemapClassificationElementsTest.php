<?php

/**
 * Unit tests for the type-level category default and the documenthandeling element of a DiWoo document.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SitemapClassificationElements;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests for {@see SitemapClassificationElements}.
 *
 * @covers \OCA\OpenCatalogi\Service\SitemapClassificationElements
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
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
			 * @param array<string, mixed> $query         The query.
			 * @param bool                 $_rbac         Whether RBAC applies.
			 * @param bool                 $_multitenancy Whether multitenancy applies.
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
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: static function (string $id) use ($schemas, $objects): object {
				if ($id === 'OCA\OpenRegister\Db\SchemaMapper') {
					return $schemas;
				}

				return $objects;
			}
		);
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(value: ['openregister']);
		return new SitemapClassificationElements(
			tooiVocabulary: ($tooi ?? \Unit\Support\RecordedTooiRegister::service()),
			openRegister: new OpenRegisterLookup(container: $container, appManager: $apps)
		);
	}

	/**
	 * A mapping row.
	 *
	 * @param array<string, mixed> $fields Overrides.
	 *
	 * @return array<string, mixed>
	 */
	private static function row(array $fields = []): array {
		$row = [
			'app' => 'opencatalogi',
			'objectType' => 'publication',
			'informatiecategorie' => self::KERN . 'c_db4862c3',
			'active' => true,
		];

		return array_merge($row, $fields);
	}

	/**
	 * The active mapping row of the publication's schema gives its default, read once per schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	public function testTheTypeDefaultIsReadOncePerSchema(): void {
		$elements = $this->elements(rows: [self::row(fields: ['active' => false]), new \ArrayObject(), self::row()]);
		$publication = ['@self' => ['schema' => 7]];

		$this->assertSame(expected: self::KERN . 'c_db4862c3', actual: $elements->typeDefault(publication: $publication)['uri'] ?? null);
		$this->assertSame(expected: self::KERN . 'c_db4862c3', actual: $elements->typeDefault(publication: $publication)['uri'] ?? null);
		$this->assertCount(expectedCount: 1, haystack: $this->queries);
		$this->assertSame(expected: 'publication', actual: $this->queries[0]['objectType']);
		$this->assertNull(actual: $elements->typeDefault(publication: ['@self' => ['schema' => '']]), message: 'no schema, no default');
	}

	/**
	 * A row for another app or slug, or a row naming no member, gives no default.
	 *
	 * @return void
	 */
	public function testARowThatDoesNotMatchGivesNoDefault(): void {
		$publication = ['@self' => ['schema' => '7']];

		$this->assertNull(actual: $this->elements(rows: [self::row(fields: ['app' => 'other'])])->typeDefault(publication: $publication));
		$this->assertNull(actual: $this->elements(rows: [self::row(fields: ['objectType' => 'other'])])->typeDefault(publication: $publication));
		$this->assertNull(actual: $this->elements(rows: [self::row(fields: ['informatiecategorie' => 'nothing'])])->typeDefault(publication: $publication));
	}

	/**
	 * The handling type resolves to its member with the moment it was made public.
	 *
	 * @return void
	 */
	public function testTheHandlingElementCarriesItsMoment(): void {
		$element = $this->elements()->handling(publication: ['soortHandeling' => 'vaststelling'], handlingTime: '2026-01-01T00:00:00+00:00');

		$this->assertSame(expected: '2026-01-01T00:00:00+00:00', actual: $element['diwoo:documenthandeling']['diwoo:atTime']);
		$this->assertArrayHasKey(key: '@resource', array: $element['diwoo:documenthandeling']['diwoo:soortHandeling']);
		$this->assertNull(actual: $this->elements()->handling(publication: ['soortHandeling' => 'no such handling'], handlingTime: ''));
	}

	/**
	 * An unreadable vocabulary register resolves nothing: the axes are omitted, never guessed.
	 *
	 * @return void
	 */
	public function testAnUnreadableVocabularyResolvesNothing(): void {
		$tooi = $this->createMock(originalClassName: TooiVocabularyService::class);
		$tooi->method('resolveSoortHandeling')->willThrowException(exception: new \RuntimeException('register unreadable'));
		$tooi->method('resolveInformatiecategorie')->willThrowException(exception: new \RuntimeException('register unreadable'));
		$elements = $this->elements(rows: [self::row()], tooi: $tooi);

		$this->assertNull(actual: $elements->handling(publication: ['soortHandeling' => 'vaststelling'], handlingTime: ''));
		$this->assertNull(actual: $elements->typeDefault(publication: ['@self' => ['schema' => 7]]));
	}

	/**
	 * Without OpenRegister's schemas the type default cannot be read, so there is none.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterThereIsNoTypeDefault(): void {
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('getInstalledApps')->willReturn(value: []);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$elements = new SitemapClassificationElements(
			tooiVocabulary: \Unit\Support\RecordedTooiRegister::service(),
			openRegister: new OpenRegisterLookup(container: $container, appManager: $apps)
		);

		$this->assertNull(actual: $elements->typeDefault(publication: ['@self' => ['schema' => 7]]));
	}
}
