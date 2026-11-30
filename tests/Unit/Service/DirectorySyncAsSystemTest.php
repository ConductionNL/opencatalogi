<?php

/**
 * Tests that the scheduled directory sync stores listings as the system.
 *
 * The background job and the occ command run with no user. OpenRegister's RBAC
 * refuses every listing write by the anonymous user, so before this fix a cron
 * sync reported success and stored nothing. They now pass asSystem: true and
 * read and write listings as the system. Having no user is not enough: the
 * public directory endpoint also runs without one and keeps RBAC.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\BroadcastService;
use OCA\OpenCatalogi\Service\DirectoryService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

class DirectorySyncAsSystemTest extends TestCase {
	/** @var array<int, array{rbac: bool, multitenancy: bool}> access flags of every searchObjects() call */
	private array $searches = [];

	/** @var array<int, array{rbac: bool, multitenancy: bool}> access flags of every saveObject() call */
	private array $saves = [];

	/**
	 * A DirectoryService over a mocked ObjectService that records access flags.
	 *
	 * @return DirectoryService
	 */
	private function service(): DirectoryService {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'listing_schema' => 'ls',
				'listing_register' => 'lr',
				default => $default,
			}
		);
		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn(['openregister']);

		$objectService = $this->createMock(originalClassName: ObjectService::class);
		$objectService->method('searchObjects')->willReturnCallback(
			function (...$args): array {
				$this->searches[] = $this->flags(method: 'searchObjects', args: $args);
				return [];
			}
		);
		$objectService->method('saveObject')->willReturnCallback(
			function (...$args) {
				$this->saves[] = $this->flags(method: 'saveObject', args: $args);
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}
		);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => $objectService
		);

		return new DirectoryService(
			urlGenerator: $this->createMock(originalClassName: IURLGenerator::class),
			config: $config,
			container: $container,
			appManager: $appManager,
			broadcastService: $this->createMock(originalClassName: BroadcastService::class),
			request: $this->createMock(originalClassName: IRequest::class)
		);
	}

	/**
	 * The RBAC and multitenancy flags an ObjectService call was made with.
	 *
	 * @param string $method The ObjectService method.
	 * @param array $args The arguments the mock received (positional).
	 *
	 * @return array{rbac: bool, multitenancy: bool}
	 */
	private function flags(string $method, array $args): array {
		$names = array_map(
			static fn (\ReflectionParameter $param): string => $param->getName(),
			(new \ReflectionMethod(objectOrMethod: ObjectService::class, method: $method))->getParameters()
		);
		$named = [];
		foreach ($args as $key => $value) {
			$name = $key;
			if (is_int($key) === true) {
				$name = $names[$key];
			}

			$named[$name] = $value;
		}

		return ['rbac' => $named['_rbac'] ?? true, 'multitenancy' => $named['_multitenancy'] ?? true];
	}

	/**
	 * Run the sync of a listing the way syncDirectory() does while a sync with
	 * the given system flag is running.
	 *
	 * @param DirectoryService $service  The service.
	 * @param bool             $asSystem The flag the entry point was called with.
	 *
	 * @return array The syncListing() result.
	 */
	private function syncListingDuring(DirectoryService $service, bool $asSystem): array {
		$flag = new \ReflectionProperty(DirectoryService::class, 'syncAsSystem');
		$flag->setValue($service, $asSystem);

		return $service->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);
	}

	/**
	 * A peer listing that passes normalisation.
	 *
	 * @return array
	 */
	private function listing(): array {
		return [
			'id' => '1bd0da5b-58ee-4ef6-896e-b8cb6e139750',
			'title' => 'Publications',
			'catalogusId' => '1bd0da5b-58ee-4ef6-896e-b8cb6e139750',
			'directory' => 'https://peer.example/apps/opencatalogi/api/directory',
			'publications' => 'https://peer.example/apps/opencatalogi/api/publications',
		];
	}

	/**
	 * During a sync started with asSystem: true (cron, occ) the existing-listing
	 * read and the save run as the system.
	 *
	 * @return void
	 */
	public function testASystemSyncReadsAndStoresTheListingAsTheSystem(): void {
		$result = $this->syncListingDuring(service: $this->service(), asSystem: true);

		$this->assertTrue(condition: $result['success'], message: (string)$result['error']);
		$this->assertSame(expected: 'created', actual: $result['action']);
		$this->assertSame(expected: [['rbac' => false, 'multitenancy' => false]], actual: $this->searches);
		$this->assertSame(expected: [['rbac' => false, 'multitenancy' => false]], actual: $this->saves);
	}

	/**
	 * Any other sync keeps RBAC and multitenancy, also without a signed-in user:
	 * the public directory endpoint runs without one.
	 *
	 * @return void
	 */
	public function testAnyOtherSyncKeepsRbac(): void {
		$result = $this->syncListingDuring(service: $this->service(), asSystem: false);

		$this->assertTrue(condition: $result['success'], message: (string)$result['error']);
		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->searches);
		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->saves);
	}

	/**
	 * A listing synced outside any sync run (the default) keeps RBAC.
	 *
	 * @return void
	 */
	public function testTheDefaultKeepsRbac(): void {
		$this->service()->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);

		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->saves);
	}

	/**
	 * syncDirectory(asSystem: true) sets the flag only for its own run: after
	 * it returns (here: throws on a refused URL), a following sync keeps RBAC.
	 *
	 * @return void
	 */
	public function testTheSystemFlagEndsWithItsSync(): void {
		$service = $this->service();
		try {
			$service->syncDirectory(directoryUrl: 'not-a-url', asSystem: true);
			$this->fail(message: 'a refused URL throws');
		} catch (\InvalidArgumentException $e) {
			// Expected: the URL is refused before any fetch.
		}

		$service->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);

		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->saves);
	}
}//end class
