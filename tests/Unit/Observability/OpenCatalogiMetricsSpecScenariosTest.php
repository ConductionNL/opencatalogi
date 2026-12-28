<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Observability;

use OCA\OpenCatalogi\Observability\OpenCatalogiMetricsProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Pins the domain-metric scenarios of the prometheus-metrics spec to the provider's samples.
 *
 * @spec openspec/specs/prometheus-metrics/spec.md
 */
class OpenCatalogiMetricsSpecScenariosTest extends TestCase {

	/**
	 * Build a provider over fake OpenRegister services holding the given objects.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $objectsBySchemaTitle Objects by schema title.
	 *
	 * @return OpenCatalogiMetricsProvider The provider.
	 */
	private function providerHolding(array $objectsBySchemaTitle): OpenCatalogiMetricsProvider {
		$schemas = [];
		$byPair = [];
		$id = 10;
		foreach ($objectsBySchemaTitle as $title => $objects) {
			$id++;
			$schemas[] = ['id' => $id, 'title' => $title];
			$byPair['1:' . $id] = $objects;
		}

		$services = [
			'OCA\OpenRegister\Db\SchemaMapper'       => new class($schemas) {
				public function __construct(private array $rows) {
				}

				public function findAll(): array {
					return $this->rows;
				}
			},
			'OCA\OpenRegister\Db\RegisterMapper'     => new class(array_column($schemas, 'id')) {
				public function __construct(private array $ids) {
				}

				public function findAll(): array {
					return [['id' => 1, 'schemas' => $this->ids]];
				}
			},
			'OCA\OpenRegister\Service\ObjectService' => new class($byPair) {
				public function __construct(private array $byPair) {
				}

				public function searchObjects(array $query = [], bool $_rbac = true, bool $_multitenancy = true): array {
					return ($this->byPair[$query['@self']['register'] . ':' . $query['@self']['schema']] ?? []);
				}
			},
		];

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);

