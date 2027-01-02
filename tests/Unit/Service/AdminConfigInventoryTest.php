<?php

/**
 * OpenCatalogi AdminConfigInventoryTest.
 *
 * The admin-settings inventory lists every configuration key the app reads or
 * writes through IAppConfig, with the default an unset key reads as.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @version GIT: <git_id>
 *
 * @link https://github.com/ConductionNL/opencatalogi
 *
 * @spec openspec/specs/admin-settings/spec.md#requirement-every-admin-config-key-follows-the-or-iappconfig-naming-convention-set-or-001
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RegisterSchemaLinkService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;

/**
 * Checks the inventory table of the admin-settings spec against lib/.
 */
class AdminConfigInventoryTest extends TestCase {
	/**
	 * A call on IAppConfig that names its key as a literal, with a dot after it for a prefix key.
	 */
	private const KEY_CALL = '/(?:getValue\w*|setValue\w*|deleteKey)\(\s*(?:\$this->appName|\$this->app|AppIdentity::APP_ID|Application::APP_ID|self::APP_ID|\'opencatalogi\')\s*,\s*\'([A-Za-z0-9_]+)\'(\s*\.)?/';

	/**
	 * The spec, as text.
	 *
	 * @return string
	 */
	private static function spec(): string {
		$spec = file_get_contents(dirname(__DIR__, 3) . '/openspec/specs/admin-settings/spec.md');
		self::assertIsString($spec);

		return $spec;
	}//end spec()

	/**
	 * The keys lib/ passes to IAppConfig as literals, by key, true for a prefix.
	 *
	 * @return array<string, bool>
	 */
	private static function keysInLib(): array {
		$keys     = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/lib', RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			preg_match_all(self::KEY_CALL, (string) file_get_contents($file->getPathname()), $matches, PREG_SET_ORDER);
			foreach ($matches as $match) {
				$keys[$match[1]] = (($keys[$match[1]] ?? false) || ($match[2] ?? '') !== '');
			}
		}

		return $keys;
	}//end keysInLib()

	/**
	 * The Default cell of a key's inventory row, without its backticks.
	 *
	 * @param string $key The key.
	 *
	 * @return string|null Null when the key has no row.
	 */
	private static function defaultOf(string $key): ?string {
		if (preg_match('/^\| `' . preg_quote($key, '/') . '` \|[^|]*\| (.*?) \|[^|]*\|/m', self::spec(), $row) !== 1) {
			return null;
		}

		return trim($row[1], '` ');
	}//end defaultOf()

	/**
	 * Every key lib/ reads or writes has a row in the inventory.
	 *
	 * @return void
	 */
	public function testEveryConfigKeyReadInLibHasAnInventoryRow(): void {
		$keys = self::keysInLib();
		$this->assertGreaterThan(30, count($keys), 'the scan found the IAppConfig calls');

		$spec    = self::spec();
		$missing = [];
		foreach ($keys as $key => $isPrefix) {
			$needle = ($isPrefix === true) ? '`' . $key : '`' . $key . '`';
			if (str_contains($spec, $needle) === false) {
				$missing[] = $key;
			}
		}

		$this->assertSame([], $missing, 'keys without an inventory row');
	}//end testEveryConfigKeyReadInLibHasAnInventoryRow()

	/**
	 * The default SettingsService reads an unset key as is the default in the inventory.
	 *
	 * @return void
	 */
	public function testAKeyNeverSetReadsItsInventoryDefault(): void {
		$defaults = (new ReflectionClassConstant('OCA\OpenCatalogi\Service\SettingsService', 'SETTING_DEFAULTS'))->getValue();
		$this->assertIsArray($defaults);

		$wrong = [];
		foreach ($defaults as $key => $default) {
			$cell = self::defaultOf($key);
			if ($cell === null || in_array($cell, [$default, '"' . $default . '"'], true) === false) {
				$wrong[$key] = $cell;
			}
		}

		$this->assertSame([], $wrong, 'keys whose inventory default differs from the one SettingsService reads');
		$this->assertSame('3600', self::defaultOf('sync_interval_seconds'));
		$this->assertSame('24', self::defaultOf('status_staleness_hours'));
	}//end testAKeyNeverSetReadsItsInventoryDefault()

	/**
	 * With nothing stored, SettingsService answers the defaults the inventory declares.
	 *
	 * @return void
	 */
	public function testSettingsServiceAnswersTheInventoryDefaultsForUnsetKeys(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(static fn (string $app, string $key, int $default): int => $default);
		$config->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $default);
		$service = new SettingsService($config, $this->createMock(ContainerInterface::class), $this->createMock(IAppManager::class), $this->createMock(LoggerInterface::class), $this->createMock(RegisterSchemaLinkService::class));

		$this->assertSame((int) self::defaultOf('sync_interval_seconds'), $service->getSyncOptions()['sync_interval_seconds']);
		$this->assertSame(
			[
				'auto_publish_attachments'      => (self::defaultOf('auto_publish_attachments') === '"true"'),
				'auto_publish_objects'          => (self::defaultOf('auto_publish_objects') === '"true"'),
				'use_old_style_publishing_view' => (self::defaultOf('use_old_style_publishing_view') === '"true"'),
				'publication_review_required'   => (self::defaultOf('publication_review_required') === '"true"'),
			],
			$service->getPublishingOptions()
		);
	}//end testSettingsServiceAnswersTheInventoryDefaultsForUnsetKeys()
}//end class
