<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use InvalidArgumentException;
use OCA\OpenCatalogi\Service\DirectoryService;
use OCA\OpenCatalogi\Service\ReadinessSections;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapService;
use OCA\OpenCatalogi\Service\SitemapStandards;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCA\OpenCatalogi\Service\Handover\HandoverState;
use OCA\OpenCatalogi\Service\WooReadinessService;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WooReadinessService.
 *
 * @covers \OCA\OpenCatalogi\Service\WooReadinessService
 * @covers \OCA\OpenCatalogi\Service\SitemapStandards
 * @covers \OCA\OpenCatalogi\Service\ReadinessSections
 * @uses \OCA\OpenCatalogi\Service\CatalogReadinessChecks
 * @uses \OCA\OpenCatalogi\BackgroundJob\DiwooSitemapReconciliation
 * @uses \OCA\OpenCatalogi\Service\Handover\HandoverState
 * @uses \OCA\OpenCatalogi\Service\Disclosure\PublicationIndexFieldMapper
 */
class WooReadinessServiceTest extends TestCase {

	private MockObject&IClientService $clientService;
	private MockObject&IClient $client;
	private MockObject&DirectoryService $directoryService;
	private MockObject&SitemapService $sitemapService;
	private MockObject&SettingsService $settingsService;
	private MockObject&IAppConfig $config;
	private MockObject&IURLGenerator $urlGenerator;
	private MockObject&StandardsVersionService $standardsVersionService;
	private WooReadinessService $service;

	private const BASE_URL = 'https://example.org';

	private const SITEMAPINDEX_XML = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <sitemap>
        <loc>https://example.org/apps/opencatalogi/api/demo-catalog/sitemaps/sitemapindex-diwoo-infocat001.xml/publications?page=1</loc>
        <lastmod>2026-01-01</lastmod>
    </sitemap>
</sitemapindex>
XML;

	private const CATEGORY_SITEMAP_XML = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:diwoo="https://standaarden.overheid.nl/diwoo/metadata/">
    <url>
        <loc>https://example.org/downloads/document-1.pdf</loc>
        <lastmod>2026-01-01T00:00:00+00:00</lastmod>
        <diwoo:Document>
            <diwoo:DiWoo />
        </diwoo:Document>
    </url>
</urlset>
XML;

	protected function setUp(): void {
		$this->clientService = $this->createMock(IClientService::class);
		$this->client = $this->createMock(IClient::class);
		$this->directoryService = $this->createMock(DirectoryService::class);
		$this->sitemapService = $this->createMock(SitemapService::class);

		// The readiness check samples the FIRST category sitemap. The categories are
		// data now, so that name comes from SitemapService::sitemapFiles(), which
		// this mock answers with a literal on purpose: building it from a real
		// WooCategoryRegistry would execute three classes outside this class's
		// `@covers`, and PHPUnit then marks the test risky and DISCARDS its whole
		// coverage report. That is how an earlier revision of this file dropped
		// WooReadinessService from 254 covered statements to 9 while every test
		// stayed green. What the real list holds is asserted by
		// WooCategoryRegistryTest and SitemapServiceTest.
		$this->sitemapService->method('sitemapFiles')->willReturn(
			['sitemapindex-diwoo-infocat001.xml' => 'Wetten en algemeen verbindende voorschriften']
		);
		$this->settingsService = $this->createMock(SettingsService::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->standardsVersionService = $this->createMock(StandardsVersionService::class);

		// By default the emitted DiWoo version is the published one, so the existing
		// expectations describe an instance that is not behind the standard.
		$this->standardsVersionService->method('diwooVersion')->willReturn(
			[
				'declared' => StandardsVersionService::DIWOO_VERSION,
				'published' => StandardsVersionService::DIWOO_VERSION,
				'status' => StandardsVersionService::STATUS_CURRENT,
			]
		);

		$this->clientService->method('newClient')->willReturn($this->client);
		$this->urlGenerator->method('getBaseUrl')->willReturn(self::BASE_URL);

		// SSRF guard is a no-op by default (does not throw); individual tests override.
		$this->directoryService->method('validateOutboundUrl');

		$this->service = new WooReadinessService(
			$this->clientService,
			$this->directoryService,
			new SitemapStandards($this->sitemapService, $this->standardsVersionService),
			$this->settingsService,
			$this->config,
			$this->urlGenerator
		);
	}

	/**
	 * Build a mock WOO-enabled catalog entity with the given slug.
	 *
	 * @param string $slug The catalog slug.
	 *
	 * @return MockObject
	 */
	private function mockCatalog(string $slug): MockObject {
		$catalog = $this->getMockBuilder(\OCA\OpenRegister\Db\ObjectEntity::class)
			->disableOriginalConstructor()
			->addMethods(['getSlug'])
			->getMock();
		$catalog->method('getSlug')->willReturn($slug);

		return $catalog;
	}

	/**
	 * Configure settingsService + an ObjectService mock to return the given WOO-enabled catalogs.
	 *
	 * @param array<int, MockObject> $catalogs The catalog mocks to return.
	 *
	 * @return void
	 */
	private function configureCatalogs(array $catalogs): void {
		$this->settingsService->method('getSettings')->willReturn([
			'configuration' => [
				'catalog_register' => '1',
				'catalog_schema' => '5',
			],
		]);

		$objectService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objectService->method('searchObjectsPaginated')->willReturn(['results' => $catalogs]);

		$this->settingsService->method('getObjectService')->willReturn($objectService);
	}

	/**
	 * Build a mock IResponse.
	 *
	 * @param int $status The HTTP status code.
	 * @param string $body The response body.
	 *
	 * @return MockObject&IResponse
	 */
	private function mockResponse(int $status, string $body): MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);

