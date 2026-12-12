<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\SettingsController;
use OCA\OpenCatalogi\Service\SettingsService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for SettingsController.
 */
class SettingsControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private SettingsService|MockObject $settingsService;
	private IL10N|MockObject $l10n;
	private IUserSession|MockObject $userSession;
	private SettingsController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->settingsService = $this->createMock(SettingsService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $text, array $params = []) => $text);

		// The controller guards its read/write endpoints on an authenticated user.
		// Default to a logged-in user so the per-method happy/error paths run; tests
		// that assert the unauthenticated path override this with willReturn(null).
		$this->userSession->method('getUser')
			->willReturn($this->createMock(\OCP\IUser::class));

		$this->controller = new SettingsController(
			'opencatalogi',
			$this->request,
			$this->settingsService,
			$this->l10n,
			$this->userSession
		);
	}

	// NOTE: getObjectService() / getConfigurationService() were removed from
	// SettingsController — the OpenRegister service resolution now lives in
	// SettingsService (and is covered by SettingsServiceTest). The former
	// testGetObjectService*/testGetConfigurationService* cases were retired, along
	// with the container/appManager constructor args they depended on.

	public function testIndexReturnsSettings(): void {
		$settingsData = [
			'configuration' => ['catalog_register' => '1', 'catalog_schema' => '5'],
		];

		$this->settingsService->method('getSettings')
			->willReturn($settingsData);

		$response = $this->controller->index();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * With ?schemas=summary every schema is answered as {id, uuid, slug, title}.
	 *
	 * @return void
	 */
	public function testIndexWithSchemaSummaryAnswersSchemaSummaries(): void {
		$document = [
			'id'         => 7,
			'uuid'       => 'u-7',
			'slug'       => 'document',
			'title'      => 'Document',
			'properties' => ['title' => ['type' => 'string']],
			'required'   => ['title'],
		];
		$this->settingsService->method('getSettings')->willReturn(
			[
				'availableRegisters' => [
					['id' => 1, 'title' => 'Publicaties', 'schemas' => [$document, 12]],
					['id' => 2, 'title' => 'Leeg'],
				],
				'configuration'      => ['catalog_register' => '1'],
			]
		);
		$this->request->method('getParam')->willReturnMap([['schemas', null, 'summary']]);

		$data = $this->controller->index()->getData();

		$this->assertSame(
			expected: [['id' => 7, 'uuid' => 'u-7', 'slug' => 'document', 'title' => 'Document'], 12],
			actual: $data['availableRegisters'][0]['schemas']
		);
		$this->assertSame(expected: 'Publicaties', actual: $data['availableRegisters'][0]['title']);
		$this->assertSame(expected: ['id' => 2, 'title' => 'Leeg'], actual: $data['availableRegisters'][1]);
		$this->assertSame(expected: ['catalog_register' => '1'], actual: $data['configuration']);
	}

	/**
	 * Without the parameter the schemas stay in full.
	 *
	 * @return void
	 */
	public function testIndexWithoutSchemaSummaryKeepsFullSchemas(): void {
		$schema = ['id' => 7, 'title' => 'Document', 'properties' => ['title' => ['type' => 'string']]];
		$this->settingsService->method('getSettings')->willReturn(
			['availableRegisters' => [['id' => 1, 'schemas' => [$schema]]]]
		);
		$this->request->method('getParam')->willReturn(null);

		$data = $this->controller->index()->getData();

		$this->assertSame(expected: [$schema], actual: $data['availableRegisters'][0]['schemas']);
	}

	public function testIndexReturns500OnException(): void {
		$this->settingsService->method('getSettings')
			->willThrowException(new \Exception('Settings error'));

		$response = $this->controller->index();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testCreateUpdatesSettings(): void {
		$params = ['theme' => 'dark', 'language' => 'nl'];
		$result = ['theme' => 'dark', 'language' => 'nl', 'updated' => true];

		$this->request->method('getParams')
			->willReturn($params);

		$this->settingsService->method('saveSettings')
			->with($params)
			->willReturn($result);

		$response = $this->controller->create();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testCreateReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn(['invalid' => 'data']);

		$this->settingsService->method('saveSettings')
			->willThrowException(new \Exception('Update failed'));

		$response = $this->controller->create();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	/**
	 * `update()` is the canonical write (PUT /api/settings): it passes the
	 * request params straight to SettingsService::saveSettings() and returns
	 * the persisted values.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-admin-settings-page-loads-and-saves-configuration-set-or-006
	 */
	public function testUpdateWritesRequestParamsAndReturnsPersistedValues(): void {
		$params = ['catalog_register' => '1', 'catalog_schema' => '5'];
		$result = ['catalog_register' => '1', 'catalog_schema' => '5'];

		$this->request->expects($this->once())
			->method('getParams')
			->willReturn($params);

		$this->settingsService->expects($this->once())
			->method('saveSettings')
			->with($params)
			->willReturn($result);

		$response = $this->controller->update();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
		$this->assertSame($result, $response->getData());
	}

	/**
	 * `update()` surfaces a service failure as a 500 with the error message,
	 * matching the shape `create()` has always returned.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-admin-settings-page-loads-and-saves-configuration-set-or-006
	 */
	public function testUpdateReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn(['invalid' => 'data']);

		$this->settingsService->method('saveSettings')
			->willThrowException(new \Exception('Update failed'));

		$response = $this->controller->update();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
		$this->assertSame(
			expected: ['error' => 'The server could not complete this request. The details are in the Nextcloud log.'],
			actual: $response->getData()
		);
	}

	/**
	 * A rejected value is the caller's error: 400 with the reason, not 500.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-admin-settings-page-loads-and-saves-configuration-set-or-006
	 */
	public function testUpdateReturns400WhenAValueIsRejected(): void {
		$this->request->method('getParams')
			->willReturn(['ooapi_consumers' => ['alice']]);

		$this->settingsService->method('saveSettings')
			->willThrowException(new \InvalidArgumentException('Setting ooapi_consumers takes a single value, not a list or an object'));

		$response = $this->controller->update();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'Setting ooapi_consumers takes a single value, not a list or an object'], $response->getData());
	}

	/**
	 * `create()` (the legacy POST alias) delegates to `update()` and is
	 * behaviourally identical — same service call, same payload out.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-admin-settings-page-loads-and-saves-configuration-set-or-006
	 */
	public function testCreateDelegatesToUpdate(): void {
		$params = ['theme_register' => '2'];
		$result = ['theme_register' => '2'];

		$this->request->method('getParams')
			->willReturn($params);

		// The single expectation is the proof of delegation: create() must
		// reach saveSettings() exactly once, via update().
		$this->settingsService->expects($this->once())
			->method('saveSettings')
			->with($params)
			->willReturn($result);

		$createResponse = $this->controller->create();

		$this->assertInstanceOf(JSONResponse::class, $createResponse);
		$this->assertEquals(200, $createResponse->getStatus());
		$this->assertSame($result, $createResponse->getData());
	}

	/**
	 * `update()` is the app-configuration write, not a catch-all: it must not
	 * absorb the sibling surfaces this controller also hosts. Those keep their
	 * own routes (`POST /api/settings/publishing`, `POST /api/settings/import`)
	 * and their own payload and response contracts.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-admin-settings-page-loads-and-saves-configuration-set-or-006
	 */
	public function testUpdateDoesNotTouchPublishingOptionsOrImportSurfaces(): void {
		$this->request->method('getParams')
			->willReturn(['auto_publish_objects' => 'true']);

		$this->settingsService->expects($this->once())
			->method('saveSettings')
			->willReturn(['auto_publish_objects' => 'true']);

		// The update() call routes everything through saveSettings(); the dedicated
		// publishing-options and import entry points must stay untouched.
		$this->settingsService->expects($this->never())
			->method('updatePublishingOptions');
		$this->settingsService->expects($this->never())
			->method('getPublishingOptions');
		$this->settingsService->expects($this->never())
			->method('manualImport');

		$response = $this->controller->update();

		$this->assertEquals(200, $response->getStatus());
	}

	public function testLoadReturnsSettings(): void {
		$loadedSettings = ['registers' => [], 'schemas' => [], 'imported' => true];

		$this->settingsService->method('loadSettings')
			->willReturn($loadedSettings);

		$response = $this->controller->load();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testLoadReturns500OnException(): void {
		$this->settingsService->method('loadSettings')
			->willThrowException(new \Exception('Load failed'));

		$response = $this->controller->load();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testGetPublishingOptionsReturnsOptions(): void {
		$options = ['autopublish' => true, 'defaultSchema' => 5];

		$this->settingsService->method('getPublishingOptions')
			->willReturn($options);

		$response = $this->controller->getPublishingOptions();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testGetPublishingOptionsReturns500OnException(): void {
		$this->settingsService->method('getPublishingOptions')
			->willThrowException(new \Exception('Options error'));

		$response = $this->controller->getPublishingOptions();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testUpdatePublishingOptionsReturnsUpdatedOptions(): void {
		$params = ['autopublish' => false];
		$result = ['autopublish' => false, 'updated' => true];

		$this->request->method('getParams')
			->willReturn($params);

		$this->settingsService->method('updatePublishingOptions')
			->with($params)
			->willReturn($result);

		$response = $this->controller->updatePublishingOptions();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testUpdatePublishingOptionsReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->settingsService->method('updatePublishingOptions')
			->willThrowException(new \Exception('Update failed'));

		$response = $this->controller->updatePublishingOptions();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testGetVersionInfoReturnsVersionData(): void {
		$versionData = ['app_version' => '1.2.3', 'config_version' => '2.0'];

		$this->settingsService->method('getVersionInfo')
			->willReturn($versionData);

		$response = $this->controller->getVersionInfo();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testGetVersionInfoReturns500OnException(): void {
		$this->settingsService->method('getVersionInfo')
			->willThrowException(new \Exception('Version error'));

		$response = $this->controller->getVersionInfo();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testManualImportReturnsSuccessResult(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->settingsService->method('manualImport')
			->with(false)
			->willReturn(['success' => true, 'imported' => 5]);

		$response = $this->controller->manualImport();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testManualImportWithForceFlag(): void {
		$this->request->method('getParams')
			->willReturn(['force' => true]);

		$this->settingsService->method('manualImport')
			->with(true)
			->willReturn(['success' => true, 'imported' => 10]);

		$response = $this->controller->manualImport();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testManualImportReturns400OnFailure(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->settingsService->method('manualImport')
			->with(false)
			->willReturn(['success' => false, 'message' => 'Nothing to import']);

		$response = $this->controller->manualImport();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testManualImportReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->settingsService->method('manualImport')
			->willThrowException(new \Exception('Import crash'));

		$response = $this->controller->manualImport();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	/*
	 * ------------------------------------------------------------------
	 * updateSyncOptions — POST /api/settings/sync
	 *
	 * New admin-only write introduced by this change. It shipped with
	 * `@NoCSRFRequired`, which is the same posture #834 removed from every
	 * other settings write: the admin gate here is carried by the session
	 * cookie, which a browser attaches automatically, so an exempted
	 * endpoint is forgeable from any page the admin happens to visit — and
	 * lowering the sync interval points this instance's outbound traffic at
	 * peer directories.
	 *
	 * The annotation was safe to drop because the only caller,
	 * src/views/settings/Settings.vue::saveSyncOptions(), already sends
	 * `OCS-APIRequest: true`, which Request::passesCSRFCheck() honours
	 * unconditionally (and cookieCheckRequired() returns false for, so the
	 * strict-cookie check does not fire either).
	 * ------------------------------------------------------------------
	 */

	/**
	 * The security property, pinned so it cannot regress silently.
	 *
	 * Asserted by reflection over the docblock rather than by driving a
	 * request, because whether CSRF is enforced is decided by Nextcloud's
	 * SecurityMiddleware BEFORE the controller body runs — a unit test that
	 * calls the method directly bypasses the very check it would be trying
	 * to prove.
	 *
	 * @return void
	 */
	public function testUpdateSyncOptionsDoesNotExemptItselfFromCsrf(): void {
		// Match the ANNOTATION, not the bare substring.
		//
		// A plain `assertStringNotContainsString('@NoCSRFRequired', ...)` fails
		// on this very method, because the docblock EXPLAINS in prose that CSRF
		// is enforced "(no `@NoCSRFRequired`)". The mention and the annotation
		// are the same characters; only the line shape tells them apart. This
		// is the same trap that inflated a `grep -c` count of the annotation
		// from 5 to 10 while reviewing #834.
		$annotation = '/^\s*\*\s*@NoCSRFRequired\s*$/m';

		$doc = (new \ReflectionMethod(SettingsController::class, 'updateSyncOptions'))->getDocComment();
		$this->assertIsString($doc, 'updateSyncOptions must keep a docblock — its auth posture is declared there');

		// Positive control: prove the pattern CAN match, so a pass below cannot
		// come from a regex that matches nothing.
		$readOnly = (new \ReflectionMethod(SettingsController::class, 'getVersionInfo'))->getDocComment();
		$this->assertMatchesRegularExpression(
			$annotation,
			(string)$readOnly,
			'the read-only getVersionInfo() should still declare @NoCSRFRequired — if this fails, the assertion below proves nothing'
		);

		$this->assertDoesNotMatchRegularExpression(
			$annotation,
			$doc,
			'updateSyncOptions is an admin-only, state-changing write; it must not exempt itself from CSRF. '
			. 'Its caller sends OCS-APIRequest, which already passes the check.'
		);

	}//end testUpdateSyncOptionsDoesNotExemptItselfFromCsrf()

	public function testUpdateSyncOptionsAnonymousReturns401(): void {
		// A LOCAL controller with its own session mock.
		//
		// setUp() already stubs userSession::getUser() to a logged-in user, and
		// a second `->method('getUser')` does NOT replace it — PHPUnit keeps the
		// first matching stub, so the override the setUp comment describes
		// silently does nothing and the anonymous branch is never exercised.
		// Building the controller here is the only way to actually test it.
		$anonymousSession = $this->createMock(IUserSession::class);
		$anonymousSession->method('getUser')->willReturn(null);

		$service = $this->createMock(SettingsService::class);
		// An anonymous caller must not reach the service at all.
		$service->expects($this->never())->method('updateSyncOptions');

		$controller = new SettingsController(
			'opencatalogi',
			$this->request,
			$service,
			$this->l10n,
			$anonymousSession
		);

		$response = $controller->updateSyncOptions();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(401, $response->getStatus());

	}//end testUpdateSyncOptionsAnonymousReturns401()

	public function testUpdateSyncOptionsReturnsThePersistedPostClampValue(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($user);

		$this->request->method('getParams')->willReturn(['sync_interval_seconds' => 30]);

		// The response must carry what the SERVICE persisted, not what the
		// caller asked for. The service clamps out-of-range intervals, and
		// echoing the request back would hide the clamp from the UI — which
		// then shows a value the instance is not actually using.
		$this->settingsService->expects($this->once())
			->method('updateSyncOptions')
			->with(['sync_interval_seconds' => 30])
			->willReturn(['sync_interval_seconds' => 900]);

		$response = $this->controller->updateSyncOptions();

		$this->assertEquals(200, $response->getStatus());
		$this->assertSame(900, $response->getData()['sync_interval_seconds']);

	}//end testUpdateSyncOptionsReturnsThePersistedPostClampValue()

	public function testUpdateSyncOptionsReturns500OnServiceFailure(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('admin');
		$this->userSession->method('getUser')->willReturn($user);
		$this->request->method('getParams')->willReturn([]);
		$this->settingsService->method('updateSyncOptions')
			->willThrowException(new \Exception('config unwritable'));

		$response = $this->controller->updateSyncOptions();

		$this->assertEquals(500, $response->getStatus());

	}//end testUpdateSyncOptionsReturns500OnServiceFailure()

	/**
	 * Every endpoint that fails on the server, with the service method it calls.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function failingEndpoints(): array {
		return [
			'index' => ['index', 'getSettings'],
			'update' => ['update', 'saveSettings'],
			'load' => ['load', 'loadSettings'],
			'publishing options' => ['getPublishingOptions', 'getPublishingOptions'],
			'save publishing options' => ['updatePublishingOptions', 'updatePublishingOptions'],
			'sync options' => ['getSyncOptions', 'getSyncOptions'],
			'save sync options' => ['updateSyncOptions', 'updateSyncOptions'],
			'version' => ['getVersionInfo', 'getVersionInfo'],
			'import' => ['manualImport', 'manualImport'],
		];
	}//end failingEndpoints()

	/**
	 * A server failure is logged with its exception and answered with a generic message,
	 * never the exception's own text (admin-settings, Security).
	 *
	 * @param string $endpoint      The controller method.
	 * @param string $serviceMethod The settings service method that throws.
	 *
	 * @dataProvider failingEndpoints
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-admin-settings/specs/admin-settings.md#security
	 */
	public function testAServerFailureIsLoggedAndAnsweredGenerically(string $endpoint, string $serviceMethod): void {
		$exception = new \Exception('SQLSTATE[42S02]: oc_openregister_objects missing');
		$this->request->method('getParams')->willReturn([]);
		$this->settingsService->method($serviceMethod)->willThrowException($exception);
		$this->settingsService->expects($this->once())
			->method('recordFailure')
			->with($this->isType(type: 'string'), $exception);

		$response = $this->controller->$endpoint();

		$this->assertSame(expected: 500, actual: $response->getStatus());
		$this->assertSame(
			expected: 'The server could not complete this request. The details are in the Nextcloud log.',
			actual: $response->getData()['error']
		);
		$this->assertStringNotContainsString(needle: 'SQLSTATE', haystack: json_encode($response->getData()));
	}//end testAServerFailureIsLoggedAndAnsweredGenerically()

	/**
	 * Every read endpoint answers 401 to an anonymous caller without asking the service.
	 *
	 * @return void
	 */
	public function testTheReadEndpointsRefuseAnAnonymousCaller(): void {
		$anonymousSession = $this->createMock(IUserSession::class);
		$anonymousSession->method('getUser')->willReturn(null);
		$service = $this->createMock(SettingsService::class);
		foreach (['getSettings', 'getPublishingOptions', 'getSyncOptions', 'getVersionInfo'] as $method) {
			$service->expects($this->never())->method($method);
		}

		$controller = new SettingsController('opencatalogi', $this->request, $service, $this->l10n, $anonymousSession);

		foreach ([$controller->index(), $controller->getPublishingOptions(), $controller->getSyncOptions(), $controller->getVersionInfo()] as $response) {
			$this->assertSame(401, $response->getStatus());
			$this->assertSame(['error' => 'Not logged in'], $response->getData());
		}
	}

	/**
	 * The sync options are answered as the service gives them; a failure is a generic 500.
	 *
	 * @return void
	 */
	public function testGetSyncOptionsAnswersTheServiceOrAGeneric500(): void {
		$this->settingsService->method('getSyncOptions')->willReturnOnConsecutiveCalls(
			['syncInterval' => 4],
			$this->throwException(new \Exception('SQLSTATE broken'))
		);
		$this->settingsService->expects($this->once())->method('recordFailure')
			->with('reading the sync options', $this->isInstanceOf(\Exception::class));

		$ok = $this->controller->getSyncOptions();
		$this->assertSame(200, $ok->getStatus());
		$this->assertSame(['syncInterval' => 4], $ok->getData());

		$failed = $this->controller->getSyncOptions();
		$this->assertSame(500, $failed->getStatus());
		$this->assertStringNotContainsString('SQLSTATE', json_encode($failed->getData()));
	}

	/**
	 * A schema summary over settings without a register list leaves the settings as they are.
	 *
	 * @return void
	 */
	public function testASchemaSummaryWithoutRegistersKeepsTheSettings(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => ['catalog_register' => '1'], 'availableRegisters' => 'none']);
		$this->request->method('getParam')->willReturnMap([['schemas', null, 'summary']]);

		$this->assertSame(
			['configuration' => ['catalog_register' => '1'], 'availableRegisters' => 'none'],
			$this->controller->index()->getData()
		);
	}
}