		return new OpenCatalogiMetricsProvider($container, $this->createMock(LoggerInterface::class));
	}//end providerHolding()

	/**
	 * The provider's samples keyed by metric name.
	 *
	 * @param OpenCatalogiMetricsProvider $provider The provider.
	 *
	 * @return array<string, array<int, array{labels: array<string, string>, value: int}>> Points by name.
	 */
	private function pointsByName(OpenCatalogiMetricsProvider $provider): array {
		$byName = [];
		foreach ($provider->metrics() as $sample) {
			$byName[$sample->name] = $sample->samples;
		}

		return $byName;
	}//end pointsByName()

	/**
	 * Publication counts split by status and catalog and add up to the total.
	 *
	 * @return void
	 */
	public function testPublicationCountsByStatusAndCatalog(): void {
		$publications = [];
		foreach ([['published', 'a', 20], ['draft', 'a', 10], ['published', 'b', 15], ['archived', 'c', 5]] as [$status, $catalog, $count]) {
			for ($i = 0; $i < $count; $i++) {
				$publications[] = ['status' => $status, 'catalog' => $catalog];
			}
		}

		$points = $this->pointsByName($this->providerHolding(['Publication' => $publications]))['publications_total'];

		$this->assertCount(4, $points);
		$this->assertSame(50, array_sum(array_column($points, 'value')));
		$this->assertSame(['status' => 'published', 'catalog' => 'b'], $points[2]['labels']);
		$this->assertSame(15, $points[2]['value']);
	}//end testPublicationCountsByStatusAndCatalog()

	/**
	 * Without publications the family has no points.
	 *
	 * @return void
	 */
	public function testNoPublicationsGivesNoPoints(): void {
		$points = $this->pointsByName($this->providerHolding([]))['publications_total'];

		$this->assertSame([], $points);
	}//end testNoPublicationsGivesNoPoints()

	/**
	 * The catalog total counts the objects of the catalog schemas only.
	 *
	 * @return void
	 */
	public function testCatalogCountIgnoresOtherSchemas(): void {
		$provider = $this->providerHolding(
			['Catalog' => array_fill(0, 5, ['title' => 'c']), 'Publication' => [['status' => 'x']]]
		);

		$this->assertSame([['labels' => [], 'value' => 5]], $this->pointsByName($provider)['catalogs_total']);
	}//end testCatalogCountIgnoresOtherSchemas()

	/**
	 * Listings are counted per status.
	 *
	 * @return void
	 */
	public function testListingCountsByStatus(): void {
		$listings = array_merge(
			array_fill(0, 60, ['status' => 'published']),
			array_fill(0, 30, ['status' => 'draft']),
			array_fill(0, 10, ['status' => 'archived'])
		);

		$points = $this->pointsByName($this->providerHolding(['Listing' => $listings]))['listings_total'];

		$this->assertSame(
			[
				['labels' => ['status' => 'published'], 'value' => 60],
				['labels' => ['status' => 'draft'], 'value' => 30],
				['labels' => ['status' => 'archived'], 'value' => 10],
			],
			$points
		);
	}//end testListingCountsByStatus()

	/**
	 * A listing stored without a status is counted under the status "unknown".
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md
	 *
	 * @return void
	 */
	public function testAListingWithoutAStatusIsCountedAsUnknown(): void {
		$listings = [['status' => 'published'], ['title' => 'no status'], ['status' => ''], ['status' => 'published']];

		$points = $this->pointsByName($this->providerHolding(['Listing' => $listings]))['listings_total'];

		$this->assertSame(
			[
				['labels' => ['status' => 'published'], 'value' => 2],
				['labels' => ['status' => 'unknown'], 'value' => 2],
			],
			$points
		);
	}//end testAListingWithoutAStatusIsCountedAsUnknown()

	/**
	 * Without listings the family shows one unlabelled zero.
	 *
	 * @return void
	 */
	public function testNoListingsShowsZeroWithoutLabel(): void {
		$points = $this->pointsByName($this->providerHolding([]))['listings_total'];

		$this->assertSame([['labels' => [], 'value' => 0]], $points);
	}//end testNoListingsShowsZeroWithoutLabel()

	/**
	 * Directory entries are counted, and show zero when none exist.
	 *
	 * @return void
	 */
	public function testDirectoryEntryCountAndNoFederation(): void {
		$with = $this->providerHolding(['Directory' => array_fill(0, 15, ['title' => 'd'])]);
		$this->assertSame([['labels' => [], 'value' => 15]], $this->pointsByName($with)['directory_entries_total']);

		$without = $this->pointsByName($this->providerHolding([]));
		$this->assertSame([['labels' => [], 'value' => 0]], $without['directory_entries_total']);
		$this->assertSame([['labels' => [], 'value' => 0]], $without['federation_reachable_total']);
		$this->assertSame([['labels' => [], 'value' => 0]], $without['federation_unreachable_total']);
	}//end testDirectoryEntryCountAndNoFederation()

	/**
	 * Twelve reachable and three failing listings split into the two gauges.
	 *
	 * @return void
	 */
	public function testFederationReachability(): void {
		$listings = array_merge(array_fill(0, 12, ['statusCode' => 200]), array_fill(0, 3, ['statusCode' => 503]));

		$byName = $this->pointsByName($this->providerHolding(['Listing' => $listings]));

		$this->assertSame([['labels' => [], 'value' => 12]], $byName['federation_reachable_total']);
		$this->assertSame([['labels' => [], 'value' => 3]], $byName['federation_unreachable_total']);
	}//end testFederationReachability()

	/**
	 * Metric names carry no app prefix (the renderer adds it) and counters end in _total.
	 *
	 * @return void
	 */
	public function testNamesAndCounterSuffixes(): void {
		foreach ($this->providerHolding([])->metrics() as $sample) {
			$this->assertStringStartsNotWith('opencatalogi_', $sample->name);
			if ($sample->type === 'counter') {
				$this->assertStringEndsWith('_total', $sample->name);
			}
		}
	}//end testNamesAndCounterSuffixes()
}//end class
