<?php

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\AppInfo\OpenRegisterCompatibility;
use OCA\OpenCatalogi\Service\RegisterSchemaLinkService;
use OCA\OpenCatalogi\Service\RegisterConfigurationFile;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ConfigurationService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenCatalogi\Service\SettingsLoadFailedException;
use RuntimeException;

/**
 * Unit tests for SettingsService.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  Unit\Service
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2
 * @link     https://www.OpenCatalogi.nl
 */
require_once __DIR__ . '/StubsConfigurationImport.php';

class SettingsServiceTest extends \PHPUnit\Framework\TestCase {

	use StubsConfigurationImport;

	/**
	 * @var IAppConfig|MockObject
	 */
	private IAppConfig|MockObject $config;

	/**
	 * @var ContainerInterface|MockObject
	 */
	private ContainerInterface|MockObject $container;

	/**
	 * @var IAppManager|MockObject
	 */
	private IAppManager|MockObject $appManager;

	/**
	 * @var LoggerInterface|MockObject
	 */
	private LoggerInterface|MockObject $logger;

	/**
	 * @var SettingsService
	 */
	private SettingsService $service;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		// Fourth constructor argument, added when the slug-fallback lookups
		// gained warning logs. The test still built the service with three, so
		// every case in this file died with ArgumentCountError before reaching
		// its assertion — 88 of them.
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->service = new SettingsService(
			$this->config,
			$this->container,
			$this->appManager,
			$this->logger,
			$this->createMock(RegisterSchemaLinkService::class)
		);

	}//end setUp()

	/**
	 * Helper: invoke a private method via reflection.
	 *
	 * @param object $object The object instance.
	 * @param string $methodName The private method name.
	 * @param array $parameters The parameters to pass.
	 *
	 * @return mixed The return value of the method.
	 */
	private function invokePrivateMethod(object $object, string $methodName, array $parameters = []): mixed {
		$reflection = new \ReflectionClass(get_class($object));
		$method = $reflection->getMethod($methodName);
		$method->setAccessible(true);

		return $method->invokeArgs($object, $parameters);
	}//end invokePrivateMethod()

	/**
	 * Create a mock ConfigurationService.
	 *
	 * @param string|null $storedVersion The version to return from getConfiguredAppVersion.
	 *
	 * @return ConfigurationService|MockObject
	 */
	private function createConfigServiceMock(?string $storedVersion = null): ConfigurationService|MockObject {
		$mock = $this->createMock(ConfigurationService::class);
		$mock->method('getConfiguredAppVersion')
			->willReturn($storedVersion);

		return $mock;
	}//end createConfigServiceMock()

	/**
	 * Create a mock RegisterMapper that returns specified registers.
	 *
	 * @param array $registers The registers to return from findAll.
	 *
	 * @return RegisterMapper|MockObject
	 */
	private function createRegisterMapperMock(array $registers = []): RegisterMapper|MockObject {
		$mock = $this->createMock(RegisterMapper::class);
		$mock->method('findAll')
			->willReturn($registers);

		return $mock;
	}//end createRegisterMapperMock()

	/**
	 * Create a mock SchemaMapper with a find callback.
	 *
	 * @param array $schemaMap Map of id => array data for jsonSerialize.
	 *
	 * @return SchemaMapper|MockObject
	 */
	private function createSchemaMapperMock(array $schemaMap = []): SchemaMapper|MockObject {
		$mock = $this->createMock(SchemaMapper::class);

		if (empty($schemaMap) === false) {
			$mock->method('find')
				->willReturnCallback(
					function (int $id) use ($schemaMap) {
						if (isset($schemaMap[$id]) === false) {
							throw new \Exception('Schema not found');
						}

						$schemaMock = $this->createMock(Schema::class);
						$schemaMock->method('jsonSerialize')
							->willReturn($schemaMap[$id]);
						return $schemaMock;
					}
				);

			// enrichRegistersWithSchemas() resolves every referenced schema in one
			// batched call rather than a find() per ID. Mirror the real mapper's
			// contract: a map keyed by schema ID, with unknown IDs simply absent.
			$mock->method('findMultipleOptimized')
				->willReturnCallback(
					function (array $ids) use ($schemaMap) {
						$found = [];
						foreach ($ids as $id) {
							if (isset($schemaMap[(int)$id]) === false) {
								continue;
							}

							$schemaMock = $this->createMock(Schema::class);
							$schemaMock->method('jsonSerialize')
								->willReturn($schemaMap[(int)$id]);
							$found[(int)$id] = $schemaMock;
						}

						return $found;
					}
				);
		}

		return $mock;
	}//end createSchemaMapperMock()

	// ---------------------------------------------------------------
	// isOpenRegisterInstalled
	// ---------------------------------------------------------------
	public function testIsOpenRegisterInstalledReturnsTrueWhenInstalledAndVersionMet(): void {
		$this->appManager->method('isInstalled')
			->with('openregister')
			->willReturn(true);

		$this->appManager->method('getAppVersion')
			->with('openregister')
			->willReturn('1.0.0');

		$this->assertTrue($this->service->isOpenRegisterInstalled('0.1.7'));

	}//end testIsOpenRegisterInstalledReturnsTrueWhenInstalledAndVersionMet()

	public function testIsOpenRegisterInstalledReturnsFalseWhenNotInstalled(): void {
		$this->appManager->method('isInstalled')
			->with('openregister')
			->willReturn(false);

		$this->assertFalse($this->service->isOpenRegisterInstalled());

	}//end testIsOpenRegisterInstalledReturnsFalseWhenNotInstalled()

	public function testIsOpenRegisterInstalledReturnsTrueWithNullVersion(): void {
		$this->appManager->method('isInstalled')
			->with('openregister')
			->willReturn(true);

		$this->assertTrue($this->service->isOpenRegisterInstalled(null));

	}//end testIsOpenRegisterInstalledReturnsTrueWithNullVersion()

	public function testIsOpenRegisterInstalledReturnsFalseWhenVersionTooLow(): void {
		$this->appManager->method('isInstalled')
			->with('openregister')
			->willReturn(true);

		$this->appManager->method('getAppVersion')
			->with('openregister')
			->willReturn('0.1.0');

		$this->assertFalse($this->service->isOpenRegisterInstalled('0.2.0'));

	}//end testIsOpenRegisterInstalledReturnsFalseWhenVersionTooLow()

	public function testIsOpenRegisterInstalledReturnsTrueWhenVersionEqual(): void {
		$this->appManager->method('isInstalled')
			->with('openregister')
			->willReturn(true);

		$this->appManager->method('getAppVersion')
			->with('openregister')
			->willReturn('0.1.7');

		$this->assertTrue($this->service->isOpenRegisterInstalled('0.1.7'));

	}//end testIsOpenRegisterInstalledReturnsTrueWhenVersionEqual()

	public function testIsOpenRegisterInstalledUsesDefaultMinVersion(): void {
		$this->appManager->method('isInstalled')
			->with('openregister')
			->willReturn(true);

		$this->appManager->method('getAppVersion')
			->with('openregister')
			->willReturn(OpenRegisterCompatibility::REQUIRED_VERSION);

		$this->assertTrue($this->service->isOpenRegisterInstalled());

	}//end testIsOpenRegisterInstalledUsesDefaultMinVersion()

	// ---------------------------------------------------------------
	// isOpenRegisterEnabled
	// ---------------------------------------------------------------
	public function testIsOpenRegisterEnabledReturnsTrue(): void {
		$this->appManager->method('isEnabledForUser')
			->with('openregister')
			->willReturn(true);

		$this->assertTrue($this->service->isOpenRegisterEnabled());

	}//end testIsOpenRegisterEnabledReturnsTrue()

	public function testIsOpenRegisterEnabledReturnsFalse(): void {
		$this->appManager->method('isEnabledForUser')
			->with('openregister')
			->willReturn(false);

		$this->assertFalse($this->service->isOpenRegisterEnabled());

	}//end testIsOpenRegisterEnabledReturnsFalse()

	// ---------------------------------------------------------------
	// getObjectService
	// ---------------------------------------------------------------
	public function testGetObjectServiceReturnsServiceWhenAvailable(): void {
		$mockObjectService = $this->createMock(ObjectService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister', 'opencatalogi']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($mockObjectService);

		$result = $this->service->getObjectService();
		$this->assertSame($mockObjectService, $result);

	}//end testGetObjectServiceReturnsServiceWhenAvailable()

	public function testGetObjectServiceThrowsWhenNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['opencatalogi']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister service is not available.');

		$this->service->getObjectService();

	}//end testGetObjectServiceThrowsWhenNotAvailable()

	// ---------------------------------------------------------------
	// getRegisterMapper
	// ---------------------------------------------------------------
	public function testGetRegisterMapperReturnsMapperWhenAvailable(): void {
		$mockMapper = $this->createMock(RegisterMapper::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Db\RegisterMapper')
			->willReturn($mockMapper);

		$result = $this->service->getRegisterMapper();
		$this->assertSame($mockMapper, $result);

	}//end testGetRegisterMapperReturnsMapperWhenAvailable()

	public function testGetRegisterMapperThrowsWhenNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('RegisterMapper is not available.');

		$this->service->getRegisterMapper();

	}//end testGetRegisterMapperThrowsWhenNotAvailable()

	// ---------------------------------------------------------------
	// getSchemaMapper
	// ---------------------------------------------------------------
	public function testGetSchemaMapperReturnsMapperWhenAvailable(): void {
		$mockMapper = $this->createMock(SchemaMapper::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Db\SchemaMapper')
			->willReturn($mockMapper);

		$result = $this->service->getSchemaMapper();
		$this->assertSame($mockMapper, $result);

	}//end testGetSchemaMapperReturnsMapperWhenAvailable()

	public function testGetSchemaMapperThrowsWhenNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('SchemaMapper is not available.');

		$this->service->getSchemaMapper();

	}//end testGetSchemaMapperThrowsWhenNotAvailable()

	// ---------------------------------------------------------------
	// getConfigurationService
	// ---------------------------------------------------------------
	public function testGetConfigurationServiceReturnsServiceWhenAvailable(): void {
		$mockService = $this->createMock(ConfigurationService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ConfigurationService')
			->willReturn($mockService);

		$result = $this->service->getConfigurationService();
		$this->assertSame($mockService, $result);

	}//end testGetConfigurationServiceReturnsServiceWhenAvailable()

	public function testGetConfigurationServiceThrowsWhenNotAvailable(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Configuration service is not available.');

		$this->service->getConfigurationService();

	}//end testGetConfigurationServiceThrowsWhenNotAvailable()

	// ---------------------------------------------------------------
	// getSettings
	// ---------------------------------------------------------------
	public function testGetSettingsWithOpenRegisterAvailable(): void {
		$mockRegister = $this->createMock(Register::class);
		$mockRegister->method('jsonSerialize')
			->willReturn(
				[
					'id' => 1,
					'slug' => 'publication',
					'schemas' => [1, 2],
				]
			);

		$mockRegisterMapper = $this->createRegisterMapperMock([$mockRegister]);
		$mockSchemaMapper = $this->createSchemaMapperMock(
			[
				1 => ['id' => 1, 'title' => 'Schema 1', 'slug' => 'schema-1'],
				2 => ['id' => 2, 'title' => 'Schema 2', 'slug' => 'schema-2'],
			]
		);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockRegisterMapper, $mockSchemaMapper) {
					if ($class === 'OCA\OpenRegister\Db\RegisterMapper') {
						return $mockRegisterMapper;
					}

					if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
						return $mockSchemaMapper;
					}

					return null;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->getSettings();

		$this->assertTrue($result['openRegisters']);
		$this->assertNotEmpty($result['availableRegisters']);
		$this->assertArrayHasKey('objectTypes', $result);
		$this->assertArrayHasKey('configuration', $result);
		$this->assertContains('catalog', $result['objectTypes']);
		$this->assertContains('listing', $result['objectTypes']);

	}//end testGetSettingsWithOpenRegisterAvailable()

	public function testGetSettingsWithoutOpenRegister(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->getSettings();

		$this->assertFalse($result['openRegisters']);
		$this->assertEmpty($result['availableRegisters']);
		$this->assertArrayHasKey('objectTypes', $result);
		$this->assertArrayHasKey('configuration', $result);

	}//end testGetSettingsWithoutOpenRegister()

	public function testGetSettingsObjectTypesContainAllExpectedTypes(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->getSettings();

		$expectedTypes = [
			'catalog',
			'listing',
			'organization',
			'theme',
			'glossary',
			'usageCounter',
			// ooapi-catalog-publication (OOAPI-010): materialized course/program/offering scope.
			'ooapi_courses',
			'ooapi_programs',
			'ooapi_offerings',
		];
		$this->assertSame($expectedTypes, $result['objectTypes']);

	}//end testGetSettingsObjectTypesContainAllExpectedTypes()

	public function testGetSettingsConfigurationContainsAllKeys(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->getSettings();

		$types = ['catalog', 'listing', 'organization', 'theme', 'glossary'];
		foreach ($types as $type) {
			$this->assertArrayHasKey("{$type}_source", $result['configuration']);
			$this->assertArrayHasKey("{$type}_schema", $result['configuration']);
			$this->assertArrayHasKey("{$type}_register", $result['configuration']);
		}

		$this->assertArrayHasKey('auto_publish_attachments', $result['configuration']);
		$this->assertArrayHasKey('auto_publish_objects', $result['configuration']);
		$this->assertArrayHasKey('use_old_style_publishing_view', $result['configuration']);

	}//end testGetSettingsConfigurationContainsAllKeys()

	public function testGetSettingsDefaultSourceIsOpenregister(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->getSettings();

		$types = ['catalog', 'listing', 'organization', 'theme', 'glossary'];
		foreach ($types as $type) {
			$this->assertSame('openregister', $result['configuration']["{$type}_source"]);
		}

	}//end testGetSettingsDefaultSourceIsOpenregister()

	public function testGetSettingsThrowsOnConfigError(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->config->method('getValueString')
			->willThrowException(new \Exception('Config read error'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to retrieve settings/');

		$this->service->getSettings();

	}//end testGetSettingsThrowsOnConfigError()

	// ---------------------------------------------------------------
	// updateSettings
	// ---------------------------------------------------------------
	public function testUpdateSettingsSuccess(): void {
		$inputData = [
			'catalog_source' => 'openregister',
			'catalog_schema' => '5',
			'catalog_register' => '1',
		];

		$this->config->expects($this->exactly(3))
			->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) {
					$this->assertSame('opencatalogi', $app);
					return true;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key) use ($inputData) {
					return $inputData[$key] ?? '';
				}
			);

		$result = $this->service->updateSettings($inputData);

		$this->assertSame('openregister', $result['catalog_source']);
		$this->assertSame('5', $result['catalog_schema']);
		$this->assertSame('1', $result['catalog_register']);

	}//end testUpdateSettingsSuccess()

	/**
	 * Throws RuntimeException when an allowlisted key causes a write failure.
	 *
	 * @return void
	 */
	public function testUpdateSettingsThrowsOnFailure(): void {
		// Use a known allowlisted key so setValueString is actually called.
		$this->config->method('setValueString')
			->willThrowException(new \Exception('Write error'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to update settings/');

		$this->service->updateSettings(['catalog_source' => 'openregister']);

	}//end testUpdateSettingsThrowsOnFailure()

	/**
	 * Silently drops unknown keys without touching config storage (C1 allowlist contract).
	 *
	 * @return void
	 */
	public function testUpdateSettingsUnknownKeyIsSilentlyFiltered(): void {
		// Unknown keys must be dropped without touching config storage.
		// This is the allowlist contract introduced in wave-3 (C1).
		$this->config->expects($this->never())->method('setValueString');

		$result = $this->service->updateSettings(['key' => 'value', 'unknown_setting' => 'bad']);

		$this->assertSame([], $result);

	}//end testUpdateSettingsUnknownKeyIsSilentlyFiltered()

	/**
	 * The channel sources keep only known channels with a source slug (REQ-WND-001).
	 *
	 * @return void
	 */
	public function testChannelSourcesKeepOnlyKnownChannelsWithASlug(): void {
		$stored = null;
		$this->config->expects($this->once())->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored = [$key, $value];
				return true;
			}
		);

		$this->service->updateSettings(
			['channel_sources' => ['plooi' => ' plooi-api ', 'national-woo-index' => '', 'somewhere-else' => 'x']]
		);

		$this->assertSame(['channel_sources', '{"plooi":"plooi-api"}'], $stored);

	}//end testChannelSourcesKeepOnlyKnownChannelsWithASlug()

	/**
	 * The publication languages are stored as a JSON list of valid tags,
	 * Dutch first and once, whether sent as a list or as its JSON text
	 * (publication-translations D6).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
	 */
	public function testPublicationLanguagesAreStoredAsTagsWithDutchFirst(): void {
		$stored = [];
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[] = [$key, $value];
				return true;
			}
		);

		$this->service->updateSettings(['publication_languages' => ['EN', ' de ', 'en', 'xx-!!', 42, 'nl', 'fr-BE']]);
		$this->service->updateSettings(['publication_languages' => '["fy"]']);
		$this->service->updateSettings(['publication_languages' => 'not json']);

		$this->assertSame(
			[
				['publication_languages', '["nl","en","de","fr-BE"]'],
				['publication_languages', '["nl","fy"]'],
				['publication_languages', '["nl"]'],
			],
			$stored
		);
	}//end testPublicationLanguagesAreStoredAsTagsWithDutchFirst()

	/**
	 * The embargo lift groups are stored as a JSON list of group ids, trimmed and once each,
	 * whether sent as a list, as its JSON text or as comma separated text; an empty list keeps
	 * the default `["admin"]` (publication-schedule-guards REQ-PSG-002).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.1
	 */
	public function testEmbargoLiftGroupsAreStoredAsAListOfGroupIds(): void {
		$stored = [];
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[] = [$key, $value];
				return true;
			}
		);

		$this->service->updateSettings(['publication_embargo_lift_groups' => [' admin ', 'publicatie-beheer', 'admin', 42, '']]);
		$this->service->updateSettings(['publication_embargo_lift_groups' => '["griffie"]']);
		$this->service->updateSettings(['publication_embargo_lift_groups' => 'griffie, admin ,']);
		$this->service->updateSettings(['publication_embargo_lift_groups' => []]);

		$this->assertSame(
			expected: [
				['publication_embargo_lift_groups', '["admin","publicatie-beheer"]'],
				['publication_embargo_lift_groups', '["griffie"]'],
				['publication_embargo_lift_groups', '["griffie","admin"]'],
				['publication_embargo_lift_groups', '["admin"]'],
			],
			actual: $stored
		);
	}//end testEmbargoLiftGroupsAreStoredAsAListOfGroupIds()

	/**
	 * Without a stored value the settings report Dutch and English.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
	 */
	public function testPublicationLanguagesDefaultToDutchAndEnglish(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $default
		);

		$this->assertSame('["nl","en"]', $this->service->getSettings()['configuration']['publication_languages']);
	}//end testPublicationLanguagesDefaultToDutchAndEnglish()

	/**
	 * Returns empty array when no settings are passed.
	 *
	 * @return void
	 */
	public function testUpdateSettingsEmptyArray(): void {
		$result = $this->service->updateSettings([]);
		$this->assertSame([], $result);

	}//end testUpdateSettingsEmptyArray()

	// ---------------------------------------------------------------
	// getPublishingOptions
	// ---------------------------------------------------------------
	public function testGetPublishingOptionsAllFalse(): void {
		$this->config->method('getValueString')
			->willReturn('false');

		$result = $this->service->getPublishingOptions();

		$this->assertFalse($result['auto_publish_attachments']);
		$this->assertFalse($result['auto_publish_objects']);
		$this->assertFalse($result['use_old_style_publishing_view']);

	}//end testGetPublishingOptionsAllFalse()

	public function testGetPublishingOptionsAllTrue(): void {
		$this->config->method('getValueString')
			->willReturn('true');

		$result = $this->service->getPublishingOptions();

		$this->assertTrue($result['auto_publish_attachments']);
		$this->assertTrue($result['auto_publish_objects']);
		$this->assertTrue($result['use_old_style_publishing_view']);

	}//end testGetPublishingOptionsAllTrue()

	public function testGetPublishingOptionsMixed(): void {
		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = 'false') {
					if ($key === 'auto_publish_attachments') {
						return 'true';
					}

					return 'false';
				}
			);

		$result = $this->service->getPublishingOptions();

		$this->assertTrue($result['auto_publish_attachments']);
		$this->assertFalse($result['auto_publish_objects']);
		$this->assertFalse($result['use_old_style_publishing_view']);

	}//end testGetPublishingOptionsMixed()

	public function testGetPublishingOptionsThrowsOnError(): void {
		$this->config->method('getValueString')
			->willThrowException(new \Exception('Config error'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to retrieve publishing options/');

		$this->service->getPublishingOptions();

	}//end testGetPublishingOptionsThrowsOnError()

	// ---------------------------------------------------------------
	// updatePublishingOptions
	// ---------------------------------------------------------------
	public function testUpdatePublishingOptionsWithBooleanTrue(): void {
		$this->config->method('setValueString')->willReturn(true);
		$this->config->method('getValueString')
			->willReturn('true');

		$result = $this->service->updatePublishingOptions(
			[
				'auto_publish_attachments' => true,
			]
		);

		$this->assertTrue($result['auto_publish_attachments']);

	}//end testUpdatePublishingOptionsWithBooleanTrue()

	public function testUpdatePublishingOptionsWithStringTrue(): void {
		$this->config->method('setValueString')->willReturn(true);
		$this->config->method('getValueString')
			->willReturn('true');

		$result = $this->service->updatePublishingOptions(
			[
				'auto_publish_objects' => 'true',
			]
		);

		$this->assertTrue($result['auto_publish_objects']);

	}//end testUpdatePublishingOptionsWithStringTrue()

	public function testUpdatePublishingOptionsWithFalseValue(): void {
		$this->config->expects($this->once())
			->method('setValueString')
			->with('opencatalogi', 'auto_publish_attachments', 'false')
			->willReturn(true);

		$this->config->method('getValueString')
			->willReturn('false');

		$result = $this->service->updatePublishingOptions(
			[
				'auto_publish_attachments' => false,
			]
		);

		$this->assertFalse($result['auto_publish_attachments']);

	}//end testUpdatePublishingOptionsWithFalseValue()

	public function testUpdatePublishingOptionsIgnoresInvalidKeys(): void {
		$this->config->expects($this->never())
			->method('setValueString')->willReturn(true);

		$result = $this->service->updatePublishingOptions(
			[
				'invalid_option' => 'true',
			]
		);

		$this->assertEmpty($result);

	}//end testUpdatePublishingOptionsIgnoresInvalidKeys()

	public function testUpdatePublishingOptionsMultipleOptions(): void {
		$this->config->expects($this->exactly(3))
			->method('setValueString')->willReturn(true);

		$this->config->method('getValueString')
			->willReturn('true');

		$result = $this->service->updatePublishingOptions(
			[
				'auto_publish_attachments' => true,
				'auto_publish_objects' => true,
				'use_old_style_publishing_view' => true,
			]
		);

		$this->assertCount(3, $result);
		$this->assertTrue($result['auto_publish_attachments']);
		$this->assertTrue($result['auto_publish_objects']);
		$this->assertTrue($result['use_old_style_publishing_view']);

	}//end testUpdatePublishingOptionsMultipleOptions()

	public function testUpdatePublishingOptionsThrowsOnError(): void {
		$this->config->method('setValueString')
			->willThrowException(new \Exception('Write error'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to update publishing options/');

		$this->service->updatePublishingOptions(
			[
				'auto_publish_attachments' => true,
			]
		);

	}//end testUpdatePublishingOptionsThrowsOnError()

	public function testUpdatePublishingOptionsBooleanConversionForZero(): void {
		$this->config->expects($this->once())
			->method('setValueString')
			->with('opencatalogi', 'auto_publish_attachments', 'false')
			->willReturn(true);

		$this->config->method('getValueString')
			->willReturn('false');

		$result = $this->service->updatePublishingOptions(
			[
				'auto_publish_attachments' => 0,
			]
		);

		$this->assertFalse($result['auto_publish_attachments']);

	}//end testUpdatePublishingOptionsBooleanConversionForZero()

	public function testUpdatePublishingOptionsEmptyInput(): void {
		$this->config->expects($this->never())
			->method('setValueString')->willReturn(true);

		$result = $this->service->updatePublishingOptions([]);

		$this->assertEmpty($result);

	}//end testUpdatePublishingOptionsEmptyInput()

	// ---------------------------------------------------------------
	// getVersionInfo
	// ---------------------------------------------------------------
	public function testGetVersionInfoVersionsMatch(): void {
		$mockConfigService = $this->createConfigServiceMock('2.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('2.0.0');

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ConfigurationService')
			->willReturn($mockConfigService);

		$result = $this->service->getVersionInfo();

		$this->assertSame('OpenCatalogi', $result['appName']);
		$this->assertSame('2.0.0', $result['appVersion']);
		$this->assertSame('2.0.0', $result['configuredVersion']);
		$this->assertTrue($result['versionsMatch']);
		$this->assertFalse($result['needsUpdate']);

	}//end testGetVersionInfoVersionsMatch()

	public function testGetVersionInfoVersionsDontMatch(): void {
		$mockConfigService = $this->createConfigServiceMock('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('2.0.0');

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ConfigurationService')
			->willReturn($mockConfigService);

		$result = $this->service->getVersionInfo();

		$this->assertFalse($result['versionsMatch']);
		$this->assertTrue($result['needsUpdate']);

	}//end testGetVersionInfoVersionsDontMatch()

	public function testGetVersionInfoNoStoredVersion(): void {
		$mockConfigService = $this->createConfigServiceMock(null);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('1.0.0');

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ConfigurationService')
			->willReturn($mockConfigService);

		$result = $this->service->getVersionInfo();

		$this->assertFalse($result['versionsMatch']);
		$this->assertTrue($result['needsUpdate']);
		$this->assertNull($result['configuredVersion']);

	}//end testGetVersionInfoNoStoredVersion()

	public function testGetVersionInfoThrowsOnError(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->appManager->method('getAppVersion')
			->willThrowException(new \Exception('Version error'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to get version information/');

		$this->service->getVersionInfo();

	}//end testGetVersionInfoThrowsOnError()

	public function testGetVersionInfoStoredVersionNewer(): void {
		$mockConfigService = $this->createConfigServiceMock('3.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('2.0.0');

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->service->getVersionInfo();

		$this->assertFalse($result['versionsMatch']);
		$this->assertFalse($result['needsUpdate']);

	}//end testGetVersionInfoStoredVersionNewer()

	// ---------------------------------------------------------------
	// manualImport
	// ---------------------------------------------------------------
	public function testManualImportVersionsMatchNoForce(): void {
		$mockConfigService = $this->createConfigServiceMock('2.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->willReturn('2.0.0');

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->service->manualImport(false);

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('already up to date', $result['message']);
		$this->assertArrayHasKey('versionInfo', $result);

	}//end testManualImportVersionsMatchNoForce()

	public function testManualImportForced(): void {
		$mockConfigService = $this->createConfigServiceMock('2.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->willReturn('2.0.0');

		// getAppPath will fail since we don't have the actual app path.
		$this->appManager->method('getAppPath')
			->willThrowException(new \Exception('App path not found'));

		$this->container->method('get')
			->willReturn($mockConfigService);

		$this->logger->expects($this->once())
			->method('error')
			->with(
				'OpenCatalogi settings: loading the configuration failed',
				$this->callback(callback: static fn (array $context): bool => $context['exception'] instanceof \Exception)
			);

		$result = $this->service->manualImport(true);

		// The load logs the failure once and throws; manualImport() does not log
		// it again, and the caller gets a generic failure without the exception's text.
		$this->assertFalse($result['success']);
		$this->assertSame(expected: 'Import failed. The details are in the Nextcloud log.', actual: $result['error']);
		$this->assertStringNotContainsString(needle: 'App path not found', haystack: json_encode($result));

	}//end testManualImportForced()

	public function testManualImportNeedsUpdate(): void {
		$mockConfigService = $this->createConfigServiceMock('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->willReturn('2.0.0');

		// loadSettings will fail due to no app path.
		$this->appManager->method('getAppPath')
			->willThrowException(new \Exception('App path not found'));

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->service->manualImport(false);

		// Versions don't match, so import is attempted, but loadSettings fails.
		$this->assertFalse($result['success']);
		$this->assertArrayHasKey('error', $result);

	}//end testManualImportNeedsUpdate()

	public function testManualImportSuccessWithValidFile(): void {
		$tmpDir = sys_get_temp_dir() . '/opencatalogi_test_' . uniqid();
		mkdir($tmpDir . '/lib/Settings', 0777, true);
		$jsonData = json_encode(
			[
				'x-openregister' => ['sourceUrl' => 'test', 'sourceType' => 'local'],
			]
		);
		file_put_contents($tmpDir . '/lib/Settings/publication_register.json', $jsonData);

		$mockConfigService = $this->createMock(ConfigurationService::class);
		$mockConfigService->method('getConfiguredAppVersion')
			->willReturn('1.0.0');
		$this->stubImport($mockConfigService, static fn (): array => ['registers' => [], 'schemas' => []]);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->willReturn('2.0.0');

		$this->appManager->method('getAppPath')
			->willReturn($tmpDir);

		$this->container->method('get')
			->willReturn($mockConfigService);

		try {
			$result = $this->service->manualImport(false);
			$this->assertTrue($result['success']);
			$this->assertStringContainsString('successfully', $result['message']);
		} finally {
			unlink($tmpDir . '/lib/Settings/publication_register.json');
			rmdir($tmpDir . '/lib/Settings');
			rmdir($tmpDir . '/lib');
			rmdir($tmpDir);
		}

	}//end testManualImportSuccessWithValidFile()

	// ---------------------------------------------------------------
	// loadSettings
	// ---------------------------------------------------------------
	public function testLoadSettingsFileNotFound(): void {
		$this->appManager->method('getAppPath')
			->with('opencatalogi')
			->willReturn('/tmp/nonexistent-app-path');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to load settings/');

		$this->service->loadSettings();

	}//end testLoadSettingsFileNotFound()

	/**
	 * A failed load is logged with the full exception, and the caller's exception names no path.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-admin-settings/tasks.md#task-4
	 */
	public function testAFailedLoadIsLoggedAndTheCallerGetsNoDetails(): void {
		$this->appManager->method('getAppPath')
			->with('opencatalogi')
			->willReturn('/tmp/nonexistent-app-path');

		$this->logger->expects($this->once())
			->method('error')
			->with(
				'OpenCatalogi settings: loading the configuration failed',
				$this->callback(
					callback: static fn (array $context): bool => str_contains((string)$context['exception']->getMessage(), '/tmp/nonexistent-app-path')
				)
			);

		try {
			$this->service->loadSettings();
			$this->fail(message: 'A missing configuration file must fail the load.');
		} catch (SettingsLoadFailedException $e) {
			$this->assertSame(expected: SettingsLoadFailedException::MESSAGE, actual: $e->getMessage());
			$this->assertStringNotContainsString(needle: 'nonexistent-app-path', haystack: $e->getMessage());
			$this->assertStringContainsString(needle: 'nonexistent-app-path', haystack: (string)$e->getPrevious()?->getMessage());
		}

	}//end testAFailedLoadIsLoggedAndTheCallerGetsNoDetails()

	public function testLoadSettingsInvalidJson(): void {
		$tmpDir = sys_get_temp_dir() . '/opencatalogi_test_' . uniqid();
		mkdir($tmpDir . '/lib/Settings', 0777, true);
		file_put_contents($tmpDir . '/lib/Settings/publication_register.json', '{invalid json}');

		$this->appManager->method('getAppPath')
			->with('opencatalogi')
			->willReturn($tmpDir);

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessageMatches('/Failed to load settings/');
			$this->service->loadSettings();
		} finally {
			unlink($tmpDir . '/lib/Settings/publication_register.json');
			rmdir($tmpDir . '/lib/Settings');
			rmdir($tmpDir . '/lib');
			rmdir($tmpDir);
		}

	}//end testLoadSettingsInvalidJson()

	public function testLoadSettingsValidJsonCallsImport(): void {
		$tmpDir = sys_get_temp_dir() . '/opencatalogi_test_' . uniqid();
		mkdir($tmpDir . '/lib/Settings', 0777, true);
		$jsonData = json_encode(
			[
				'x-openregister' => [
					'sourceUrl' => 'test/path',
					'sourceType' => 'local',
				],
				'registers' => [],
				'schemas' => [],
			]
		);
		file_put_contents($tmpDir . '/lib/Settings/publication_register.json', $jsonData);

		$mockConfigService = $this->createMock(ConfigurationService::class);
		$this->stubImport($mockConfigService, static fn (): array => ['registers' => [], 'schemas' => []]);

		$this->appManager->method('getAppPath')
			->with('opencatalogi')
			->willReturn($tmpDir);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ConfigurationService')
			->willReturn($mockConfigService);

		try {
			$result = $this->service->loadSettings();
			$this->assertIsArray($result);
			$this->assertArrayHasKey('registers', $result);
			$this->assertArrayHasKey('schemas', $result);
		} finally {
			unlink($tmpDir . '/lib/Settings/publication_register.json');
			rmdir($tmpDir . '/lib/Settings');
			rmdir($tmpDir . '/lib');
			rmdir($tmpDir);
		}

	}//end testLoadSettingsValidJsonCallsImport()

	public function testLoadSettingsForceFlag(): void {
		$tmpDir = sys_get_temp_dir() . '/opencatalogi_test_' . uniqid();
		mkdir($tmpDir . '/lib/Settings', 0777, true);
		$jsonData = json_encode(['data' => 'test']);
		file_put_contents($tmpDir . '/lib/Settings/publication_register.json', $jsonData);

		$mockConfigService = $this->createMock(ConfigurationService::class);
		$this->stubImport(
			$mockConfigService,
			function (string $appId, array $data, string $version, bool $force): array {
				$this->assertSame('opencatalogi', $appId);
				$this->assertIsArray($data);
				$this->assertSame('1.0.0', $version);
				$this->assertTrue($force);
				return ['registers' => [], 'schemas' => []];
			},
			$this->once()
		);

		$this->appManager->method('getAppPath')
			->willReturn($tmpDir);

		$this->appManager->method('getAppVersion')
			->willReturn('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockConfigService);

		try {
			$this->service->loadSettings(true);
		} finally {
			unlink($tmpDir . '/lib/Settings/publication_register.json');
			rmdir($tmpDir . '/lib/Settings');
			rmdir($tmpDir . '/lib');
			rmdir($tmpDir);
		}

	}//end testLoadSettingsForceFlag()

	public function testLoadSettingsAddsOpenregisterMetadata(): void {
		$tmpDir = sys_get_temp_dir() . '/opencatalogi_test_' . uniqid();
		mkdir($tmpDir . '/lib/Settings', 0777, true);
		// JSON without x-openregister metadata.
		$jsonData = json_encode(['someKey' => 'someValue']);
		file_put_contents($tmpDir . '/lib/Settings/publication_register.json', $jsonData);

		$capturedData = null;
		$mockConfigService = $this->createMock(ConfigurationService::class);
		$this->stubImport(
			$mockConfigService,
			function (string $appId, array $data, string $version, bool $force) use (&$capturedData): array {
				$capturedData = $data;
				return ['registers' => [], 'schemas' => []];
			}
		);

		$this->appManager->method('getAppPath')
			->willReturn($tmpDir);

		$this->appManager->method('getAppVersion')
			->willReturn('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockConfigService);

		try {
			$this->service->loadSettings();
			$this->assertArrayHasKey('x-openregister', $capturedData);
			$this->assertArrayHasKey('sourceUrl', $capturedData['x-openregister']);
			$this->assertSame('local', $capturedData['x-openregister']['sourceType']);
		} finally {
			unlink($tmpDir . '/lib/Settings/publication_register.json');
			rmdir($tmpDir . '/lib/Settings');
			rmdir($tmpDir . '/lib');
			rmdir($tmpDir);
		}

	}//end testLoadSettingsAddsOpenregisterMetadata()

	// ---------------------------------------------------------------
	// autoConfigure
	// ---------------------------------------------------------------
	public function testAutoConfigureEmptyRegisters(): void {
		$mockMapper = $this->createRegisterMapperMock([]);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockMapper);

		$result = $this->service->autoConfigure();

		$this->assertSame([], $result);

	}//end testAutoConfigureEmptyRegisters()

	public function testAutoConfigureWithMatchingRegister(): void {
		$mockMapper = $this->createRegisterMapperMock(
			[
				[
					'id' => 1,
					'slug' => 'publication',
					'schemas' => [
						['id' => 10, 'title' => 'catalog'],
						['id' => 11, 'title' => 'listing'],
					],
				],
			]
		);

		$mockSchemaMapper = $this->createSchemaMapperMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockMapper, $mockSchemaMapper) {
					if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
						return $mockSchemaMapper;
					}

					return $mockMapper;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->autoConfigure();

		$this->assertArrayHasKey('catalog_register', $result);
		$this->assertSame(1, $result['catalog_register']);
		$this->assertArrayHasKey('catalog_schema', $result);
		$this->assertSame(10, $result['catalog_schema']);
		$this->assertArrayHasKey('listing_register', $result);
		$this->assertArrayHasKey('listing_schema', $result);

	}//end testAutoConfigureWithMatchingRegister()

	public function testAutoConfigureWithRegisterObjectEntities(): void {
		$mockRegister = $this->createMock(Register::class);
		$mockRegister->method('jsonSerialize')
			->willReturn(
				[
					'id' => 5,
					'slug' => 'my-publication-register',
					'schemas' => [
						['id' => 20, 'title' => 'organization'],
					],
				]
			);

		$mockMapper = $this->createRegisterMapperMock([$mockRegister]);
		$mockSchemaMapper = $this->createSchemaMapperMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockMapper, $mockSchemaMapper) {
					if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
						return $mockSchemaMapper;
					}

					return $mockMapper;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->autoConfigure();

		$this->assertArrayHasKey('organization_register', $result);
		$this->assertSame(5, $result['organization_register']);

	}//end testAutoConfigureWithRegisterObjectEntities()

	public function testAutoConfigureNoMatchingRegister(): void {
		$mockMapper = $this->createRegisterMapperMock(
			[
				[
					'id' => 1,
					'slug' => 'completely-different',
					'schemas' => [],
				],
			]
		);

		$mockSchemaMapper = $this->createSchemaMapperMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockMapper, $mockSchemaMapper) {
					if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
						return $mockSchemaMapper;
					}

					return $mockMapper;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->autoConfigure();

		$this->assertEmpty($result);

	}//end testAutoConfigureNoMatchingRegister()

	public function testAutoConfigureThrowsOnError(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/Failed to auto-configure/');

		$this->service->autoConfigure();

	}//end testAutoConfigureThrowsOnError()

	public function testAutoConfigureWithEmptySchemas(): void {
		$mockMapper = $this->createRegisterMapperMock(
			[
				[
					'id' => 1,
					'slug' => 'publication',
					'schemas' => [],
				],
			]
		);

		$mockSchemaMapper = $this->createSchemaMapperMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockMapper, $mockSchemaMapper) {
					if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
						return $mockSchemaMapper;
					}

					return $mockMapper;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->autoConfigure();

		// Register matches but no schemas to match.
		$this->assertArrayHasKey('catalog_register', $result);
		$this->assertArrayNotHasKey('catalog_schema', $result);

	}//end testAutoConfigureWithEmptySchemas()

	public function testAutoConfigureSkipsNonArraySchemas(): void {
		$mockMapper = $this->createRegisterMapperMock(
			[
				[
					'id' => 1,
					'slug' => 'publication',
					'schemas' => ['not-an-array', 42],
				],
			]
		);

		$mockSchemaMapper = $this->createSchemaMapperMock();

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockMapper, $mockSchemaMapper) {
					if ($class === 'OCA\OpenRegister\Db\SchemaMapper') {
						return $mockSchemaMapper;
					}

					return $mockMapper;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->autoConfigure();

		// Register matches, but non-array schemas are skipped.
		$this->assertArrayHasKey('catalog_register', $result);
		$this->assertArrayNotHasKey('catalog_schema', $result);

	}//end testAutoConfigureSkipsNonArraySchemas()

	// ---------------------------------------------------------------
	// initialize
	// ---------------------------------------------------------------
	public function testInitializeSuccess(): void {
		$this->appManager->method('isInstalled')
			->willReturn(true);

		$this->appManager->method('getAppVersion')
			->willReturnCallback(
				function (string $appId) {
					if ($appId === 'openregister') {
						return OpenRegisterCompatibility::REQUIRED_VERSION;
					}

					return '2.0.0';
				}
			);

		$mockRegisterMapper = $this->createRegisterMapperMock([]);
		$mockConfigService = $this->createConfigServiceMock('2.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockRegisterMapper, $mockConfigService) {
					if ($class === 'OCA\OpenRegister\Db\RegisterMapper') {
						return $mockRegisterMapper;
					}

					if ($class === 'OCA\OpenRegister\Service\ConfigurationService') {
						return $mockConfigService;
					}

					return null;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$result = $this->service->initialize();

		$this->assertTrue($result['openRegister']);
		$this->assertTrue($result['settingsLoaded']);
		$this->assertEmpty($result['errors']);

	}//end testInitializeSuccess()

	public function testInitializeWithPartialFailure(): void {
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->appManager->method('enableApp')
			->willThrowException(new \InvalidArgumentException('openregister is not installed, cannot be enabled.'));

		$result = $this->service->initialize();

		$this->assertFalse($result['openRegister']);
		$this->assertFalse($result['autoConfigured']);
		$this->assertCount(1, $result['errors']);
		$this->assertStringContainsString('App Store', $result['errors'][0]);

	}//end testInitializeWithPartialFailure()

	public function testInitializeAutoConfiguresWhenNotEmpty(): void {
		$this->appManager->method('isInstalled')
			->willReturn(true);

		$this->appManager->method('getAppVersion')
			->willReturnCallback(
				function (string $appId) {
					return OpenRegisterCompatibility::REQUIRED_VERSION;
				}
			);

		$mockRegisterMapper = $this->createRegisterMapperMock(
			[
				[
					'id' => 1,
					'slug' => 'publication',
					'schemas' => [
						['id' => 10, 'title' => 'catalog'],
					],
				],
			]
		);

		$mockConfigService = $this->createConfigServiceMock('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturnCallback(
				function (string $class) use ($mockRegisterMapper, $mockConfigService) {
					if ($class === 'OCA\OpenRegister\Db\RegisterMapper') {
						return $mockRegisterMapper;
					}

					if ($class === 'OCA\OpenRegister\Service\ConfigurationService') {
						return $mockConfigService;
					}

					return null;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key, string $default = '') {
					return $default;
				}
			);

		$this->config->method('setValueString')->willReturn(true);

		$result = $this->service->initialize();

		$this->assertTrue($result['openRegister']);
		$this->assertTrue($result['autoConfigured']);

	}//end testInitializeAutoConfiguresWhenNotEmpty()

	// ---------------------------------------------------------------
	// Private: enrichRegistersWithSchemas
	// ---------------------------------------------------------------
	public function testEnrichRegistersWithSchemasEmptyArray(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$mockSchemaMapper = $this->createSchemaMapperMock();
		$this->container->method('get')
			->willReturn($mockSchemaMapper);

		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [[]]);
		$this->assertSame([], $result);

	}//end testEnrichRegistersWithSchemasEmptyArray()

	public function testEnrichRegistersWithSchemasNoSchemaMapper(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$registers = [['id' => 1, 'slug' => 'test', 'schemas' => [1, 2]]];
		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [$registers]);

		// Falls back to returning registers as-is.
		$this->assertSame($registers, $result);

	}//end testEnrichRegistersWithSchemasNoSchemaMapper()

	public function testEnrichRegistersWithSchemasReplacesIds(): void {
		$mockSchemaMapper = $this->createSchemaMapperMock(
			[
				10 => ['id' => 10, 'title' => 'Schema 10'],
				20 => ['id' => 20, 'title' => 'Schema 20'],
			]
		);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Db\SchemaMapper')
			->willReturn($mockSchemaMapper);

		$registers = [['id' => 1, 'slug' => 'test', 'schemas' => [10, 20]]];
		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [$registers]);

		$this->assertCount(1, $result);
		$this->assertCount(2, $result[0]['schemas']);
		$this->assertSame(10, $result[0]['schemas'][0]['id']);
		$this->assertSame(20, $result[0]['schemas'][1]['id']);

	}//end testEnrichRegistersWithSchemasReplacesIds()

	public function testEnrichRegistersWithSchemasHandlesObjects(): void {
		$mockSchemaMapper = $this->createSchemaMapperMock(
			[
				5 => ['id' => 5, 'title' => 'Schema 5'],
			]
		);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockSchemaMapper);

		$registerObj = $this->createMock(Register::class);
		$registerObj->method('jsonSerialize')
			->willReturn(['id' => 1, 'slug' => 'test', 'schemas' => [5]]);

		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [[$registerObj]]);

		$this->assertCount(1, $result);
		$this->assertSame(5, $result[0]['schemas'][0]['id']);

	}//end testEnrichRegistersWithSchemasHandlesObjects()

	public function testEnrichRegistersWithSchemasEmptySchemasArray(): void {
		$mockSchemaMapper = $this->createSchemaMapperMock([]);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockSchemaMapper);

		$registers = [['id' => 1, 'slug' => 'test', 'schemas' => []]];
		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [$registers]);

		$this->assertCount(1, $result);
		$this->assertEmpty($result[0]['schemas']);

	}//end testEnrichRegistersWithSchemasEmptySchemasArray()

	public function testEnrichRegistersWithSchemasSkipsNonNumericIds(): void {
		$mockSchemaMapper = $this->createSchemaMapperMock([]);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockSchemaMapper);

		$existingSchemaData = ['id' => 99, 'title' => 'Already resolved'];
		$registers = [['id' => 1, 'slug' => 'test', 'schemas' => [$existingSchemaData]]];
		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [$registers]);

		$this->assertCount(1, $result);
		$this->assertSame($existingSchemaData, $result[0]['schemas'][0]);

	}//end testEnrichRegistersWithSchemasSkipsNonNumericIds()

	public function testEnrichRegistersWithSchemasHandlesSchemaNotFound(): void {
		$mockSchemaMapper = $this->createMock(SchemaMapper::class);
		$mockSchemaMapper->method('find')
			->willThrowException(new \Exception('Schema not found'));

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockSchemaMapper);

		$registers = [['id' => 1, 'slug' => 'test', 'schemas' => [999]]];
		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [$registers]);

		$this->assertCount(1, $result);
		$this->assertEmpty($result[0]['schemas']);

	}//end testEnrichRegistersWithSchemasHandlesSchemaNotFound()

	public function testEnrichRegistersWithSchemasNoSchemasKey(): void {
		$mockSchemaMapper = $this->createSchemaMapperMock([]);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->willReturn($mockSchemaMapper);

		$registers = [['id' => 1, 'slug' => 'test']];
		$result = $this->invokePrivateMethod($this->service, 'enrichRegistersWithSchemas', [$registers]);

		$this->assertCount(1, $result);

	}//end testEnrichRegistersWithSchemasNoSchemasKey()

	// ---------------------------------------------------------------
	// Private: updateObjectTypeConfiguration
	// ---------------------------------------------------------------
	public function testUpdateObjectTypeConfigurationWithSchemaArrays(): void {
		$importResult = [
			'schemas' => [
				['slug' => 'catalog', 'id' => 10],
				['slug' => 'listing', 'id' => 11],
			],
			'registers' => [
				['slug' => 'publication', 'id' => 1],
			],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$this->assertSame('openregister', $storedValues['catalog_source']);
		$this->assertSame('10', $storedValues['catalog_schema']);
		$this->assertSame('1', $storedValues['catalog_register']);
		$this->assertSame('11', $storedValues['listing_schema']);
		$this->assertSame('1', $storedValues['listing_register']);

	}//end testUpdateObjectTypeConfigurationWithSchemaArrays()

	public function testUpdateObjectTypeConfigurationWithSchemaObjects(): void {
		$schemaMock = $this->createMock(Schema::class);
		$schemaMock->method('jsonSerialize')
			->willReturn(['slug' => 'theme', 'id' => 30]);

		$registerMock = $this->createMock(Register::class);
		$registerMock->method('jsonSerialize')
			->willReturn(['slug' => 'publication', 'id' => 2]);

		$importResult = [
			'schemas' => [$schemaMock],
			'registers' => [$registerMock],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$this->assertSame('30', $storedValues['theme_schema']);
		$this->assertSame('2', $storedValues['theme_register']);

	}//end testUpdateObjectTypeConfigurationWithSchemaObjects()

	public function testUpdateObjectTypeConfigurationNoMatchingRegister(): void {
		$importResult = [
			'schemas' => [
				['slug' => 'catalog', 'id' => 10],
			],
			'registers' => [
				['slug' => 'something-else', 'id' => 1],
			],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$this->assertSame('openregister', $storedValues['catalog_source']);
		$this->assertSame('10', $storedValues['catalog_schema']);
		$this->assertArrayNotHasKey('catalog_register', $storedValues);

	}//end testUpdateObjectTypeConfigurationNoMatchingRegister()

	public function testUpdateObjectTypeConfigurationEmptyResult(): void {
		$importResult = [
			'schemas' => [],
			'registers' => [],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		// 'organization' is absent: its keys come from OpenRegister's shared
		// organisation now, not from this app's own import result.
		$types = ['catalog', 'listing', 'theme', 'glossary'];
		foreach ($types as $type) {
			$this->assertSame('openregister', $storedValues["{$type}_source"]);
			$this->assertArrayNotHasKey("{$type}_schema", $storedValues);
			$this->assertArrayNotHasKey("{$type}_register", $storedValues);
		}

	}//end testUpdateObjectTypeConfigurationEmptyResult()

	public function testUpdateObjectTypeConfigurationWithUuidFallback(): void {
		// `catalog` stands in for what `page` used to demonstrate here. The
		// behaviour under test is the uuid fallback when a row carries no id,
		// not anything specific to the object type.
		$importResult = [
			'schemas' => [
				['slug' => 'catalog', 'uuid' => 'abc-123'],
			],
			'registers' => [
				['slug' => 'publication', 'uuid' => 'reg-456'],
			],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$this->assertSame('abc-123', $storedValues['catalog_schema']);
		$this->assertSame('reg-456', $storedValues['catalog_register']);

	}//end testUpdateObjectTypeConfigurationWithUuidFallback()

	public function testUpdateObjectTypeConfigurationSetsAllObjectTypes(): void {
		$importResult = [
			'schemas' => [],
			'registers' => [],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$expectedTypes = ['catalog', 'listing', 'theme', 'glossary'];
		foreach ($expectedTypes as $type) {
			$this->assertArrayHasKey("{$type}_source", $storedValues);
		}

		// The organisation is NOT resolved from this app's import result. It is
		// OpenRegister's schema now, so an import carrying a row called
		// `organization` must not reinstate a key pointing at this app's copy.
		$this->assertArrayNotHasKey('organization_source', $storedValues);
		$this->assertArrayNotHasKey('organization_schema', $storedValues);
		$this->assertArrayNotHasKey('organization_register', $storedValues);

	}//end testUpdateObjectTypeConfigurationSetsAllObjectTypes()

	/**
	 * The organisation keys are resolved from OpenRegister.
	 *
	 * They cannot come from this app's import result any more: the schema is
	 * OpenRegister's `nc-organisation` projection. They keep their NAMES so the
	 * object store resolves the type exactly as before and no frontend change
	 * was needed, which is the whole reason that consolidation was cheap.
	 *
	 * @return void
	 */
	public function testTheOrganisationKeysComeFromOpenRegister(): void {
		// The accessors declare OpenRegister return types, so these must be
		// mocks of the real mappers — an anonymous stand-in trips the return
		// type, the accessor throws, and the method bails looking like a
		// deliberate soft failure.
		// Real entities with their ids set by reflection. `getId()` is a magic
		// Entity accessor, so PHPUnit refuses to configure it on a mock.
		$register = new \OCA\OpenRegister\Db\Register();
		$schema = new \OCA\OpenRegister\Db\Schema();
		foreach ([[$register, 2], [$schema, 38]] as [$entity, $id]) {
			$property = (new \ReflectionClass($entity))->getProperty('id');
			$property->setAccessible(true);
			$property->setValue($entity, $id);
		}

		$registerMapper = $this->createMock(\OCA\OpenRegister\Db\RegisterMapper::class);
		$registerMapper->method('find')->willReturn($register);
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($schema);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static function (string $id) use ($registerMapper, $schemaMapper) {
				if (str_contains($id, 'RegisterMapper') === true) {
					return $registerMapper;
				}

				return $schemaMapper;
			}
		);

		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'resolveSharedOrganisationConfiguration', []);

		$this->assertSame('openregister', $stored['organization_source']);
		$this->assertSame('2', $stored['organization_register']);
		$this->assertSame('38', $stored['organization_schema']);

	}//end testTheOrganisationKeysComeFromOpenRegister()

	/**
	 * The import path, on a fresh install and after an upgrade alike, points the
	 * organisation keys at OpenRegister's `directory` register and its
	 * `nc-organisation` projection, the keys the Organizations pages resolve.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-organisations-page-edits-the-shared-organisation/specs/shared-organisation/spec.md
	 */
	public function testOrganisationKeysResolveToTheProjection(): void {
		$register = new \OCA\OpenRegister\Db\Register();
		$schema = new \OCA\OpenRegister\Db\Schema();
		foreach ([[$register, 4], [$schema, 51]] as [$entity, $id]) {
			$property = (new \ReflectionClass($entity))->getProperty('id');
			$property->setAccessible(true);
			$property->setValue($entity, $id);
		}

		// Other lookups on the import path ask the same mappers for other slugs; only these two exist.
		$asked = [];
		$only = static function (string $slug, object $entity) use (&$asked): \Closure {
			return static function ($id) use ($slug, $entity, &$asked): object {
				$asked[] = $id;
				if ($id === $slug) {
					return $entity;
				}

				throw new \OCP\AppFramework\Db\DoesNotExistException('no ' . (string)$id);
			};
		};
		$registerMapper = $this->createMock(\OCA\OpenRegister\Db\RegisterMapper::class);
		$registerMapper->method('find')->willReturnCallback($only('directory', $register));
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$schemaMapper->method('find')->willReturnCallback($only('nc-organisation', $schema));

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static function (string $id) use ($registerMapper, $schemaMapper) {
				if (str_contains($id, 'RegisterMapper') === true) {
					return $registerMapper;
				}

				return $schemaMapper;
			}
		);

		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [['schemas' => [], 'registers' => []]]);

		$this->assertSame('4', $stored['organization_register']);
		$this->assertSame('51', $stored['organization_schema']);
		$this->assertContains('directory', $asked);
		$this->assertContains('nc-organisation', $asked);

	}//end testOrganisationKeysResolveToTheProjection()

	/**
	 * OpenRegister being absent leaves the keys unset rather than failing.
	 *
	 * A missing picker option is a smaller failure than an import that dies, and
	 * an older OpenRegister may simply not carry the projection yet.
	 *
	 * @return void
	 */
	public function testAnAbsentOpenRegisterLeavesTheKeysUnset(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);

		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'resolveSharedOrganisationConfiguration', []);

		$this->assertSame([], $stored, 'nothing is written when OpenRegister is absent');

	}//end testAnAbsentOpenRegisterLeavesTheKeysUnset()

	/**
	 * A missing projection is the same soft failure: an OpenRegister too old to
	 * carry `nc-organisation` must not break an import.
	 *
	 * @return void
	 */
	public function testAMissingProjectionLeavesTheKeysUnset(): void {
		$registerMapper = $this->createMock(\OCA\OpenRegister\Db\RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new \RuntimeException('no such register'));

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn($registerMapper);

		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'resolveSharedOrganisationConfiguration', []);

		$this->assertSame([], $stored, 'nothing is written when the projection is absent');

	}//end testAMissingProjectionLeavesTheKeysUnset()

	// ---------------------------------------------------------------
	// Private: shouldLoadSettings
	// ---------------------------------------------------------------
	public function testShouldLoadSettingsReturnsTrueNoStoredVersion(): void {
		$mockConfigService = $this->createConfigServiceMock(null);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->willReturn('1.0.0');

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->invokePrivateMethod($this->service, 'shouldLoadSettings', []);

		$this->assertTrue($result);

	}//end testShouldLoadSettingsReturnsTrueNoStoredVersion()

	public function testShouldLoadSettingsReturnsTrueWhenNewer(): void {
		$mockConfigService = $this->createConfigServiceMock('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('2.0.0');

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->invokePrivateMethod($this->service, 'shouldLoadSettings', []);

		$this->assertTrue($result);

	}//end testShouldLoadSettingsReturnsTrueWhenNewer()

	public function testShouldLoadSettingsReturnsFalseWhenSameVersion(): void {
		$mockConfigService = $this->createConfigServiceMock('1.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('1.0.0');

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->invokePrivateMethod($this->service, 'shouldLoadSettings', []);

		$this->assertFalse($result);

	}//end testShouldLoadSettingsReturnsFalseWhenSameVersion()

	public function testShouldLoadSettingsReturnsTrueOnException(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn([]);

		$this->appManager->method('getAppVersion')
			->willThrowException(new \Exception('Error'));

		$result = $this->invokePrivateMethod($this->service, 'shouldLoadSettings', []);

		$this->assertTrue($result);

	}//end testShouldLoadSettingsReturnsTrueOnException()

	public function testShouldLoadSettingsReturnsFalseWhenOlderVersion(): void {
		$mockConfigService = $this->createConfigServiceMock('3.0.0');

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->appManager->method('getAppVersion')
			->with('opencatalogi')
			->willReturn('2.0.0');

		$this->container->method('get')
			->willReturn($mockConfigService);

		$result = $this->invokePrivateMethod($this->service, 'shouldLoadSettings', []);

		$this->assertFalse($result);

	}//end testShouldLoadSettingsReturnsFalseWhenOlderVersion()

	/**
	 * `document` was retired: an attachment is a file on the publication now.
	 *
	 * This test used to assert the opposite, that `document_*` keys were
	 * persisted. It is inverted rather than deleted, because the case it guards
	 * is real: a legacy instance still HAS the schema, so an import result will
	 * still carry it, and provisioning must not quietly reinstate configuration
	 * for a type the app no longer offers.
	 *
	 * The publication keys must still be written, which is what proves the
	 * document schema was skipped rather than the whole result being ignored.
	 *
	 * @return void
	 */
	public function testUpdateObjectTypeConfigurationSkipsTheRetiredDocumentSchema(): void {
		$importResult = [
			'schemas' => [
				['slug' => 'publication', 'id' => 42],
				['slug' => 'document', 'id' => 43],
			],
			'registers' => [
				['slug' => 'publication', 'id' => 7],
			],
		];

		$storedValues = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$storedValues) {
					$storedValues[$key] = $value;
					return true;
				}
			);

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		// No document_* key is written, even though the import result carries the
		// schema — which is exactly what a legacy instance's import looks like.
		$this->assertArrayNotHasKey('document_source', $storedValues, 'document_source was reinstated');
		$this->assertArrayNotHasKey('document_schema', $storedValues, 'document_schema was reinstated');
		$this->assertArrayNotHasKey('document_register', $storedValues, 'document_register was reinstated');

		// The publication keys ARE written. Without this the test would pass
		// just as well if provisioning had done nothing at all.
		$this->assertSame('42', $storedValues['publication_schema']);
		$this->assertSame('7', $storedValues['publication_register']);

	}//end testUpdateObjectTypeConfigurationSkipsTheRetiredDocumentSchema()

	/**
	 * `updateSettings()` no longer accepts `document_*` keys.
	 *
	 * The allowlist is built from the same object-type enumeration the settings
	 * screen renders, so retiring the type retires the keys with it. Inverted
	 * from the test that asserted they were accepted: an API that still took
	 * them would let an operator configure a type the app does not have.
	 *
	 * @return void
	 */
	public function testUpdateSettingsRejectsTheRetiredDocumentKeys(): void {
		$inputData = [
			'document_source' => 'openregister',
			'document_schema' => '43',
			'document_register' => '7',
		];

		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key) use (&$stored) {
					return $stored[$key] ?? '';
				}
			);

		$result = $this->service->updateSettings($inputData);

		$this->assertArrayNotHasKey('document_source', $result, 'document_source is still accepted');
		$this->assertArrayNotHasKey('document_schema', $result, 'document_schema is still accepted');
		$this->assertArrayNotHasKey('document_register', $result, 'document_register is still accepted');
		$this->assertSame([], $stored, 'a rejected key must not be written to app-config either');

	}//end testUpdateSettingsRejectsTheRetiredDocumentKeys()

	/**
	 * The allowlist still ACCEPTS a live object type.
	 *
	 * Added alongside the inversion above, and not merely for symmetry: with
	 * only the rejection test, an allowlist that rejected EVERYTHING would pass.
	 * The two together say what the allowlist actually does — this type through,
	 * that one not.
	 *
	 * @return void
	 */
	public function testUpdateSettingsAcceptsALiveObjectType(): void {
		$inputData = [
			'catalog_source' => 'openregister',
			'catalog_schema' => '43',
			'catalog_register' => '7',
		];

		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$this->config->method('getValueString')
			->willReturnCallback(
				function (string $app, string $key) use (&$stored) {
					return $stored[$key] ?? '';
				}
			);

		$result = $this->service->updateSettings($inputData);

		$this->assertSame('openregister', $result['catalog_source']);
		$this->assertSame('43', $result['catalog_schema']);
		$this->assertSame('7', $result['catalog_register']);
		$this->assertSame('43', $stored['catalog_schema'], 'an accepted key must reach app-config');

	}//end testUpdateSettingsAcceptsALiveObjectType()

	// ---------------------------------------------------------------
	// updateObjectTypeConfiguration() — WOO key map
	// (fix-woo-capability-provisioning / WOO-PROV-002)
	// ---------------------------------------------------------------

	/**
	 * A mocked import result containing the `publication` register and both
	 * `wooBatch`/`wooAssessment` schemas must set all three WOO config keys:
	 * `woo_register` (the register id), `woo_batch_schema` and
	 * `woo_assessment_schema` (the respective schema ids).
	 *
	 * @return void
	 */
	public function testUpdateObjectTypeConfigurationSetsAllThreeWooKeys(): void {
		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$importResult = [
			'registers' => [
				['id' => 99, 'slug' => 'publication'],
			],
			'schemas' => [
				['id' => 101, 'slug' => 'wooBatch'],
				['id' => 102, 'slug' => 'wooAssessment'],
			],
		];

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$this->assertSame('99', $stored['woo_register']);
		$this->assertSame('101', $stored['woo_batch_schema']);
		$this->assertSame('102', $stored['woo_assessment_schema']);

	}//end testUpdateObjectTypeConfigurationSetsAllThreeWooKeys()

	/**
	 * When the import result does not contain a `wooAssessment` schema,
	 * `woo_assessment_schema` must be left untouched (never overwritten with
	 * an empty value) — while `woo_register` and `woo_batch_schema` are still
	 * set from the data that IS present.
	 *
	 * @return void
	 */
	public function testUpdateObjectTypeConfigurationLeavesMissingWooAssessmentSchemaUntouched(): void {
		$stored = [];
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) use (&$stored) {
					$stored[$key] = $value;
					return true;
				}
			);

		$importResult = [
			'registers' => [
				['id' => 99, 'slug' => 'publication'],
			],
			'schemas' => [
				['id' => 101, 'slug' => 'wooBatch'],
			],
		];

		$this->invokePrivateMethod($this->service, 'updateObjectTypeConfiguration', [$importResult]);

		$this->assertSame('99', $stored['woo_register']);
		$this->assertSame('101', $stored['woo_batch_schema']);
		$this->assertArrayNotHasKey('woo_assessment_schema', $stored);

	}//end testUpdateObjectTypeConfigurationLeavesMissingWooAssessmentSchemaUntouched()

	/**
	 * A disabled-but-installed OpenRegister is enabled through the public app manager.
	 *
	 * @return void
	 */
	public function testInstallOrUpdateOpenRegisterEnablesAnInstalledButDisabledApp(): void {
		$enabled = false;
		$this->appManager->method('isInstalled')
			->willReturnCallback(
				function () use (&$enabled): bool {
					return $enabled;
				}
			);
		$this->appManager->method('getAppVersion')->willReturn('1.0.0');
		$this->appManager->expects($this->once())
			->method('enableApp')
			->with('openregister')
			->willReturnCallback(
				function () use (&$enabled): void {
					$enabled = true;
				}
			);

		$this->assertTrue($this->service->installOrUpdateOpenRegister('0.1.7'));

	}//end testInstallOrUpdateOpenRegisterEnablesAnInstalledButDisabledApp()

	/**
	 * A missing OpenRegister cannot be installed through public API: a clear RuntimeException.
	 *
	 * @return void
	 */
	public function testInstallOrUpdateOpenRegisterThrowsClearErrorWhenMissing(): void {
		$this->appManager->method('isInstalled')->willReturn(false);
		$this->appManager->method('enableApp')
			->willThrowException(new \OCP\App\AppPathNotFoundException('Could not find path for openregister'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Install it from the Nextcloud App Store');

		$this->service->installOrUpdateOpenRegister();

	}//end testInstallOrUpdateOpenRegisterThrowsClearErrorWhenMissing()

	/**
	 * A too-old OpenRegister cannot be upgraded through public API: a clear RuntimeException.
	 *
	 * @return void
	 */
	public function testInstallOrUpdateOpenRegisterThrowsClearErrorWhenTooOld(): void {
		$this->appManager->method('isInstalled')->willReturn(true);
		$this->appManager->method('getAppVersion')->willReturn('0.1.0');
		$this->appManager->expects($this->never())->method('enableApp');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('version 0.1.0 is older than the required 0.2.0');

		$this->service->installOrUpdateOpenRegister('0.2.0');

	}//end testInstallOrUpdateOpenRegisterThrowsClearErrorWhenTooOld()

	/**
	 * The method no longer references the private OC_App API.
	 *
	 * @return void
	 */
	public function testSettingsServiceUsesNoPrivateOcAppApi(): void {
		$source = (string)file_get_contents(__DIR__ . '/../../../lib/Service/SettingsService.php');
		$code = (string)preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source);
		$this->assertStringNotContainsString('OC_App', $code);

	}//end testSettingsServiceUsesNoPrivateOcAppApi()
	/**
	 * The public cache time defaults to 60 seconds (REQ-PAC-003).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-the-administrator-sets-the-cache-time-req-pac-003
	 *
	 * @return void
	 */
	public function testThePublicCacheTimeDefaultsToSixtySeconds(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = '') => $default
		);

		$result = $this->service->getSettings();

		$this->assertSame('60', $result['configuration']['public_api_cache_seconds']);

	}//end testThePublicCacheTimeDefaultsToSixtySeconds()

	/**
	 * The administrator sets the cache time; zero is kept, a negative or unreadable value becomes zero (REQ-PAC-003).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-the-administrator-sets-the-cache-time-req-pac-003
	 *
	 * @return void
	 */
	public function testTheAdministratorSetsThePublicCacheTime(): void {
		$stored = [];
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored) {
				$stored[$key] = $value;
				return true;
			}
		);
		$this->config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') use (&$stored) {
				return ($stored[$key] ?? $default);
			}
		);

		$this->assertSame('300', $this->service->updateSettings(['public_api_cache_seconds' => 300])['public_api_cache_seconds']);
		$this->assertSame('0', $this->service->updateSettings(['public_api_cache_seconds' => '0'])['public_api_cache_seconds']);
		$this->assertSame('0', $this->service->updateSettings(['public_api_cache_seconds' => '-5'])['public_api_cache_seconds']);
		$this->assertSame('0', $this->service->updateSettings(['public_api_cache_seconds' => 'soon'])['public_api_cache_seconds']);
		$this->assertSame('3600', $this->service->updateSettings(['public_api_cache_seconds' => 31536000])['public_api_cache_seconds']);
		// REQ-PTS-001: the two settings that shape a publication's pages can be saved.
		$this->assertSame(
			['publication_url_template' => 'https://open.gemeente.nl/p/{id}', 'publication_url_catalog' => 'woo'],
			$this->service->updateSettings(['publication_url_template' => 'https://open.gemeente.nl/p/{id}', 'publication_url_catalog' => 'woo'])
		);

	}//end testTheAdministratorSetsThePublicCacheTime()

	/**
	 * The administrator saves a valid list of websites; it is stored as the CSV the allowlist reads (REQ-SCO-003).
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-administrator-edits-the-list-of-allowed-websites-req-sco-003
	 *
	 * @return void
	 */
	public function testTheAdministratorSavesTheAllowedWebsites(): void {
		$stored = [];
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[$key] = $value;
				return true;
			}
		);
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key) use (&$stored): string {
				return ($stored[$key] ?? '');
			}
		);

		$result = $this->service->updateSettings(['cors_allowed_origins' => "https://www.voorbeeldgemeente.nl
https://andere.example"]);

		$this->assertSame(['cors_allowed_origins' => 'https://www.voorbeeldgemeente.nl,https://andere.example'], $result);

	}//end testTheAdministratorSavesTheAllowedWebsites()

	/**
	 * A line with a path refuses the save before anything is written, naming the line (REQ-SCO-003).
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-administrator-edits-the-list-of-allowed-websites-req-sco-003
	 *
	 * @return void
	 */
	public function testALineWithAPathIsRefusedByName(): void {
		$this->config->expects($this->never())->method('setValueString');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('"https://www.voorbeeldgemeente.nl/zoeken" is not a website origin');

		$this->service->updateSettings(['public_api_cache_seconds' => 30, 'cors_allowed_origins' => 'https://www.voorbeeldgemeente.nl/zoeken']);

	}//end testALineWithAPathIsRefusedByName()

	/**
	 * The allowlist is reported with the other settings, `*` until an administrator sets it.
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-administrator-edits-the-list-of-allowed-websites-req-sco-003
	 *
	 * @return void
	 */
	public function testTheAllowlistIsReportedWithItsDefault(): void {
		$this->appManager->method('getInstalledApps')->willReturn([]);
		$this->config->method('getValueString')->willReturnArgument(2);

		$this->assertSame('*', $this->service->getSettings()['configuration']['cors_allowed_origins']);

	}//end testTheAllowlistIsReportedWithItsDefault()

	/**
	 * Search indexing defaults to allowed, and only `blocked` is stored as blocked (REQ-WAB-003).
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md
	 *
	 * @return void
	 */
	public function testTheAdministratorSwitchesSearchIndexing(): void {
		$stored = [];
		$this->appManager->method('getInstalledApps')->willReturn([]);
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored) {
				$stored[$key] = $value;
				return true;
			}
		);
		$this->config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') use (&$stored) {
				return ($stored[$key] ?? $default);
			}
		);

		$this->assertSame('allowed', $this->service->getSettings()['configuration']['search_indexing']);
		$this->assertSame('blocked', $this->service->updateSettings(['search_indexing' => 'blocked'])['search_indexing']);
		$this->assertSame('allowed', $this->service->updateSettings(['search_indexing' => 'allowed'])['search_indexing']);
		$this->assertSame('allowed', $this->service->updateSettings(['search_indexing' => 'BLOCK'])['search_indexing']);

	}//end testTheAdministratorSwitchesSearchIndexing()
	/**
	 * A default licence named by its code is stored as its EU authority IRI (REQ-DCC-001).
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/tasks.md#task-1.4
	 *
	 * @return void
	 */
	public function testTheDefaultLicenceIsStoredAsItsAuthorityIri(): void {
		$stored = [];
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored[$key] = $value;
				return true;
			}
		);
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key) use (&$stored): string {
				return ($stored[$key] ?? '');
			}
		);

		$result = $this->service->updateSettings(data: ['dcat_default_license' => 'CC_BY_4_0']);

		$this->assertSame(
			expected: ['dcat_default_license' => 'http://publications.europa.eu/resource/authority/licence/CC_BY_4_0'],
			actual: $result
		);

	}//end testTheDefaultLicenceIsStoredAsItsAuthorityIri()

	/**
	 * A default licence outside the list refuses the whole save before anything is written (REQ-DCC-001).
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/tasks.md#task-1.4
	 *
	 * @return void
	 */
	public function testAnUnlistedDefaultLicenceIsRefused(): void {
		$this->config->expects($this->never())->method('setValueString');

		$this->expectException(exception: \InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'dcat_default_license');

		$this->service->updateSettings(data: ['public_api_cache_seconds' => 30, 'dcat_default_license' => 'vrij te gebruiken']);

	}//end testAnUnlistedDefaultLicenceIsRefused()

	/**
	 * The sync interval is stored clamped into the allowed range and read back.
	 *
	 * @return void
	 */
	public function testUpdateSyncOptionsStoresTheClampedInterval(): void {
		$stored = [];
		$this->config->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value) use (&$stored): bool {
				$stored[] = [$app, $key, $value];
				return true;
			}
		);
		$this->config->method('getValueInt')->willReturnCallback(static function () use (&$stored): int {
			return ($stored[count($stored) - 1][2] ?? 3600);
		});

		$tooShort = $this->service->updateSyncOptions(['sync_interval_seconds' => '5']);
		$tooLong = $this->service->updateSyncOptions(['sync_interval_seconds' => 99999999]);

		$this->assertSame([['opencatalogi', 'sync_interval_seconds', 900], ['opencatalogi', 'sync_interval_seconds', 86400]], $stored);
		$this->assertSame(900, $tooShort['sync_interval_seconds']);
		$this->assertSame(86400, $tooLong['sync_interval_seconds']);
		$this->assertSame(3600, $tooLong['default_interval_seconds']);
	}//end testUpdateSyncOptionsStoresTheClampedInterval()

	/**
	 * Without the interval nothing is written and the current options are answered.
	 *
	 * @return void
	 */
	public function testUpdateSyncOptionsWithoutTheIntervalWritesNothing(): void {
		$this->config->expects($this->never())->method('setValueInt');
		$this->config->method('getValueInt')->willReturn(7200);

		$this->assertSame(7200, $this->service->updateSyncOptions(['other' => 1])['sync_interval_seconds']);
	}//end testUpdateSyncOptionsWithoutTheIntervalWritesNothing()

	/**
	 * A failing config read is wrapped in a RuntimeException naming the read.
	 *
	 * @return void
	 */
	public function testGetSyncOptionsWrapsAFailingRead(): void {
		$this->config->method('getValueInt')->willThrowException(new \Exception('db gone'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Failed to retrieve sync options: db gone');

		$this->service->getSyncOptions();
	}//end testGetSyncOptionsWrapsAFailingRead()

	/**
	 * A failing config write is wrapped in a RuntimeException naming the update.
	 *
	 * @return void
	 */
	public function testUpdateSyncOptionsWrapsAFailingWrite(): void {
		$this->config->method('setValueInt')->willThrowException(new \Exception('read-only'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Failed to update sync options: read-only');

		$this->service->updateSyncOptions(['sync_interval_seconds' => 3600]);
	}//end testUpdateSyncOptionsWrapsAFailingWrite()

	/**
	 * A container entry of the wrong type is no connection reporter and no job list.
	 *
	 * @return void
	 */
	public function testAWrongContainerEntryIsNoReporterAndNoJobList(): void {
		$this->container->method('get')->willReturn(new \stdClass());

		$this->assertNull($this->invokePrivateMethod($this->service, 'connectionReporter'));
		$this->assertNull($this->invokePrivateMethod($this->service, 'jobList'));
	}//end testAWrongContainerEntryIsNoReporterAndNoJobList()

	/**
	 * Lift groups that are neither a string nor a list fall back to the default group.
	 *
	 * @return void
	 */
	public function testLiftGroupsOfAnotherTypeFallBackToTheDefault(): void {
		$key     = 'publication_embargo_lift_groups';
		$default = $this->invokePrivateMethod($this->service, 'storableSetting', [$key, 42]);

		$this->assertSame($default, $this->invokePrivateMethod($this->service, 'storableSetting', [$key, null]));
		$this->assertSame(['admin'], json_decode($default, true));
		$this->assertSame(['redactie'], json_decode($this->invokePrivateMethod($this->service, 'storableSetting', [$key, ' redactie ']), true));
	}//end testLiftGroupsOfAnotherTypeFallBackToTheDefault()

	/**
	 * Without OpenRegister's mappers the shared organisation writes no organization_* setting.
	 *
	 * @return void
	 */
	public function testWithoutMappersTheSharedOrganisationIsNotConfigured(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturn(null);
		$this->config->expects($this->never())->method('setValueString');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->invokePrivateMethod($this->service, 'resolveSharedOrganisationConfiguration'));
	}//end testWithoutMappersTheSharedOrganisationIsNotConfigured()

	/**
	 * A shipped register that is not JSON, or a schema that is not an object, answers no schema.
	 *
	 * @return void
	 */
	public function testShippedSchemaOfAnUnusableRegisterIsEmpty(): void {
		$dir = sys_get_temp_dir() . '/oc-shipped-' . bin2hex(random_bytes(4));
		mkdir($dir);
		try {
			file_put_contents($dir . '/publication_register.json', 'not json');
			$this->assertSame([], SettingsService::shippedSchema(settingsDir: $dir, slug: 'publication'));

			file_put_contents($dir . '/publication_register.json', json_encode(['components' => ['schemas' => ['publication' => 'text', 'theme' => ['title' => 'Theme']]]]));
			$this->assertSame([], SettingsService::shippedSchema(settingsDir: $dir, slug: 'publication'));
			$this->assertSame(['title' => 'Theme'], SettingsService::shippedSchema(settingsDir: $dir, slug: 'theme'));
		} finally {
			unlink($dir . '/publication_register.json');
			rmdir($dir);
		}
	}//end testShippedSchemaOfAnUnusableRegisterIsEmpty()

	/**
	 * A schema map that already names every expected schema is returned without a lookup.
	 *
	 * @return void
	 */
	public function testACompleteSchemaMapNeedsNoLookup(): void {
		$this->container->expects($this->never())->method('get');
		$slugs = $this->invokePrivateMethod($this->service, 'expectedSchemaSlugs');
		$map = array_fill_keys($slugs, 7);

		$this->assertSame($map, $this->invokePrivateMethod($this->service, 'fillMissingSchemaIds', [$map]));
	}//end testACompleteSchemaMapNeedsNoLookup()
	/**
	 * A failure before the load (OpenRegister absent) is logged once by manualImport()
	 * itself, and the caller gets the generic failure without the exception's text.
	 *
	 * @return void
	 */
	public function testManualImportLogsAFailureThatIsNotALoadFailure(): void {
		$this->appManager->method('getInstalledApps')->willReturn(['files']);
		$this->appManager->method('getAppVersion')->willReturn('2.0.0');
		$this->container->expects($this->never())->method('get');

		$this->logger->expects($this->once())
			->method('error')
			->with(
				'OpenCatalogi settings: importing the configuration failed',
				$this->callback(callback: static fn (array $context): bool => $context['exception'] instanceof \RuntimeException
					&& str_contains($context['exception']->getMessage(), 'Configuration service is not available.'))
			);

		$result = $this->service->manualImport(true);

		$this->assertFalse($result['success']);
		$this->assertSame('Import failed. The details are in the Nextcloud log.', $result['error']);
		$this->assertStringNotContainsString('Configuration service', (string)json_encode($result));
	}//end testManualImportLogsAFailureThatIsNotALoadFailure()

	/**
	 * A configuration file that exists but cannot be read is refused, not read as empty.
	 *
	 * @return void
	 */
	public function testAnUnreadableConfigurationFileIsRefused(): void {
		$path = tempnam(sys_get_temp_dir(), 'oc-config-');
		file_put_contents($path, '{"a": 1}');
		chmod($path, 0000);
		if (is_readable($path) === true) {
			unlink($path);
			$this->markTestSkipped('This user can read a file with no permissions (root).');
		}

		set_error_handler(static fn (): bool => true);
		try {
			$this->invokePrivateMethod(new RegisterConfigurationFile(), 'readConfigurationFile', [$path]);
			$this->fail('An unreadable configuration file must be refused.');
		} catch (\RuntimeException $e) {
			$this->assertSame('Failed to read configuration file: ' . $path, $e->getMessage());
		} finally {
			restore_error_handler();
			unlink($path);
		}
	}//end testAnUnreadableConfigurationFileIsRefused()

	/**
	 * An unreadable register fragment is skipped; the readable ones still merge.
	 *
	 * @return void
	 */
	public function testAnUnreadableRegisterFragmentIsSkipped(): void {
		$dir = sys_get_temp_dir() . '/oc-fragments-' . uniqid();
		mkdir($dir);
		file_put_contents($dir . '/01-unreadable.json', '{"unreadable": true}');
		file_put_contents($dir . '/02-readable.json', '{"readable": true}');
		chmod($dir . '/01-unreadable.json', 0000);
		if (is_readable($dir . '/01-unreadable.json') === true) {
			array_map('unlink', glob($dir . '/*.json'));
			rmdir($dir);
			$this->markTestSkipped('This user can read a file with no permissions (root).');
		}

		set_error_handler(static fn (): bool => true);
		try {
			$merged = $this->invokePrivateMethod(new RegisterConfigurationFile(), 'mergeRegisterFragments', [['base' => true], $dir]);
		} finally {
			restore_error_handler();
			array_map('unlink', glob($dir . '/*.json'));
			rmdir($dir);
		}

		$this->assertSame(['base' => true, 'readable' => true], $merged);
	}//end testAnUnreadableRegisterFragmentIsSkipped()
}//end class
