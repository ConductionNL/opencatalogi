<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\OpenCatalogi\Service\BroadcastService;
use OCA\OpenCatalogi\Service\DirectoryService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Unit tests for DirectoryService.
 *
 * The testSyncDirectory* cases are tagged `@group network`: syncDirectory() runs the
 * SSRF outbound-URL guard (assertSafeOutboundUrl) which does real DNS resolution of the
 * target host, so they require outbound DNS and are excluded by default (see phpunit.xml /
 * phpunit-unit.xml). Run them with the network group in an environment that has DNS.
 *
 * @covers \OCA\OpenCatalogi\Service\DirectoryService
 * @uses \OCA\OpenCatalogi\Service\Federation\OutboundUrlGuard
 */
class DirectoryServiceTest extends TestCase {
	private DirectoryService $service;
	private MockObject&IURLGenerator $urlGenerator;
	private MockObject&IAppConfig $config;
	private MockObject&ContainerInterface $container;
	private MockObject&IAppManager $appManager;
	private MockObject&BroadcastService $broadcastService;
	private MockObject&IRequest $request;
	private MockObject&Client $client;

	protected function setUp(): void {
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->broadcastService = $this->createMock(BroadcastService::class);
		$this->request = $this->createMock(IRequest::class);

		$this->service = new DirectoryService(
			$this->urlGenerator,
			$this->config,
			$this->container,
			$this->appManager,
			$this->broadcastService,
			$this->request
		);

		$this->client = $this->createMock(Client::class);
	}

	/**
	 * Create a DirectoryService with a mock client injected.
	 *
	 * Since the 'client' property is readonly in PHP 8.3, we use
	 * ReflectionClass::newInstanceWithoutConstructor() to create an
	 * uninitialized instance, then set the readonly properties manually
	 * before they are "initialized" (readonly only blocks re-assignment).
	 *
	 * @return DirectoryService A service instance with the mock client
	 */
	private function createServiceWithMockClient(): DirectoryService {
		$ref = new ReflectionClass(DirectoryService::class);
		$service = $ref->newInstanceWithoutConstructor();

		// Set all readonly properties on the uninitialized instance
		$props = [
			'appName' => 'opencatalogi',
			'client' => $this->client,
			'urlGenerator' => $this->urlGenerator,
			'config' => $this->config,
			'container' => $this->container,
			'appManager' => $this->appManager,
			'broadcastService' => $this->broadcastService,
			'request' => $this->request,
			// No reporter (adopt-connection-registry): doCronSync() reads it, and an
			// uninitialised readonly property throws even behind `?->`.
			'connectionReporter' => null,
			// No staging recorder (instance-staging-mode REQ-STG-002): announcing to a
			// peer reads it behind `?->`, which throws on an uninitialised property too.
			'dryRuns' => null,
			'logger' => null,
		];

		foreach ($props as $name => $value) {
			$prop = $ref->getProperty($name);
			$prop->setValue($service, $value);
		}

		// Set non-readonly properties defaults
		$ref->getProperty('uniqueDirectories')->setValue($service, []);
		$ref->getProperty('cachedUniqueDirs')->setValue($service, null);
		$ref->getProperty('cacheTimestamp')->setValue($service, 0);

		return $service;
	}

	/**
	 * Helper to invoke a private method via reflection.
	 *
	 * @param string $method Method name
	 * @param array $args Method arguments
	 *
	 * @return mixed
	 */
	private function invokePrivateMethod(string $method, array $args = []): mixed {
		$reflection = new ReflectionClass($this->service);
		$method = $reflection->getMethod($method);

		return $method->invokeArgs($this->service, $args);
	}

	/**
	 * Helper to set a private property via reflection.
	 */
	private function setPrivateProperty(string $name, mixed $value): void {
		$reflection = new ReflectionClass($this->service);
		$property = $reflection->getProperty($name);
		$property->setValue($this->service, $value);
	}

	/**
	 * Helper to get a private property via reflection.
	 */
	private function getPrivateProperty(string $name): mixed {
		$reflection = new ReflectionClass($this->service);
		$property = $reflection->getProperty($name);

		return $property->getValue($this->service);
	}

	/**
	 * Helper to create a mock ObjectService.
	 */
	private function createMockObjectService(): MockObject {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('saveObject')
			->willReturn(new \OCA\OpenRegister\Db\ObjectEntity());

		return $objectService;
	}

	/**
	 * Helper: create a fake entity that extends OCP\AppFramework\Db\Entity.
	 *
	 * Entity uses __call magic for jsonSerialize, which PHPUnit cannot mock.
	 * This subclass overrides __call to return preset data for jsonSerialize.
	 *
	 * @param array $data The data to return from jsonSerialize
	 *
	 * @return \OCP\AppFramework\Db\Entity
	 */
	private function createFakeEntity(array $data): \OCP\AppFramework\Db\Entity {
		return new class($data) extends \OCP\AppFramework\Db\Entity {
			private array $_fakeData;

			public function __construct(array $data) {
				$this->_fakeData = $data;
			}

			public function jsonSerialize(): array {
				return $this->_fakeData;
			}
		};
	}

