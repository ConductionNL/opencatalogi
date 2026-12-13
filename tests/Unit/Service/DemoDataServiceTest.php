<?php

/**
 * DemoDataServiceTest.
 *
 * The failure this service must never have is the quiet one: reporting that
 * demo data was installed on an instance where nothing was written. So the
 * assertions here are about what it refuses to do — skip on a version gate,
 * swallow a missing descriptor, or claim success without OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\DemoDataService;
use OCP\App\IAppManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers the demo import's decision table.
 */
class DemoDataServiceTest extends TestCase {
	private IAppManager&MockObject $appManager;

	private ContainerInterface&MockObject $container;

	private DemoDataService $service;

	private string $appDir;

	protected function setUp(): void {
		$this->appDir = sys_get_temp_dir() . '/oc-demo-' . uniqid();
		mkdir($this->appDir . '/lib/Settings', 0777, true);

		$this->appManager = $this->createMock(IAppManager::class);
		$this->container = $this->createMock(ContainerInterface::class);

		$this->appManager->method('getAppPath')->willReturn($this->appDir);
		$this->appManager->method('getAppVersion')->willReturn('1.2.3');
		$this->appManager->method('getInstalledApps')->willReturn(['opencatalogi', 'openregister']);

		$this->service = new DemoDataService(
			$this->appManager,
			$this->container,
			$this->createMock(LoggerInterface::class)
		);
	}

	protected function tearDown(): void {
		$file = $this->appDir . '/lib/Settings/opencatalogi_mock_register.json';
		if (is_file($file) === true) {
			unlink($file);
		}
		@rmdir($this->appDir . '/lib/Settings');
		@rmdir($this->appDir . '/lib');
		@rmdir($this->appDir);
	}

	private function shipDescriptor(int $objects = 2): void {
		file_put_contents(
			$this->appDir . '/lib/Settings/opencatalogi_mock_register.json',
			json_encode(
				[
					'x-openregister' => ['type' => 'mock', 'app' => 'opencatalogi'],
					'components' => [
						'registers' => ['opencatalogi' => ['schemas' => ['Publication']]],
						'schemas' => ['Publication' => ['type' => 'object']],
						'objects' => array_fill(0, $objects, ['@self' => ['register' => 'opencatalogi', 'schema' => 'Publication']]),
					],
				]
			)
		);
	}

	/**
	 * A stand-in for OpenRegister's importer that records how it was called.
	 *
	 * @return object The fake.
	 */
	private function importerSpy(): object {
		return new class {
			/** @var array<string, mixed> */
			public array $seen = [];

			/**
			 * @param string $appId Config identity.
			 * @param array<string, mixed> $data Descriptor.
			 * @param string $version App version.
			 * @param boolean $force Whether the version gate is bypassed.
			 *
			 * @return array<string, mixed>
			 */
			public function importFromApp(string $appId, array $data, string $version, bool $force): array {
				$this->seen = ['appId' => $appId, 'version' => $version, 'force' => $force];
				return ['registers' => ['opencatalogi'], 'schemas' => ['Publication']];
			}
		};
	}

	/**
	 * Declining is offered even when no dataset ships.
	 *
	 * 🔴 "NO THANKS" HAS TO BE SAYABLE. This app implemented a
	 * `skip-demo-data` action that no manifest step could reach, so the step
	 * stayed outstanding and CnAppRoot reopened the wizard over every page
	 * unless the operator imported data they did not want.
	 *
	 * @return void
	 */
	public function testDecliningIsOfferedEvenWhenNoDatasetShips(): void {
		$choices = $this->service->listChoices();

		$this->assertSame(['none'], array_column($choices, 'id'));
		$this->assertNotSame('', $choices[0]['description']);
		$this->assertNotSame('', $choices[0]['icon']);

	}//end testDecliningIsOfferedEvenWhenNoDatasetShips()

	/**
	 * The shipped dataset is offered with the count it actually carries.
	 *
	 * The card promises a number, so the number has to come from the file that
	 * will be imported rather than from a manifest that could disagree with it.
	 *
	 * @return void
	 */
	public function testTheShippedDatasetIsOfferedWithItsRealCount(): void {
		$this->shipDescriptor(objects: 5);

		$choices = $this->service->listChoices();

		$this->assertSame(['none', 'demo'], array_column($choices, 'id'));
		$this->assertSame(5, $choices[1]['objectCount']);
		$this->assertNotSame('', $choices[1]['label']);
		// 🔴 NO NUMBER IN THE SENTENCE. The wizard translates a card's
		// description by literal lookup, so an interpolated count would leave a
		// Dutch operator reading English.
		$this->assertDoesNotMatchRegularExpression('/\d/', $choices[1]['description']);

	}//end testTheShippedDatasetIsOfferedWithItsRealCount()

