<?php

/**
 * Unit tests for DcatController.
 *
 * Covers content negotiation (406 on unsupported), unknown/disabled catalog 404s,
 * conditional-GET 304, and CORS preflight. The serializer and DcatService are real
 * where pure and mocked where they touch OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\DcatController;
use OCA\OpenCatalogi\Http\DcatResponse;
use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenCatalogi\Service\DcatSerializer;
use OCA\OpenCatalogi\Service\DcatService;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\StandardsVersionService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for DcatController.
 */
class DcatControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private DcatService|MockObject $dcatService;
	private CatalogiService|MockObject $catalogiService;
	private PublicationQueryService|MockObject $queryService;
	private StandardsVersionService|MockObject $standardsVersions;

	/** @var \Closure(array): array The read-rule guard the query-service mock applies. */
	private \Closure $guard;
	private DcatController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->dcatService = $this->createMock(DcatService::class);
		$this->catalogiService = $this->createMock(CatalogiService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		// Pass-through by default; the WOO-581 tests below swap $this->guard.
		$this->guard = static fn (array $catalog): array => $catalog;
		$this->standardsVersions = $this->createMock(StandardsVersionService::class);
		$this->standardsVersions->method('dcatApNlVersion')->willReturn(
			[
				'declared' => StandardsVersionService::DCAT_AP_NL_VERSION,
				'published' => StandardsVersionService::DCAT_AP_NL_VERSION,
				'status' => StandardsVersionService::STATUS_CURRENT,
				'profile' => StandardsVersionService::DCAT_AP_NL_PROFILE,
			]
		);
		$this->queryService = $this->createMock(PublicationQueryService::class);
		$this->queryService->method('applyCatalogReadRuleGuard')
			->willReturnCallback(fn (array $catalog): array => ($this->guard)($catalog));

		$this->controller = new DcatController(
			'opencatalogi',
			$this->request,
			$this->dcatService,
			new DcatSerializer(),
			$this->catalogiService,
			$this->queryService,
			$l10n,
			$this->createMock(LoggerInterface::class),
			$this->standardsVersions,
			null
		);
	}

	public function testCatalogUnsupportedFormatReturns406(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => $key === 'format' ? 'excel' : $default
		);
		$this->request->method('getHeader')->willReturn('*/*');

		$response = $this->controller->catalog('woo');
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(406, $response->getStatus());
	}

	/**
	 * A catalog lookup that fails answers 500, not a half-built feed.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 *
	 * @return void
	 */
	public function testAFailingCatalogLookupAnswers500(): void {
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getHeader')->willReturn('application/ld+json');
		$this->catalogiService->method('getCatalogBySlug')->willThrowException(new \RuntimeException('database is down'));

		$response = $this->controller->catalog(catalogSlug: 'woo');

		$this->assertSame(expected: 500, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'Internal server error'], actual: $response->getData());
	}

	public function testCatalogUnknownSlugReturns404(): void {
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getHeader')->willReturn('application/ld+json');
		$this->catalogiService->method('getCatalogBySlug')->with('nope')->willReturn(null);

		$response = $this->controller->catalog('nope');
		$this->assertSame(404, $response->getStatus());
	}

	public function testCatalogDisabledReturns404(): void {
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getHeader')->willReturn('application/ld+json');
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => false]);
		$this->dcatService->method('isDcatEnabled')->willReturn(false);

		$response = $this->controller->catalog('disabled');
		$this->assertSame(404, $response->getStatus());
	}

	public function testCatalogServesJsonLd(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => $key === 'page' ? 1 : null
		);
		$this->request->method('getHeader')->willReturnCallback(
			static fn ($key) => $key === 'Accept' ? 'application/ld+json' : ''
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => true]);
		$this->dcatService->method('isDcatEnabled')->willReturn(true);
		$this->dcatService->method('buildCatalogDocument')->willReturn(
			[
				'@context' => ['dcat' => 'http://www.w3.org/ns/dcat#'],
				'@graph' => [['@id' => 'https://host/api/catalogs/woo/dcat', '@type' => 'dcat:Catalog']],
				'_meta' => ['lastModified' => 'Mon, 01 Jan 2025 00:00:00 GMT', 'etag' => '"abc"', 'count' => 0],
			]
		);

		$response = $this->controller->catalog('woo');
		$this->assertInstanceOf(DcatResponse::class, $response);
		$this->assertSame(200, $response->getStatus());
		$this->assertStringContainsString('dcat:Catalog', $response->render());
		$this->assertSame('"abc"', $response->getHeaders()['ETag']);
	}

	/**
	 * WOO-581: the feed builds from the GUARDED catalog. A schema the
	 * SCH-PFTS-CAT-002 guard drops must not reach buildCatalogDocument(), or an
	 * anonymous harvester would crawl it.
	 *
	 * @return void
	 */
	public function testCatalogBuildsTheFeedFromTheReadRuleGuardedCatalog(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => $key === 'page' ? 1 : null
		);
		$this->request->method('getHeader')->willReturnCallback(
			static fn ($key) => $key === 'Accept' ? 'application/ld+json' : ''
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => true, 'registers' => [20], 'schemas' => [28, 56]]);
		$this->dcatService->method('isDcatEnabled')->willReturn(true);
		$this->guard = static fn (array $catalog): array => array_merge($catalog, ['schemas' => [28]]);

		$this->dcatService->expects($this->once())
			->method('buildCatalogDocument')
			->with($this->callback(static fn (array $catalog): bool => $catalog['schemas'] === [28]))
			->willReturn(['@context' => [], '@graph' => [], '_meta' => ['etag' => '"e"']]);

		$this->assertSame(200, $this->controller->catalog('woo')->getStatus());
	}//end testCatalogBuildsTheFeedFromTheReadRuleGuardedCatalog()

	/**
	 * WOO-581: the guard runs before anything is built — also when it drops
	 * every schema. The feed then still answers 200 (an empty catalog), which
	 * DcatServiceTest pins down to "zero datasets, no search".
	 *
	 * @return void
	 */
	public function testCatalogStillServesWhenTheGuardEmptiesTheScope(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => $key === 'page' ? 1 : null
		);
		$this->request->method('getHeader')->willReturnCallback(
			static fn ($key) => $key === 'Accept' ? 'application/ld+json' : ''
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => true, 'registers' => [20], 'schemas' => [56]]);
		$this->dcatService->method('isDcatEnabled')->willReturn(true);
		$this->guard = static fn (array $catalog): array => array_merge($catalog, ['schemas' => []]);

		$this->dcatService->expects($this->once())
			->method('buildCatalogDocument')
			->with($this->callback(static fn (array $catalog): bool => $catalog['schemas'] === []))
			->willReturn(['@context' => [], '@graph' => [['@type' => 'dcat:Catalog', 'dcat:dataset' => []]], '_meta' => ['etag' => '"e"', 'count' => 0]]);

		$this->assertSame(200, $this->controller->catalog('woo')->getStatus());
	}//end testCatalogStillServesWhenTheGuardEmptiesTheScope()

	public function testCatalogConditionalGetReturns304(): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn ($key, $default = null) => $key === 'page' ? 1 : null
		);
		$this->request->method('getHeader')->willReturnCallback(
			static fn ($key) => match ($key) {
				'Accept' => 'application/ld+json',
				'If-None-Match' => '"abc"',
				default => '',
			}
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => true]);
		$this->dcatService->method('isDcatEnabled')->willReturn(true);
		$this->dcatService->method('buildCatalogDocument')->willReturn(
			[
				'@context' => [],
				'@graph' => [],
				'_meta' => ['etag' => '"abc"', 'lastModified' => 'Mon, 01 Jan 2025 00:00:00 GMT'],
			]
		);

		$response = $this->controller->catalog('woo');
		$this->assertSame(304, $response->getStatus());
	}

	public function testPreflightedCorsHasCorsHeaders(): void {
		$response = $this->controller->preflightedCors();
		$headers = $response->getHeaders();
		$this->assertSame('*', $headers['Access-Control-Allow-Origin']);
		$this->assertStringContainsString('GET', $headers['Access-Control-Allow-Methods']);
	}

	public function testValidateUnknownCatalogReturns404(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(null);
		$response = $this->controller->validate('nope');
		$this->assertSame(404, $response->getStatus());
	}

	public function testValidateReportsViolations(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => true]);
		$this->dcatService->method('validateCatalog')->willReturn(
			[['iri' => 'https://host/api/woo/u1', 'missing' => ['dct:publisher']]]
		);

		$response = $this->controller->validate('woo');
		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertFalse($data['valid']);
		$this->assertCount(1, $data['violations']);

		// The report must name the profile version its verdict was measured against.
		$this->assertSame(StandardsVersionService::DCAT_AP_NL_VERSION, $data['profile']['declared']);
		$this->assertSame(StandardsVersionService::STATUS_CURRENT, $data['profile']['status']);

		// The report says what it checked, not only what failed (DCAT-010, task 6.3).
		$this->assertSame(['dct:title', 'dct:publisher', 'dcat:landingPage'], $data['checked']);
	}

	public function testDonlReportUnknownCatalogReturns404(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(null);
		$response = $this->controller->donlReport('nope');
		$this->assertSame(404, $response->getStatus());
	}

	public function testDonlReportReturnsSourceUrlAndViolations(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['hasDcat' => true]);
		$this->dcatService->method('validateForDonl')->willReturn(
			[
				'sourceUrl' => 'https://host/apps/opencatalogi/api/dcat',
				'valid' => false,
				'violations' => [['iri' => 'https://host/api/woo/u1', 'axis' => 'dcat:theme', 'reason' => 'unmapped']],
			]
		);

		$response = $this->controller->donlReport('woo');
		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('https://host/apps/opencatalogi/api/dcat', $data['sourceUrl']);
		$this->assertFalse($data['valid']);
		$this->assertSame('woo', $data['catalogSlug']);
	}

	/**
	 * A controller wired with a data.overheid.nl registration service and this logger.
	 */
	private function controllerWithDonl(?\OCA\OpenCatalogi\Contract\DonlRegistrationServiceInterface $donl, ?LoggerInterface $logger = null): DcatController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $params = []): string => vsprintf($text, $params)
		);

		return new DcatController(
			'opencatalogi',
			$this->request,
			$this->dcatService,
			new DcatSerializer(),
			$this->catalogiService,
			$this->queryService,
			$l10n,
			($logger ?? $this->createMock(LoggerInterface::class)),
			$this->standardsVersions,
			null,
			$donl
		);
	}

	public function testDonlRegistrationWithoutServiceAnswers500(): void {
		$response = $this->controllerWithDonl(donl: null)->donlRegistration();
		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Internal server error'], $response->getData());
	}

	public function testDonlRegistrationReturnsStatus(): void {
		$donl = $this->createMock(\OCA\OpenCatalogi\Contract\DonlRegistrationServiceInterface::class);
		$donl->method('status')->willReturn(['registered' => true]);

		$response = $this->controllerWithDonl(donl: $donl)->donlRegistration();
		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['registered' => true], $response->getData());
	}

	public function testRecordDonlRegistrationWithoutServiceAnswers500(): void {
		$response = $this->controllerWithDonl(donl: null)->recordDonlRegistration();
		$this->assertSame(500, $response->getStatus());
	}

	public function testRecordDonlRegistrationRecordsTheRequestParams(): void {
		$this->request->method('getParams')->willReturn(['status' => 'registered']);
		$donl = $this->createMock(\OCA\OpenCatalogi\Contract\DonlRegistrationServiceInterface::class);
		$donl->expects($this->once())->method('record')
			->with(['status' => 'registered'])
			->willReturn(['status' => 'registered', 'saved' => true]);

		$response = $this->controllerWithDonl(donl: $donl)->recordDonlRegistration();
		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['status' => 'registered', 'saved' => true], $response->getData());
	}

	public function testRecordDonlRegistrationRefusesAnInvalidValue(): void {
		$this->request->method('getParams')->willReturn(['status' => 'bogus']);
		$donl = $this->createMock(\OCA\OpenCatalogi\Contract\DonlRegistrationServiceInterface::class);
		$donl->method('record')->willThrowException(new \InvalidArgumentException('unknown status'));

		$response = $this->controllerWithDonl(donl: $donl)->recordDonlRegistration();
		$this->assertSame(400, $response->getStatus());
		$this->assertSame(
			['error' => 'The data.overheid.nl registration could not be saved: unknown status'],
			$response->getData()
		);
	}

	public function testAFailingHarvesterFetchRecordStillServesTheInstanceFeed(): void {
		$this->request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $default);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => $name === 'User-Agent' ? 'data.overheid.nl harvester' : 'application/ld+json'
		);
		$donl = $this->createMock(\OCA\OpenCatalogi\Contract\DonlRegistrationServiceInterface::class);
		$donl->expects($this->once())->method('recordFetch')
			->with('data.overheid.nl harvester')
			->willThrowException(new \RuntimeException('config write failed'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('[DcatController] the harvester fetch was not recorded', ['error' => 'config write failed']);
		$logger->expects($this->never())->method('error');
		$this->dcatService->method('buildInstanceDocument')->willReturn(['@context' => [], '@graph' => []]);

		$response = $this->controllerWithDonl(donl: $donl, logger: $logger)->instance();
		$this->assertInstanceOf(DcatResponse::class, $response);
		$this->assertSame(200, $response->getStatus());
	}
}//end class