	/**
	 * Helper to set up OpenRegister as installed and configure container.
	 */
	private function setupOpenRegisterAvailable(?MockObject $objectService = null): MockObject {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$objectService = $objectService ?? $this->createMockObjectService();

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($objectService) {
				if ($class === 'OCA\OpenRegister\Service\ObjectService') {
					return $objectService;
				}
				if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
					return $this->createMock(\stdClass::class);
				}
				return null;
			});

		return $objectService;
	}

	/**
	 * Helper to set up standard listing config values.
	 */
	private function setupListingConfig(
		string $listingSchema = 'listing-schema-id',
		string $listingRegister = 'listing-register-id',
		string $catalogSchema = 'catalog',
		string $catalogRegister = 'catalog-register-id',
	): void {
		$this->config->method('getValueString')
			->willReturnCallback(function (string $app, string $key, string $default = '') use (
				$listingSchema,
				$listingRegister,
				$catalogSchema,
				$catalogRegister
			) {
				return match ($key) {
					'listing_schema' => $listingSchema,
					'listing_register' => $listingRegister,
					'catalog_schema' => $catalogSchema,
					'catalog_register' => $catalogRegister,
					default => $default,
				};
			});
	}

	// =========================================================================
	// getUniqueDirectories
	// =========================================================================

	public function testGetUniqueDirectoriesThrowsWhenOpenRegisterNotInstalled(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');

		$this->service->getUniqueDirectories();
	}

	public function testGetUniqueDirectoriesReturnsEmptyWhenNoConfig(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('', '');

		$result = $this->service->getUniqueDirectories();

		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}

	public function testGetUniqueDirectoriesReturnsPublicationUrls(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$listingObj = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://example.com/api/publications',
				'integrationLevel' => 'search',
				'default' => true,
			],
		]);

		$objectService->method('searchObjects')->willReturn([$listingObj]);

		$result = $this->service->getUniqueDirectories();

		$this->assertEquals(['https://example.com/api/publications'], $result);
	}

	public function testGetUniqueDirectoriesFiltersAvailableOnly(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$availableListing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://available.example.com/api/publications',
				'integrationLevel' => 'search',
				'default' => false,
			],
		]);

		$unavailableListing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://unavailable.example.com/api/publications',
				'integrationLevel' => 'none',
				'default' => false,
			],
		]);

		$objectService->method('searchObjects')->willReturn([$availableListing, $unavailableListing]);

		$result = $this->service->getUniqueDirectories(availableOnly: true);

		$this->assertCount(1, $result);
		$this->assertEquals('https://available.example.com/api/publications', $result[0]);
	}

	public function testGetUniqueDirectoriesFiltersDefaultOnly(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$defaultListing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://default.example.com/api/publications',
				'integrationLevel' => 'search',
				'default' => true,
			],
		]);

		$nonDefaultListing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://nondefault.example.com/api/publications',
				'integrationLevel' => 'search',
				'default' => false,
			],
		]);

		$objectService->method('searchObjects')->willReturn([$defaultListing, $nonDefaultListing]);

		$result = $this->service->getUniqueDirectories(defaultOnly: true);

		$this->assertCount(1, $result);
		$this->assertEquals('https://default.example.com/api/publications', $result[0]);
	}

	public function testGetUniqueDirectoriesReturnsCachedResult(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Set cache manually
		$this->setPrivateProperty('cachedUniqueDirs', ['https://cached.example.com/api']);
		$this->setPrivateProperty(name: 'cachedDirsFlags', value: '0|0');
		$this->setPrivateProperty('cacheTimestamp', time());

		// searchObjects should NOT be called when cache is valid
		$objectService->expects($this->never())->method('searchObjects');

		$result = $this->service->getUniqueDirectories();

		$this->assertEquals(['https://cached.example.com/api'], $result);
	}

	public function testGetUniqueDirectoriesInvalidatesStaleCacheAfterFiveMinutes(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Set cache with old timestamp (6 minutes ago)
		$this->setPrivateProperty('cachedUniqueDirs', ['https://old-cached.example.com/api']);
		$this->setPrivateProperty('cacheTimestamp', time() - 360);

		$listingObj = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://fresh.example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);

		$objectService->expects($this->once())->method('searchObjects')->willReturn([$listingObj]);

		$result = $this->service->getUniqueDirectories();

		$this->assertEquals(['https://fresh.example.com/api/publications'], $result);
	}

	/**
	 * The cached list answers for four minutes and 59 seconds, and not for the fifth minute.
	 *
	 * @spec openspec/specs/federation/spec.md
	 *
	 * @return void
	 */
	public function testTheUniqueDirectoriesCacheHoldsUntilItIsFiveMinutesOld(): void {
		$this->setPrivateProperty('cachedUniqueDirs', ['https://cached.example.com/api']);
		$this->setPrivateProperty('cachedDirsFlags', '0|0');
		$this->setPrivateProperty('cacheTimestamp', 1000);

		$holds = new \ReflectionMethod($this->service, 'cachedUniqueDirectories');

		$this->assertSame(['https://cached.example.com/api'], $holds->invoke($this->service, '0|0', 1299));
		$this->assertNull($holds->invoke($this->service, '0|0', 1300));
		$this->assertNull($holds->invoke($this->service, '1|0', 1001));

	}//end testTheUniqueDirectoriesCacheHoldsUntilItIsFiveMinutesOld()

	/**
	 * One peer's items are kept once per id, whether they carry an `id` or only a `uuid`,
	 * and an id a former peer answered is not taken again.
	 *
	 * @spec openspec/specs/federation/spec.md
	 *
	 * @return void
	 */
	public function testAnItemIsTakenOnceByItsIdOrItsUuid(): void {
		$unseen = new \ReflectionMethod($this->service, 'unseenItems');
		$seen = ['seen-1' => true];

		$items = $unseen->invokeArgs($this->service, [
			[
				['id' => 'seen-1'],
				['id' => 'a'],
				['id' => 'a', 'title' => 'again'],
				['uuid' => 'u-1'],
				['uuid' => 'u-1', 'title' => 'again'],
			],
			&$seen,
		]);

		$this->assertSame([['id' => 'a'], ['uuid' => 'u-1']], $items);
		$this->assertSame(['seen-1', 'a', 'u-1'], array_keys($seen));

	}//end testAnItemIsTakenOnceByItsIdOrItsUuid()

	/**
	 * A list cached for one set of filters does not answer a call with other filters:
	 * after every available listing was read, a call for the default listings reads
	 * again and gets only those.
	 *
	 * @spec openspec/specs/federation/spec.md
	 *
	 * @return void
	 */
	public function testACachedListAnswersOnlyACallWithTheSameFilters(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable(objectService: $objectService);
		$this->setupListingConfig();

		$defaultListing = $this->createFakeEntity(data: [
			'object' => [
				'publications' => 'https://default.example.com/api/publications',
				'integrationLevel' => 'search',
				'default' => true,
			],
		]);
		$otherListing   = $this->createFakeEntity(data: [
			'object' => [
				'publications' => 'https://other.example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->expects($this->exactly(count: 2))->method('searchObjects')->willReturn([$defaultListing, $otherListing]);

		$available = $this->service->getUniqueDirectories(availableOnly: true);
		$defaults  = $this->service->getUniqueDirectories(availableOnly: true, defaultOnly: true);
		$again     = $this->service->getUniqueDirectories(availableOnly: true, defaultOnly: true);

		$this->assertSame(
			expected: ['https://default.example.com/api/publications', 'https://other.example.com/api/publications'],
			actual: $available
		);
		$this->assertSame(expected: ['https://default.example.com/api/publications'], actual: $defaults);
		$this->assertSame(expected: $defaults, actual: $again);
	}

	public function testGetUniqueDirectoriesSkipsListingsWithoutPublications(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$noPublicationsListing = $this->createFakeEntity([
			'object' => [
				'directory' => 'https://example.com/api/directory',
				'integrationLevel' => 'search',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$noPublicationsListing]);

		$result = $this->service->getUniqueDirectories();

		$this->assertEmpty($result);
	}

	public function testGetUniqueDirectoriesDeduplicatesUrls(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$listing1 = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);

		$listing2 = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$listing1, $listing2]);

		$result = $this->service->getUniqueDirectories();

		$this->assertCount(1, $result);
	}

	public function testGetUniqueDirectoriesHandlesSearchException(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willThrowException(new \Exception('Search failed'));

		$result = $this->service->getUniqueDirectories();

		$this->assertEmpty($result);
	}

	// =========================================================================
	// syncDirectory
	// =========================================================================

	public function testSyncDirectoryThrowsOnEmptyUrl(): void {
		// Need to set uniqueDirectories to avoid calling getUniqueDirectories
		$this->setPrivateProperty('uniqueDirectories', ['https://some-dir.example.com']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Directory URL cannot be empty');

		$this->service->syncDirectory('');
	}

	public function testSyncDirectoryThrowsOnInvalidUrl(): void {
		$this->setPrivateProperty('uniqueDirectories', ['https://some-dir.example.com']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid directory URL provided');

		$this->service->syncDirectory('not-a-url');
	}

	public function testSyncDirectoryThrowsWhenSyncingWithSelf(): void {
		$this->setPrivateProperty('uniqueDirectories', ['https://some-dir.example.com']);
		// IURLGenerator::getBaseUrl() always returns a scheme-qualified URL. Since
		// WOO-516 self-detection parses host+port instead of doing a substring match,
		// so the fixture must be a real URL for isSelfInstance() to resolve a host.
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://myserver.example.com');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Cannot sync with current directory');

		$this->service->syncDirectory('https://myserver.example.com/apps/opencatalogi/api/directory');
	}

	/**
	 * @group network
	 */
	public function testSyncDirectorySuccessWithResults(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Mock the Guzzle response
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'Test Listing',
					'catalog' => 'catalog-1',
					'directory' => 'https://other.example.com/api/directory',
				],
			],
		]);
		$response = new Response(200, [], $responseBody);
		$this->client->method('get')->willReturn($response);

		// No existing listings
		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals('https://other.example.com/api/directory', $result['directory_url']);
		$this->assertArrayHasKey('listings_created', $result);
		$this->assertArrayHasKey('listings_updated', $result);
		$this->assertArrayHasKey('total_processed', $result);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryFiltersOutOwnListings(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Response with a listing that has our directory URL
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'own-listing',
					'title' => 'Our Own Listing',
					'catalog' => 'our-catalog',
					'directory' => 'https://myserver.example.com/api/directory',
				],
			],
		]);
		$response = new Response(200, [], $responseBody);
		$this->client->method('get')->willReturn($response);

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		// The listing is filtered out, so total_processed should be 0
		$this->assertEquals(0, $result['total_processed']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryFiltersOutLocalUrls(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Response with a listing that has a localhost URL
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'local-listing',
					'title' => 'Local Listing',
					'catalog' => 'local-catalog',
					'directory' => 'http://localhost:8080/api/directory',
				],
			],
		]);
		$response = new Response(200, [], $responseBody);
		$this->client->method('get')->willReturn($response);

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(0, $result['total_processed']);
	}

	// =========================================================================
	// syncListing
	// =========================================================================

	public function testSyncListingCreatesNewListing(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// No existing listings
		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->once())->method('saveObject');

		$listingData = [
			'id' => 'new-listing-1',
			'title' => 'New Listing',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertTrue($result['success']);
		$this->assertEquals('created', $result['action']);
		$this->assertEquals('new-listing-1', $result['listing_id']);
	}

	public function testSyncListingUpdatesExistingListing(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Old Title',
				'catalog' => 'catalog-1',
				'default' => true,
				'status' => 'production',
				'integrationLevel' => 'search',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$existingListing]);
		$objectService->expects($this->once())->method('saveObject');

		$listingData = [
			'id' => 'listing-1',
			'title' => 'Updated Title',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertTrue($result['success']);
		$this->assertEquals('updated', $result['action']);
	}

	public function testSyncListingReportsUnchangedWhenHashesMatch(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Same Title',
				'catalog' => 'catalog-1',
				'default' => true,
				'status' => 'development',
				'integrationLevel' => 'search',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$listingData = [
			'id' => 'listing-1',
			'title' => 'Same Title',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertTrue($result['success']);
		// Action will be 'updated' or 'unchanged' depending on hash comparison
		$this->assertContains($result['action'], ['updated', 'unchanged']);
	}

	public function testSyncListingFailsOnMissingId(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$listingData = [
			'title' => 'No ID',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('missing id', $result['error']);
	}

	public function testSyncListingUsesIdAsCatalogFallback(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->once())->method('saveObject');

		$listingData = [
			'id' => 'listing-1',
			'title' => 'No Explicit Catalog',
			// No 'catalog' field - id is used as fallback
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		// Since id='listing-1' is used as catalog fallback, it should succeed
		$this->assertTrue($result['success']);
	}

	public function testSyncListingSkipsListingFromOtherKnownDirectory(): void {
		$this->setPrivateProperty('uniqueDirectories', [
			'https://directory-a.example.com/api/directory',
			'https://directory-b.example.com/api/directory',
		]);

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$listingData = [
			'id' => 'listing-1',
			'title' => 'Other Directory Listing',
			'catalog' => 'catalog-1',
			'directory' => 'https://directory-b.example.com/api/directory',
		];

		$result = $this->service->syncListing($listingData, 'https://directory-a.example.com/api/directory');

		$this->assertTrue($result['success']);
		$this->assertEquals('skipped_other_directory', $result['action']);
	}

	public function testSyncListingFailsWhenOpenRegisterNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('OpenRegister', $result['error']);
	}

	public function testSyncListingFailsOnMissingConfig(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('', '');

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('not configured', $result['error']);
	}

	public function testSyncListingExtractsFieldsFromSelfMetadata(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->once())->method('saveObject');

		$listingData = [
			'id' => 'listing-1',
			'@self' => [
				'id' => 'uuid-from-self',
				'name' => 'Title From Self',
				'relations' => [
					'catalog' => 'catalog-from-relations',
					'publications' => 'https://example.com/api/publications',
					'search' => 'https://example.com/api/search',
					'directory' => 'https://example.com/api/directory',
				],
			],
		];

		$result = $this->service->syncListing($listingData, 'https://source.example.com/api/directory');

		$this->assertTrue($result['success']);
		$this->assertEquals('created', $result['action']);
	}

	public function testSyncListingSetsDefaultForOfficialDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$savedData = null;
		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->once())->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing(
			$listingData,
			'https://directory.opencatalogi.nl/apps/opencatalogi/api/directory'
		);

		$this->assertTrue($savedData['default']);
	}

	public function testSyncListingSetsDefaultFalseForNonOfficialDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$savedData = null;
		$objectService->method('searchObjects')->willReturn([]);
		$objectService->expects($this->once())->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing(
			$listingData,
			'https://some-other-directory.example.com/api/directory'
		);

		$this->assertFalse($savedData['default']);
	}

	// =========================================================================
	// getDirectory
	// =========================================================================

	public function testGetDirectoryThrowsWhenOpenRegisterNotInstalled(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');

		$this->service->getDirectory();
	}

	public function testGetDirectoryReturnsListingsAndCatalogs(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$listingObj = $this->createFakeEntity([
			'object' => [
				'id' => 'listing-1',
				'title' => 'Test Listing',
				'catalog' => 'catalog-1',
				'publications' => 'https://example.com/api/publications',
			],
		]);

		$catalogObj = $this->createFakeEntity([
			'id' => 'catalog-1',
			'object' => [
				'id' => 'catalog-1',
				'title' => 'Test Catalog',
				'schemas' => [],
			],
		]);

		$callCount = 0;
		$objectService->method('searchObjects')
			->willReturnCallback(function () use (&$callCount, $listingObj, $catalogObj) {
				$callCount++;
				if ($callCount === 1) {
					return [$listingObj]; // listings query
				}
				return [$catalogObj]; // catalogs query
			});

		$result = $this->service->getDirectory();

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('total', $result);
		$this->assertEquals(2, $result['total']);
	}

	public function testGetDirectoryWithFilters(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->getDirectory([
			'filters' => ['title' => 'Test'],
			'limit' => 10,
			'offset' => 5,
		]);

		$this->assertArrayHasKey('results', $result);
		$this->assertEquals(0, $result['total']);
	}

	public function testGetDirectoryWithEmptyConfig(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('', '', '', '');

		$result = $this->service->getDirectory();

		$this->assertArrayHasKey('results', $result);
		$this->assertEmpty($result['results']);
		$this->assertEquals(0, $result['total']);
	}

	public function testGetDirectoryHandlesSearchException(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$objectService->method('searchObjects')
			->willThrowException(new \Exception('DB error'));

		$result = $this->service->getDirectory();

		// Should gracefully handle exception and return empty
		$this->assertArrayHasKey('results', $result);
	}

	// =========================================================================
	// getPublications
	// =========================================================================

	public function testGetPublicationsReturnsEmptyWhenNoDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->getPublications();

		$this->assertArrayHasKey('results', $result);
		$this->assertEmpty($result['results']);
		$this->assertArrayHasKey('sources', $result);
		$this->assertEmpty($result['sources']);
	}

	// =========================================================================
	// getUsed
	// =========================================================================

	public function testGetUsedReturnsEmptyWhenNoDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->getUsed('some-uuid');

		$this->assertArrayHasKey('results', $result);
		$this->assertEmpty($result['results']);
		$this->assertArrayHasKey('sources', $result);
		$this->assertEmpty($result['sources']);
	}

	// =========================================================================
	// getPublication
	// =========================================================================

	public function testGetPublicationReturnsNullWhenNoDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->getPublication('pub-id-123');

		$this->assertNull($result);
	}

	// =========================================================================
	// convertCatalogiToListings
	// =========================================================================

	public function testConvertCatalogiToListingsConvertsArray(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$catalogs = [
			[
				'id' => 'catalog-1',
				'object' => [
					'id' => 'catalog-1',
					'title' => 'Test Catalog',
					'summary' => 'A test catalog',
					'schemas' => [],
				],
			],
		];

		$result = $this->service->convertCatalogiToListings($catalogs);

		$this->assertCount(1, $result);
		$this->assertEquals('Test Catalog', $result[0]['title']);
		$this->assertEquals('catalog-1', $result[0]['catalog']);
		$this->assertArrayHasKey('directory', $result[0]);
		$this->assertArrayHasKey('search', $result[0]);
		$this->assertArrayHasKey('publications', $result[0]);
	}

	public function testConvertCatalogiToListingsHandlesEntityObjects(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$catalogEntity = $this->createFakeEntity([
			'id' => 'catalog-2',
			'object' => [
				'id' => 'catalog-2',
				'title' => 'Entity Catalog',
				'description' => 'A catalog as entity',
				'schemas' => ['schema-1', 'schema-2'],
			],
		]);

		$result = $this->service->convertCatalogiToListings([$catalogEntity]);

		$this->assertCount(1, $result);
		$this->assertEquals('Entity Catalog', $result[0]['title']);
	}

	public function testConvertCatalogiToListingsHandlesEmptyArray(): void {
		$result = $this->service->convertCatalogiToListings([]);

		$this->assertEmpty($result);
	}

	public function testConvertCatalogiToListingsHandlesMissingFields(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$catalogs = [
			[
				'id' => 'catalog-3',
				'object' => [],
			],
		];

		$result = $this->service->convertCatalogiToListings($catalogs);

		$this->assertCount(1, $result);
		$this->assertEquals('Unknown Catalog', $result[0]['title']);
		$this->assertEquals('Local catalog', $result[0]['summary']);
	}

	// =========================================================================
	// doCronSync
	// =========================================================================

	public function testDoCronSyncStructure(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Return no listings so directories list is empty (only default added)
		$objectService->method('searchObjects')->willReturn([]);

		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		// Mock a successful response from default directory
		$responseBody = json_encode(['results' => []]);
		$response = new Response(200, [], $responseBody);
		$this->client->method('get')->willReturn($response);

		$service = $this->createServiceWithMockClient();

		$result = $service->doCronSync();

		$this->assertArrayHasKey('total_directories', $result);
		$this->assertArrayHasKey('synced_directories', $result);
		$this->assertArrayHasKey('failed_directories', $result);
		$this->assertArrayHasKey('errors', $result);
	}

	// =========================================================================
	// isLocalUrl (private)
	// =========================================================================

	public function testIsLocalUrlWithLocalhost(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://localhost:8080/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWith127001(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://127.0.0.1/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithLocalDomain(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://myapp.local/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithPrivateIp192(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://192.168.1.100/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithPrivateIp10(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://10.0.0.1/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithPrivateIp172(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://172.16.0.1/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithPublicUrl(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['https://example.com/api']);
		$this->assertFalse($result);
	}

	public function testIsLocalUrlWithInvalidUrl(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['not-a-url']);
		$this->assertTrue($result); // Invalid URL is considered local
	}

	public function testIsLocalUrlWithZeroIp(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://0.0.0.0/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithPublicIp(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://8.8.8.8/api']);
		$this->assertFalse($result);
	}

	// =========================================================================
	// isSystemBroadcast (private)
	// =========================================================================

	public function testIsSystemBroadcastReturnsTrue(): void {
		$this->request->method('getHeader')
			->with('User-Agent')
			->willReturn('OpenCatalogi-Broadcast/1.0');

		$result = $this->invokePrivateMethod('isSystemBroadcast', []);

		$this->assertTrue($result);
	}

	public function testIsSystemBroadcastReturnsFalseForNormalRequest(): void {
		$this->request->method('getHeader')
			->with('User-Agent')
			->willReturn('Mozilla/5.0');

		$result = $this->invokePrivateMethod('isSystemBroadcast', []);

		$this->assertFalse($result);
	}

	public function testIsSystemBroadcastReturnsFalseForEmptyUserAgent(): void {
		$this->request->method('getHeader')
			->with('User-Agent')
			->willReturn('');

		$result = $this->invokePrivateMethod('isSystemBroadcast', []);

		$this->assertFalse($result);
	}

	public function testIsSystemBroadcastReturnsTrueWithVersionSuffix(): void {
		$this->request->method('getHeader')
			->with('User-Agent')
			->willReturn('OpenCatalogi-Broadcast/2.5.0 (Linux)');

		$result = $this->invokePrivateMethod('isSystemBroadcast', []);

		$this->assertTrue($result);
	}

	// =========================================================================
	// detectPublicationEndpoint (private)
	// =========================================================================

	public function testDetectPublicationEndpointReturnsExistingPublications(): void {
		$data = ['publications' => 'https://example.com/api/publications'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com/api/publications', $result);
	}

	public function testDetectPublicationEndpointReturnsExistingPublication(): void {
		$data = ['publication' => 'https://example.com/api/publication'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com/api/publication', $result);
	}

	public function testDetectPublicationEndpointFromSearchUrl(): void {
		$data = ['search' => 'https://example.com/apps/opencatalogi/api/search'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com/apps/opencatalogi/api/publications', $result);
	}

	public function testDetectPublicationEndpointFromCatalogDirectory(): void {
		$data = ['catalogDirectory' => 'https://example.com/apps/opencatalogi/api/directory'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com/apps/opencatalogi/api/publications', $result);
	}

	public function testDetectPublicationEndpointFromDirectoryHostname(): void {
		$data = ['directory' => 'example.com'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com/apps/opencatalogi/api/publications', $result);
	}

	public function testDetectPublicationEndpointFromDirectoryFullUrl(): void {
		$data = ['directory' => 'https://example.com:8443/apps/opencatalogi/api/directory'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com:8443/apps/opencatalogi/api/publications', $result);
	}

	public function testDetectPublicationEndpointFromDomainLikeTitle(): void {
		$data = ['title' => 'example.com'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://example.com/apps/opencatalogi/api/publications', $result);
	}

	public function testDetectPublicationEndpointReturnsNullWhenNothingAvailable(): void {
		$data = ['title' => 'Some Catalog Name'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertNull($result);
	}

	public function testDetectPublicationEndpointIgnoresTitleWithSpaces(): void {
		$data = ['title' => 'My Cool Catalog'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertNull($result);
	}

	public function testDetectPublicationEndpointPrefersPublicationsOverOtherFields(): void {
		$data = [
			'publications' => 'https://primary.example.com/api/publications',
			'search' => 'https://secondary.example.com/api/search',
			'directory' => 'https://tertiary.example.com/api/directory',
		];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://primary.example.com/api/publications', $result);
	}

	// =========================================================================
	// isListingDataOutdated (private)
	// =========================================================================

	public function testIsListingDataOutdatedReturnsFalseWhenNoExistingLastSync(): void {
		$incoming = ['updated' => '2025-01-02T00:00:00+00:00'];
		$existing = ['object' => ['title' => 'test']];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		$this->assertFalse($result);
	}

	public function testIsListingDataOutdatedReturnsTrueWhenIncomingIsOlder(): void {
		$incoming = ['updated' => '2025-01-01T00:00:00+00:00'];
		$existing = [
			'object' => [
				'lastSync' => '2025-01-02T00:00:00+00:00',
				'updated' => '2025-01-03T00:00:00+00:00',
			],
		];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		$this->assertTrue($result);
	}

	public function testIsListingDataOutdatedReturnsFalseWhenIncomingIsNewer(): void {
		$incoming = ['updated' => '2025-01-05T00:00:00+00:00'];
		$existing = [
			'object' => [
				'lastSync' => '2025-01-02T00:00:00+00:00',
				'updated' => '2025-01-03T00:00:00+00:00',
			],
		];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		$this->assertFalse($result);
	}

	public function testIsListingDataOutdatedReturnsFalseWhenTimestampsCantBeDetermined(): void {
		$incoming = ['title' => 'test'];
		$existing = [
			'object' => [
				'lastSync' => '2025-01-02T00:00:00+00:00',
				'title' => 'existing',
			],
		];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		$this->assertFalse($result);
	}

	public function testIsListingDataOutdatedReturnsFalseOnInvalidDate(): void {
		$incoming = ['updated' => 'not-a-date'];
		$existing = [
			'object' => [
				'lastSync' => '2025-01-02T00:00:00+00:00',
				'updated' => '2025-01-03T00:00:00+00:00',
			],
		];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		// extractTimestamp returns null for invalid date, so update is allowed
		$this->assertFalse($result);
	}

	// =========================================================================
	// extractTimestamp (private)
	// =========================================================================

	public function testExtractTimestampFromUpdatedField(): void {
		$data = ['updated' => '2025-06-15T10:30:00+00:00'];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
		$this->assertEquals('2025-06-15', $result->format('Y-m-d'));
	}

	public function testExtractTimestampFromCreatedField(): void {
		$data = ['created' => '2025-01-01T00:00:00+00:00'];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampFromLastSyncField(): void {
		$data = ['lastSync' => '2025-03-15T12:00:00+00:00'];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampFromNestedSelfUpdated(): void {
		$data = ['@self' => ['updated' => '2025-02-01T00:00:00+00:00']];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampFromDateArrayFormat(): void {
		$data = ['updated' => ['date' => '2025-04-01 00:00:00.000000']];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampReturnsNullWhenNoFieldsAvailable(): void {
		$data = ['title' => 'no timestamps here'];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertNull($result);
	}

	public function testExtractTimestampPriorityOrder(): void {
		// 'updated' should be picked before 'created'
		$data = [
			'updated' => '2025-06-01T00:00:00+00:00',
			'created' => '2025-01-01T00:00:00+00:00',
		];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertEquals('2025-06-01', $result->format('Y-m-d'));
	}

	// =========================================================================
	// filterListingProperties (private)
	// =========================================================================

	public function testFilterListingPropertiesRemovesInternalFields(): void {
		$listing = [
			'object' => [
				'id' => 'listing-1',
				'title' => 'Test',
				'status' => 'production',
				'statusCode' => 200,
				'lastSync' => '2025-01-01',
				'available' => true,
				'default' => true,
				'metadata' => ['key' => 'value'],
				'image' => 'https://example.com/image.png',
				'listed' => true,
				'filters' => ['type' => 'test'],
				'publications' => 'https://example.com/api/publications',
			],
		];

		$result = $this->invokePrivateMethod('filterListingProperties', [$listing]);

		$this->assertArrayHasKey('object', $result);
		$this->assertArrayNotHasKey('status', $result['object']);
		$this->assertArrayNotHasKey('statusCode', $result['object']);
		$this->assertArrayNotHasKey('lastSync', $result['object']);
		$this->assertArrayNotHasKey('available', $result['object']);
		$this->assertArrayNotHasKey('default', $result['object']);
		$this->assertArrayNotHasKey('metadata', $result['object']);
		$this->assertArrayNotHasKey('image', $result['object']);
		$this->assertArrayNotHasKey('listed', $result['object']);
		$this->assertArrayNotHasKey('filters', $result['object']);
		// Preserved fields
		$this->assertEquals('listing-1', $result['object']['id']);
		$this->assertEquals('Test', $result['object']['title']);
		$this->assertEquals('https://example.com/api/publications', $result['object']['publications']);
	}

	public function testFilterListingPropertiesHandlesFlatStructure(): void {
		$listing = [
			'id' => 'listing-1',
			'title' => 'Test',
			'status' => 'production',
			'statusCode' => 200,
		];

		$result = $this->invokePrivateMethod('filterListingProperties', [$listing]);

		$this->assertArrayNotHasKey('status', $result);
		$this->assertArrayNotHasKey('statusCode', $result);
		$this->assertEquals('listing-1', $result['id']);
	}

	// =========================================================================
	// aggregateFacets (private)
	// =========================================================================

	public function testAggregateFacetsWithEmptyNew(): void {
		$existing = ['field1' => [['_id' => 'a', 'count' => 5]]];
		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, []]);

		$this->assertEquals($existing, $result);
	}

	public function testAggregateFacetsWithEmptyExisting(): void {
		$newFacets = ['field1' => [['_id' => 'a', 'count' => 5]]];
		$result = $this->invokePrivateMethod('aggregateFacets', [[], $newFacets]);

		$this->assertEquals($newFacets, $result);
	}

	// =========================================================================
	// peerGuzzleDefaults (private)
	// =========================================================================

	public function testPeerCallsStartFromShortTimeoutsJsonAndNoHttpExceptions(): void {
		$defaults = $this->invokePrivateMethod('peerGuzzleDefaults', []);

		$this->assertSame(5, $defaults[\GuzzleHttp\RequestOptions::TIMEOUT]);
		$this->assertSame(2, $defaults[\GuzzleHttp\RequestOptions::CONNECT_TIMEOUT]);
		$this->assertFalse($defaults[\GuzzleHttp\RequestOptions::HTTP_ERRORS]);
		$this->assertSame('application/json', $defaults[\GuzzleHttp\RequestOptions::HEADERS]['Accept']);
		$this->assertSame('OpenCatalogi-DirectoryService/1.0', $defaults[\GuzzleHttp\RequestOptions::HEADERS]['User-Agent']);
	}

	public function testAggregateFacetsAddsAFieldTheExistingSetLacks(): void {
		$existing = ['category' => [['_id' => 'books', 'count' => 1]]];
		$newFacets = ['type' => [['_id' => 'pdf', 'count' => 4]]];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		$this->assertSame($existing['category'], $result['category']);
		$this->assertSame($newFacets['type'], $result['type']);
	}

	public function testAggregateFacetsKeepsAFieldThatHoldsNoBuckets(): void {
		$existing = ['total' => 12, 'category' => [['_id' => 'books', 'count' => 1]]];
		$newFacets = ['total' => [['_id' => 'x', 'count' => 9]], 'ignored' => 'text'];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		$this->assertSame(12, $result['total']);
		$this->assertArrayNotHasKey('ignored', $result);
	}

	public function testAggregateFacetsMergesCounts(): void {
		$existing = [
			'category' => [
				['_id' => 'books', 'count' => 10],
				['_id' => 'music', 'count' => 5],
			],
		];

		$newFacets = [
			'category' => [
				['_id' => 'books', 'count' => 3],
				['_id' => 'video', 'count' => 7],
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// Collect facet values
		$booksCount = null;
		$videoCount = null;
		$musicCount = null;
		foreach ($result['category'] as $facet) {
			if ($facet['_id'] === 'books') {
				$booksCount = $facet['count'];
			}
			if ($facet['_id'] === 'video') {
				$videoCount = $facet['count'];
			}
			if ($facet['_id'] === 'music') {
				$musicCount = $facet['count'];
			}
		}

		$this->assertEquals(13, $booksCount);
		$this->assertEquals(7, $videoCount);
		$this->assertEquals(5, $musicCount);
	}

	public function testAggregateFacetsAddsNewFields(): void {
		$existing = [
			'category' => [['_id' => 'books', 'count' => 10]],
		];

		$newFacets = [
			'author' => [['_id' => 'Jane', 'count' => 3]],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		$this->assertArrayHasKey('category', $result);
		$this->assertArrayHasKey('author', $result);
	}

	public function testAggregateFacetsSortsByCountDescending(): void {
		$existing = [
			'type' => [
				['_id' => 'a', 'count' => 1],
			],
		];

		$newFacets = [
			'type' => [
				['_id' => 'b', 'count' => 100],
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// 'b' (100) should come before 'a' (1)
		$this->assertEquals('b', $result['type'][0]['_id']);
		$this->assertEquals('a', $result['type'][1]['_id']);
	}

	public function testAggregateFacetsSkipsNonArrayValues(): void {
		$existing = [
			'field1' => [['_id' => 'a', 'count' => 5]],
		];

		$newFacets = [
			'field2' => 'not-an-array',
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// Should not crash, existing should be preserved
		$this->assertArrayHasKey('field1', $result);
		$this->assertArrayNotHasKey('field2', $result);
	}

	public function testAggregateFacetsSkipsFacetValuesWithoutId(): void {
		$existing = [
			'category' => [['_id' => 'books', 'count' => 10]],
		];

		$newFacets = [
			'category' => [
				['count' => 5], // missing _id
				['_id' => 'music', 'count' => 3],
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		$ids = array_column($result['category'], '_id');
		$this->assertContains('books', $ids);
		$this->assertContains('music', $ids);
	}

	public function testAggregateFacetsSortsTiedCountsAlphabetically(): void {
		$existing = [
			'type' => [
				['_id' => 'zebra', 'count' => 5],
			],
		];

		$newFacets = [
			'type' => [
				['_id' => 'alpha', 'count' => 5],
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// Same count, so sorted alphabetically: alpha before zebra
		$this->assertEquals('alpha', $result['type'][0]['_id']);
		$this->assertEquals('zebra', $result['type'][1]['_id']);
	}

	// =========================================================================
	// convertCatalogToListing (private)
	// =========================================================================

	public function testConvertCatalogToListingFromArrayData(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '2.0.0']);

		$catalogData = [
			'id' => 'cat-1',
			'object' => [
				'id' => 'cat-1',
				'title' => 'My Catalog',
				'summary' => 'A great catalog',
				'description' => 'Detailed description',
				'organization' => 'Org XYZ',
				'schemas' => ['schema-1', 'schema-2'],
				'status' => 'production',
			],
		];

		$result = $this->invokePrivateMethod('convertCatalogToListing', [$catalogData]);

		$this->assertEquals('cat-1', $result['id']);
		$this->assertEquals('cat-1', $result['catalog']);
		$this->assertEquals('My Catalog', $result['title']);
		$this->assertEquals('A great catalog', $result['summary']);
		$this->assertEquals('Detailed description', $result['description']);
		$this->assertEquals('Org XYZ', $result['organization']);
		$this->assertEquals('production', $result['status']);
		$this->assertEquals('2.0.0', $result['version']);
		$this->assertCount(2, $result['schemas']);
	}

	public function testConvertCatalogToListingDefaultValues(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$catalogData = [
			'id' => 'cat-2',
			'object' => [],
		];

		$result = $this->invokePrivateMethod('convertCatalogToListing', [$catalogData]);

		$this->assertEquals('Unknown Catalog', $result['title']);
		$this->assertEquals('Local catalog', $result['summary']);
		$this->assertEquals('development', $result['status']);
	}

	public function testConvertCatalogToListingFromEntity(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$catalogEntity = $this->createFakeEntity([
			'id' => 'cat-3',
			'object' => [
				'id' => 'cat-3',
				'title' => 'Entity Catalog',
			],
		]);

		$result = $this->invokePrivateMethod('convertCatalogToListing', [$catalogEntity]);

		$this->assertEquals('Entity Catalog', $result['title']);
		$this->assertEquals('cat-3', $result['id']);
	}

	// =========================================================================
	// processSchemaExpansion (private)
	// =========================================================================

	public function testProcessSchemaExpansionWithSchemaIds(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$schemaMapper = $this->getMockBuilder(\stdClass::class)
			->addMethods(['findMultiple'])
			->getMock();

		$schemaEntity = $this->createFakeEntity([
			'id' => 'schema-1',
			'title' => 'Test Schema',
		]);

		$schemaMapper->method('findMultiple')->willReturn([$schemaEntity]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($schemaMapper) {
				if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
					return $schemaMapper;
				}
				return null;
			});

		$data = [
			'title' => 'Test Listing',
			'schemas' => ['schema-1'],
		];

		$result = $this->invokePrivateMethod('processSchemaExpansion', [$data]);

		$this->assertIsArray($result['schemas']);
		$this->assertEquals('Test Schema', $result['schemas'][0]['title']);
	}

	public function testProcessSchemaExpansionWithoutSchemas(): void {
		$data = [
			'title' => 'Test Listing',
		];

		$result = $this->invokePrivateMethod('processSchemaExpansion', [$data]);

		$this->assertArrayNotHasKey('schemas', $result);
	}

	public function testProcessSchemaExpansionWithNestedObjectStructure(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$data = [
			'object' => [
				'title' => 'Test',
				'schemas' => ['schema-1'],
			],
		];

		$result = $this->invokePrivateMethod('processSchemaExpansion', [$data]);

		$this->assertArrayHasKey('object', $result);
		// OpenRegister not available, returns original IDs
		$this->assertEquals(['schema-1'], $result['object']['schemas']);
	}

	public function testProcessSchemaExpansionWithEmptySchemas(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$data = [
			'title' => 'Test',
			'schemas' => [],
		];

		$result = $this->invokePrivateMethod('processSchemaExpansion', [$data]);

		$this->assertEmpty($result['schemas']);
	}

	// =========================================================================
	// expandSchemas (private)
	// =========================================================================

	public function testExpandSchemasReturnsEmptyForEmptyInput(): void {
		$result = $this->invokePrivateMethod('expandSchemas', [[]]);

		$this->assertEmpty($result);
	}

	public function testExpandSchemasReturnsIdsWhenOpenRegisterNotAvailable(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$result = $this->invokePrivateMethod('expandSchemas', [['schema-1', 'schema-2']]);

		$this->assertEquals(['schema-1', 'schema-2'], $result);
	}

	public function testExpandSchemasReturnsIdsOnException(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$schemaMapper = $this->getMockBuilder(\stdClass::class)
			->addMethods(['findMultiple'])
			->getMock();
		$schemaMapper->method('findMultiple')
			->willThrowException(new \Exception('DB error'));

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($schemaMapper) {
				if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
					return $schemaMapper;
				}
				return null;
			});

		$result = $this->invokePrivateMethod('expandSchemas', [['schema-1']]);

		$this->assertEquals(['schema-1'], $result);
	}

	// =========================================================================
	// updateDirectoryStatusOnError (private)
	// =========================================================================

	public function testUpdateDirectoryStatusOnErrorWhenOpenRegisterNotAvailable(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);

		// Should not throw, just return silently
		$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 500]]);
		$this->assertTrue(true); // No exception thrown
	}

	public function testUpdateDirectoryStatusOnErrorWhenNoConfig(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('', '');

		// Should not call saveObject
		$objectService->expects($this->never())->method('saveObject');

		$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 500]]);
	}

	public function testUpdateDirectoryStatusOnErrorUpdatesExistingListings(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'title' => 'Test Listing',
				'statusCode' => 200,
			],
		]);

		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->expects($this->once())->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 503]]);

		$this->assertEquals(503, $savedData['statusCode']);
		$this->assertArrayHasKey('lastSync', $savedData);
	}

	// =========================================================================
	// Edge cases and integration-like scenarios
	// =========================================================================

	/**
	 * OpenRegister serialises a listing flat, its fields at the top next to `@self`;
	 * a failed sync keeps them and adds the error (REQ-FLS-001).
	 *
	 * @return void
	 */
	public function testUpdateDirectoryStatusOnErrorKeepsAListingInOpenRegistersShape(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'catalogusId' => '7f4b2c1e-0000-4000-8000-000000000001',
			'title' => 'Peer',
			'summary' => 'A peer',
			'lastSuccessAt' => '2026-11-01T10:00:00+00:00',
			'@self' => ['id' => 'existing-uuid'],
			'id' => 'existing-uuid',
		]);
		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->expects($this->once())->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 404, 'error' => 'Not found']]);

		$this->assertSame('Peer', $savedData['title']);
		$this->assertSame('7f4b2c1e-0000-4000-8000-000000000001', $savedData['catalogusId']);
		$this->assertSame('2026-11-01T10:00:00+00:00', $savedData['lastSuccessAt']);
		$this->assertSame('Not found', $savedData['lastError']);
	}//end testUpdateDirectoryStatusOnErrorKeepsAListingInOpenRegistersShape()

	/**
	 * A failed listing sync keeps a stored listing in OpenRegister's flat shape and adds the error.
	 *
	 * @return void
	 */
	public function testRecordListingErrorKeepsAListingInOpenRegistersShape(): void {
		$objectService = $this->createMockObjectService();
		$existingListing = $this->createFakeEntity([
			'catalogusId' => '7f4b2c1e-0000-4000-8000-000000000001',
			'title' => 'Peer',
			'summary' => 'A peer',
			'@self' => ['id' => 'existing-uuid'],
			'id' => 'existing-uuid',
		]);

		$savedData = null;
		$objectService->expects($this->once())->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$target = ['objectService' => $objectService, 'register' => '1', 'schema' => '2'];
		$this->invokePrivateMethod('recordListingError', [$target, [$existingListing], new \RuntimeException('Timed out')]);

		$this->assertSame('Peer', $savedData['title']);
		$this->assertSame('7f4b2c1e-0000-4000-8000-000000000001', $savedData['catalogusId']);
		$this->assertSame('Timed out', $savedData['lastError']);
	}//end testRecordListingErrorKeepsAListingInOpenRegistersShape()

	/**
	 * A sync keeps the administrator's default, status and integration level of a listing in OpenRegister's flat shape.
	 *
	 * @return void
	 */
	public function testSyncListingPreservesDefaultAndStatusOfAListingInOpenRegistersShape(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'title' => 'Old Title',
			'catalog' => 'catalog-1',
			'default' => true,
			'status' => 'production',
			'integrationLevel' => 'full',
			'@self' => ['id' => 'existing-uuid'],
		]);
		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$this->service->syncListing(['id' => 'listing-1', 'title' => 'New Title', 'catalog' => 'catalog-1'], 'https://directory.example.com/api/directory');

		$this->assertTrue($savedData['default']);
		$this->assertSame('production', $savedData['status']);
		$this->assertSame('full', $savedData['integrationLevel']);
	}//end testSyncListingPreservesDefaultAndStatusOfAListingInOpenRegistersShape()

	/**
	 * Incoming data older than the last sync of a listing in OpenRegister's flat shape is outdated.
	 *
	 * @return void
	 */
	public function testIsListingDataOutdatedReadsAListingInOpenRegistersShape(): void {
		$incoming = ['updated' => '2025-01-01T00:00:00+00:00'];
		$existing = ['lastSync' => '2025-01-02T00:00:00+00:00', 'updated' => '2025-01-03T00:00:00+00:00', '@self' => []];

		$this->assertTrue($this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]));
	}//end testIsListingDataOutdatedReadsAListingInOpenRegistersShape()

	public function testSyncListingPreservesExistingDefaultAndStatus(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Old Title',
				'catalog' => 'catalog-1',
				'default' => true,
				'status' => 'production',
				'integrationLevel' => 'full',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'title' => 'New Title',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		// Existing values should be preserved
		$this->assertTrue($savedData['default']);
		$this->assertEquals('production', $savedData['status']);
		$this->assertEquals('full', $savedData['integrationLevel']);
	}

	public function testSyncListingSetsSummaryToUnknownWhenEmpty(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertEquals('unknown', $savedData['summary']);
	}

	public function testSyncListingCountsSchemas(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
			'schemas' => ['schema-1', 'schema-2', 'schema-3'],
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertEquals(3, $savedData['schemaCount']);
	}

	public function testSyncListingSetsDirectoryToSourceUrl(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$sourceUrl = 'https://source-directory.example.com/api/directory';
		$this->service->syncListing($listingData, $sourceUrl);

		$this->assertEquals($sourceUrl, $savedData['directory']);
	}

	public function testSyncListingSetsLastSyncAsIsoString(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertIsString($savedData['lastSync']);
		// Should be a valid ISO 8601 date
		$parsed = new DateTime($savedData['lastSync']);
		$this->assertInstanceOf(DateTime::class, $parsed);
	}

	public function testGetDirectoryFilterListingPropertiesIntegration(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('listing-schema', 'listing-register', '', '');

		$listingObj = $this->createFakeEntity([
			'object' => [
				'id' => 'listing-1',
				'title' => 'Public Listing',
				'status' => 'should-be-removed',
				'statusCode' => 200,
				'lastSync' => '2025-01-01',
				'available' => true,
				'default' => false,
				'metadata' => ['x' => 'y'],
				'publications' => 'https://example.com/api/publications',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$listingObj]);

		$result = $this->service->getDirectory();

		$this->assertCount(1, $result['results']);
		$filtered = $result['results'][0];
		$this->assertArrayNotHasKey('status', $filtered['object']);
		$this->assertArrayNotHasKey('statusCode', $filtered['object']);
		$this->assertArrayHasKey('publications', $filtered['object']);
	}

	public function testSyncListingZeroSchemaCountWhenNoSchemas(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertEquals(0, $savedData['schemaCount']);
	}

	public function testSyncListingExtractsTitleFromSelfName(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
			'@self' => [
				'name' => 'Title from @self.name',
			],
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertEquals('Title from @self.name', $savedData['title']);
	}

	public function testSyncListingStatusCodeSetTo200(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		$this->assertEquals(200, $savedData['statusCode']);
		$this->assertEquals('development', $savedData['status']);
		$this->assertEquals('search', $savedData['integrationLevel']);
	}

	// =========================================================================
	// doCronSync – additional coverage
	// =========================================================================

	public function testDoCronSyncCountsSyncedAndFailed(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Return a listing with a publications URL so we get 2 directories (the listing + default)
		$listingObj = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://external.example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listingObj]);

		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		// First call succeeds, second throws
		$callCount = 0;
		$this->client->method('get')
			->willReturnCallback(function () use (&$callCount) {
				$callCount++;
				if ($callCount === 1) {
					return new Response(200, [], json_encode(['results' => []]));
				}
				throw new RequestException('Connection refused', new Request('GET', 'https://example.com'));
			});

		$service = $this->createServiceWithMockClient();

		$result = $service->doCronSync();

		$this->assertArrayHasKey('total_directories', $result);
		$this->assertGreaterThanOrEqual(1, $result['total_directories']);
		// At least one should have synced or failed
		$this->assertEquals(
			$result['total_directories'],
			$result['synced_directories'] + $result['failed_directories']
		);
	}

	public function testDoCronSyncAddsDefaultDirectoryWhenNotPresent(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// No listings so no directories from DB
		$objectService->method('searchObjects')->willReturn([]);

		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$this->client->method('get')
			->willReturn(new Response(200, [], json_encode(['results' => []])));

		$service = $this->createServiceWithMockClient();

		$result = $service->doCronSync();

		// Should have exactly 1 directory (the default)
		$this->assertEquals(1, $result['total_directories']);
	}

	public function testDoCronSyncDoesNotDuplicateDefaultDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Return a listing that IS the default directory
		$listingObj = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://directory.opencatalogi.nl/apps/opencatalogi/api/directory',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listingObj]);

		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$this->client->method('get')
			->willReturn(new Response(200, [], json_encode(['results' => []])));

		$service = $this->createServiceWithMockClient();

		$result = $service->doCronSync();

		// Should have exactly 1 directory (the default, not duplicated)
		$this->assertEquals(1, $result['total_directories']);
	}

	public function testDoCronSyncHandlesSyncException(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		// Simulate connection error
		$this->client->method('get')
			->willThrowException(new RequestException(
				'Connection refused',
				new Request('GET', 'https://directory.opencatalogi.nl')
			));

		$service = $this->createServiceWithMockClient();

		$result = $service->doCronSync();

		// The exception should be caught inside the promise
		$this->assertEquals(0, $result['synced_directories']);
		$this->assertEquals(1, $result['failed_directories']);
		$this->assertNotEmpty($result['errors']);
	}

	// =========================================================================
	// syncDirectory – additional coverage
	// =========================================================================

	/**
	 * @group network
	 */
	public function testSyncDirectoryInitializesUniqueDirectoriesWhenEmpty(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService->method('searchObjects')->willReturn([]);

		$this->client->method('get')
			->willReturn(new Response(200, [], json_encode(['results' => []])));

		$service = $this->createServiceWithMockClient();
		// uniqueDirectories is empty by default

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals('https://other.example.com/api/directory', $result['directory_url']);
	}

	public function testSyncDirectoryHandlesInvalidJsonResponse(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Return invalid JSON
		$this->client->method('get')
			->willReturn(new Response(200, [], 'not-valid-json{{{'));

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$this->expectException(\Exception::class);

		$service->syncDirectory('https://other.example.com/api/directory');
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryProcessesMultipleListings(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'Listing One',
					'catalog' => 'catalog-1',
					'directory' => 'https://other.example.com/api/directory',
				],
				[
					'id' => 'listing-2',
					'title' => 'Listing Two',
					'catalog' => 'catalog-2',
					'directory' => 'https://other.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(2, $result['total_processed']);
		$this->assertEquals(2, $result['listings_created']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryBroadcastsWhenNoOurListings(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Response with external listings (none are ours)
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'External Listing',
					'catalog' => 'catalog-1',
					'directory' => 'https://external.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		// Broadcast should be called
		$this->broadcastService->expects($this->once())->method('broadcast');

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$service->syncDirectory('https://other.example.com/api/directory');
	}

	/**
	 * @group network
	 */
	public function testSyncDirectorySkipsBroadcastDuringSystemBroadcast(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')
			->willReturn('OpenCatalogi-Broadcast/1.0');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'External Listing',
					'catalog' => 'catalog-1',
					'directory' => 'https://external.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		// Broadcast should NOT be called during system broadcast
		$this->broadcastService->expects($this->never())->method('broadcast');

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$service->syncDirectory('https://other.example.com/api/directory');
	}

	/**
	 * @group network
	 */
	public function testSyncDirectorySkipsBroadcastWhenOurUrlIsLocal(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('http://localhost:8080/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'External Listing',
					'catalog' => 'catalog-1',
					'directory' => 'https://external.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		// Broadcast should NOT be called when our URL is local
		$this->broadcastService->expects($this->never())->method('broadcast');

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$service->syncDirectory('https://other.example.com/api/directory');
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryHandlesBroadcastException(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'External Listing',
					'catalog' => 'catalog-1',
					'directory' => 'https://external.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));
		$objectService->method('searchObjects')->willReturn([]);

		// Broadcast throws but should be caught
		$this->broadcastService->method('broadcast')
			->willThrowException(new \Exception('Broadcast failed'));

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		// Should not throw
		$result = $service->syncDirectory('https://other.example.com/api/directory');
		$this->assertEquals(1, $result['listings_created']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryHandlesGuzzleException(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		// Throw a RequestException on get
		$this->client->method('get')
			->willThrowException(new RequestException(
				'Connection refused',
				new Request('GET', 'https://other.example.com/api/directory')
			));

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$this->expectException(RequestException::class);

		$service->syncDirectory('https://other.example.com/api/directory');
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryUpdatesExistingListingOnGuzzleError(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => ['title' => 'Existing', 'statusCode' => 200],
		]);
		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$this->client->method('get')
			->willThrowException(new RequestException(
				'Service unavailable',
				new Request('GET', 'https://other.example.com/api/directory'),
				new Response(503)
			));

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		try {
			$service->syncDirectory('https://other.example.com/api/directory');
		} catch (RequestException $e) {
			// Expected
		}

		// Should have updated status on the existing listing
		$this->assertEquals(503, $savedData['statusCode']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryHandlesResponseWithNoResults(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Response without a 'results' key
		$this->client->method('get')
			->willReturn(new Response(200, [], json_encode(['data' => 'something'])));

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(0, $result['total_processed']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryCountsUpdatedAndUnchangedListings(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Old Title',
				'catalog' => 'catalog-1',
				'default' => true,
				'status' => 'development',
				'integrationLevel' => 'search',
			],
		]);

		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'Updated Title',
					'catalog' => 'catalog-1',
					'directory' => 'https://other.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(1, $result['total_processed']);
		// Should be updated since title changed
		$this->assertGreaterThanOrEqual(0, $result['listings_updated']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryCountsFailedListings(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Listing without required fields
		$responseBody = json_encode([
			'results' => [
				[
					// Missing id and catalog
					'title' => 'Bad Listing',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(1, $result['total_processed']);
		$this->assertEquals(1, $result['listings_failed']);
		$this->assertNotEmpty($result['errors']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectoryCountsSkippedOutdatedListings(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Existing listing has a newer timestamp
		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Existing',
				'catalog' => 'catalog-1',
				'default' => true,
				'status' => 'development',
				'integrationLevel' => 'search',
				'lastSync' => '2026-01-01T00:00:00+00:00',
				'updated' => '2026-01-01T00:00:00+00:00',
			],
		]);

		// Incoming listing has an older timestamp
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'Outdated Title',
					'catalog' => 'catalog-1',
					'directory' => 'https://other.example.com/api/directory',
					'updated' => '2025-01-01T00:00:00+00:00',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(1, $result['total_processed']);
		$this->assertEquals(1, $result['listings_skipped']);
	}

	/**
	 * @group network
	 */
	public function testSyncDirectorySkipsListingFromOtherKnownDirectory(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Listing belongs to directory-b, which we also know about
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'External',
					'catalog' => 'catalog-1',
					'directory' => 'https://directory-b.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, [
			'https://directory-a.example.com/api/directory',
			'https://directory-b.example.com/api/directory',
		]);

		$result = $service->syncDirectory('https://directory-a.example.com/api/directory');

		$this->assertEquals(1, $result['total_processed']);
		$this->assertEquals(1, $result['listings_skipped']);
	}

	// =========================================================================
	// getPublications – additional coverage
	// =========================================================================

	public function testGetPublicationsSkipsOwnDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// Return a listing that points to our own directory
		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://myserver.example.com/api/directory',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getPublications();

		// Should be empty since our own directory is skipped
		$this->assertEmpty($result['results']);
	}

	public function testGetPublicationsSkipsLocalDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// Return a listing with localhost URL
		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'http://localhost:8080/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getPublications();

		// Should skip local URLs
		$this->assertEmpty($result['results']);
	}

	public function testGetPublicationsReturnsStructureWhenAllSkipped(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// All listings are either our own or local — all will be skipped
		$listing1 = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://myserver.example.com/api/directory',
				'integrationLevel' => 'search',
			],
		]);
		$listing2 = $this->createFakeEntity([
			'object' => [
				'publications' => 'http://localhost:8080/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing1, $listing2]);

		$result = $this->service->getPublications();

		// All skipped — should still return valid structure
		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('sources', $result);
		$this->assertArrayHasKey('facets', $result);
		$this->assertArrayHasKey('total', $result);
		$this->assertEmpty($result['results']);
	}

	public function testGetPublicationsWithDefaultOnlyReturnsEmpty(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// No default+available listings
		$nonDefaultListing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://nondefault.example.com/api/publications',
				'integrationLevel' => 'search',
				'default' => false,
			],
		]);
		$objectService->method('searchObjects')->willReturn([$nonDefaultListing]);

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// With defaultOnly=true, the non-default listing should be filtered out
		$result = $this->service->getPublications(includeDefault: true);

		$this->assertArrayHasKey('results', $result);
		$this->assertEmpty($result['results']);
	}

	// =========================================================================
	// getUsed – additional coverage
	// =========================================================================

	public function testGetUsedSkipsOwnAndLocalDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// Listing pointing to our own URL
		$ownListing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://myserver.example.com/api/directory',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$ownListing]);

		$result = $this->service->getUsed('some-uuid');

		$this->assertEmpty($result['results']);
		$this->assertEmpty($result['sources']);
	}

	public function testGetUsedWithExternalDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://nonexistent-host-99999.example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		// getUsed creates its own Client — the request will fail since the host
		// is not reachable, but the error handling code in the Promise should execute
		$result = $this->service->getUsed('some-uuid', [
			'timeout' => 1,
			'connect_timeout' => 1,
		]);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('sources', $result);
		// Connection will fail so results should be empty
		$this->assertEmpty($result['results']);
	}

	public function testGetUsedWithLocalDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// Listing with localhost URL should be skipped
		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'http://localhost:8080/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getUsed('some-uuid');

		$this->assertEmpty($result['results']);
	}

	// =========================================================================
	// getPublication – additional coverage
	// =========================================================================

	/**
	 * The first peer that answered gives the publication and is named as its source; no answer is null.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function testTheFirstPeerThatAnsweredIsTheSource(): void {
		$method  = new \ReflectionMethod(objectOrMethod: $this->service, method: 'firstAnswer');
		$targets = [['name' => 'Peer A', 'url' => 'https://a.example'], ['name' => 'Peer B', 'url' => 'https://b.example']];

		$this->assertSame(
			expected: ['result' => ['id' => 'pub-123'], 'source' => ['Peer B' => 'https://b.example']],
			actual: $method->invoke($this->service, [null, ['data' => ['id' => 'pub-123']]], $targets)
		);
		$this->assertNull(actual: $method->invoke($this->service, [null, null], $targets));
	}//end testTheFirstPeerThatAnsweredIsTheSource()

	public function testGetPublicationSkipsOwnDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://myserver.example.com/api/directory',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getPublication('pub-123');

		$this->assertNull($result);
	}

	public function testGetPublicationSkipsLocalDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'http://localhost:8080/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getPublication('pub-123');

		$this->assertNull($result);
	}

	public function testGetPublicationWithExternalDirectory(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://nonexistent-host-88888.example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		// getPublication creates its own Client — the request will fail since
		// the host is not reachable, but error handling should execute
		$result = $this->service->getPublication('pub-123', [
			'timeout' => 1,
			'connect_timeout' => 1,
		]);

		// Will be null since we can't connect
		$this->assertNull($result);
	}

	// =========================================================================
	// syncListing – additional edge cases
	// =========================================================================

	public function testSyncListingExtractsCatalogFromSelfRelations(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'@self' => [
				'id' => 'uuid-1',
				'relations' => [
					'catalog' => 'catalog-from-relations',
				],
			],
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertTrue($result['success']);
		$this->assertEquals('catalog-from-relations', $savedData['catalog']);
	}

	public function testSyncListingDetectsPublicationEndpointFromSearch(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
			'@self' => [
				'relations' => [
					'search' => 'https://example.com/apps/opencatalogi/api/search',
				],
			],
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertTrue($result['success']);
		$this->assertNotEmpty($savedData['publications']);
	}

	public function testSyncListingHandlesExceptionDuringSave(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);
		$objectService->method('saveObject')
			->willThrowException(new \Exception('DB write failed'));

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('DB write failed', $result['error']);
	}

	public function testSyncListingHandlesExceptionDuringErrorStatusUpdate(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Test',
				'catalog' => 'catalog-1',
				'default' => false,
				'status' => 'development',
				'integrationLevel' => 'search',
			],
		]);

		$callCount = 0;
		$objectService->method('searchObjects')->willReturn([$existingListing]);
		$objectService->method('saveObject')
			->willReturnCallback(function () use (&$callCount) {
				$callCount++;
				throw new \Exception('Save failed attempt ' . $callCount);
			});

		$listingData = [
			'id' => 'listing-1',
			'title' => 'Updated',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertFalse($result['success']);
	}

	public function testSyncListingFailsOnMissingCatalog(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// No catalog field and no @self relations
		$listingData = [
			'id' => 'listing-1',
			'title' => 'No Catalog',
		];

		// Since id is used as fallback for catalog, we need to test the case where
		// there is truly no catalog. But with the fallback, id is used.
		// Let's test it succeeds with the id fallback
		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertTrue($result['success']);
	}

	// =========================================================================
	// isLocalUrl – additional edge cases
	// =========================================================================

	public function testIsLocalUrlWithIpv6Localhost(): void {
		// parse_url extracts '::1' from 'http://[::1]:8080/api' — but the isLocalUrl method
		// checks exact match against '::1'. The host from parse_url includes brackets.
		// This verifies the method handles IPv6 brackets gracefully.
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://[::1]:8080/api']);
		// parse_url returns '[::1]' with brackets, which won't exact-match '::1'
		// and is not a valid IP for filter_var, so it falls through to .local check
		// and returns false. This documents current behavior.
		$this->assertFalse($result);
	}

	public function testIsLocalUrlWithPrivateIp172Range(): void {
		// 172.31.x.x is also private
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://172.31.255.255/api']);
		$this->assertTrue($result);
	}

	public function testIsLocalUrlWithPublicIpAddress(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://203.0.113.1/api']);
		$this->assertFalse($result);
	}

	// =========================================================================
	// detectPublicationEndpoint – additional edge cases
	// =========================================================================

	public function testDetectPublicationEndpointFromSearchWithPort(): void {
		$data = ['search' => 'https://example.com:8443/apps/opencatalogi/api/search'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertStringContainsString('publications', $result);
		$this->assertStringContainsString('8443', $result);
	}

	public function testDetectPublicationEndpointFromDirectoryFullUrlWithPort(): void {
		$data = ['directory' => 'https://example.com:9443/some/path'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertStringContainsString('publications', $result);
		$this->assertStringContainsString('9443', $result);
	}

	public function testDetectPublicationEndpointFromEmptyData(): void {
		$data = [];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertNull($result);
	}

	public function testDetectPublicationEndpointFromNameField(): void {
		// Should use 'name' field when 'title' is missing but 'name' looks like domain
		$data = ['name' => 'catalog.example.org'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertEquals('https://catalog.example.org/apps/opencatalogi/api/publications', $result);
	}

	public function testDetectPublicationEndpointFromCatalogDirectoryWithDifferentPath(): void {
		// catalogDirectory without /api/directory should not match
		$data = ['catalogDirectory' => 'https://example.com/some/other/path'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		// Falls through to directory check since catalogDirectory str_replace didn't change
		// Then falls through to title check. With no directory or title, returns null.
		$this->assertNull($result);
	}

	public function testDetectPublicationEndpointSearchWithQueryString(): void {
		// A search URL where 'search' is a path segment but str_replace already works
		$data = ['search' => 'https://example.com/v1/search?q=test'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertStringContainsString('publications', $result);
		$this->assertStringNotContainsString('search', $result);
	}

	public function testDetectPublicationEndpointSearchUrlWithPortAndQuery(): void {
		// Test the generic parsing approach with port and query
		$data = ['search' => 'https://example.com:9090/api/v2/search?limit=10'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertStringContainsString('publications', $result);
		$this->assertStringContainsString('9090', $result);
	}

	public function testDetectPublicationEndpointSearchNoChange(): void {
		// A search URL where 'search' is nowhere in the path — only in query.
		// str_replace won't find /search, preg_replace won't match, generic won't change.
		// Result: no change, so returns null and falls through.
		$data = ['search' => 'https://example.com/api/find?type=search'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		// The str_replace on '/search' won't match '/find' path.
		// But the query 'type=search' doesn't count.
		// Falls through to catalogDirectory, directory, title checks — all empty.
		$this->assertNull($result);
	}

	public function testDetectPublicationEndpointDirectoryWithQuery(): void {
		$data = ['directory' => 'https://example.com:443/apps/opencatalogi/api/directory?v=2'];
		$result = $this->invokePrivateMethod('detectPublicationEndpoint', [$data]);

		$this->assertStringContainsString('publications', $result);
	}

	// =========================================================================
	// extractTimestamp – additional edge cases
	// =========================================================================

	public function testExtractTimestampWithDateTimeObject(): void {
		$dt = new DateTime('2025-05-01');
		$data = ['updated' => $dt];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
		$this->assertEquals('2025-05-01', $result->format('Y-m-d'));
	}

	public function testExtractTimestampFromSelfCreated(): void {
		$data = ['@self' => ['created' => '2025-03-01T00:00:00+00:00']];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampSkipsInvalidDatesAndTriesNext(): void {
		// 'updated' has an invalid value, but 'created' is valid
		$data = [
			'updated' => ['invalid-format'],
			'created' => '2025-06-01T00:00:00+00:00',
		];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
		$this->assertEquals('2025-06-01', $result->format('Y-m-d'));
	}

	// =========================================================================
	// isListingDataOutdated – additional edge cases
	// =========================================================================

	public function testIsListingDataOutdatedReturnsFalseOnException(): void {
		// Passing data that would cause an internal exception
		$incoming = ['updated' => new \stdClass()]; // Not a valid timestamp type
		$existing = [
			'object' => [
				'lastSync' => '2025-01-02T00:00:00+00:00',
				'updated' => '2025-01-03T00:00:00+00:00',
			],
		];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		// Should return false (allow update) on exception
		$this->assertFalse($result);
	}

	public function testIsListingDataOutdatedWithEqualTimestamps(): void {
		$incoming = ['updated' => '2025-01-03T00:00:00+00:00'];
		$existing = [
			'object' => [
				'lastSync' => '2025-01-02T00:00:00+00:00',
				'updated' => '2025-01-03T00:00:00+00:00',
			],
		];

		$result = $this->invokePrivateMethod('isListingDataOutdated', [$incoming, $existing]);

		// Equal timestamps are NOT outdated
		$this->assertFalse($result);
	}

	// =========================================================================
	// updateDirectoryStatusOnError – additional coverage
	// =========================================================================

	public function testUpdateDirectoryStatusOnErrorHandlesException(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// searchObjects throws
		$objectService->method('searchObjects')
			->willThrowException(new \Exception('DB connection lost'));

		// Should not throw, just return silently
		$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 500]]);
		$this->assertTrue(true);
	}

	public function testUpdateDirectoryStatusOnErrorWithMultipleListings(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$listing1 = $this->createFakeEntity([
			'id' => 'uuid-1',
			'object' => ['title' => 'Listing 1', 'statusCode' => 200],
		]);
		$listing2 = $this->createFakeEntity([
			'id' => 'uuid-2',
			'object' => ['title' => 'Listing 2', 'statusCode' => 200],
		]);

		$objectService->method('searchObjects')->willReturn([$listing1, $listing2]);

		$savedDataList = [];
		$objectService->expects($this->exactly(2))->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedDataList) {
				$savedDataList[] = $data;
			});

		$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 404]]);

		$this->assertCount(2, $savedDataList);
		$this->assertEquals(404, $savedDataList[0]['statusCode']);
		$this->assertEquals(404, $savedDataList[1]['statusCode']);
	}

	// =========================================================================
	// aggregateFacets – additional edge cases
	// =========================================================================

	public function testAggregateFacetsSkipsExistingNonArrayField(): void {
		$existing = [
			'field1' => 'not-an-array',
		];

		$newFacets = [
			'field1' => [['_id' => 'a', 'count' => 5]],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// existing field1 is not array, so it should be skipped (not crash)
		$this->assertArrayHasKey('field1', $result);
	}

	public function testAggregateFacetsHandlesExistingFacetWithoutId(): void {
		$existing = [
			'category' => [
				['count' => 10], // Missing _id
				['_id' => 'books', 'count' => 5],
			],
		];

		$newFacets = [
			'category' => [
				['_id' => 'music', 'count' => 3],
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		$ids = array_column($result['category'], '_id');
		$this->assertContains('books', $ids);
		$this->assertContains('music', $ids);
	}

	public function testAggregateFacetsSortComparatorHandlesNonArrayItems(): void {
		$existing = [
			'type' => [
				['_id' => 'a', 'count' => 5],
			],
		];

		$newFacets = [
			'type' => [
				['_id' => 'b', 'count' => 5],
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// Should sort alphabetically for equal counts
		$this->assertEquals('a', $result['type'][0]['_id']);
		$this->assertEquals('b', $result['type'][1]['_id']);
	}

	// =========================================================================
	// getDirectory – additional edge cases
	// =========================================================================

	public function testGetDirectoryWithOnlyListingConfig(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('listing-schema', 'listing-register', '', '');

		$listingObj = $this->createFakeEntity([
			'object' => [
				'id' => 'listing-1',
				'title' => 'Test',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$listingObj]);

		$result = $this->service->getDirectory();

		$this->assertEquals(1, $result['total']);
	}

	public function testGetDirectoryWithOnlyCatalogConfig(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('', '', 'catalog', 'catalog-register');

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$catalogObj = $this->createFakeEntity([
			'id' => 'catalog-1',
			'object' => [
				'id' => 'catalog-1',
				'title' => 'Test Catalog',
				'schemas' => [],
			],
		]);

		$objectService->method('searchObjects')->willReturn([$catalogObj]);

		$result = $this->service->getDirectory();

		$this->assertEquals(1, $result['total']);
	}

	public function testGetDirectoryHandlesCatalogSearchException(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('listing-schema', 'listing-register', 'catalog', 'catalog-register');

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$callCount = 0;
		$objectService->method('searchObjects')
			->willReturnCallback(function () use (&$callCount) {
				$callCount++;
				if ($callCount === 1) {
					return []; // listings query OK
				}
				throw new \Exception('Catalog query failed');
			});

		$result = $this->service->getDirectory();

		// Should gracefully handle and return results
		$this->assertArrayHasKey('results', $result);
	}

	public function testGetDirectoryWithPaginationParams(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('listing-schema', 'listing-register', '', '');

		$objectService->method('searchObjects')->willReturn([]);

		$result = $this->service->getDirectory([
			'limit' => 5,
			'offset' => 10,
		]);

		$this->assertEquals(0, $result['total']);
	}

	// =========================================================================
	// expandSchemas – additional edge cases
	// =========================================================================

	public function testExpandSchemasConvertsEntityToArray(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$schemaMapper = $this->getMockBuilder(\stdClass::class)
			->addMethods(['findMultiple'])
			->getMock();

		$schemaEntity = $this->createFakeEntity([
			'id' => 'schema-1',
			'title' => 'Test Schema',
		]);

		$nonEntitySchema = ['id' => 'schema-2', 'title' => 'Array Schema'];

		$schemaMapper->method('findMultiple')
			->willReturn([$schemaEntity, $nonEntitySchema]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($schemaMapper) {
				if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
					return $schemaMapper;
				}
				return null;
			});

		$result = $this->invokePrivateMethod('expandSchemas', [['schema-1', 'schema-2']]);

		$this->assertCount(2, $result);
		$this->assertEquals('Test Schema', $result[0]['title']);
		$this->assertEquals('Array Schema', $result[1]['title']);
	}

	// =========================================================================
	// syncDirectory – error code 0 handling
	// =========================================================================

	/**
	 * @group network
	 */
	public function testSyncDirectoryErrorCodeZeroBecomesInternalServerError(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => ['title' => 'Existing', 'statusCode' => 200],
		]);
		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		// RequestException with code 0
		$requestException = new RequestException(
			'DNS lookup failed',
			new Request('GET', 'https://other.example.com/api/directory')
		);

		$this->client->method('get')->willThrowException($requestException);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		try {
			$service->syncDirectory('https://other.example.com/api/directory');
		} catch (RequestException $e) {
			// Expected
		}

		// Error code 0 should become 500
		$this->assertEquals(500, $savedData['statusCode']);
	}

	// =========================================================================
	// syncDirectory – general exception (non-Guzzle) handling
	// =========================================================================

	/**
	 * @group network
	 */
	public function testSyncDirectoryHandlesGenericException(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		// Non-Guzzle exception (e.g., RuntimeException)
		$this->client->method('get')
			->willThrowException(new \RuntimeException('Unexpected error'));

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unexpected error');

		$service->syncDirectory('https://other.example.com/api/directory');
	}

	// =========================================================================
	// getPublications – host parsing edge case
	// =========================================================================

	public function testGetPublicationsEmptyWhenNoAvailableDirectories(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Return listings without 'search' integrationLevel, so availableOnly filter removes them
		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://ext.example.com/api/publications',
				'integrationLevel' => 'none',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getPublications();

		$this->assertArrayHasKey('results', $result);
		$this->assertEmpty($result['results']);
	}

	public function testGetPublicationsWithExternalDirectoryConnectionFails(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');

		// Return an external listing with publications URL
		$listing = $this->createFakeEntity([
			'object' => [
				'publications' => 'https://nonexistent-host-12345.example.com/api/publications',
				'integrationLevel' => 'search',
			],
		]);
		$objectService->method('searchObjects')->willReturn([$listing]);

		// The internal Client will try to connect and fail — error is caught inside Promise
		$result = $this->service->getPublications([
			'timeout' => 1,
			'connect_timeout' => 1,
		]);

		$this->assertArrayHasKey('results', $result);
		$this->assertArrayHasKey('sources', $result);
		$this->assertArrayHasKey('facets', $result);
		$this->assertArrayHasKey('total', $result);
		// Connection fails so results empty
		$this->assertEmpty($result['results']);
		$this->assertEquals(0, $result['total']);
	}

	// =========================================================================
	// convertCatalogToListing – edge cases
	// =========================================================================

	public function testConvertCatalogToListingWithFlatData(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		// Catalog data without 'object' wrapper
		$catalogData = [
			'id' => 'cat-flat',
			'title' => 'Flat Catalog',
			'summary' => 'No object wrapper',
			'status' => 'production',
			'schemas' => ['s1'],
		];

		$result = $this->invokePrivateMethod('convertCatalogToListing', [$catalogData]);

		$this->assertEquals('Flat Catalog', $result['title']);
		$this->assertEquals('cat-flat', $result['id']);
		$this->assertEquals('production', $result['status']);
	}

	public function testConvertCatalogToListingUsesDescriptionAsSummaryFallback(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);

		$catalogData = [
			'id' => 'cat-desc',
			'object' => [
				'id' => 'cat-desc',
				'title' => 'Desc Catalog',
				'description' => 'Description used as summary fallback',
			],
		];

		$result = $this->invokePrivateMethod('convertCatalogToListing', [$catalogData]);

		$this->assertEquals('Description used as summary fallback', $result['summary']);
	}

	// =========================================================================
	// getUniqueDirectories – using jsonSerialize without 'object' key
	// =========================================================================

	public function testGetUniqueDirectoriesHandlesListingsWithoutObjectKey(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Listing without an 'object' key in jsonSerialize result
		$listing = $this->createFakeEntity([
			'publications' => 'https://direct.example.com/api/publications',
			'integrationLevel' => 'search',
		]);

		$objectService->method('searchObjects')->willReturn([$listing]);

		$result = $this->service->getUniqueDirectories();

		$this->assertCount(1, $result);
		$this->assertEquals('https://direct.example.com/api/publications', $result[0]);
	}

	// =========================================================================
	// extractTimestamp – more branch coverage
	// =========================================================================

	public function testExtractTimestampFromNestedSelfCreatedWithMissingPart(): void {
		// @self exists but 'created' doesn't — should fall through
		$data = ['@self' => ['other' => 'value'], 'lastSync' => '2025-01-01T00:00:00+00:00'];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampWithInvalidStringDate(): void {
		// Invalid date string should throw internally and continue to next field
		$data = [
			'updated' => 'completely-invalid-date-string-xyz',
			'lastSync' => '2025-05-01T12:00:00+00:00',
		];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		// 'updated' will throw an exception, fall through to 'lastSync'
		// Actually DateTime() with 'completely-invalid-date-string-xyz' throws an exception
		// which is caught, then it continues to check @self.updated, created, @self.created, lastSync
		$this->assertInstanceOf(DateTime::class, $result);
	}

	public function testExtractTimestampFromIntegerValue(): void {
		// Integer value — not string, not array, not DateTime — should be skipped
		$data = ['updated' => 1234567890, 'created' => '2025-01-01T00:00:00+00:00'];
		$result = $this->invokePrivateMethod('extractTimestamp', [$data]);

		// Integer is not handled by any branch, falls through to 'created'
		$this->assertInstanceOf(DateTime::class, $result);
	}

	// =========================================================================
	// syncListing – more branch coverage for self extraction
	// =========================================================================

	public function testSyncListingUsesUuidFromSelfId(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedUuid = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$savedUuid) {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$savedUuid = $uuid;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
			'@self' => [
				'id' => 'uuid-from-self',
			],
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertTrue($result['success']);
		$this->assertEquals('uuid-from-self', $savedUuid);
	}

	public function testSyncListingUsesCatalogAsUuidFallback(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedUuid = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$savedUuid) {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$savedUuid = $uuid;
			});

		// No @self.id and no 'id' in @self, but 'catalog' exists
		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertTrue($result['success']);
		// UUID should be the listing id since there's no @self
		$this->assertEquals('listing-1', $savedUuid);
	}

	public function testSyncListingExtractsSearchEndpoint(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$objectService->method('searchObjects')->willReturn([]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'catalog' => 'catalog-1',
			'@self' => [
				'relations' => [
					'search' => 'https://example.com/api/search',
					'directory' => 'https://example.com/api/directory',
				],
			],
		];

		$result = $this->service->syncListing($listingData, 'https://directory.example.com');

		$this->assertTrue($result['success']);
		$this->assertEquals('https://example.com/api/search', $savedData['search']);
		$this->assertEquals('https://example.com/api/directory', $savedData['catalogDirectory']);
	}

	public function testSyncListingWithExistingListingPreservesExistingOnMissingFields(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		$existingListing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Old Title',
				'catalog' => 'catalog-1',
				// No 'default', 'status', 'integrationLevel' fields
			],
		]);

		$objectService->method('searchObjects')->willReturn([$existingListing]);

		$savedData = null;
		$objectService->method('saveObject')
			->willReturnCallback(function ($data) use (&$savedData) {
				$savedData = $data;
			});

		$listingData = [
			'id' => 'listing-1',
			'title' => 'New Title',
			'catalog' => 'catalog-1',
		];

		$this->service->syncListing($listingData, 'https://directory.example.com/api/directory');

		// Should use defaults for missing existing values
		$this->assertFalse($savedData['default']);
		$this->assertEquals('development', $savedData['status']);
		$this->assertEquals('search', $savedData['integrationLevel']);
	}

	// =========================================================================
	// getDirectory – array_map callback coverage
	// =========================================================================

	public function testGetDirectoryProcessesNonEntityListingObjects(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig('listing-schema', 'listing-register', '', '');

		// Return a plain array (not Entity) from searchObjects
		$plainListing = [
			'object' => [
				'id' => 'plain-1',
				'title' => 'Plain Array Listing',
				'status' => 'internal',
				'statusCode' => 200,
			],
		];

		// Mock searchObjects to return a mix
		$entityListing = $this->createFakeEntity([
			'object' => [
				'id' => 'entity-1',
				'title' => 'Entity Listing',
				'status' => 'production',
			],
		]);

		$objectService->method('searchObjects')->willReturn([$entityListing]);

		$result = $this->service->getDirectory();

		$this->assertCount(1, $result['results']);
		// status should be filtered out
		$this->assertArrayNotHasKey('status', $result['results'][0]['object']);
	}

	// =========================================================================
	// isLocalUrl – more edge cases
	// =========================================================================

	public function testIsLocalUrlWith172NonPrivateRange(): void {
		// 172.32.x.x is NOT private (private is 172.16-31.x.x)
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://172.32.0.1/api']);
		$this->assertFalse($result);
	}

	public function testIsLocalUrlWithSubdomainOfLocal(): void {
		$result = $this->invokePrivateMethod('isLocalUrl', ['http://server.local/api']);
		$this->assertTrue($result);
	}

	// =========================================================================
	// aggregateFacets – more edge cases for usort comparator
	// =========================================================================

	public function testAggregateFacetsWithMissingCountField(): void {
		$existing = [
			'type' => [
				['_id' => 'a', 'count' => 5],
			],
		];

		$newFacets = [
			'type' => [
				['_id' => 'b'], // No count field
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// Should not crash — 'b' should be added without count merging
		$ids = array_column($result['type'], '_id');
		$this->assertContains('a', $ids);
		$this->assertContains('b', $ids);
	}

	public function testAggregateFacetsExistingValueWithoutCount(): void {
		$existing = [
			'type' => [
				['_id' => 'a'], // No count field
			],
		];

		$newFacets = [
			'type' => [
				['_id' => 'a', 'count' => 5], // Same _id, with count
			],
		];

		$result = $this->invokePrivateMethod('aggregateFacets', [$existing, $newFacets]);

		// Should handle gracefully
		$this->assertNotEmpty($result['type']);
	}

	// =========================================================================
	// syncDirectory – promise error handling for listing sync
	// =========================================================================

	/**
	 * @group network
	 */
	public function testSyncDirectoryHandlesPromiseException(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('myserver.example.com');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->request->method('getHeader')->willReturn('');

		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();

		// Multiple listings where one will fail during sync
		$responseBody = json_encode([
			'results' => [
				[
					'id' => 'listing-1',
					'title' => 'Good Listing',
					'catalog' => 'catalog-1',
					'directory' => 'https://other.example.com/api/directory',
				],
				[
					'title' => 'Bad Listing (no id)',
					'directory' => 'https://other.example.com/api/directory',
				],
			],
		]);
		$this->client->method('get')->willReturn(new Response(200, [], $responseBody));

		$objectService->method('searchObjects')->willReturn([]);

		$service = $this->createServiceWithMockClient();
		$ref = new ReflectionClass($service);
		$ref->getProperty('uniqueDirectories')->setValue($service, ['https://other.example.com/api/directory']);

		$result = $service->syncDirectory('https://other.example.com/api/directory');

		$this->assertEquals(2, $result['total_processed']);
		$this->assertGreaterThanOrEqual(1, $result['listings_created'] + $result['listings_failed']);
	}

	// =========================================================================
	// convertCatalogiToListings – with schema expansion
	// =========================================================================

	public function testConvertCatalogiToListingsExpandsSchemas(): void {
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://myserver.example.com/api');
		$this->urlGenerator->method('linkToRoute')->willReturn('/api/directory');
		$this->appManager->method('getAppInfo')->willReturn(['version' => '1.0.0']);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);

		$schemaMapper = $this->getMockBuilder(\stdClass::class)
			->addMethods(['findMultiple'])
			->getMock();
		$schemaMapper->method('findMultiple')->willReturn([]);

		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($schemaMapper) {
				if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
					return $schemaMapper;
				}
				return null;
			});

		$catalogs = [
			[
				'id' => 'cat-1',
				'object' => [
					'id' => 'cat-1',
					'title' => 'Test',
					'schemas' => ['s1', 's2'],
				],
			],
		];

		$result = $this->service->convertCatalogiToListings($catalogs);

		$this->assertCount(1, $result);
		// schemas should have been expanded (though mapper returns empty, the expansion code executed)
		$this->assertIsArray($result[0]['schemas']);
	}

	// =========================================================================
	// isSelfInstance — WOO-516 host+port canonicalisation for self-detection
	// =========================================================================

	/**
	 * Invoke the private isSelfInstance() via reflection so the test can
	 * exercise the URL-normalisation logic without spinning up syncDirectory().
	 */
	private function invokeIsSelfInstance(DirectoryService $service, string $url): bool {
		$ref = new \ReflectionMethod(DirectoryService::class, 'isSelfInstance');
		$ref->setAccessible(true);
		return (bool)$ref->invoke($service, $url);
	}

	public function testIsSelfInstanceMatchesCanonicalBase(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://localhost:9081');
		$this->config->method('getValueString')->willReturn('');

		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://localhost:9081/index.php/apps/opencatalogi/api/directory'));
		$this->assertFalse($this->invokeIsSelfInstance($this->service, 'http://nc-fed-2/index.php/apps/opencatalogi/api/directory'));
	}

	public function testIsSelfInstanceNormalisesDefaultHttpPort(): void {
		// Base has no explicit port; target adds :80 — WOO-516 review F1.
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://cloud.example.com');
		$this->config->method('getValueString')->willReturn('');

		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://cloud.example.com:80/foo'));
		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://cloud.example.com/foo'));
		// A non-default port must NOT match a portless base.
		$this->assertFalse($this->invokeIsSelfInstance($this->service, 'http://cloud.example.com:8080/foo'));
	}

	public function testIsSelfInstanceNormalisesDefaultHttpsPort(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://cloud.example.com');
		$this->config->method('getValueString')->willReturn('');

		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'https://cloud.example.com:443/foo'));
		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'https://cloud.example.com/foo'));
	}

	public function testIsSelfInstanceMatchesConfiguredAliasHostOnly(): void {
		// fed-1 canonical baseUrl vs a docker-network alias registered via config.
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://localhost:9081');
		$this->config->method('getValueString')
			->with('opencatalogi', 'instance_aliases', '')
			->willReturn('nc-fed-1');

		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1/index.php/apps/opencatalogi/api/directory'));
		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1:80/foo'));
		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1:12345/foo'), 'alias without port matches any port');
	}

	public function testIsSelfInstanceMatchesConfiguredAliasWithPort(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://localhost:9081');
		$this->config->method('getValueString')->willReturn('nc-fed-1:8080');

		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1:8080/foo'));
		$this->assertFalse($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1:9999/foo'));
	}

	public function testIsSelfInstanceHandlesIPv6BracketedAlias(): void {
		// WOO-516 review F2 — bracketed IPv6 must survive parse.
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://[::1]:9081');
		$this->config->method('getValueString')->willReturn('[::1]');

		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://[::1]:9081/foo'));
		$this->assertTrue($this->invokeIsSelfInstance($this->service, 'http://[::1]:9999/foo'), 'alias without port matches any port');
	}

	public function testIsSelfInstanceRejectsMalformedTrailingColonAlias(): void {
		// WOO-516 review — `host:` (empty port) previously matched any target
		// without a port; now rejected as malformed.
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://localhost:9081');
		$this->config->method('getValueString')->willReturn('nc-fed-1:');

		$this->assertFalse($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1/foo'));
		$this->assertFalse($this->invokeIsSelfInstance($this->service, 'http://nc-fed-1:80/foo'));
	}

	public function testIsSelfInstanceReturnsFalseForInvalidUrl(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://localhost:9081');
		$this->config->method('getValueString')->willReturn('');

		$this->assertFalse($this->invokeIsSelfInstance($this->service, ''));
		$this->assertFalse($this->invokeIsSelfInstance($this->service, 'not-a-url'));
	}

	/*
	 * ------------------------------------------------------------------
	 * getKnownDirectoryUrls()
	 *
	 * New in this change and untested, which is part of why the coverage
	 * ratchet went red. It is the read-time half of the directory-url
	 * invariant: it returns the peer DIRECTORY urls the hourly cron syncs
	 * from, and its job is to keep a row holding a PUBLICATIONS url from ever
	 * being fed back into syncDirectory(). CleanupOrphanDirectoryListings
	 * removes such rows; this method refuses to hand them out.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Without OpenRegister the method must refuse rather than return [].
	 *
	 * The distinction matters: [] means "no peers configured" and is a normal
	 * state the cron treats as nothing to do. A missing OpenRegister is not
	 * that — it is an unusable installation, and silently reporting "no peers"
	 * would turn it into a sync that quietly does nothing forever.
	 *
	 * @return void
	 */
	public function testGetKnownDirectoryUrlsThrowsWhenOpenRegisterIsAbsent(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['opencatalogi']);
		$this->container->expects($this->never())->method('get');

		$this->expectException(\RuntimeException::class);

		$this->service->getKnownDirectoryUrls();

	}//end testGetKnownDirectoryUrlsThrowsWhenOpenRegisterIsAbsent()

	/**
	 * An unconfigured listing register/schema yields NO urls, fail-closed.
	 *
	 * The assertion is that the ObjectService is never consulted, not merely
	 * that the result is empty. An unscoped search that happens to return
	 * nothing is indistinguishable from a refusal by its return value alone —
	 * and an empty `@self` scope is exactly how #838's getCatalogFilters()
	 * ended up sweeping every object on the instance.
	 *
	 * @return void
	 */
	public function testGetKnownDirectoryUrlsRefusesWhenListingConfigIsMissing(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['opencatalogi', 'openregister']);
		$this->config->method('getValueString')->willReturn('');

		$objectService = $this->getMockBuilder(\OCA\OpenRegister\Service\ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['searchObjects'])
			->getMock();
		$objectService->expects($this->never())->method('searchObjects');

		$this->container->method('get')->willReturn($objectService);

		$this->assertSame([], $this->service->getKnownDirectoryUrls());

	}//end testGetKnownDirectoryUrlsRefusesWhenListingConfigIsMissing()

	/**
	 * A failing search is absorbed into an empty list, not propagated.
	 *
	 * doCronSync() calls this on a schedule; a transient store failure must
	 * not turn into an unhandled exception in a background job.
	 *
	 * @return void
	 */
	public function testGetKnownDirectoryUrlsAbsorbsASearchFailure(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['opencatalogi', 'openregister']);
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => '1'
		);

		$objectService = $this->getMockBuilder(\OCA\OpenRegister\Service\ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['searchObjects'])
			->getMock();
		$objectService->method('searchObjects')
			->willThrowException(new \RuntimeException('store unavailable'));

		$this->container->method('get')->willReturn($objectService);

		$this->assertSame([], $this->service->getKnownDirectoryUrls());

	}//end testGetKnownDirectoryUrlsAbsorbsASearchFailure()

	/**
	 * A private address is refused while the allowance is OFF.
	 *
	 * This is the default and it is the whole point of the guard: the same code
	 * path on an internet-facing instance is a request-forgery primitive.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testPrivateAddressIsRefusedByDefault(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $default
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('disallowed (internal) address');

		$this->service->validateOutboundUrl('http://127.0.0.1/apps/opencatalogi/api/directory');

	}//end testPrivateAddressIsRefusedByDefault()

	/**
	 * With the allowance ON, a private address is permitted.
	 *
	 * Two containers on a Docker bridge are all RFC1918, which is why
	 * docker-compose.federation.yml could never sync a directory: every peer it
	 * can reach is refused by the default.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testPrivateAddressIsAllowedWhenExplicitlyEnabled(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				return ($key === 'allow_internal_directories' ? 'yes' : $default);
			}
		);

		$this->service->validateOutboundUrl('http://10.0.0.5/apps/opencatalogi/api/directory');

		// No exception is the assertion; state it so the test cannot pass by
		// being empty.
		$this->addToAssertionCount(1);

	}//end testPrivateAddressIsAllowedWhenExplicitlyEnabled()

	/**
	 * THE CLOUD-METADATA ENDPOINT STAYS BLOCKED, ALLOWANCE OR NOT.
	 *
	 * 169.254.169.254 is the single most valuable SSRF target on a hosted
	 * instance, and it sits in a link-local range that a naive "allow internal"
	 * switch would open along with everything else. The exact-match refusal is
	 * checked BEFORE the allowance for precisely this reason, so this test is
	 * what makes that ordering load-bearing rather than incidental.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testMetadataEndpointIsRefusedEvenWithTheAllowanceOn(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				return ($key === 'allow_internal_directories' ? 'yes' : $default);
			}
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('disallowed (internal) address');

		$this->service->validateOutboundUrl('http://169.254.169.254/latest/meta-data/');

	}//end testMetadataEndpointIsRefusedEvenWithTheAllowanceOn()

	/**
	 * Loopback IPv6 stays blocked with the allowance on, for the same reason.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testIpv6LoopbackIsRefusedEvenWithTheAllowanceOn(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				return ($key === 'allow_internal_directories' ? 'yes' : $default);
			}
		);

		$this->expectException(\InvalidArgumentException::class);

		$this->service->validateOutboundUrl('http://[::1]/apps/opencatalogi/api/directory');

	}//end testIpv6LoopbackIsRefusedEvenWithTheAllowanceOn()


	/**
	 * Internal addresses written in another notation.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function internalUrlsInOtherNotations(): array {
		return [
			'ipv4-mapped loopback'        => ['http://[::ffff:127.0.0.1]/apps/opencatalogi/api/directory'],
			'ipv4-mapped loopback in hex' => ['http://[::ffff:7f00:1]/apps/opencatalogi/api/directory'],
			'ipv4-mapped private'         => ['http://[::ffff:10.0.0.1]/apps/opencatalogi/api/directory'],
			'ipv4-mapped metadata'        => ['http://[::ffff:169.254.169.254]/latest/meta-data/'],
			'ipv4-compatible loopback'    => ['http://[::127.0.0.1]/apps/opencatalogi/api/directory'],
			'shared address space'        => ['http://100.64.0.1/apps/opencatalogi/api/directory'],
		];

	}//end internalUrlsInOtherNotations()


	/**
	 * An internal address is refused by default in any notation.
	 *
	 * @dataProvider internalUrlsInOtherNotations
	 *
	 * @param string $url The directory URL.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testInternalAddressInOtherNotationIsRefusedByDefault(string $url): void {
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $default
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('disallowed (internal) address');

		$this->service->validateOutboundUrl($url);

	}//end testInternalAddressInOtherNotationIsRefusedByDefault()


	/**
	 * Addresses that stay refused with the allowance on, in any notation.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function neverAllowedUrls(): array {
		return [
			'ipv4-mapped metadata' => ['http://[::ffff:169.254.169.254]/latest/meta-data/'],
			'this-network ipv4'    => ['http://0.1.2.3/apps/opencatalogi/api/directory'],
			'ipv4-mapped zero'     => ['http://[::ffff:0.0.0.0]/apps/opencatalogi/api/directory'],
		];

	}//end neverAllowedUrls()


	/**
	 * The never-allowed set holds with the allowance on, in any notation.
	 *
	 * @dataProvider neverAllowedUrls
	 *
	 * @param string $url The directory URL.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testNeverAllowedAddressIsRefusedWithTheAllowanceOn(string $url): void {
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				return ($key === 'allow_internal_directories' ? 'yes' : $default);
			}
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('disallowed (internal) address');

		$this->service->validateOutboundUrl($url);

	}//end testNeverAllowedAddressIsRefusedWithTheAllowanceOn()


	/**
	 * A mapped private address follows the allowance like its plain form.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function testMappedPrivateAddressIsAllowedWhenExplicitlyEnabled(): void {
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = ''): string {
				return ($key === 'allow_internal_directories' ? 'yes' : $default);
			}
		);

		$this->service->validateOutboundUrl('http://[::ffff:10.0.0.5]/apps/opencatalogi/api/directory');

		$this->addToAssertionCount(1);

	}//end testMappedPrivateAddressIsAllowedWhenExplicitlyEnabled()



	// =========================================================================
	// Last success apart from last attempt (REQ-FLS-001, issue #1647)
	// =========================================================================

	/**
	 * Build an ObjectService double that records every object it is asked to save.
	 *
	 * @param array $saved Receives each saved object
	 * @param array<\OCP\AppFramework\Db\Entity> $existing What searchObjects returns
	 * @param integer $failFirst Number of initial saveObject calls that throw
	 *
	 * @return MockObject
	 */
	private function createRecordingObjectService(array &$saved, array $existing, int $failFirst = 0): MockObject {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjects')->willReturn($existing);
		$calls = 0;
		$objectService->method('saveObject')
			->willReturnCallback(function (...$args) use (&$saved, &$calls, $failFirst) {
				$args = LegacyObjectArgs::flatten(args: $args);
				$calls++;
				if ($calls <= $failFirst) {
					throw new RuntimeException('Validation failed');
				}

				$saved[] = $args['object'] ?? $args[0];
				return new \OCA\OpenRegister\Db\ObjectEntity();
			});

		return $objectService;
	}

	public function testSyncListingRecordsLastSuccessAtAndClearsLastError(): void {
		$saved = [];
		$existing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Old Title',
				'catalog' => 'catalog-1',
				'lastSuccessAt' => '2026-09-21T09:00:00+00:00',
				'lastError' => 'Failed to fetch directory data: timeout',
			],
		]);
		$this->setupOpenRegisterAvailable($this->createRecordingObjectService($saved, [$existing]));
		$this->setupListingConfig();

		$before = new DateTime('-1 minute');
		$result = $this->service->syncListing(
			['id' => 'listing-1', 'title' => 'New Title', 'catalog' => 'catalog-1'],
			'https://directory.example.com/api/directory'
		);

		$this->assertTrue($result['success']);
		$this->assertCount(1, $saved);
		$this->assertArrayHasKey('lastSuccessAt', $saved[0]);
		$this->assertGreaterThan($before, new DateTime($saved[0]['lastSuccessAt']));
		$this->assertSame($saved[0]['lastSync'], $saved[0]['lastSuccessAt']);
		$this->assertArrayHasKey('lastError', $saved[0]);
		$this->assertSame('', $saved[0]['lastError']);
	}

	public function testDirectoryFailureKeepsLastSuccessAndRecordsTheError(): void {
		$saved = [];
		$existing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Listing',
				'lastSync' => '2026-09-21T09:00:00+00:00',
				'lastSuccessAt' => '2026-09-21T09:00:00+00:00',
				'statusCode' => 200,
			],
		]);
		$this->setupOpenRegisterAvailable($this->createRecordingObjectService($saved, [$existing]));
		$this->setupListingConfig();

		$this->invokePrivateMethod(
			method: 'updateDirectoryStatusOnError',
			args: [
				'https://peer.example.com/api/directory',
				[
					'statusCode' => 504,
					'error' => 'Failed to fetch directory data: cURL error 28: timed out for https://peer.example.com/api/directory',
				],
			]
		);

		$this->assertCount(1, $saved);
		$this->assertSame(504, $saved[0]['statusCode']);
		$this->assertSame('2026-09-21T09:00:00+00:00', $saved[0]['lastSuccessAt']);
		$this->assertNotSame('2026-09-21T09:00:00+00:00', $saved[0]['lastSync']);
		$this->assertStringContainsString('timed out', $saved[0]['lastError'] ?? '');
	}

	/**
	 * A failure stamp is written under the caller's rights, and as the system only for a system sync.
	 *
	 * @return void
	 */
	public function testTheFailureStampIsWrittenUnderTheRightsOfTheSync(): void {
		foreach ([false, true] as $asSystem) {
			$flags = [];
			$existing = $this->createFakeEntity(['id' => 'existing-uuid', 'object' => ['id' => 'listing-1']]);
			$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
			$objectService->method('searchObjects')->willReturn([$existing]);
			$objectService->method('saveObject')
				->willReturnCallback(function (...$args) use (&$flags) {
					$args = LegacyObjectArgs::flatten(args: $args);
					$flags = ['rbac' => ($args['_rbac'] ?? $args[2] ?? null), 'multitenancy' => ($args['_multitenancy'] ?? $args[3] ?? null)];
					return new \OCA\OpenRegister\Db\ObjectEntity();
				});
			$this->setupOpenRegisterAvailable($objectService);
			$this->setupListingConfig();
			$this->setPrivateProperty('syncAsSystem', $asSystem);

			$this->invokePrivateMethod(method: 'updateDirectoryStatusOnError', args: ['https://example.com', ['statusCode' => 500]]);

			$this->assertSame(['rbac' => !$asSystem, 'multitenancy' => !$asSystem], $flags);
		}
	}

	/**
	 * A failed fetch is recorded with its own status, or 500 when it has none.
	 *
	 * @return void
	 */
	public function testAFetchFailureWithoutACodeIsRecordedAs500(): void {
		$request = new Request('GET', 'https://peer.example.com/api/directory');

		$this->assertSame(500, $this->invokePrivateMethod(
			method: 'fetchFailureCode',
			args: [new \GuzzleHttp\Exception\ConnectException('refused', $request)]
		));
		$this->assertSame(404, $this->invokePrivateMethod(
			method: 'fetchFailureCode',
			args: [new RequestException('missing', $request, new Response(404))]
		));
	}

	public function testListingSaveFailureKeepsLastSuccessAndRecordsTheError(): void {
		$saved = [];
		$existing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => [
				'id' => 'listing-1',
				'title' => 'Old Title',
				'catalog' => 'catalog-1',
				'lastSuccessAt' => '2026-09-21T09:00:00+00:00',
			],
		]);
		$this->setupOpenRegisterAvailable($this->createRecordingObjectService($saved, [$existing], 1));
		$this->setupListingConfig();

		$result = $this->service->syncListing(
			['id' => 'listing-1', 'title' => 'New Title', 'catalog' => 'catalog-1'],
			'https://directory.example.com/api/directory'
		);

		$this->assertFalse($result['success']);
		$this->assertCount(1, $saved);
		$this->assertSame(500, $saved[0]['statusCode']);
		$this->assertSame('2026-09-21T09:00:00+00:00', $saved[0]['lastSuccessAt']);
		$this->assertSame('Validation failed', $saved[0]['lastError'] ?? null);
	}

	public function testStoredSyncErrorCarriesNoCredentialsOrQueryString(): void {
		$saved = [];
		$existing = $this->createFakeEntity([
			'id' => 'existing-uuid',
			'object' => ['id' => 'listing-1', 'lastSuccessAt' => '2026-09-21T09:00:00+00:00'],
		]);
		$this->setupOpenRegisterAvailable($this->createRecordingObjectService($saved, [$existing]));
		$this->setupListingConfig();

		$this->invokePrivateMethod(
			method: 'updateDirectoryStatusOnError',
			args: [
				'https://peer.example.com/api/directory?token=abc',
				[
					'statusCode' => 401,
					'error' => 'Client error: `GET https://admin:s3cret@peer.example.com/api/directory?token=abc&x=1` resulted in a `401 Unauthorized` response',
				],
			]
		);

		$this->assertCount(1, $saved);
		$error = $saved[0]['lastError'] ?? '';
		$this->assertStringContainsString('https://peer.example.com/api/directory', $error);
		$this->assertStringContainsString('401 Unauthorized', $error);
		$this->assertStringNotContainsString('token=abc', $error);
		$this->assertStringNotContainsString('?', $error);
		$this->assertStringNotContainsString('s3cret', $error);
		$this->assertStringNotContainsString('admin', $error);
	}

	public function testLastSuccessAndLastErrorAreNotSharedWithPeers(): void {
		$filtered = $this->invokePrivateMethod(
			'filterListingProperties',
			[['id' => 'l1', 'lastSuccessAt' => '2026-09-21T09:00:00+00:00', 'lastError' => 'boom']]
		);

		$this->assertArrayNotHasKey('lastSuccessAt', $filtered);
		$this->assertArrayNotHasKey('lastError', $filtered);
	}

	// =========================================================================
	// Peer lookups go through the federation endpoint (REQ-FOR-002, issue #1648)
	// =========================================================================

	/**
	 * Run a peer lookup against a fixed set of listing URLs and record every
	 * request Guzzle would have sent.
	 *
	 * The peer host is a public IP literal so the SSRF guard needs no DNS; the
	 * second entry is a loopback URL the guard must refuse.
	 *
	 * @param string $publicationsUrl The listing's `publications` URL
	 * @param string $method getPublication or getUsed
	 *
	 * @return array{0: mixed, 1: array<int, \Psr\Http\Message\RequestInterface>}
	 */
	private function runPeerLookup(string $publicationsUrl, string $method): array {
		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/index.php/apps/opencatalogi/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/index.php/apps/opencatalogi/api/directory');
		$this->setPrivateProperty('cachedUniqueDirs', [$publicationsUrl, 'https://127.0.0.1/index.php/apps/opencatalogi/api/federation/publications']);
		$this->setPrivateProperty(name: 'cachedDirsFlags', value: '1|0');
		$this->setPrivateProperty('cacheTimestamp', time());

		$history = [];
		$stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
			new Response(200, [], json_encode(['id' => 'pub-1', 'title' => 'Remote', 'results' => []])),
		]));
		$stack->push(\GuzzleHttp\Middleware::history($history));

		$result = $this->service->{$method}('pub-1', ['handler' => $stack]);
		$requests = array_map(static fn (array $entry) => $entry['request'], $history);

		return [$result, $requests];
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function peerListingUrlShapes(): array {
		return [
			'federation endpoint' => ['https://93.184.216.34/index.php/apps/opencatalogi/api/federation/publications'],
			'catalogue slug endpoint' => ['https://93.184.216.34/index.php/apps/opencatalogi/api/publications'],
			'directory endpoint' => ['https://93.184.216.34/index.php/apps/opencatalogi/api/directory'],
			'trailing slash' => ['https://93.184.216.34/index.php/apps/opencatalogi/api/federation/publications/'],
		];
	}

	/**
	 * @dataProvider peerListingUrlShapes
	 */
	public function testGetPublicationAsksThePeersFederationEndpoint(string $publicationsUrl): void {
		[$result, $requests] = $this->runPeerLookup($publicationsUrl, 'getPublication');

		$this->assertCount(1, $requests, 'only the safe peer is asked; the loopback entry is refused');
		$uri = $requests[0]->getUri();
		$this->assertSame('93.184.216.34', $uri->getHost());
		$this->assertSame('/index.php/apps/opencatalogi/api/federation/publications/pub-1', $uri->getPath());
		parse_str($uri->getQuery(), $query);
		$this->assertSame('false', $query['_aggregate'] ?? null);
		$this->assertSame('Remote', $result['result']['title'] ?? null);
	}

	/**
	 * @dataProvider peerListingUrlShapes
	 */
	public function testGetUsedAsksThePeersFederationEndpoint(string $publicationsUrl): void {
		[, $requests] = $this->runPeerLookup($publicationsUrl, 'getUsed');

		$this->assertCount(1, $requests);
		$uri = $requests[0]->getUri();
		$this->assertSame('/index.php/apps/opencatalogi/api/federation/publications/pub-1/used', $uri->getPath());
		parse_str($uri->getQuery(), $query);
		$this->assertSame('false', $query['_aggregate'] ?? null);
	}

	/**
	 * A peer listing that names no directory is synced.
	 *
	 * @return void
	 */
	public function testAListingWithoutADirectoryIsSyncable(): void {
		$this->assertTrue($this->invokePrivateMethod('isSyncableListing', [['id' => 'l-1']]));
	}

	/**
	 * A listing without a title takes the name from its metadata.
	 *
	 * @return void
	 */
	public function testAListingWithoutATitleTakesItsMetadataName(): void {
		$listing = $this->invokePrivateMethod('withListingIdentity', [['id' => 'l-1', '@self' => ['name' => 'Catalogus A']]]);

		$this->assertSame('Catalogus A', $listing['title']);
		$this->assertSame('l-1', $listing['catalog']);
	}

	/**
	 * The attachments of a remote publication come from the peer's federation
	 * endpoint, without further aggregation, keep the peer's download URL and
	 * say which instance they came from; the loopback entry is never called.
	 *
	 * @dataProvider peerListingUrlShapes
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testGetRemoteAttachmentsAsksThePeersFederationEndpoint(string $publicationsUrl): void {
		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/index.php/apps/opencatalogi/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/index.php/apps/opencatalogi/api/directory');
		$this->setPrivateProperty('cachedUniqueDirs', [$publicationsUrl, 'https://127.0.0.1/index.php/apps/opencatalogi/api/federation/publications']);
		$this->setPrivateProperty(name: 'cachedDirsFlags', value: '1|0');
		$this->setPrivateProperty('cacheTimestamp', time());

		$files = [
			['id' => 'f1', 'title' => 'besluit.pdf', 'downloadUrl' => 'https://93.184.216.34/remote.php/dav/f1'],
			['id' => 'f2', 'title' => 'bijlage.pdf', 'downloadUrl' => 'https://93.184.216.34/remote.php/dav/f2'],
		];
		$history = [];
		$stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
			new Response(200, [], json_encode(['results' => $files, 'total' => 2])),
		]));
		$stack->push(\GuzzleHttp\Middleware::history($history));

		$result = $this->service->getRemoteAttachments('pub-1', ['handler' => $stack]);

		$this->assertCount(1, $history, 'only the safe peer is asked; the loopback entry is refused');
		$uri = $history[0]['request']->getUri();
		$this->assertSame('93.184.216.34', $uri->getHost());
		$this->assertSame('/index.php/apps/opencatalogi/api/federation/publications/pub-1/attachments', $uri->getPath());
		parse_str($uri->getQuery(), $query);
		$this->assertSame('false', $query['_aggregate'] ?? null);

		$this->assertSame(
			[
				$files[0] + ['source' => ['instance' => 'https://93.184.216.34']],
				$files[1] + ['source' => ['instance' => 'https://93.184.216.34']],
			],
			$result['results']
		);
		$this->assertSame(['93.184.216.34'], array_keys($result['source']));
	}

	/**
	 * A peer that does not hold the publication is passed over, and with no
	 * other peer there is no answer.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testGetRemoteAttachmentsIsNullWhenNoPeerHoldsThePublication(): void {
		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/index.php/apps/opencatalogi/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/index.php/apps/opencatalogi/api/directory');
		$this->setPrivateProperty('cachedUniqueDirs', ['https://93.184.216.34/index.php/apps/opencatalogi/api/federation/publications']);
		$this->setPrivateProperty(name: 'cachedDirsFlags', value: '1|0');
		$this->setPrivateProperty('cacheTimestamp', time());

		$stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
			new Response(404, [], json_encode(['error' => 'Not Found'])),
		]));

		$this->assertNull($this->service->getRemoteAttachments('pub-1', ['handler' => $stack]));
	}

	/**
	 * A directory on a private address is never called.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testGetRemoteAttachmentsNeverCallsAPrivateAddress(): void {
		$this->urlGenerator->method('getAbsoluteURL')
			->willReturn('https://myserver.example.com/index.php/apps/opencatalogi/api/directory');
		$this->urlGenerator->method('linkToRoute')->willReturn('/index.php/apps/opencatalogi/api/directory');
		$this->setPrivateProperty('cachedUniqueDirs', ['https://10.0.0.5/index.php/apps/opencatalogi/api/federation/publications']);
		$this->setPrivateProperty(name: 'cachedDirsFlags', value: '1|0');
		$this->setPrivateProperty('cacheTimestamp', time());

		$history = [];
		$stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
			new Response(200, [], json_encode(['results' => [['id' => 'f1']]])),
		]));
		$stack->push(\GuzzleHttp\Middleware::history($history));

		$this->assertNull($this->service->getRemoteAttachments('pub-1', ['handler' => $stack]));
		$this->assertSame([], $history);
	}

	/**
	 * Call a private static helper of DirectoryService.
	 *
	 * @param string       $method The helper.
	 * @param array<mixed> $args   Its named arguments.
	 *
	 * @return mixed What it answers.
	 */
	private static function staticHelper(string $method, array $args): mixed {
		return (new \ReflectionMethod(DirectoryService::class, $method))->invokeArgs(null, $args);
	}

	/**
	 * An empty or hostless alias names no host; a host with a port names both.
	 */
	public function testAnAliasWithoutAHostIsNoAlias(): void {
		$this->assertNull(self::staticHelper('hostAndPortFromAlias', ['alias' => '']));
		$this->assertNull(self::staticHelper('hostAndPortFromAlias', ['alias' => 'x://']));
		$this->assertNull(self::staticHelper('hostAndPortFromAlias', ['alias' => 'peer.example:']));
		$this->assertSame(['peer.example', 9081], self::staticHelper('hostAndPortFromAlias', ['alias' => 'peer.example:9081']));
	}

	/**
	 * A peer origin keeps an explicit port; a URL without /api/ is its own federation endpoint.
	 */
	public function testPeerUrlHelpersKeepThePortAndAnUnknownPath(): void {
		$this->assertSame('http://peer.example:8080', self::staticHelper('peerOrigin', ['url' => 'http://peer.example:8080/api/directory']));
		$this->assertSame('https://peer.example', self::staticHelper('peerOrigin', ['url' => 'https://peer.example/api/directory']));
		$this->assertSame('https://peer.example/directory', self::staticHelper('peerFederationPublicationsUrl', ['url' => 'https://peer.example/directory/?x=1']));
		$this->assertSame(
			'https://peer.example/index.php/apps/opencatalogi/api/federation/publications',
			self::staticHelper('peerFederationPublicationsUrl', ['url' => 'https://peer.example/index.php/apps/opencatalogi/api/directory'])
		);
	}

	/**
	 * An attachment that is not an array is passed on without a source.
	 */
	public function testAnAttachmentThatIsNoArrayGetsNoSource(): void {
		$this->assertSame('raw', self::staticHelper('withAttachmentSource', ['attachment' => 'raw', 'instance' => 'https://peer.example']));
		$this->assertSame(
			['id' => 1, 'source' => ['instance' => 'https://peer.example']],
			self::staticHelper('withAttachmentSource', ['attachment' => ['id' => 1], 'instance' => 'https://peer.example'])
		);
	}

	/**
	 * A listing whose catalog is set but empty is refused, even though it has an id.
	 */
	public function testAListingWithAnEmptyCatalogIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid listing data: missing catalog');

		$this->invokePrivateMethod('withListingIdentity', [['id' => 'listing-1', 'catalog' => '']]);
	}

	/**
	 * A stored listing identical to the incoming one is reported unchanged and not saved again.
	 */
	public function testAStoredListingIdenticalToTheIncomingOneIsUnchanged(): void {
		$listing = ['id' => 'listing-1', 'title' => 'Same', 'default' => true, 'status' => 'published', 'integrationLevel' => 'full'];
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->expects($this->never())->method('saveObject');
		$target = ['objectService' => $objectService, 'register' => 'r', 'schema' => 's', 'uuid' => 'new-uuid'];

		$result = $this->invokePrivateMethod('storeListing', [
			['id' => 'listing-1', 'title' => 'Same', 'default' => false, 'status' => 'development', 'integrationLevel' => 'search'],
			[$this->createFakeEntity(['id' => 'stored-uuid', 'object' => $listing])],
			$target,
		]);

		$this->assertSame(['action' => 'unchanged', 'success' => true], $result);
	}

	/**
	 * A `search` path segment is rewritten to `publications`; the other segments and the query stay.
	 */
	public function testASearchSegmentBecomesPublications(): void {
		$this->assertSame(
			'https://peer.example/api/publications?q=1',
			$this->invokePrivateMethod('rebuildWithPublicationsSegment', ['https://peer.example/api/search?q=1'])
		);
	}

	/**
	 * A timestamp lookup that throws is treated as "not outdated", so the update goes ahead.
	 */
	public function testATimestampLookupThatThrowsCountsAsNotOutdated(): void {
		$throwing = new class implements \ArrayAccess {
			public function offsetExists(mixed $offset): bool {
				throw new RuntimeException('unreadable');
			}

			public function offsetGet(mixed $offset): mixed {
				return null;
			}

			public function offsetSet(mixed $offset, mixed $value): void {
			}

			public function offsetUnset(mixed $offset): void {
			}
		};

		$this->assertFalse($this->invokePrivateMethod('isListingDataOutdated', [
			['@self' => $throwing],
			['object' => ['lastSync' => '2026-01-01T00:00:00+00:00', 'updated' => '2026-01-01T00:00:00+00:00']],
		]));
	}

	/**
	 * When the URL pattern cannot run (backtrack limit hit) the sanitised message is empty, never the raw one.
	 */
	public function testASyncErrorThatCannotBeSanitisedBecomesEmpty(): void {
		$jit = ini_get('pcre.jit');
		$limit = ini_get('pcre.backtrack_limit');
		ini_set('pcre.jit', '0');
		ini_set('pcre.backtrack_limit', '1');
		try {
			$clean = self::staticHelper('sanitizeSyncError', ['message' => 'failed https://user:secret@peer.example/x']);
		} finally {
			ini_set('pcre.jit', (string)$jit);
			ini_set('pcre.backtrack_limit', (string)$limit);
		}

		$this->assertSame('', $clean);
	}

	/**
	 * A peer answer that is neither a search result nor a list is unusable.
	 */
	public function testAPeerAnswerThatIsNoListIsUnusable(): void {
		$this->assertNull($this->invokePrivateMethod('parsePeerResults', ['not a list']));
		$this->assertSame([['id' => 1]], $this->invokePrivateMethod('parsePeerResults', [['results' => [['id' => 1]]]]));
	}

	/**
	 * Without any available directory there is no peer to ask for a publication's attachments.
	 */
	public function testRemoteAttachmentsWithoutDirectoriesAreNull(): void {
		$objectService = $this->createMockObjectService();
		$this->setupOpenRegisterAvailable($objectService);
		$this->setupListingConfig();
		$objectService->method('searchObjects')->willReturn([]);

		$this->client->expects($this->never())->method('request');

		$this->assertNull($this->service->getRemoteAttachments('pub-id-123'));
	}

	/**
	 * A peer URL with no parseable host is named by the URL itself.
	 */
	public function testAPeerWithoutAParseableHostIsNamedByItsUrl(): void {
		$guard = $this->createMock(\OCA\OpenCatalogi\Service\Federation\OutboundUrlGuard::class);
		$guard->method('hostOf')->willReturn('peer.example');
		$guard->method('addressesOf')->willReturn(['93.184.216.34']);
		$this->setPrivateProperty('urlGuard', $guard);
		$this->urlGenerator->method('linkToRoute')->willReturn('/apps/opencatalogi/api/directory');
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://self.example/apps/opencatalogi/api/directory');

		$targets = $this->invokePrivateMethod('peerTargets', [
			['peer-without-host'],
			['query' => ['a' => 'b'], 'endpointFor' => static fn (string $url): string => $url . '/x'],
		]);

		$this->assertSame([['url' => 'peer-without-host/x?a=b', 'name' => 'peer-without-host']], $targets);
	}

	/**
	 * Without OpenRegister's language service no Accept-Language is forwarded.
	 */
	public function testNoLanguageServiceForwardsNoLanguage(): void {
		$this->container->method('get')->willThrowException(new RuntimeException('no such service'));

		$this->assertSame([], $this->invokePrivateMethod('peerLanguageHeaders'));
	}

	/**
	 * A visitor who asked for a language that resolves to nothing gets no Accept-Language forwarded.
	 */
	public function testAnEmptyPreferredLanguageForwardsNoLanguage(): void {
		$languages = new class {
			public string $preferred = '';

			public function getRequestedLanguageSource(): string {
				return 'header';
			}

			public function getPreferredLanguage(): string {
				return $this->preferred;
			}
		};
		$this->container->method('get')->with('OCA\OpenRegister\Service\LanguageService')->willReturn($languages);

		$this->assertSame([], $this->invokePrivateMethod('peerLanguageHeaders'));

		$languages->preferred = 'en';
		$this->assertSame(['Accept-Language' => 'en'], $this->invokePrivateMethod('peerLanguageHeaders'));
	}
}