	/**
	 * A malformed descriptor offers nothing rather than an import that cannot run.
	 *
	 * @return void
	 */
	public function testAMalformedDescriptorOffersOnlyDeclining(): void {
		file_put_contents($this->appDir . '/lib/Settings/opencatalogi_mock_register.json', 'not json at all');

		$this->assertSame(['none'], array_column($this->service->listChoices(), 'id'));

	}//end testAMalformedDescriptorOffersOnlyDeclining()

	/**
	 * A descriptor with no objects block is still a real dataset, with nothing
	 * to count.
	 *
	 * @return void
	 */
	public function testADescriptorWithNoObjectsBlockOffersTheSetWithNoCount(): void {
		file_put_contents($this->appDir . '/lib/Settings/opencatalogi_mock_register.json', json_encode(['components' => ['schemas' => []]]));

		$choices = $this->service->listChoices();

		$this->assertSame(['none', 'demo'], array_column($choices, 'id'));
		$this->assertSame(0, $choices[1]['objectCount']);

	}//end testADescriptorWithNoObjectsBlockOffersTheSetWithNoCount()

	public function testItImportsTheDescriptorAndReportsTheCounts(): void {
		$this->shipDescriptor(objects: 5);
		$spy = $this->importerSpy();
		$this->container->method('get')->willReturn($spy);

		$result = $this->service->install();

		$this->assertSame(5, $result['objects']);
		$this->assertSame(1, $result['registers']);
		$this->assertSame(1, $result['schemas']);
	}

	/**
	 * 🔴 THE IMPORT IS FORCED. OpenRegister version-gates a non-forced import
	 * and SKIPS silently when the version has not moved. An operator who asks
	 * for demo data and is told it worked, on an instance where nothing was
	 * written, has been lied to by a version compare.
	 */
	public function testTheImportIsForcedSoAVersionGateCannotSilentlySkipIt(): void {
		$this->shipDescriptor();
		$spy = $this->importerSpy();
		$this->container->method('get')->willReturn($spy);

		$this->service->install();

		$this->assertTrue($spy->seen['force'], 'a version gate must not be able to skip an explicit request');
	}

	/**
	 * Its own configuration identity, so the demo import and the real
	 * configuration import cannot mask one another's version gate.
	 */
	public function testItImportsUnderItsOwnConfigurationIdentity(): void {
		$this->shipDescriptor();
		$spy = $this->importerSpy();
		$this->container->method('get')->willReturn($spy);

		$this->service->install();

		$this->assertSame('opencatalogi.demo', $spy->seen['appId']);
	}

	public function testAMissingDescriptorThrowsRatherThanReportingSuccess(): void {
		$this->container->expects($this->never())->method('get');

		$this->expectException(RuntimeException::class);
		$this->service->install();
	}

	public function testAnUnreadableDescriptorThrowsRatherThanImportingNothing(): void {
		$file = $this->appDir . '/lib/Settings/opencatalogi_mock_register.json';
		$this->shipDescriptor();
		chmod($file, 0000);
		if (is_readable($file) === true) {
			$this->markTestSkipped('This user can read a file with no permissions (root).');
		}

		$this->container->expects($this->never())->method('get');

		set_error_handler(static fn (): bool => true);
		try {
			$this->service->install();
			$this->fail('An unreadable descriptor must not import.');
		} catch (RuntimeException $e) {
			$this->assertSame('The demo dataset could not be read: ' . $file, $e->getMessage());
		} finally {
			restore_error_handler();
		}
	}

	public function testUnparsableJsonThrowsRatherThanImportingNothing(): void {
		file_put_contents($this->appDir . '/lib/Settings/opencatalogi_mock_register.json', 'not json');
		$this->container->expects($this->never())->method('get');

		$this->expectException(RuntimeException::class);
		$this->service->install();
	}

	/**
	 * 🔴 NAMES THE MISSING APP. "Something went wrong" on a cross-app lookup
	 * leaves an operator with nothing to act on; a cross-app class is a runtime
	 * lookup that finds nobody rather than erroring usefully.
	 */
	public function testWithoutOpenRegisterItRefusesAndSaysWhichAppIsMissing(): void {
		$this->shipDescriptor();
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->willReturn($this->appDir);
		$appManager->method('getAppVersion')->willReturn('1.2.3');
		$appManager->method('getInstalledApps')->willReturn(['opencatalogi']);

		$service = new DemoDataService($appManager, $this->container, $this->createMock(LoggerInterface::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/OpenRegister/');
		$service->install();
	}

	public function testIsAvailableReflectsWhetherTheDescriptorShips(): void {
		$this->assertFalse($this->service->isAvailable(), 'no descriptor on disk');
		$this->shipDescriptor();
		$this->assertTrue($this->service->isAvailable());
	}
}
