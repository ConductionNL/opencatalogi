<?php

/**
 * The catalogue lookup behind a harvest feed's target: the refusals and the lenient readings.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Harvest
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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Harvest;

use OCA\OpenCatalogi\Service\Harvest\HarvestFeedCatalogues;
use OCA\OpenCatalogi\Service\Harvest\HarvestFeedRefused;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for HarvestFeedCatalogues.
 */
class HarvestFeedCataloguesTest extends TestCase {

	/**
	 * The catalogue lookup over these search results (or a throwing search) and register mapper.
	 *
	 * @param array<int, mixed>|null $results The catalogues the search answers; null makes the search throw.
	 * @param object|null            $mapper  The register mapper; null makes it unavailable.
	 * @param bool                   $configured Whether the catalogue register and schema are configured.
	 *
	 * @return HarvestFeedCatalogues
	 */
	private function catalogues(?array $results, ?object $mapper=null, bool $configured=true): HarvestFeedCatalogues {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => ($configured === true ? ['catalog_register' => '1', 'catalog_schema' => '2'][$key] ?? $default : $default)
		);

		$objects = new class($results) {
			/**
			 * Constructor.
			 *
			 * @param array<int, mixed>|null $results The results, or null to throw.
			 */
			public function __construct(private ?array $results) {
			}

			/**
			 * The catalogue search.
			 *
			 * @param array<string, mixed> $query         The query.
			 * @param bool                 $_rbac         RBAC.
			 * @param bool                 $_multitenancy Multitenancy.
			 *
			 * @return array{results: array<int, mixed>}
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac=true, bool $_multitenancy=true): array {
				if ($this->results === null) {
					throw new RuntimeException('database gone');
				}

				return ['results' => $this->results];
			}
		};

		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('installedObjectService')->willReturn($objects);
		$lookup->method('installedService')->willReturnCallback(
			static function (string $serviceId, string $unavailable) use ($mapper): object {
				if ($mapper === null) {
					throw new RuntimeException($unavailable);
				}

				return $mapper;
			}
		);

		return new HarvestFeedCatalogues(config: $config, openRegister: $lookup);
	}//end catalogues()

	/**
	 * The refusal a call throws.
	 *
	 * @param callable $call The call.
	 *
	 * @return HarvestFeedRefused
	 */
	private function refusal(callable $call): HarvestFeedRefused {
		try {
			$call();
		} catch (HarvestFeedRefused $refused) {
			return $refused;
		}

		$this->fail('Expected a HarvestFeedRefused.');
	}//end refusal()

	/**
	 * Without a configured catalogue register and schema the lookup answers 503.
	 *
	 * @return void
	 */
	public function testUnconfiguredCataloguesAnswer503(): void {
		$refused = $this->refusal(fn () => $this->catalogues(results: [], configured: false)->target(catalogId: 'c1', schemaId: 5));

		$this->assertSame(503, $refused->status);
		$this->assertSame('The catalogue register and schema are not configured.', $refused->getMessage());
	}

	/**
	 * A catalogue search that throws answers 503 with the reason.
	 *
	 * @return void
	 */
	public function testAFailingCatalogueSearchAnswers503(): void {
		$refused = $this->refusal(fn () => $this->catalogues(results: null)->target(catalogId: 'c1', schemaId: 5));

		$this->assertSame(503, $refused->status);
		$this->assertSame('The catalogues could not be read: database gone', $refused->getMessage());
	}

	/**
	 * Entities are serialised, non-arrays skipped, and JSON id lists read; an untitled catalogue is named by its id.
	 *
	 * @return void
	 */
	public function testAnUntitledCatalogueIsNamedByItsIdInTheSchemaRefusal(): void {
		$entity = new class {
			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'c1', 'schemas' => '[5, "6"]', 'registers' => '[7]'];
			}
		};

		$refused = $this->refusal(fn () => $this->catalogues(results: ['not-a-catalogue', $entity])->target(catalogId: 'c1', schemaId: 9));

		$this->assertSame(422, $refused->status);
		$this->assertSame('targetSchema', $refused->field);
		$this->assertSame('Schema 9 is not one of the schemas of catalogue c1.', $refused->getMessage());
	}

	/**
	 * A JSON-encoded schema list is read, and a register list that is no list counts as none.
	 *
	 * @return void
	 */
	public function testAnUnreadableRegisterListHoldsNoSchema(): void {
		$refused = $this->refusal(fn () => $this->catalogues(results: [['id' => 'c1', 'title' => 'Wijk', 'schemas' => '[5]', 'registers' => 42]])->target(catalogId: 'c1', schemaId: 5));

		$this->assertSame(422, $refused->status);
		$this->assertSame('No register of catalogue c1 holds schema 5.', $refused->getMessage());
	}

	/**
	 * A register whose schemas cannot be read holds none; the next register that holds the schema wins.
	 *
	 * @return void
	 */
	public function testAnUnreadableRegisterIsSkipped(): void {
		$register = new class {
			/**
			 * @return array<int, int>
			 */
			public function getSchemas(): array {
				return [5];
			}
		};
		$mapper = new class($register) {
			/**
			 * @param object $register The readable register.
			 */
			public function __construct(private object $register) {
			}

			/**
			 * @param int $id The register id.
			 *
			 * @return object
			 */
			public function find(int $id): object {
				if ($id === 3) {
					throw new RuntimeException('register 3 is gone');
				}

				return $this->register;
			}
		};

		$target = $this->catalogues(results: [['id' => 'c1', 'schemas' => [5], 'registers' => [3, 4]]], mapper: $mapper)->target(catalogId: 'c1', schemaId: 5);

		$this->assertSame(['targetRegister' => '4', 'targetSchema' => '5'], $target);
	}
}//end class
