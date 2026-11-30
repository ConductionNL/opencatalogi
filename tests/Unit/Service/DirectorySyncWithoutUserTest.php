<?php

/**
 * Tests that the scheduled directory sync stores listings without a user.
 *
 * The background job and the occ command run with no user. OpenRegister's RBAC
 * refuses every listing write by the anonymous user, so before this fix a cron
 * sync reported success and stored nothing. Without a user the sync now reads
 * and writes listings as the system; a signed-in caller keeps RBAC.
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
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

class DirectorySyncWithoutUserTest extends TestCase {
	/** @var array<int, array{rbac: bool, multitenancy: bool}> access flags of every searchObjects() call */
	private array $searches = [];

	/** @var array<int, array{rbac: bool, multitenancy: bool}> access flags of every saveObject() call */
	private array $saves = [];

	/**
	 * A DirectoryService whose container answers IUserSession with the given session.
	 *
	 * @param mixed $session What the container returns for IUserSession, or a Throwable to throw.
	 *
	 * @return DirectoryService
	 */
	private function service(mixed $session): DirectoryService {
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
			static function (string $id) use ($objectService, $session) {
				if ($id === IUserSession::class) {
					if ($session instanceof \Throwable) {
						throw $session;
					}

					return $session;
				}

				return $objectService;
			}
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
	 * A user session with the given user (null: nobody signed in).
	 *
	 * @param IUser|null $user The acting user.
	 *
	 * @return IUserSession
	 */
	private function session(?IUser $user): IUserSession {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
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
	 * Without a user (cron, occ) the existing-listing read and the save run as the system.
	 *
	 * @return void
	 */
	public function testWithoutAUserTheListingIsReadAndStoredAsTheSystem(): void {
		$result = $this->service(session: $this->session(user: null))->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);

		$this->assertTrue(condition: $result['success'], message: (string)$result['error']);
		$this->assertSame(expected: 'created', actual: $result['action']);
		$this->assertSame(expected: [['rbac' => false, 'multitenancy' => false]], actual: $this->searches);
		$this->assertSame(expected: [['rbac' => false, 'multitenancy' => false]], actual: $this->saves);
	}

	/**
	 * A signed-in caller (an administrator's Sync now) keeps RBAC and multitenancy.
	 *
	 * @return void
	 */
	public function testASignedInCallerKeepsRbac(): void {
		$user = $this->createMock(originalClassName: IUser::class);
		$result = $this->service(session: $this->session(user: $user))->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);

		$this->assertTrue(condition: $result['success'], message: (string)$result['error']);
		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->searches);
		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->saves);
	}

	/**
	 * A session service that cannot be resolved counts as a user acting.
	 *
	 * @return void
	 */
	public function testAnUnresolvableSessionKeepsRbac(): void {
		$this->service(session: new RuntimeException(message: 'no session service'))->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);

		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->saves);
	}

	/**
	 * A container answer that is not a session counts as a user acting.
	 *
	 * @return void
	 */
	public function testSomethingOtherThanASessionKeepsRbac(): void {
		$this->service(session: new \stdClass())->syncListing(
			listingData: $this->listing(),
			sourceDirectoryUrl: 'https://peer.example/apps/opencatalogi/api/directory'
		);

		$this->assertSame(expected: [['rbac' => true, 'multitenancy' => true]], actual: $this->saves);
	}
}//end class
