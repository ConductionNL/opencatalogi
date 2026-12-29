<?php

/**
 * Tests for RegisterConfigurationFile: the shipped register file is read with
 * its register.d fragments merged in, schemas no register declares are attached
 * to the publication register, and the source location is recorded.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/admin-settings/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\RegisterConfigurationFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \OCA\OpenCatalogi\Service\RegisterConfigurationFile
 */
class RegisterConfigurationFileTest extends TestCase {

	/**
	 * The temporary directory of one test.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Create a fake Nextcloud tree with apps-extra/opencatalogi inside.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/rcf-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/apps-extra/opencatalogi/lib/Settings/register.d', 0777, true);
	}//end setUp()

	/**
	 * Remove the temporary tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($items as $item) {
			($item->isDir() === true) ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}

		rmdir($this->root);
	}//end tearDown()

	/**
	 * The app directory of the fake tree.
	 *
	 * @return string
	 */
	private function appPath(): string {
		return $this->root . '/apps-extra/opencatalogi';
	}//end appPath()

	/**
	 * Write the base register file and the fragments.
	 *
	 * @param array<string, mixed>              $base      The base register.
	 * @param array<string, array<string, mixed>> $fragments The fragments by file name.
	 *
	 * @return void
	 */
	private function ship(array $base, array $fragments=[]): void {
		file_put_contents($this->appPath() . '/lib/Settings/publication_register.json', json_encode($base));
		foreach ($fragments as $name => $fragment) {
			file_put_contents($this->appPath() . '/lib/Settings/register.d/' . $name, json_encode($fragment));
		}
	}//end ship()

	/**
	 * Fragments merge in file name order, lists append and a stray schema joins the publication register.
	 *
	 * @return void
	 */
	public function testFragmentsMergeAndStraySchemasAttach(): void {
		$this->ship(
			base: [
				'components' => [
					'registers' => ['publication' => ['schemas' => ['publication']]],
					'schemas'   => ['publication' => ['title' => 'Publication']],
				],
			],
			fragments: [
				'b.json' => ['components' => ['schemas' => ['course' => ['title' => 'Course B']]]],
				'a.json' => ['components' => ['schemas' => ['course' => ['title' => 'Course A'], 'theme' => ['title' => 'Theme']]]],
			]
		);

		$data = (new RegisterConfigurationFile())->read(appPath: $this->appPath());

		// b.json merges after a.json, so its value wins.
		$this->assertSame('Course B', $data['components']['schemas']['course']['title']);
		$this->assertSame(['publication', 'course', 'theme'], $data['components']['registers']['publication']['schemas']);
		$this->assertTrue($data['components']['registers']['publication']['configuration']['schemas']['theme']['magicMapping']);
	}//end testFragmentsMergeAndStraySchemasAttach()

	/**
	 * An explicit magicMapping false in a fragment is kept, and the source is recorded.
	 *
	 * @return void
	 */
	public function testExplicitMagicMappingStaysAndSourceIsRecorded(): void {
		$this->ship(
			base: [
				'components' => [
					'registers' => ['publication' => ['schemas' => [], 'configuration' => ['schemas' => ['theme' => ['magicMapping' => false]]]]],
					'schemas'   => ['theme' => ['title' => 'Theme']],
				],
			]
		);

		$data = (new RegisterConfigurationFile())->read(appPath: $this->appPath());

		$this->assertFalse($data['components']['registers']['publication']['configuration']['schemas']['theme']['magicMapping']);
		$this->assertSame('apps-extra/opencatalogi/lib/Settings/publication_register.json', $data['x-openregister']['sourceUrl']);
		$this->assertSame('local', $data['x-openregister']['sourceType']);
	}//end testExplicitMagicMappingStaysAndSourceIsRecorded()

	/**
	 * A missing file and invalid JSON both throw.
	 *
	 * @return void
	 */
	public function testAMissingOrBrokenFileThrows(): void {
		try {
			(new RegisterConfigurationFile())->read(appPath: $this->appPath());
			$this->fail('A missing file must throw.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString('Configuration file not found', $exception->getMessage());
		}

		file_put_contents($this->appPath() . '/lib/Settings/publication_register.json', '{broken');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Invalid JSON in configuration file');
		(new RegisterConfigurationFile())->read(appPath: $this->appPath());
	}//end testAMissingOrBrokenFileThrows()

	/**
	 * A malformed fragment is skipped; the shipped schema reads from the merged result.
	 *
	 * @return void
	 */
	public function testShippedSchemaSkipsAMalformedFragment(): void {
		$this->ship(
			base: ['components' => ['schemas' => ['theme' => ['title' => 'Theme']]]],
			fragments: ['a.json' => ['components' => ['schemas' => ['theme' => ['description' => 'Merged']]]]]
		);
		file_put_contents($this->appPath() . '/lib/Settings/register.d/b.json', '{nope');

		$schema = (new RegisterConfigurationFile())->shippedSchema(settingsDir: $this->appPath() . '/lib/Settings', slug: 'theme');

		$this->assertSame(['title' => 'Theme', 'description' => 'Merged'], $schema);
		$this->assertSame([], (new RegisterConfigurationFile())->shippedSchema(settingsDir: $this->appPath() . '/lib/Settings', slug: 'unknown'));
	}//end testShippedSchemaSkipsAMalformedFragment()
}//end class