		return $response;
	}

	public function testHasWooEnabledCatalogsFalseWhenNoCatalogRegisterConfigured(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);

		$this->client->expects($this->never())->method('get');

		$this->assertFalse($this->service->hasWooEnabledCatalogs());
	}

	public function testHasWooEnabledCatalogsTrueWhenCatalogPresent(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->assertTrue($this->service->hasWooEnabledCatalogs());
	}

	public function testGetPersistedReportPerformsZeroOutboundRequests(): void {
		$this->config->method('getValueString')->willReturn('');

		$this->client->expects($this->never())->method('get');

		$this->assertNull($this->service->getPersistedReport());
	}

	public function testGetPersistedReportReturnsDecodedReport(): void {
		$report = ['verdict' => 'ready', 'checks' => []];
		$this->config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') use ($report) {
				if ($key === 'woo_readiness_report') {
					return json_encode($report);
				}
				return $default;
			}
		);

		$this->client->expects($this->never())->method('get');

		$this->assertSame($report, $this->service->getPersistedReport());
	}

	public function testRunCheckAllPassReportsReady(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') {
				return match ($key) {
					'woo_index_registration_status' => 'registered',
					'woo_index_registration_url' => self::BASE_URL,
					'woo_index_registration_at' => '2026-01-01',
					default => $default,
				};
			}
		);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				if (str_contains($url, '/sitemaps/sitemapindex-diwoo-infocat001.xml') === true
					&& str_contains($url, 'publications') === false
				) {
					return $this->mockResponse(200, self::SITEMAPINDEX_XML);
				}

				if (str_contains($url, 'publications') === true) {
					return $this->mockResponse(200, self::CATEGORY_SITEMAP_XML);
				}

				if (str_contains($url, 'document-1.pdf') === true) {
					return $this->mockResponse(200, 'binary-content');
				}

				return $this->mockResponse(404, '');
			}
		);

		$this->sitemapService->expects($this->once())->method('validateDiwooOutput')
			->with('demo-catalog', 'sitemapindex-diwoo-infocat001.xml', 1)
			->willReturn([
				'catalogSlug' => 'demo-catalog',
				'categoryCode' => 'sitemapindex-diwoo-infocat001.xml',
				'valid' => true,
				'violations' => [],
			]);

		$this->config->expects($this->once())->method('setValueString')
			->with('opencatalogi', 'woo_readiness_report', $this->isType('string'));

		$report = $this->service->runCheck();

		$this->assertSame('ready', $report['verdict']);
		foreach ($report['checks'] as $check) {
			$this->assertSame('pass', $check['status'], (string)json_encode($check));
		}
	}

	public function testRunCheckSitemapIndex404FailsAndSkipsDependents(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				// Sitemapindex 404s.
				return $this->mockResponse(404, '');
			}
		);

		$report = $this->service->runCheck();

		$this->assertSame('not-ready', $report['verdict']);

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['sitemapindex:demo-catalog']['status']);
		$this->assertSame('http-404', $byId['sitemapindex:demo-catalog']['reason']);

		$this->assertSame('skipped', $byId['category-sitemap:demo-catalog']['status']);
		$this->assertSame('sitemapindex-unreachable', $byId['category-sitemap:demo-catalog']['reason']);
		$this->assertSame('skipped', $byId['diwoo-xsd:demo-catalog']['status']);
		$this->assertSame('skipped', $byId['publication-sample:demo-catalog']['status']);

		// Prerequisite-failed checks must never report pass.
		foreach (['category-sitemap:demo-catalog', 'diwoo-xsd:demo-catalog', 'publication-sample:demo-catalog'] as $id) {
			$this->assertNotSame('pass', $byId[$id]['status']);
		}
	}

	public function testRunCheckInvalidXmlSitemapindexFails(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				return $this->mockResponse(200, '<not-well-formed');
			}
		);

		$report = $this->service->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['sitemapindex:demo-catalog']['status']);
		$this->assertSame('invalid-xml', $byId['sitemapindex:demo-catalog']['reason']);
		$this->assertSame('not-ready', $report['verdict']);
	}

	public function testRunCheckDiwooXsdInvalidFails(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				if (str_contains($url, 'publications') === false) {
					return $this->mockResponse(200, self::SITEMAPINDEX_XML);
				}

				return $this->mockResponse(200, self::CATEGORY_SITEMAP_XML);
			}
		);

		$this->sitemapService->method('validateDiwooOutput')->willReturn([
			'catalogSlug' => 'demo-catalog',
			'categoryCode' => 'sitemapindex-diwoo-infocat001.xml',
			'valid' => false,
			'violations' => [['documentLoc' => 'x', 'axis' => 'publisher', 'reason' => 'unresolved']],
		]);

		$report = $this->service->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['diwoo-xsd:demo-catalog']['status']);
		$this->assertSame('diwoo-xsd-invalid', $byId['diwoo-xsd:demo-catalog']['reason']);
		$this->assertSame('not-ready', $report['verdict']);
	}

	public function testRunCheckSsrfGuardRejectionFailsCheckAndSkipsFetch(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		// Every outbound URL is rejected by the SSRF guard.
		$this->directoryService->method('validateOutboundUrl')
			->willThrowException(new InvalidArgumentException('blocked'));

		$this->client->expects($this->never())->method('get');

		$report = $this->service->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['robots-txt']['status']);
		$this->assertSame('ssrf-blocked', $byId['robots-txt']['reason']);
		$this->assertSame('not-ready', $report['verdict']);
	}

	public function testRunCheckRegistrationUrlMismatchFails(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') {
				return match ($key) {
					'woo_index_registration_status' => 'registered',
					'woo_index_registration_url' => 'https://old.example.org',
					'woo_index_registration_at' => '2025-01-01',
					default => $default,
				};
			}
		);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				if (str_contains($url, 'publications') === false) {
					return $this->mockResponse(200, self::SITEMAPINDEX_XML);
				}

				if (str_contains($url, 'document-1.pdf') === true) {
					return $this->mockResponse(200, 'binary-content');
				}

				return $this->mockResponse(200, self::CATEGORY_SITEMAP_XML);
			}
		);

		$this->sitemapService->method('validateDiwooOutput')->willReturn([
			'catalogSlug' => 'demo-catalog',
			'categoryCode' => 'sitemapindex-diwoo-infocat001.xml',
			'valid' => true,
			'violations' => [],
		]);

		$report = $this->service->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['registration']['status']);
		$this->assertSame('url-mismatch', $byId['registration']['reason']);
		$this->assertSame('not-ready', $report['verdict']);
		$this->assertSame('https://old.example.org', $report['registration']['registeredUrl']);
	}

	/**
	 * Build a service whose DiWoo version comparison returns the given result.
	 *
	 * @param array{declared: string, published: string|null, status: string} $version The comparison.
	 *
	 * @return WooReadinessService
	 */
	private function serviceWithDiwooVersion(array $version): WooReadinessService {
		$versions = $this->createMock(StandardsVersionService::class);
		$versions->method('diwooVersion')->willReturn($version);

		return new WooReadinessService(
			$this->clientService,
			$this->directoryService,
			new SitemapStandards($this->sitemapService, $versions),
			$this->settingsService,
			$this->config,
			$this->urlGenerator
		);
	}

	/**
	 * The readiness report carries what the hand-over to dossiq left, without it deciding the verdict.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/tasks.md#task-3.2
	 */
	public function testUnmigratedRequestsAreReported(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'woo_requests_unmigrated' => '2',
				'woo_requests_failed' => '1',
				'woo_requests_migration_checked_at' => '2026-11-15T10:00:00+00:00',
				default => $default,
			}
		);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('dossiq')->willReturn(true);
		$versions = $this->createMock(StandardsVersionService::class);
		$versions->method('diwooVersion')->willReturn(['declared' => '0.9.8', 'published' => '0.9.8', 'status' => StandardsVersionService::STATUS_CURRENT]);
		$service = new WooReadinessService(
			$this->clientService,
			$this->directoryService,
			new SitemapStandards($this->sitemapService, $versions),
			$this->settingsService,
			$this->config,
			$this->urlGenerator,
			new ReadinessSections(handover: new HandoverState(config: $this->config, appManager: $apps))
		);

		$report = $service->runCheck();

		$this->assertSame(
			['unmigrated' => 2, 'failed' => 1, 'checkedAt' => '2026-11-15T10:00:00+00:00', 'readOnly' => false, 'dossiqInstalled' => true],
			$report['wooRequests']
		);
		$this->assertNotContains('woo-requests', array_column($report['checks'], 'id'));
		$this->assertArrayNotHasKey('wooRequests', $this->service->runCheck());
	}

	/**
	 * The report carries how many Woo reads fell back to the unclassified activity, without it deciding the verdict (REQ-WAB-001).
	 *
	 * @return void
	 */
	public function testFallbackAttributedReadsAreReported(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));
		$versions = $this->createMock(StandardsVersionService::class);
		$versions->method('diwooVersion')->willReturn(['declared' => '0.9.8', 'published' => '0.9.8', 'status' => StandardsVersionService::STATUS_CURRENT]);
		$attribution = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\ReadAttribution::class);
		$attribution->method('report')->willReturn(['fallbackAttributedReads' => 3, 'days' => 30]);
		$service = new WooReadinessService(
			$this->clientService,
			$this->directoryService,
			new SitemapStandards($this->sitemapService, $versions),
			$this->settingsService,
			$this->config,
			$this->urlGenerator,
			new ReadinessSections(readAttribution: $attribution)
		);

		$report = $service->runCheck();

		$this->assertSame(['fallbackAttributedReads' => 3, 'days' => 30], $report['readLogging']);
		$this->assertNotContains('read-logging', array_column($report['checks'], 'id'));
		$this->assertArrayNotHasKey('readLogging', $this->service->runCheck());

	}//end testFallbackAttributedReadsAreReported()

	/**
	 * REQ-WNO-003: the readiness report shows the last reconciliation, and leaves it out before the first run.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 */
	public function testTheReportShowsTheLastReconciliation(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));
		$stored = '';
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$stored): string {
				return $key === \OCA\OpenCatalogi\BackgroundJob\DiwooSitemapReconciliation::CONFIG_KEY ? $stored : $default;
			}
		);

		$this->assertArrayNotHasKey('reconciliation', $this->service->runCheck());

		$stored = '[{"catalog":"woo","category":"sitemapindex-diwoo-infocat012.xml","missing":["https://example.com/b.pdf"],"extra":[],"complete":true}]';
		$report = $this->service->runCheck();

		$this->assertSame(['https://example.com/b.pdf'], $report['reconciliation'][0]['missing']);
		$this->assertSame('woo', $report['reconciliation'][0]['catalog']);
	}

	/**
	 * REQ-WNO-004: while no incident group is set, nobody receives pipeline failures and readiness fails.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 */
	public function testNoIncidentGroupFailsReadiness(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));
		$group = '';
		$this->config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$group): string {
				return $key === 'woo_incident_group' ? $group : $default;
			}
		);
		$service = new WooReadinessService(
			$this->clientService,
			$this->directoryService,
			new SitemapStandards($this->sitemapService, $this->standardsVersionService),
			$this->settingsService,
			$this->config,
			$this->urlGenerator,
			new ReadinessSections(incidents: $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents::class))
		);

		$report = $service->runCheck();
		$checks = array_column($report['checks'], null, 'id');
		$this->assertSame('not-ready', $report['verdict']);
		$this->assertSame(['id' => 'incident-group', 'status' => 'fail', 'reason' => 'nobody receives pipeline failures'], $checks['incident-group']);

		$group = 'woo-team';
		$checks = array_column($service->runCheck()['checks'], null, 'id');
		$this->assertSame(['id' => 'incident-group', 'status' => 'pass'], $checks['incident-group']);
	}

	public function testBeingBehindTheDiwooStandardFailsTheReport(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));

		$report = $this->serviceWithDiwooVersion(
			[
				'declared' => '0.9.1',
				'published' => '0.9.8',
				'status' => StandardsVersionService::STATUS_BEHIND,
			]
		)->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['diwoo-standard-version']['status']);
		$this->assertSame('declared-0.9.1-published-0.9.8', $byId['diwoo-standard-version']['reason']);
		$this->assertSame('not-ready', $report['verdict']);
	}

	public function testDiwooConformanceDoesNotPassAgainstASupersededVersion(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				if (str_contains($url, 'publications') === false) {
					return $this->mockResponse(200, self::SITEMAPINDEX_XML);
				}

				return $this->mockResponse(200, self::CATEGORY_SITEMAP_XML);
			}
		);

		// The renderer's own validator says the output is valid. It validated against
		// the superseded version, so that green must not reach the report.
		$this->sitemapService->method('validateDiwooOutput')->willReturn([
			'catalogSlug' => 'demo-catalog',
			'categoryCode' => 'sitemapindex-diwoo-infocat001.xml',
			'valid' => true,
			'violations' => [],
		]);

		$report = $this->serviceWithDiwooVersion(
			[
				'declared' => '0.9.1',
				'published' => '0.9.8',
				'status' => StandardsVersionService::STATUS_BEHIND,
			]
		)->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('fail', $byId['diwoo-xsd:demo-catalog']['status']);
		$this->assertSame('diwoo-version-behind:0.9.8', $byId['diwoo-xsd:demo-catalog']['reason']);
		$this->assertSame('not-ready', $report['verdict']);
	}

	public function testAnUnreachableStandardIndexIsReportedAsUncheckedNotAsPass(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));

		$report = $this->serviceWithDiwooVersion(
			[
				'declared' => StandardsVersionService::DIWOO_VERSION,
				'published' => null,
				'status' => StandardsVersionService::STATUS_UNKNOWN,
			]
		)->runCheck();

		$byId = [];
		foreach ($report['checks'] as $check) {
			$byId[$check['id']] = $check;
		}

		$this->assertSame('skipped', $byId['diwoo-standard-version']['status']);
		$this->assertSame('standard-version-unreadable', $byId['diwoo-standard-version']['reason']);
	}

	public function testRunCheckUnconfiguredProducesNoCatalogChecks(): void {
		// The fail-closed gate (WOO-HR-004) lives in the controller: it calls
		// hasWooEnabledCatalogs() and never invokes runCheck() at all when that is
		// false. runCheck() itself is documented as requiring that precondition; here
		// we only assert that with an empty catalog set it produces no per-catalog
		// checks (the robots.txt prerequisite check still runs — it is not itself a
		// WOO-enabled-catalog check).
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));

		$report = $this->service->runCheck();

		$catalogChecks = array_filter(
			$report['checks'],
			fn (array $check) => isset($check['catalogSlug']) === true
		);

		$this->assertSame([], $catalogChecks);
	}

	/**
	 * The report says where the Woo-index fields come from: built in without
	 * integriq, from the mapping when it fills fields, with the refusal when
	 * integriq refuses (REQ-WIM-004).
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-index-fields-from-the-mapping/specs/woo-compliance/spec.md#requirement-the-administrator-sees-where-the-fields-come-from-req-wim-004
	 */
	public function testTheReportNamesTheMappingSource(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);
		$this->client->method('get')->willReturn($this->mockResponse(200, "Sitemap: /sitemaps/x\n"));

		$this->assertSame(['source' => 'built-in', 'refusal' => null, 'fieldsFromMapping' => []], $this->service->runCheck()['mapping']);

		$answer = static function (\OCA\Integriq\Event\MappingExecutionRequestedEvent $event): void {
			$event->setOutput(['publisher' => '', 'officieleTitel' => $event->getInput()['summary'], 'soortHandeling' => 'ontvangst']);
		};
		$this->assertSame(
			['source' => 'integriq', 'refusal' => null, 'fieldsFromMapping' => ['officieleTitel', 'soortHandeling']],
			$this->serviceWithMapping($answer)->runCheck()['mapping']
		);

		$refused = $this->serviceWithMapping(static function (\OCA\Integriq\Event\MappingExecutionRequestedEvent $event): void {
			$event->refuse('No mapping has this slug.', 'not-found');
		})->runCheck()['mapping'];
		$this->assertSame(['source' => 'built-in', 'refusal' => ['code' => 'not-found', 'reason' => 'No mapping has this slug.'], 'fieldsFromMapping' => []], $refused);
	}

	/**
	 * The service with a field mapper whose listener answers as given.
	 *
	 * @param callable $answer How integriq answers the event.
	 *
	 * @return WooReadinessService
	 */
	private function serviceWithMapping(callable $answer): WooReadinessService {
		$dispatcher = $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(static function (object $event) use ($answer): void {
			$answer($event);
		});

		return new WooReadinessService(
			$this->clientService,
			$this->directoryService,
			new SitemapStandards($this->sitemapService, $this->standardsVersionService),
			$this->settingsService,
			$this->config,
			$this->urlGenerator,
			new ReadinessSections(fieldMapper: new \OCA\OpenCatalogi\Service\Disclosure\PublicationIndexFieldMapper($dispatcher))
		);
	}

	public function testRunWhenEnabledMakesNoRequestAndReturnsNullWithoutWooCatalogs(): void {
		$this->settingsService->method('getSettings')->willReturn(['configuration' => []]);

		$this->client->expects($this->never())->method('get');
		$this->config->expects($this->never())->method('setValueString');

		$this->assertNull($this->service->runWhenEnabled());
	}

	public function testRunWhenEnabledRunsAndPersistsTheCheckWithAWooCatalog(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);
		$this->client->method('get')->willReturn($this->mockResponse(404, ''));

		$this->config->expects($this->once())->method('setValueString')
			->with('opencatalogi', 'woo_readiness_report', $this->isType('string'));

		$report = $this->service->runWhenEnabled();

		$this->assertIsArray($report);
		$this->assertSame('not-ready', $report['verdict']);
	}

	public function testGetPersistedReportIsNullForAStoredValueThatIsNoJsonObject(): void {
		$this->config->method('getValueString')->willReturn('not-json');

		$this->assertNull($this->service->getPersistedReport());
	}

	public function testAnEmptySitemapindexBodyIsInvalidXml(): void {
		$this->configureCatalogs([$this->mockCatalog('demo-catalog')]);

		$this->client->method('get')->willReturnCallback(
			function (string $url) {
				if (str_ends_with($url, '/robots.txt') === true) {
					return $this->mockResponse(200, "Sitemap: $url/apps/opencatalogi/api/demo-catalog/sitemaps/x\n");
				}

				return $this->mockResponse(200, "  \n ");
			}
		);

		$byId = array_column($this->service->runCheck()['checks'], null, 'id');

		$this->assertSame('fail', $byId['sitemapindex:demo-catalog']['status']);
		$this->assertSame('invalid-xml', $byId['sitemapindex:demo-catalog']['reason']);
		$this->assertSame('sitemapindex-invalid', $byId['category-sitemap:demo-catalog']['reason']);
	}
}
