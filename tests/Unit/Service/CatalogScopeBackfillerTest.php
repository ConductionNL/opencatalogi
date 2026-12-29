<?php

/**
 * Unit tests for CatalogScopeBackfiller.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenCatalogi\Service\CatalogScopeBackfill;
use OCA\OpenCatalogi\Service\CatalogScopeBackfiller;
use OCA\OpenCatalogi\Service\CatalogScopeLookups;
use OCA\OpenCatalogi\Service\CatalogScopeSlugResolver;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The backfiller fills an empty scope with the publication register and schema, and
 * leaves everything alone when OpenRegister or its settings are missing.
 */
#[CoversClass(CatalogScopeBackfiller::class)]
#[UsesClass(CatalogScopeBackfill::class)]
#[UsesClass(CatalogScopeLookups::class)]
#[UsesClass(CatalogScopeSlugResolver::class)]
class CatalogScopeBackfillerTest extends TestCase {

	/**
	 * The app config the config double reads and writes.
	 *
	 * @var array<string, string>
	 */
	private array $store = [];

	/**
	 * The objects the object service double was asked to save.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * Build a backfiller over doubles.
	 *
	 * @param bool                       $installed Whether OpenRegister is installed.
	 * @param array<int, array>          $catalogs  The stored catalogues.
	 * @param array<string, string>|null $settings  Config overrides, or null for a configured app.
	 *
	 * @return CatalogScopeBackfiller
	 */
	private function backfiller(bool $installed, array $catalogs, ?array $settings = null): CatalogScopeBackfiller {
		$this->store = ($settings ?? [
			'publication_register' => '23',
			'publication_schema' => '126',
			'catalog_register' => '23',
			'catalog_schema' => '127',
		]);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->store[$key] ?? $default)
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->store[$key] = $value;
				return true;
			}
		);

		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn($installed === true ? ['openregister'] : []);

		$objects = new class ($catalogs, $this) {
			public function __construct(private array $catalogs, private CatalogScopeBackfillerTest $test) {
			}

			public function searchObjects(array $query, bool $_rbac, bool $_multitenancy): array {
				return $this->catalogs;
			}

			public function saveObject(object $options, array $object, bool $_rbac, bool $_multitenancy): void {
				$this->test->record(object: $object);
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($objects);

		return new CatalogScopeBackfiller(
			config: $config,
			appName: 'opencatalogi',
			appManager: $apps,
			container: $container,
			registerMapper: static fn () => null,
			schemaMapper: static fn () => null,
		);
	}//end backfiller()

	/**
	 * Called by the object service double.
	 *
	 * @param array<string, mixed> $object The saved object.
	 *
	 * @return void
	 */
	public function record(array $object): void {
		$this->saved[] = $object;
	}//end record()

	/**
	 * A catalogue without a scope receives the publication register and schema.
	 *
	 * @return void
	 */
	public function testEmptyScopeIsFilledWithThePublicationRegisterAndSchema(): void {
		$catalog = ['@self' => ['id' => 'c1'], 'slug' => 'main', 'registers' => [], 'schemas' => []];
		$this->backfiller(installed: true, catalogs: [$catalog])->run();

		$this->assertCount(expectedCount: 1, haystack: $this->saved);
		$this->assertSame(expected: ['23'], actual: $this->saved[0]['registers']);
		$this->assertSame(expected: ['126'], actual: $this->saved[0]['schemas']);
		$this->assertSame(expected: '[]', actual: $this->store[SettingsServiceInterface::CATALOG_SCOPE_PENDING_KEY]);
	}//end testEmptyScopeIsFilledWithThePublicationRegisterAndSchema()

	/**
	 * A catalogue with a scope of its own is never touched.
	 *
	 * @return void
	 */
	public function testCatalogueWithAScopeIsLeftAlone(): void {
		$catalog = ['@self' => ['id' => 'c1'], 'slug' => 'main', 'registers' => [5], 'schemas' => [6]];
		$this->backfiller(installed: true, catalogs: [$catalog])->run();

		$this->assertSame(expected: [], actual: $this->saved);
	}//end testCatalogueWithAScopeIsLeftAlone()

	/**
	 * Without OpenRegister nothing is read, saved or recorded.
	 *
	 * @return void
	 */
	public function testNothingHappensWithoutOpenRegister(): void {
		$catalog = ['@self' => ['id' => 'c1'], 'slug' => 'main', 'registers' => [], 'schemas' => []];
		$this->backfiller(installed: false, catalogs: [$catalog])->run();

		$this->assertSame(expected: [], actual: $this->saved);
		$this->assertArrayNotHasKey(key: SettingsServiceInterface::CATALOG_SCOPE_PENDING_KEY, array: $this->store);
	}//end testNothingHappensWithoutOpenRegister()

	/**
	 * Without the publication settings the run is skipped.
	 *
	 * @return void
	 */
	public function testNothingHappensWhenTheAppIsNotConfigured(): void {
		$catalog = ['@self' => ['id' => 'c1'], 'slug' => 'main', 'registers' => [], 'schemas' => []];
		$this->backfiller(installed: true, catalogs: [$catalog], settings: [])->run();

		$this->assertSame(expected: [], actual: $this->saved);
	}//end testNothingHappensWhenTheAppIsNotConfigured()

	/**
	 * A slug that cannot be resolved stays pending for a later register event.
	 *
	 * @return void
	 */
	public function testUnresolvedSlugStaysPending(): void {
		$catalog = ['@self' => ['id' => 'c1'], 'slug' => 'main', 'registers' => ['stackiq'], 'schemas' => ['module']];
		$this->backfiller(installed: true, catalogs: [$catalog])->run();

		$this->assertSame(expected: '["stackiq"]', actual: $this->store[SettingsServiceInterface::CATALOG_SCOPE_PENDING_KEY]);
	}//end testUnresolvedSlugStaysPending()
}//end class
