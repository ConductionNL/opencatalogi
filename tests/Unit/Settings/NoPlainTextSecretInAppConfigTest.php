<?php

/**
 * No secret reaches opencatalogi's app config without the sensitive flag.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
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
 * @spec openspec/specs/admin-settings/spec.md#requirement-secrets-are-stored-per-or-conventions-set-or-002
 */

declare(strict_types=1);

namespace Unit\Settings;

use OCA\OpenCatalogi\Service\SettingsService;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;

/**
 * Guards SET-OR-002: a key that carries a secret is stored sensitive, so generic settings dumps never show it.
 */
class NoPlainTextSecretInAppConfigTest extends TestCase {

	/**
	 * Key names that carry a secret.
	 */
	private const SECRET_SHAPED = '/(secret|token|password|passwd|credential|api_?key|private_?key)/i';

	/**
	 * The settings page writes no secret-shaped key, so none of its values lands in plain text.
	 *
	 * @return void
	 */
	public function testTheSettingsWriterStoresNoSecretShapedKey(): void {
		$service = (new \ReflectionClass(SettingsService::class))->newInstanceWithoutConstructor();
		$keys = (new ReflectionMethod($service, 'writableSettingKeys'))->invoke($service);

		$this->assertNotEmpty($keys, 'the settings writer must list its keys');
		$this->assertSame([], array_values(array_filter($keys, static fn (string $key): bool => self::isSecretShaped(key: $key))));

	}//end testTheSettingsWriterStoresNoSecretShapedKey()

	/**
	 * Every literal app-config key in lib/ that names a secret is written with `sensitive: true`.
	 *
	 * @return void
	 */
	public function testEverySecretShapedLiteralKeyIsWrittenSensitive(): void {
		$plain = [];
		foreach (self::phpFiles(dir: dirname(__DIR__, 3).'/lib') as $file) {
			foreach (self::plainSecretWrites(source: (string)file_get_contents($file)) as $key) {
				$plain[] = basename($file).': '.$key;
			}
		}

		$this->assertSame([], $plain, 'store these keys with sensitive: true');

	}//end testEverySecretShapedLiteralKeyIsWrittenSensitive()

	/**
	 * The scan itself finds a plain secret write and accepts a sensitive one.
	 *
	 * @return void
	 */
	public function testTheScanTellsAPlainSecretFromASensitiveOne(): void {
		$this->assertSame(['api_token'], self::plainSecretWrites(source: "\$this->config->setValueString('opencatalogi', 'api_token', \$v);"));
		$this->assertSame([], self::plainSecretWrites(source: "\$this->config->setValueString('opencatalogi', 'api_token', \$v, sensitive: true);"));
		$this->assertSame([], self::plainSecretWrites(source: "\$this->config->setValueString('opencatalogi', 'search_backend', \$v);"));

	}//end testTheScanTellsAPlainSecretFromASensitiveOne()

	/**
	 * Whether a key name carries a secret.
	 *
	 * @param string $key The key.
	 *
	 * @return boolean
	 */
	private static function isSecretShaped(string $key): bool {
		return preg_match(self::SECRET_SHAPED, $key) === 1;

	}//end isSecretShaped()

	/**
	 * The secret-shaped literal keys a source writes without the sensitive flag.
	 *
	 * @param string $source The PHP source.
	 *
	 * @return list<string>
	 */
	private static function plainSecretWrites(string $source): array {
		$found = [];
		preg_match_all('/setValue[A-Za-z]*\(([^;]*?)\);/s', $source, $calls);
		foreach ($calls[1] as $args) {
			if (preg_match("/^\s*[^,]+,\s*(?:key:\s*)?'([^']+)'/", $args, $key) !== 1) {
				continue;
			}

			if (self::isSecretShaped(key: $key[1]) === true && preg_match('/sensitive:\s*true/', $args) !== 1) {
				$found[] = $key[1];
			}
		}

		return $found;

	}//end plainSecretWrites()

	/**
	 * Every PHP file under a directory.
	 *
	 * @param string $dir The directory.
	 *
	 * @return list<string>
	 */
	private static function phpFiles(string $dir): array {
		$files = [];
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'php') {
				$files[] = $file->getPathname();
			}
		}

		return $files;

	}//end phpFiles()
}//end class
