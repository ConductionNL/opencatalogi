<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\CatalogScopeBackfill;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the settings one catalogue scope backfill run works with
 * (REQ-PFS-004).
 *
 * @covers \OCA\OpenCatalogi\Service\CatalogScopeBackfill
 */
class CatalogScopeBackfillTest extends TestCase {

	/**
	 * Build the backfill over an app config that answers the given settings.
	 *
	 * @param array<string, string> $settings The settings by key; a missing key reads empty.
	 *
	 * @return CatalogScopeBackfill
	 */
	private function backfill(array $settings): CatalogScopeBackfill {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($app === 'opencatalogi' ? ($settings[$key] ?? $default) : 'wrong-app')
		);

		return new CatalogScopeBackfill($config, 'opencatalogi');
	}

	/**
	 * The four settings are read from the app they belong to.
	 *
	 * @return void
	 */
	public function testSettingsAreReadFromTheNamedApp(): void {
		$backfill = $this->backfill(
			[
				'publication_register' => '1',
				'publication_schema' => '2',
				'catalog_register' => '3',
				'catalog_schema' => '4',
			]
		);

		$this->assertSame('1', $backfill->publicationRegister);
		$this->assertSame('2', $backfill->publicationSchema);
		$this->assertSame('3', $backfill->catalogRegister);
		$this->assertSame('4', $backfill->catalogSchema);
		$this->assertTrue($backfill->isConfigured());
	}

	/**
	 * With every setting empty there is nothing to backfill against.
	 *
	 * @return void
	 */
	public function testNothingIsConfiguredWhenAllSettingsAreEmpty(): void {
		$backfill = $this->backfill([]);

		$this->assertFalse($backfill->isConfigured());
		$this->assertSame([], $backfill->pending);
		$this->assertNull($backfill->objectService);
	}

	/**
	 * Each one missing setting alone makes the backfill unconfigured.
	 *
	 * @return void
	 */
	public function testOneMissingSettingLeavesItUnconfigured(): void {
		$all = [
			'publication_register' => '1',
			'publication_schema' => '2',
			'catalog_register' => '3',
			'catalog_schema' => '4',
		];

		foreach (array_keys($all) as $missing) {
			$settings = $all;
			unset($settings[$missing]);

			$this->assertFalse($this->backfill($settings)->isConfigured(), $missing . ' missing');
		}
	}

	/**
	 * The catalogue search names the catalogue register and schema.
	 *
	 * @return void
	 */
	public function testCatalogQueryNamesTheCatalogueRegisterAndSchema(): void {
		$backfill = $this->backfill(['catalog_register' => '3', 'catalog_schema' => '4']);

		$this->assertSame(
			['@self' => ['register' => '3', 'schema' => '4']],
			$backfill->catalogQuery()
		);
	}
}
