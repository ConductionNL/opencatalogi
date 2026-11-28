<?php

/**
 * The harvest intake is registered as the obligation source `harvest` (woo-obligation-overview, REQ-WOO-002).
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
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
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Harvest\DcatJsonLdFetcher;
use OCA\OpenCatalogi\Harvest\PagedBatchFetcher;
use OCA\OpenCatalogi\Harvest\HarvestObligations;
use PHPUnit\Framework\TestCase;

/**
 * The seeded source object fits the real `obligationSource` schema, and the
 * fetchers offer the term the overview reads.
 *
 * @coversNothing
 */
class HarvestObligationSourceFragmentTest extends TestCase {

	/**
	 * Parse a register fragment.
	 *
	 * @param string $name The fragment's file name.
	 *
	 * @return array<string, mixed>
	 */
	private static function fragment(string $name): array {
		$path = __DIR__ . '/../../../lib/Settings/register.d/' . $name;
		return (array) json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end fragment()

	/**
	 * The seeded object names the harvest source and satisfies the schema's
	 * required fields, property types and the `kind` enumeration.
	 *
	 * @return void
	 */
	public function testTheHarvestSourceIsSeededAsAnObligationSource(): void {
		$objects = self::fragment(name: 'harvest-obligation-source.json')['components']['objects'];
		$schema  = self::fragment(name: 'publication-inspection-and-the-national-indexes.json')['components']['schemas']['obligationSource'];

		$this->assertCount(expectedCount: 1, haystack: $objects);
		$source = $objects[0];
		$this->assertSame(expected: ['register' => 'publication', 'schema' => 'obligationSource', 'slug' => 'harvest'], actual: $source['@self']);
		$this->assertSame(expected: HarvestObligations::SOURCE, actual: $source['appId']);
		$this->assertTrue(condition: $source['enabled']);

		$payload = array_diff_key($source, ['@self' => true]);
		foreach ($schema['required'] as $required) {
			$this->assertArrayHasKey(key: $required, array: $payload);
		}

		$types = ['string' => 'is_string', 'boolean' => 'is_bool'];
		foreach ($payload as $key => $value) {
			$this->assertArrayHasKey(key: $key, array: $schema['properties'], message: $key . ' is a property of obligationSource');
			$this->assertTrue(condition: $types[$schema['properties'][$key]['type']]($value), message: $key . ' has the schema type');
		}

		$this->assertContains(needle: $source['kind'], haystack: $schema['properties']['kind']['enum']);
	}//end testTheHarvestSourceIsSeededAsAnObligationSource()

	/**
	 * The DCAT JSON-LD fetcher and the paged fetchers offer `publishWithinDays` as an optional whole number of days.
	 *
	 * @return void
	 */
	public function testTheFetchersOfferTheTerm(): void {
		$this->assertSame(expected: 'integer', actual: PagedBatchFetcher::PUBLISH_WITHIN_DAYS['type']);
		$this->assertSame(expected: 1, actual: PagedBatchFetcher::PUBLISH_WITHIN_DAYS['minimum']);

		$source = (string) file_get_contents(__DIR__ . '/../../../lib/Harvest/DcatJsonLdFetcher.php');
		$this->assertStringContainsString(needle: "'publishWithinDays' => self::PUBLISH_WITHIN_DAYS", haystack: $source);
		$this->assertTrue(condition: is_subclass_of(DcatJsonLdFetcher::class, PagedBatchFetcher::class));
	}//end testTheFetchersOfferTheTerm()
}//end class
