<?php

/**
 * Unit tests for SetupController (ADR-042 first-time-setup contract).
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\BroadcastServiceInterface;
use OCA\OpenCatalogi\Contract\ConnectionReporterInterface;
use OCA\OpenCatalogi\Contract\DemoDataServiceInterface;
use OCA\OpenCatalogi\Contract\DirectoryServiceInterface;
use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenCatalogi\Controller\Setup\SetupActions;
use OCA\OpenCatalogi\Controller\Setup\SetupCatalogSteps;
use OCA\OpenCatalogi\Controller\Setup\SetupDemoDataSteps;
use OCA\OpenCatalogi\Controller\Setup\SetupFederationSteps;
use OCA\OpenCatalogi\Controller\Setup\SetupSettingsStep;
use OCA\OpenCatalogi\Controller\Setup\SetupStatusReport;
use OCA\OpenCatalogi\Controller\Setup\SetupStepRunner;
use OCA\OpenCatalogi\Controller\SetupController;
use OCA\OpenCatalogi\Service\BroadcastService;
use OCA\OpenCatalogi\Service\DemoDataService;
use OCA\OpenCatalogi\Service\DirectoryService;
use OCA\OpenCatalogi\Service\SettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for SetupController.
 */
class SetupControllerTest extends TestCase {

	/**
	 * The setup contract version, read from the code rather than typed.
	 *
	 * These assertions used to hardcode `2`. Bumping the setup version
	 * to 3 left three literals in this file
	 * stale at once — one asserting the reported version, one seeding the
	 * `onboarding_completed_version` short-circuit (which then no longer
	 * matched, so a step silently reported "not done"), and one asserting the
	 * value written back. Reading the constant means the next bump cannot
	 * quietly invalidate the tests that are supposed to guard it.
	 *
	 * @return int
	 */
	private static function setupVersion(): int {
		return SetupCatalogSteps::SETUP_VERSION;
	}//end setupVersion()
	private $demoDataService;

	private IRequest|MockObject $request;
	private IAppConfig|MockObject $config;
	private SettingsService|MockObject $settingsService;
	private DirectoryService|MockObject $directoryService;
	private BroadcastService|MockObject $broadcastService;
	private ContainerInterface|MockObject $container;
	private IL10N|MockObject $l10n;
	private LoggerInterface|MockObject $logger;
	private IUserSession|MockObject $userSession;
	private SetupController $controller;

