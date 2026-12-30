<?php

/**
 * Unit tests for CatalogSeedPublication.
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

use OCA\OpenCatalogi\Service\CatalogScopeSlugResolver;
use OCA\OpenCatalogi\Service\CatalogSeedPublication;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A seeded catalogue is published once, when its scope is complete ids.
 */
#[CoversClass(CatalogSeedPublication::class)]
#[UsesClass(CatalogScopeSlugResolver::class)]
class CatalogSeedPublicationTest extends TestCase {

	/**
	 * The seeds-published config value.
	 *
	 * @var string
	 */
	private string $stored = '[]';

	/**
	 * Build the rules over a config double.
	 *
	 * @return CatalogSeedPublication
	 */
	private function seeds(): CatalogSeedPublication {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (): string => $this->stored);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored = $value;
				return true;
			}
		);

		return new CatalogSeedPublication(config: $config, appName: 'opencatalogi');
	}//end seeds()

	/**
	 * A scope.
	 *
	 * @param array<string, mixed> $data      Catalogue fields to override.
	 * @param mixed                $registers Register entries.
	 * @param mixed                $schemas   Schema entries.
	 *
	 * @return array<string, mixed>
	 */
	private function scope(array $data = [], mixed $registers = [21], mixed $schemas = [119]): array {
		return ['data' => ($data + ['slug' => 'applicatielandschap']), 'registers' => $registers, 'schemas' => $schemas];
	}//end scope()

	/**
	 * A resolved seed that was never published gets a published stamp.
	 *
	 * @return void
	 */
	public function testAResolvedSeedIsStamped(): void {
		$stamp = $this->seeds()->publicationStamp(scope: $this->scope());

		$this->assertArrayHasKey(key: 'published', array: $stamp);
	}//end testAResolvedSeedIsStamped()

	/**
	 * A scope that still holds a slug, an unknown catalogue or a published one is not stamped.
	 *
	 * @return void
	 */
	public function testUnresolvedUnknownAndPublishedSeedsAreNotStamped(): void {
		$seeds = $this->seeds();

		$this->assertSame(expected: [], actual: $seeds->publicationStamp(scope: $this->scope(registers: ['stackiq'])));
		$this->assertSame(expected: [], actual: $seeds->publicationStamp(scope: $this->scope(data: ['slug' => 'other'])));
		$this->assertSame(expected: [], actual: $seeds->publicationStamp(scope: $this->scope(data: ['published' => '2026-01-01'])));
	}//end testUnresolvedUnknownAndPublishedSeedsAreNotStamped()

	/**
	 * A seed marked published is never stamped again, so an admin's unpublish stands.
	 *
	 * @return void
	 */
	public function testAMarkedSeedIsNotStampedAgain(): void {
		$seeds = $this->seeds();
		$seeds->markSeedPublished(slug: 'applicatielandschap');

		$this->assertSame(expected: '["applicatielandschap"]', actual: $this->stored);
		$this->assertSame(expected: [], actual: $seeds->publicationStamp(scope: $this->scope()));
	}//end testAMarkedSeedIsNotStampedAgain()

	/**
	 * The slug is reported only when the change set publishes the catalogue.
	 *
	 * @return void
	 */
	public function testPublishedSlugIsReportedOnlyForAPublishingChange(): void {
		$seeds = $this->seeds();

		$this->assertSame(expected: 'x', actual: $seeds->publishedSlugOf(catalog: ['slug' => 'x'], changes: ['published' => 'now']));
		$this->assertNull($seeds->publishedSlugOf(catalog: ['slug' => 'x'], changes: []));
	}//end testPublishedSlugIsReportedOnlyForAPublishingChange()

	/**
	 * A corrupt stored list reads as empty.
	 *
	 * @return void
	 */
	public function testACorruptStoredListReadsAsEmpty(): void {
		$this->stored = 'not json';

		$this->assertSame(expected: [], actual: $this->seeds()->publishedSeeds());
	}//end testACorruptStoredListReadsAsEmpty()
}//end class