	/**
	 * Backing store for the mocked IAppConfig getValueString/setValueString.
	 *
	 * @var array<string,string>
	 */
	private array $configValues = [];

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->settingsService = $this->createMock(SettingsService::class);
		$this->directoryService = $this->createMock(DirectoryService::class);
		$this->broadcastService = $this->createMock(BroadcastService::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userSession = $this->createMock(IUserSession::class);

		// Default to a signed-in user so status()'s login guard passes; the
		// anonymous path is asserted explicitly in its own test.
		$this->userSession->method('getUser')->willReturn($this->createMock(\OCP\IUser::class));

		$this->l10n->method('t')
			->willReturnCallback(
				fn (string $text, array $params = []) => $params === [] ? $text : vsprintf($text, $params)
			);

		// A stateful IAppConfig backed by $this->configValues.
		$this->config->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = '') => $this->configValues[$key] ?? $default
			);
		$this->config->method('setValueString')
			->willReturnCallback(
				function (string $app, string $key, string $value) {
					$this->configValues[$key] = $value;
					return true;
				}
			);

		$this->demoDataService = $this->createMock(DemoDataService::class);

		$this->directoryService->method('getDefaultDirectoryUrl')
			->willReturn('https://directory.opencatalogi.nl/apps/opencatalogi/api/directory');

		$this->controller = self::setupController(
			'opencatalogi',
			$this->request,
			$this->config,
			$this->settingsService,
			// Positional: DemoDataService sits between $settingsService and
			// $directoryService (ADR-111 rule 4). Omitting it shifts every later
			// argument by one — PHPUnit reports that as a type error on the
			// NEXT argument, which is what it did on buildiq.
			$this->demoDataService,
			$this->directoryService,
			$this->broadcastService,
			$this->container,
			$this->l10n,
			$this->logger,
			$this->userSession
		);
	}

	public function testStatusRejectsAnonymous(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$controller = self::setupController(
			'opencatalogi',
			$this->request,
			$this->config,
			$this->settingsService,
			// Positional: DemoDataService sits between $settingsService and
			// $directoryService (ADR-111 rule 4). Omitting it shifts every later
			// argument by one — PHPUnit reports that as a type error on the
			// NEXT argument, which is what it did on buildiq.
			$this->createMock(DemoDataService::class),
			$this->directoryService,
			$this->broadcastService,
			$this->container,
			$this->l10n,
			$this->logger,
			$session
		);

		$response = $controller->status();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	/**
	 * Seed the four register/schema keys so registersConfigured() is true.
	 */
	private function wireRegisters(): void {
		$this->configValues['catalog_register'] = '14';
		$this->configValues['catalog_schema'] = '54';
		$this->configValues['publication_register'] = '14';
		$this->configValues['listing_register'] = '14';
		$this->configValues['listing_schema'] = '55';
	}

	/**
	 * Wire the container to return an ObjectService whose searchObjects yields $result.
	 */
	private function mockObjectService(array $result = []): MockObject {
		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjects')->willReturn($result);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($objectService);

		return $objectService;
	}

	/**
	 * Build an ObjectEntity mock whose jsonSerialize() returns a safe wrapper.
	 *
	 * @param array<string,mixed> $object The inner object payload.
	 */
	private function makeEntity(array $object = []): MockObject {
		$entity = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn(['object' => $object]);
		return $entity;
	}

	public function testStatusConfigCheckDoneWhenRegistersWired(): void {
		$this->wireRegisters();
		$this->configValues['default_catalog_scope'] = 'public';
		$this->mockObjectService([$this->makeEntity()]);

		$response = $this->controller->status();
		$body = $response->getData();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(self::setupVersion(), $body['version']);
		// The register check is an admin settings action now
		// (wizard-dataset-card-load); its state travels as information.
		$this->assertArrayNotHasKey('config-check', $body['steps']);
		$this->assertTrue($body['registersReady']);
		$this->assertTrue($body['steps']['catalog-scope']['done']);
		$this->assertTrue($body['steps']['create-catalog']['done']);
		$this->assertTrue($body['completed']);
	}

	public function testStatusConfigCheckNotDoneWhenRegistersMissing(): void {
		// Only some keys set — catalog_register missing.
		$this->configValues['catalog_schema'] = '54';
		$this->configValues['publication_register'] = '14';
		$this->configValues['listing_register'] = '14';
		$this->mockObjectService([]);

		$body = $this->controller->status()->getData();

		$this->assertFalse($body['registersReady']);
		$this->assertFalse($body['completed']);
	}

	public function testStatusCreateCatalogDoneViaOnboardingFlag(): void {
		$this->wireRegisters();
		$this->configValues['default_catalog_scope'] = 'internal';
		$this->configValues['onboarding_completed_version'] = (string)self::setupVersion();
		// No ObjectService needed — the onboarding flag short-circuits catalogExists().

		$body = $this->controller->status()->getData();

		$this->assertTrue($body['steps']['create-catalog']['done']);
		$this->assertTrue($body['completed']);
	}

	/**
	 * The scope the user picks is saved to the bound config key.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-onboarding/spec.md#scenario-user-picks-a-default-catalog-scope
	 */
	public function testConfigPersistsOnlyWhitelistedKeys(): void {
		$this->request->method('getParams')->willReturn(
			[
				'default_catalog_scope' => 'private',
				'catalog_register' => '999',
				'unrelated_key' => 'nope',
			]
		);

		$body = $this->controller->config()->getData();

		$this->assertContains('default_catalog_scope', $body['saved']);
		$this->assertNotContains('catalog_register', $body['saved']);
		$this->assertNotContains('unrelated_key', $body['saved']);
		$this->assertSame('private', $this->configValues['default_catalog_scope']);
		// The non-whitelisted key was not written.
		$this->assertArrayNotHasKey('catalog_register', $this->configValues);
	}

	public function testActionReloadSettingsSucceedsWhenRegistersBecomeConfigured(): void {
		$this->settingsService->expects($this->once())
			->method('loadSettings')
			->willReturnCallback(
				function () {
					$this->wireRegisters();
					return [];
				}
			);

		$body = $this->controller->action('reload-settings')->getData();

		$this->assertTrue($body['success']);
	}

	public function testActionReloadSettingsFailsWhenStillUnconfigured(): void {
		$this->settingsService->method('loadSettings')->willReturn([]);

		$body = $this->controller->action('reload-settings')->getData();

		$this->assertFalse($body['success']);
	}

	public function testCreateFirstCatalogCreatesWhenNoneExists(): void {
		$this->wireRegisters();
		$this->configValues['default_catalog_scope'] = 'public';
		$objectService = $this->mockObjectService([]);

		$objectService->expects($this->once())->method('saveObject');

		$body = $this->controller->action('create-first-catalog')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame((string)self::setupVersion(), $this->configValues['onboarding_completed_version']);
	}

	/**
	 * The seeded catalog must include `registers` + `schemas` so
	 * `PublicationService::getCatalogFilters()` has a scope to union.
	 * Regression coverage for WOO-529: without these arrays the /search
	 * endpoint returns 0 local rows on a fresh install and the create-
	 * publication modal falls into the WOO-527 "not configured" state.
	 */
	public function testCreateFirstCatalogSeedsRegistersAndSchemasFromPublicationConfig(): void {
		$this->wireRegisters();
		$this->configValues['publication_schema'] = '77';
		$this->configValues['default_catalog_scope'] = 'public';
		$objectService = $this->mockObjectService([]);

		$capturedObject = null;
		$saved = $this->makeEntity();
		$objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(function ($object) use (&$capturedObject, $saved) {
				$capturedObject = $object;
				return $saved;
			});

		$body = $this->controller->action('create-first-catalog')->getData();

		$this->assertTrue($body['success']);
		$this->assertIsArray($capturedObject, 'saveObject received a payload');
		$this->assertArrayHasKey('registers', $capturedObject, 'catalog has registers scope');
		$this->assertArrayHasKey('schemas', $capturedObject, 'catalog has schemas scope');
		$this->assertSame(['14'], $capturedObject['registers']);
		$this->assertSame(['77'], $capturedObject['schemas']);
	}

	/**
	 * Absent publication_register / publication_schema keys must not abort
	 * catalog creation — the wizard still produces a catalog that an admin
	 * can retro-fit later. Only the corresponding array is omitted.
	 */
	public function testCreateFirstCatalogOmitsScopeArraysWhenPublicationKeysMissing(): void {
		$this->wireRegisters();
		unset($this->configValues['publication_register']);
		// publication_schema was never set in wireRegisters; make it explicit.
		$this->configValues['default_catalog_scope'] = 'public';
		$objectService = $this->mockObjectService([]);

		$capturedObject = null;
		$saved = $this->makeEntity();
		$objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(function ($object) use (&$capturedObject, $saved) {
				$capturedObject = $object;
				return $saved;
			});

		$body = $this->controller->action('create-first-catalog')->getData();

		$this->assertTrue($body['success']);
		$this->assertArrayNotHasKey('registers', $capturedObject);
		$this->assertArrayNotHasKey('schemas', $capturedObject);
	}

	/**
	 * The wizard's "Private (explicitly granted groups only)" choice restricts
	 * the first catalogue's staff access to the named groups, besides leaving
	 * it unlisted (catalogue-staff-access REQ-CSA-003).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-onboarding/spec.md#scenario-user-picks-a-default-catalog-scope
	 */
	public function testThePrivateChoiceRestrictsTheCatalogue(): void {
		$this->wireRegisters();
		$this->configValues['default_catalog_scope'] = 'private';
		$this->configValues['default_catalog_groups'] = 'griffie, woo-team';
		$objectService = $this->mockObjectService([]);

		$capturedObject = null;
		$saved = $this->makeEntity();
		$objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(function ($object) use (&$capturedObject, $saved) {
				$capturedObject = $object;
				return $saved;
			});

		$this->controller->action('create-first-catalog');

		$this->assertFalse($capturedObject['listed']);
		$this->assertSame(
			['restricted' => true, 'readGroups' => ['griffie', 'woo-team'], 'editGroups' => ['griffie', 'woo-team']],
			$capturedObject['staffAccess']
		);
	}

	public function testThePublicChoiceLeavesStaffAccessAlone(): void {
		$this->wireRegisters();
		$this->configValues['default_catalog_scope'] = 'public';
		$objectService = $this->mockObjectService([]);

		$capturedObject = null;
		$saved = $this->makeEntity();
		$objectService->method('saveObject')
			->willReturnCallback(function ($object) use (&$capturedObject, $saved) {
				$capturedObject = $object;
				return $saved;
			});

		$this->controller->action('create-first-catalog');

		$this->assertArrayNotHasKey('staffAccess', $capturedObject);
	}

	public function testCreateFirstCatalogIsIdempotentWhenCatalogExists(): void {
		$this->wireRegisters();
		$objectService = $this->mockObjectService([$this->makeEntity()]);

		$objectService->expects($this->never())->method('saveObject');

		$body = $this->controller->action('create-first-catalog')->getData();

		$this->assertTrue($body['success']);
	}

	public function testConnectFederationSyncsTheNationalDirectory(): void {
		$url = 'https://directory.opencatalogi.nl/apps/opencatalogi/api/directory';

		$this->directoryService->expects($this->once())
			->method('syncDirectory')
			->with($url)
			->willReturn(['listings_created' => 3, 'listings_updated' => 1]);

		$this->broadcastService->expects($this->once())
			->method('broadcast')
			->with($url)
			->willReturn([$url => true]);

		$body = $this->controller->action('connect-federation')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame(3, $body['details']['listings_created']);
		$this->assertSame(1, $body['details']['listings_updated']);
		$this->assertTrue($body['details']['advertised']);
		$this->assertStringContainsString('Fetched 3 new and 1 updated', $body['message']);
		$this->assertStringContainsString('announced to the directory', $body['message']);
	}

	public function testConnectFederationZeroListingsReportsEmptyDirectoryAndAdvertise(): void {
		$url = 'https://directory.opencatalogi.nl/apps/opencatalogi/api/directory';

		$this->directoryService->method('syncDirectory')
			->willReturn(['listings_created' => 0, 'listings_updated' => 0]);

		$this->broadcastService->method('broadcast')
			->willReturn([$url => true]);

		$body = $this->controller->action('connect-federation')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame(0, $body['details']['listings_created']);
		$this->assertSame(0, $body['details']['listings_updated']);
		$this->assertTrue($body['details']['advertised']);
		// No misleading "connected" — instead explain what 0/0 actually means.
		$this->assertStringContainsString('no other peer instances registered yet', $body['message']);
		$this->assertStringContainsString('announced to the directory', $body['message']);
	}

	public function testConnectFederationBroadcastFailureIsReportedButStepSucceeds(): void {
		$this->directoryService->method('syncDirectory')
			->willReturn(['listings_created' => 0, 'listings_updated' => 0]);

		$this->broadcastService->method('broadcast')
			->willThrowException(new \RuntimeException('remote unreachable'));

		$body = $this->controller->action('connect-federation')->getData();

		// Pull succeeded → step is still success:true, but advertise=false surfaces
		// in the details and the message tells the admin explicitly.
		$this->assertTrue($body['success']);
		$this->assertFalse($body['details']['advertised']);
		$this->assertStringContainsString('could not be announced', $body['message']);
	}

	public function testConnectFederationFailureIsNonFatal(): void {
		$this->directoryService->method('syncDirectory')
			->willThrowException(new \RuntimeException('unreachable'));

		$response = $this->controller->action('connect-federation');
		$body = $response->getData();

		// Non-fatal: success=false but HTTP 200 so the optional step stays skippable.
		$this->assertFalse($body['success']);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * ONB-007 regression: the federation step can never hold the wizard back.
	 *
	 * With the catalogue steps done, the wizard reads as completed, the
	 * federation step not done; an unreachable directory answers the action
	 * with success false and HTTP 200 and leaves the completion record alone;
	 * an empty directory leaves completion unaffected too.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-robust-first-run-setup/specs/first-time-setup/spec.md#requirement-connect-to-federation-privileged-action-onb-007
	 */
	public function testTheFederationStepNeverGatesCompletion(): void {
		$this->wireRegisters();
		$this->configValues['default_catalog_scope'] = 'public';
		$this->mockObjectService([$this->makeEntity()]);
		$this->directoryService->method('syncDirectory')->willReturnOnConsecutiveCalls(
			$this->throwException(new \RuntimeException('directory unreachable')),
			['listings_created' => 0, 'listings_updated' => 0]
		);

		$before = $this->controller->status()->getData();
		$this->assertTrue($before['completed']);
		if (isset($before['steps']['connect-federation']) === true) {
			$this->assertFalse($before['steps']['connect-federation']['done'] ?? false);
		}

		$completionBefore = ($this->configValues['onboarding_completed_version'] ?? null);
		$failed = $this->controller->action('connect-federation');
		$this->assertSame(Http::STATUS_OK, $failed->getStatus());
		$this->assertFalse($failed->getData()['success']);
		$this->assertSame($completionBefore, ($this->configValues['onboarding_completed_version'] ?? null));
		$this->assertTrue($this->controller->status()->getData()['completed']);

		$empty = $this->controller->action('connect-federation')->getData();
		$this->assertTrue($empty['success']);
		$this->assertSame($completionBefore, ($this->configValues['onboarding_completed_version'] ?? null));
		$this->assertTrue($this->controller->status()->getData()['completed']);
	}

	/**
	 * Picking the shipped dataset stores it, and the load step then imports it.
	 *
	 * The two halves are one flow: the choice step writes the answer through
	 * `config()` and the run-action step reads it back, because
	 * `CnSetupWizard::runAction()` posts no body and so cannot carry it.
	 */
	public function testPickingTheDatasetAndThenLoadingImportsIt(): void {
		$this->demoDataService->method('listChoices')->willReturn(
			[
				['id' => 'none', 'label' => 'None', 'description' => 'Nothing.', 'objectCount' => 0, 'icon' => 'CloseCircleOutline'],
				['id' => 'demo', 'label' => 'Example data', 'description' => 'Sample values.', 'objectCount' => 48, 'icon' => 'DatabaseOutline'],
			]
		);
		$this->request->method('getParams')->willReturn(['demo_dataset' => 'demo']);

		$saved = $this->controller->config()->getData();
		$this->assertContains('demo_dataset', $saved['saved']);
		$this->assertSame('demo', $this->configValues['demo_dataset']);

		$this->demoDataService->expects($this->once())
			->method('install')
			->willReturn(['objects' => 48, 'schemas' => 16]);

		$body = $this->controller->action('load-demo-data')->getData();

		$this->assertTrue($body['success']);
		$this->assertStringContainsString('48', $body['message']);
		$this->assertSame('installed', $this->configValues['demo_data_decided']);
	}

	/**
	 * The happy path, and the numbers reach the operator.
	 *
	 * 🔴 THE COUNTS, ALWAYS. "Demo data installed" with no numbers cannot be told
	 * apart from an import that wrote nothing — which is exactly the defect the
	 * openregister side of this programme shipped and had to fix.
	 */
	public function testInstallDemoDataReportsWhatLandedAndRecordsTheDecision(): void {
		$this->demoDataService->expects($this->once())
			->method('install')
			->willReturn(['objects' => 48, 'schemas' => 16]);

		$body = $this->controller->action('install-demo-data')->getData();

		$this->assertTrue($body['success']);
		$this->assertStringContainsString('48', $body['message']);
		$this->assertStringContainsString('16', $body['message']);
		$this->assertSame(['objects' => 48, 'schemas' => 16], $body['detail']);
		$this->assertSame('installed', $this->configValues['demo_data_decided']);
	}

	/**
	 * 🔴 A FAILED INSTALL MUST NOT RECORD THE DECISION.
	 *
	 * The controller marks the step decided only AFTER the import returns. Doing
	 * it first would let a failed install present as a finished step — the wizard
	 * would never offer it again, and the operator would never learn the demo
	 * data is absent.
	 */
	public function testAFailedInstallIsReportedAndLeavesTheStepUndecided(): void {
		$this->demoDataService->method('install')
			->willThrowException(new \RuntimeException('openregister is not installed'));

		$body = $this->controller->action('install-demo-data')->getData();

		$this->assertFalse($body['success']);
		$this->assertStringContainsString('openregister', $body['message']);
		$this->assertArrayNotHasKey(
			'demo_data_decided',
			$this->configValues,
			'a failed install must leave the step undecided so it is offered again'
		);
	}

	/**
	 * Skipping is a DECISION, not an absence of one: it records `skipped` so the
	 * optional wizard stops offering the step, without importing anything.
	 */
	public function testSkipDemoDataRecordsTheDecisionWithoutImporting(): void {
		$this->demoDataService->expects($this->never())->method('install');

		$body = $this->controller->action('skip-demo-data')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame('skipped', $this->configValues['demo_data_decided']);
		// 🔴 IT HAS TO ANSWER BOTH STEPS. The step split into a choice plus a
		// run-action, and CnAppRoot opens the wizard while ANY optional step is
		// outstanding — so writing only the decision flag would leave the
		// choice open and the wizard covering every page.
		$this->assertSame('none', $this->configValues['demo_dataset'] ?? null, 'skipping IS choosing none');
	}

	/**
	 * Declining the national directory is a DECISION: it records `declined`,
	 * and neither pulls from nor announces to the directory.
	 *
	 * @spec openspec/changes/federation-step-can-be-declined/specs/first-time-setup/spec.md
	 */
	public function testSkipFederationRecordsTheDecisionWithoutConnecting(): void {
		$this->directoryService->expects($this->never())->method('syncDirectory');
		$this->broadcastService->expects($this->never())->method('broadcast');

		$body = $this->controller->action('skip-federation')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame('declined', $this->configValues['federation_decided']);
	}

	/**
	 * An operator who chose not to connect has finished the optional federation
	 * steps, so the wizard does not reopen on its own; before the choice both
	 * stay open.
	 *
	 * @spec openspec/changes/federation-step-can-be-declined/specs/first-time-setup/spec.md
	 */
	public function testDecliningFederationMakesTheFederationStepsDone(): void {
		$this->wireRegisters();
		$this->mockObjectService([]);

		$before = $this->controller->status()->getData()['steps'];
		$this->assertFalse($before['connect-federation']['done']);
		$this->assertFalse($before['sync-all-directories']['done']);

		$this->controller->action('skip-federation');

		$after = $this->controller->status()->getData()['steps'];
		$this->assertTrue($after['connect-federation']['done']);
		$this->assertTrue($after['sync-all-directories']['done']);
	}

	/**
	 * The status document carries the datasets the choice step offers.
	 *
	 * 🔴 THIS RESPONSE *IS* THE OPTION LIST. The step declares
	 * `optionsSource: datasets` and carries no options of its own, so a dataset
	 * missing here is a dataset nobody can pick.
	 */
	public function testStatusCarriesTheOptionListTheChoiceStepReads(): void {
		$this->demoDataService->method('listChoices')->willReturn(
			[
				['id' => 'none', 'label' => 'None', 'description' => 'Nothing.', 'objectCount' => 0, 'icon' => 'CloseCircleOutline'],
				['id' => 'demo', 'label' => 'Example data', 'description' => 'Sample values.', 'objectCount' => 11, 'icon' => 'DatabaseOutline'],
			]
		);

		$data = $this->controller->status()->getData();

		$this->assertSame(['none', 'demo'], array_column($data['datasets'], 'id'));
		$this->assertSame(11, $data['datasets'][1]['objectCount']);
		$this->assertArrayNotHasKey('load-demo-data', $data['steps'], 'the cards load themselves');
	}

	/**
	 * Choosing none closes both steps without running anything.
	 *
	 * 🔴 THE DEFECT THIS FIXES. This app implemented `skip-demo-data` and no
	 * manifest step could reach it, so declining was unsayable.
	 */
	public function testChoosingNoneClosesTheStepWithoutRunningAnything(): void {
		$this->configValues['demo_dataset'] = 'none';

		$steps = $this->controller->status()->getData()['steps'];

		$this->assertTrue($steps['demo-data']['done']);
		$this->assertArrayNotHasKey('load-demo-data', $steps);
	}

	/**
	 * Running the load step with no dataset picked refuses rather than guessing.
	 *
	 * 🔴 NO SILENT DEFAULT. Importing because the operator clicked Run one step
	 * early would plant example objects nobody asked for.
	 */
	public function testLoadingWithoutAChoiceRefusesRatherThanGuessing(): void {
		$this->demoDataService->expects($this->never())->method('install');

		$response = $this->controller->action('load-demo-data');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	/**
	 * Choosing none and then running imports nothing, rather than refusing.
	 */
	public function testChoosingNoneAndThenRunningImportsNothing(): void {
		$this->configValues['demo_dataset'] = 'none';
		$this->demoDataService->expects($this->never())->method('install');

		$body = $this->controller->action('load-demo-data')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame('skipped', $this->configValues['demo_data_decided']);
	}

	public function testUnknownActionReturnsBadRequest(): void {
		$response = $this->controller->action('does-not-exist');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertFalse($response->getData()['success']);
	}

	/**
	 * Every manifest step id is reported, and nothing else.
	 *
	 * @spec openspec/changes/wizard-dataset-card-load/specs/first-time-setup/spec.md
	 */
	public function testStatusReportsEveryManifestStepId(): void {
		$this->mockObjectService([]);
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../../src/manifest.json'), true);
		$declared = array_column($manifest['setup']['steps'], 'id');
		$reported = array_keys($this->controller->status()->getData()['steps']);
		sort($declared);
		sort($reported);

		$this->assertSame($declared, $reported);
		$steps = array_column($manifest['setup']['steps'], null, 'id');
		$this->assertSame('load-demo-data', $steps['demo-data']['loadAction'] ?? null);
		$this->assertArrayNotHasKey('config-check', $steps);
	}

	/**
	 * The catalog-scope step is a required choice, after the example data and before the first catalog,
	 * bound to the key the first catalog reads, offering public, internal and private.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-onboarding/spec.md#scenario-user-picks-a-default-catalog-scope
	 */
	public function testTheCatalogScopeStepIsARequiredChoiceBoundToTheScopeKey(): void {
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../../src/manifest.json'), true);
		$ids = array_column($manifest['setup']['steps'], 'id');
		$steps = array_column($manifest['setup']['steps'], null, 'id');

		$this->assertGreaterThan(array_search('demo-data', $ids, true), array_search('catalog-scope', $ids, true));
		$this->assertLessThan(array_search('create-catalog', $ids, true), array_search('catalog-scope', $ids, true));
		$this->assertSame('choice', $steps['catalog-scope']['type']);
		$this->assertTrue($steps['catalog-scope']['required']);
		$this->assertSame('default_catalog_scope', $steps['catalog-scope']['configKey']);
		$this->assertSame(['public', 'internal', 'private'], array_column($steps['catalog-scope']['options'], 'value'));
	}//end testTheCatalogScopeStepIsARequiredChoiceBoundToTheScopeKey()

	/**
	 * The wizard declares its run-action steps and no config-check step, and keeps the completion key.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-onboarding/spec.md#scenario-the-wizard-declares-its-run-action-steps
	 */
	public function testTheManifestDeclaresItsRunActionSteps(): void {
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../../src/manifest.json'), true);
		$steps = array_column($manifest['setup']['steps'], null, 'id');

		$this->assertArrayNotHasKey('config-check', $steps);
		$this->assertSame('onboarding_completed_version', $manifest['setup']['completionConfigKey']);

		$runActions = array_keys(array_filter($steps, static fn (array $step): bool => ($step['type'] ?? '') === 'run-action'));
		$this->assertSame(['create-catalog', 'connect-federation', 'sync-all-directories'], $runActions);
		$this->assertSame('create-first-catalog', $steps['create-catalog']['action']);
		$this->assertTrue($steps['create-catalog']['required']);
	}

	/**
	 * Let the request answer the given body params.
	 *
	 * @param array<string, mixed> $params The posted body.
	 */
	private function posting(array $params): void {
		$this->request->method('getParam')
			->willReturnCallback(static fn (string $key, $default = null) => ($params[$key] ?? $default));
	}

	/**
	 * The card's Load button posts `{ dataset }`; the load records the pick.
	 *
	 * @spec openspec/changes/wizard-dataset-card-load/specs/first-time-setup/spec.md
	 */
	public function testTheCardPostsItsDatasetAndTheLoadRecordsTheChoice(): void {
		$this->posting(['dataset' => 'demo']);
		$this->demoDataService->method('listChoices')->willReturn(
			[['id' => 'demo', 'label' => 'Example data', 'description' => '', 'objectCount' => 11, 'icon' => '']]
		);
		$this->demoDataService->expects($this->once())->method('install')->willReturn(['objects' => 11, 'schemas' => 4]);

		$body = $this->controller->action('load-demo-data')->getData();

		$this->assertTrue($body['success']);
		$this->assertSame('demo', $this->configValues['demo_dataset'] ?? null);
		$this->assertSame('installed', $this->configValues['demo_data_decided'] ?? null);
	}

	/**
	 * A posted dataset no card offers is refused, and nothing loads.
	 *
	 * @spec openspec/changes/wizard-dataset-card-load/specs/first-time-setup/spec.md
	 */
	public function testAnUnknownPostedDatasetIsRefusedAndNothingLoads(): void {
		$this->posting(['dataset' => 'atlantis']);
		$this->configValues['demo_dataset'] = 'demo';
		$this->demoDataService->method('listChoices')->willReturn(
			[['id' => 'demo', 'label' => 'Example data', 'description' => '', 'objectCount' => 11, 'icon' => '']]
		);
		$this->demoDataService->expects($this->never())->method('install');

		$response = $this->controller->action('load-demo-data');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('atlantis', $response->getData()['message']);
		$this->assertArrayNotHasKey('demo_data_decided', $this->configValues);
	}

	/**
	 * A failed card load stores neither the pick nor the decision.
	 *
	 * @spec openspec/changes/wizard-dataset-card-load/specs/first-time-setup/spec.md
	 */
	public function testAFailedCardLoadStoresNothing(): void {
		$this->posting(['dataset' => 'demo']);
		$this->demoDataService->method('listChoices')->willReturn(
			[['id' => 'demo', 'label' => 'Example data', 'description' => '', 'objectCount' => 11, 'icon' => '']]
		);
		$this->demoDataService->method('install')->willThrowException(new \RuntimeException('OpenRegister is not installed.'));

		$body = $this->controller->action('load-demo-data')->getData();

		$this->assertFalse($body['success']);
		$this->assertArrayNotHasKey('demo_dataset', $this->configValues);
		$this->assertArrayNotHasKey('demo_data_decided', $this->configValues);
	}

	/**
	 * A SetupController wired over the given collaborators the way the container wires it.
	 *
	 * @param string $appName The app id.
	 * @param IRequest $request The request.
	 * @param IAppConfig $config App configuration.
	 * @param SettingsServiceInterface $settings Settings service.
	 * @param DemoDataServiceInterface $demo Demo data service.
	 * @param DirectoryServiceInterface $directory Directory service.
	 * @param BroadcastServiceInterface $broadcast Broadcast service.
	 * @param ContainerInterface $container Container.
	 * @param IL10N $l10n Localization.
	 * @param LoggerInterface $logger Logger.
	 * @param IUserSession $session User session.
	 * @param ConnectionReporterInterface|null $reporter Connection reporter.
	 *
	 * @return SetupController The controller.
	 */
	private static function setupController(
		string $appName,
		IRequest $request,
		IAppConfig $config,
		SettingsServiceInterface $settings,
		DemoDataServiceInterface $demo,
		DirectoryServiceInterface $directory,
		BroadcastServiceInterface $broadcast,
		ContainerInterface $container,
		IL10N $l10n,
		LoggerInterface $logger,
		IUserSession $session,
		?ConnectionReporterInterface $reporter = null,
	): SetupController {
		$catalog = new SetupCatalogSteps($config, $container, $l10n, $logger);
		return new SetupController(
			$appName,
			$request,
			$l10n,
			$session,
			new SetupStatusReport($config, $demo, $directory, $catalog),
			new SetupActions(
				$config,
				$l10n,
				new SetupStepRunner(
					new SetupDemoDataSteps($config, $demo, $l10n, $logger),
					new SetupSettingsStep($settings, $catalog, $l10n, $logger),
					$catalog,
					new SetupFederationSteps($directory, $broadcast, $l10n, $logger, $config)
				),
				$reporter
			)
		);

	}//end setupController()
}//end class
