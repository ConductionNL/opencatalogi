<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Controller\CatalogSlugQuery;
use OCA\OpenCatalogi\Controller\FederationController;
use OCA\OpenCatalogi\Controller\PublicationTombstone;
use OCA\OpenCatalogi\Http\TombstoneResponse;
use OCA\OpenCatalogi\Service\PublicationService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Unit\Support\ServerAwareRequest;

/**
 * Unit tests for FederationController.
 */
class FederationControllerTest extends TestCase {

	private IRequest|MockObject $request;
	private PublicationService|MockObject $publicationService;
	private IL10N|MockObject $l10n;
	/**
	 * The container the cache headers read the session and config from.
	 *
	 * @var ContainerInterface|MockObject
	 */
	private ContainerInterface|MockObject $container;
	private FederationController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->publicationService = $this->createMock(PublicationService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->container = $this->createMock(originalClassName: ContainerInterface::class);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $text, array $params = []) => $text);

		$this->controller = new FederationController(
			$this->request,
			$this->publicationService,
			$this->l10n,
			container: $this->container
		);
	}

	/**
	 * A session and a config the cache headers read, as a given caller.
	 *
	 * @param boolean $signedIn Whether the caller is signed in.
	 *
	 * @return void
	 */
	private function callerIs(bool $signedIn): void {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('isLoggedIn')->willReturn($signedIn);
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnArgument(2);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				IUserSession::class => $session,
				IAppConfig::class => $config,
				default => throw new \RuntimeException('not available'),
			}
		);
	}

	/**
	 * A publication read through the federation route, as a given caller.
	 *
	 * @param boolean $signedIn    Whether the caller is signed in.
	 * @param string  $ifNoneMatch The If-None-Match header the caller sends.
	 *
	 * @return JSONResponse The answer.
	 */
	private function publicationAs(bool $signedIn, string $ifNoneMatch = ''): JSONResponse {
		$this->callerIs(signedIn: $signedIn);
		$this->request->method('getParams')->willReturn(['_extend' => '@self.schema']);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name) => match ($name) {
				'If-None-Match' => $ifNoneMatch,
				default => '',
			}
		);
		$this->publicationService->method('getFederatedPublication')
			->willReturn(['data' => ['id' => 'pub-1', '@self' => ['schema' => ['properties' => []]]], 'status' => 200]);

		return $this->controller->publication('pub-1');
	}

	/**
	 * An anonymous publication answer of the federation route may be cached publicly (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 *
	 * @return void
	 */
	public function testAnAnonymousFederatedPublicationIsPubliclyCacheable(): void {
		$response = $this->publicationAs(signedIn: false);
		$headers = $response->getHeaders();

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: 'public, max-age=60, must-revalidate', actual: $headers['Cache-Control']);
		$this->assertArrayHasKey(key: 'ETag', array: $headers);
		$this->assertSame(expected: 'Origin, Accept, Accept-Language', actual: $headers['Vary']);
	}

	/**
	 * A matching If-None-Match turns the federated publication into a 304 (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 *
	 * @return void
	 */
	public function testAMatchingIfNoneMatchOnTheFederationRouteAnswers304(): void {
		$tag = $this->publicationAs(signedIn: false)->getHeaders()['ETag'];

		$this->setUp();
		$response = $this->publicationAs(signedIn: false, ifNoneMatch: $tag);

		$this->assertSame(expected: 304, actual: $response->getStatus());
		$this->assertSame(expected: [], actual: $response->getData());
	}

	/**
	 * A signed-in federated publication answer stays private (REQ-PAC-002).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-answers-to-a-signed-in-user-stay-private-req-pac-002
	 *
	 * @return void
	 */
	public function testASignedInFederatedPublicationStaysPrivate(): void {
		$headers = $this->publicationAs(signedIn: true)->getHeaders();

		$this->assertSame(expected: 'private, no-store', actual: $headers['Cache-Control']);
		$this->assertArrayNotHasKey(key: 'ETag', array: $headers);
	}

	/**
	 * An anonymous attachments answer of the federation route may be cached publicly (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 *
	 * @return void
	 */
	public function testAnAnonymousFederatedAttachmentsAnswerIsPubliclyCacheable(): void {
		$this->callerIs(signedIn: false);
		$this->request->method('getHeader')->willReturn('');
		$this->request->method('getParams')->willReturn([]);
		$this->publicationService->method('getFederatedAttachments')
			->willReturn(new JSONResponse(['results' => [['name' => 'file.pdf']]], 200));

		$headers = $this->controller->publicationAttachments('pub-1')->getHeaders();

		$this->assertSame(expected: 'public, max-age=60, must-revalidate', actual: $headers['Cache-Control']);
		$this->assertArrayHasKey(key: 'ETag', array: $headers);
	}

	/**
	 * A federated publication that is not found, also a peer that failed, carries no public cache header (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 *
	 * @return void
	 */
	public function testAnAnonymousFederated404CarriesNoPublicCacheHeader(): void {
		$this->callerIs(signedIn: false);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getHeader')->willReturn('');
		$this->publicationService->method('getFederatedPublication')
			->willReturn(['data' => ['error' => 'Not found'], 'status' => 404]);

		$response = $this->controller->publication('pub-1');
		$headers  = $response->getHeaders();

		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertArrayNotHasKey(key: 'ETag', array: $headers);
		$this->assertStringStartsNotWith(prefix: 'public', string: ($headers['Cache-Control'] ?? ''));
	}

	public function testPublicationsReturnsJsonResponse(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$_SERVER['HTTPS'] = '';
		$_SERVER['HTTP_HOST'] = 'localhost';
		$_SERVER['REQUEST_URI'] = '/api/publications';

		$this->publicationService->method('getAggregatedPublications')
			->willReturn(['results' => [], 'total' => 0]);

		$response = $this->controller->publications();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testPublicationsWithHttps(): void {
		$this->request->method('getParams')
			->willReturn(['page' => '2']);

		$_SERVER['HTTPS'] = 'on';
		$_SERVER['HTTP_HOST'] = 'secure.example.com';
		$_SERVER['REQUEST_URI'] = '/api/publications?page=2';

		$this->publicationService->method('getAggregatedPublications')
			->willReturn(['results' => [['id' => 1]], 'total' => 1]);

		$response = $this->controller->publications();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testPublicationsReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$_SERVER['HTTPS'] = '';
		$_SERVER['HTTP_HOST'] = 'localhost';
		$_SERVER['REQUEST_URI'] = '/api/publications';

		$this->publicationService->method('getAggregatedPublications')
			->willThrowException(new \Exception('Service error'));

		$response = $this->controller->publications();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testPublicationReturnsJsonResponse(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedPublication')
			->with('abc-123', [])
			->willReturn(['data' => ['id' => 'abc-123'], 'status' => 200]);

		$response = $this->controller->publication('abc-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testPublicationReturns404WhenNotFound(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedPublication')
			->willReturn(['data' => ['error' => 'Not found'], 'status' => 404]);

		$response = $this->controller->publication('nonexistent');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	/**
	 * A container that answers the given tombstone reader and nothing else.
	 *
	 * @param PublicationTombstone $tombstones The tombstone reader.
	 *
	 * @return void
	 */
	private function tombstonesAre(PublicationTombstone $tombstones): void {
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				PublicationTombstone::class => $tombstones,
				default => throw new class('not available') extends \RuntimeException implements NotFoundExceptionInterface {
				},
			}
		);
	}

	/**
	 * A withdrawn publication answers 410 with its tombstone on the federation route too (REQ-PWA-002).
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
	 *
	 * @return void
	 */
	public function testAWithdrawnPublicationAnswers410WithItsTombstone(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->publicationService->method('getFederatedPublication')
			->willReturn(['success' => false, 'error' => 'Publication not found', 'status' => 404]);
		$this->publicationService->method('getCatalogFilters')
			->willReturn(['registers' => [7], 'schemas' => [11, 12]]);
		$tombstone = ['id' => 'pub-1', 'withdrawnAt' => '2026-11-24T10:00:00+00:00', 'publicReason' => 'Gepubliceerd in strijd met de AVG'];
		$tombstones = $this->createMock(originalClassName: PublicationTombstone::class);
		$tombstones->expects($this->once())->method('tombstone')
			->with($this->callback(callback: 
				static fn (CatalogSlugQuery $query): bool => $query->slug === 'pub-1'
					&& $query->catalogSlug === ''
					&& $query->registers === [7]
					&& $query->schemas === [11, 12]
			))
			->willReturn($tombstone);
		$this->tombstonesAre(tombstones: $tombstones);

		$response = $this->controller->publication(id: 'pub-1');

		$this->assertInstanceOf(expected: TombstoneResponse::class, actual: $response);
		$this->assertSame(expected: 410, actual: $response->getStatus());
		$this->assertSame(expected: $tombstone, actual: $response->getData());
		$this->assertStringNotContainsString(needle: 'public', haystack: (string)($response->getHeaders()['Cache-Control'] ?? ''));
	}

	/**
	 * A miss that was never withdrawn, or a lookup that fails, stays the plain 404.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
	 *
	 * @return void
	 */
	public function testAMissThatWasNeverWithdrawnStays404(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->publicationService->method('getFederatedPublication')
			->willReturn(['success' => false, 'error' => 'Publication not found', 'status' => 404]);
		$this->publicationService->method('getCatalogFilters')
			->willThrowException(new \RuntimeException('no catalogue'));
		$this->tombstonesAre(tombstones: $this->createMock(originalClassName: PublicationTombstone::class));

		$response = $this->controller->publication(id: 'draft-1');

		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'Publication not found'], actual: $response->getData());
	}

	/**
	 * A served publication never asks for a tombstone.
	 *
	 * @return void
	 */
	public function testAServedPublicationNeverAsksForATombstone(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->publicationService->method('getFederatedPublication')
			->willReturn(['data' => ['id' => 'pub-2'], 'status' => 200, 'federated' => true]);
		$tombstones = $this->createMock(originalClassName: PublicationTombstone::class);
		$tombstones->expects($this->never())->method('tombstone');
		$this->tombstonesAre(tombstones: $tombstones);

		$this->assertSame(expected: 200, actual: $this->controller->publication(id: 'pub-2')->getStatus());
	}

	public function testPublicationReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedPublication')
			->willThrowException(new \Exception('Error'));

		$response = $this->controller->publication('abc-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testPublicationUsesReturnsJsonResponse(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedUses')
			->willReturn(['data' => ['results' => []], 'status' => 200]);

		$response = $this->controller->publicationUses('abc-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testPublicationUsesReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedUses')
			->willThrowException(new \Exception('Error'));

		$response = $this->controller->publicationUses('abc-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testPublicationUsedReturnsJsonResponse(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedUsed')
			->willReturn(['data' => ['results' => []], 'status' => 200]);

		$response = $this->controller->publicationUsed('abc-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testPublicationUsedReturns500OnException(): void {
		$this->request->method('getParams')
			->willReturn([]);

		$this->publicationService->method('getFederatedUsed')
			->willThrowException(new \Exception('Error'));

		$response = $this->controller->publicationUsed('abc-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	/**
	 * The attachments come from the federated lookup with the request's parameters,
	 * so a remote publication's attachments are read from its source.
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function testPublicationAttachmentsDelegatesToTheFederatedLookup(): void {
		$expectedResponse = new JSONResponse(['results' => []]);
		$this->request->method('getParams')->willReturn(['_aggregate' => 'false']);

		$this->publicationService->expects($this->never())->method('attachments');
		$this->publicationService->expects($this->once())
			->method('getFederatedAttachments')
			->with('pub-123', ['_aggregate' => 'false'])
			->willReturn($expectedResponse);

		$this->assertSame($expectedResponse, $this->controller->publicationAttachments('pub-123'));
	}

	public function testPublicationDownloadDelegatesToService(): void {
		$expectedResponse = new JSONResponse(['download' => 'url']);

		$this->publicationService->method('download')
			->with('pub-123')
			->willReturn($expectedResponse);

		$response = $this->controller->publicationDownload('pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	/**
	 * A controller over a request carrying an Accept-Language header and a
	 * query service that records the order of the language and the read.
	 *
	 * @param array<int, string> $order The recorded order.
	 *
	 * @return FederationController The controller.
	 */
	private function controllerInEnglish(array &$order): FederationController {
		$request = $this->createMock(ServerAwareRequest::class);
		$request->method('getParams')->willReturn([]);
		$request->server = ['HTTP_ACCEPT_LANGUAGE' => 'en'];

		$queryService = $this->createMock(PublicationQueryServiceInterface::class);
		$visitorLanguage = $this->createMock(\OCA\OpenCatalogi\Service\VisitorLanguage::class);
		$queryService->method('getVisitorLanguage')->willReturn($visitorLanguage);
		$visitorLanguage->expects($this->once())
			->method('applyVisitorLanguage')
			->with([], 'en')
			->willReturnCallback(static function () use (&$order): string {
				$order[] = 'language';
				return 'en';
			});
		$visitorLanguage->method('languageHeaders')->willReturn(['Content-Language' => 'en', 'X-Source-Language' => 'nl']);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static function (string $class) use ($queryService): object {
			if ($class === PublicationQueryServiceInterface::class) {
				return $queryService;
			}

			throw new class ('not registered') extends \RuntimeException implements NotFoundExceptionInterface {
			};
		});

		return new FederationController(
			request: $request,
			publicationService: $this->publicationService,
			l10n: $this->l10n,
			container: $container
		);
	}

	/**
	 * The federated list sets the visitor's language before it reads locally or
	 * asks a peer, and names the language served (REQ-PTR-002).
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testPublicationsAreReadInTheVisitorsLanguage(): void {
		$order = [];
		$controller = $this->controllerInEnglish(order: $order);
		$this->publicationService->method('getAggregatedPublications')
			->willReturnCallback(static function () use (&$order): array {
				$order[] = 'read';
				return ['results' => [], 'total' => 0];
			});

		$response = $controller->publications();

		$this->assertSame(['language', 'read'], $order);
		$this->assertSame('en', $response->getHeaders()['Content-Language']);
		$this->assertSame('nl', $response->getHeaders()['X-Source-Language']);
	}

	/**
	 * A federated publication is read in the visitor's language too.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testAPublicationIsReadInTheVisitorsLanguage(): void {
		$order = [];
		$controller = $this->controllerInEnglish(order: $order);
		$this->publicationService->method('getFederatedPublication')
			->willReturnCallback(static function () use (&$order): array {
				$order[] = 'read';
				return ['data' => ['id' => 'p1'], 'status' => 200, 'federated' => true];
			});

		$response = $controller->publication('p1');

		$this->assertSame(['language', 'read'], $order);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('en', $response->getHeaders()['Content-Language']);
	}

	/**
	 * A federation controller whose allowlist is $allowlist, called from $origin.
	 *
	 * @param string $allowlist The `cors_allowed_origins` setting.
	 * @param string $origin    The caller's Origin header.
	 *
	 * @return FederationController The controller.
	 */
	private function controllerCalledFrom(string $allowlist, string $origin): FederationController {
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default): string => ($key === 'cors_allowed_origins' ? $allowlist : $default)
		);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ($name === 'Origin' ? $origin : '')
		);

		return new FederationController(
			request: $this->request,
			publicationService: $this->publicationService,
			l10n: $this->l10n,
			container: $this->containerWith(service: $config, class: \OCP\IAppConfig::class)
		);
	}//end controllerCalledFrom()

	/**
	 * A municipality's website on the allowlist is named on every federation answer.
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
	 *
	 * @return void
	 */
	public function testAnAllowedWebsiteIsNamedOnEveryFederationAnswer(): void {
		$_SERVER['HTTP_HOST'] = 'localhost';
		$_SERVER['REQUEST_URI'] = '/api/federation/publications';
		$this->request->method('getParams')->willReturn([]);
		$this->publicationService->method('getAggregatedPublications')->willReturn(['results' => []]);
		$this->publicationService->method('getFederatedPublication')->willReturn(['data' => ['id' => 'pub-1'], 'status' => 200]);
		$this->publicationService->method('getFederatedUses')->willThrowException(new \RuntimeException('peer down'));
		$this->publicationService->method('getFederatedUsed')->willReturn(['data' => [], 'status' => 200]);
		$this->publicationService->method('getFederatedAttachments')->willReturn(new JSONResponse([]));
		$this->publicationService->method('download')->willReturn(new JSONResponse([], 404));
		$controller = $this->controllerCalledFrom(allowlist: 'https://www.voorbeeldgemeente.nl', origin: 'https://www.voorbeeldgemeente.nl');

		$answers = [
			'publications' => $controller->publications(),
			'publication' => $controller->publication('pub-1'),
			'publicationUses' => $controller->publicationUses('pub-1'),
			'publicationUsed' => $controller->publicationUsed('pub-1'),
			'publicationAttachments' => $controller->publicationAttachments('pub-1'),
			'publicationDownload' => $controller->publicationDownload('pub-1'),
		];

		foreach ($answers as $action => $response) {
			$headers = $response->getHeaders();
			$this->assertSame('https://www.voorbeeldgemeente.nl', $headers['Access-Control-Allow-Origin'], $action);
			$this->assertSame('false', $headers['Access-Control-Allow-Credentials'], $action);
			$this->assertSame('Origin', $headers['Vary'], $action);
		}

		$this->assertSame(500, $answers['publicationUses']->getStatus());

	}//end testAnAllowedWebsiteIsNamedOnEveryFederationAnswer()

	/**
	 * A preflight from a site that is not on the list does not name that site.
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
	 *
	 * @return void
	 */
	public function testAPreflightFromAnUnlistedSiteDoesNotNameIt(): void {
		$controller = $this->controllerCalledFrom(allowlist: 'https://www.voorbeeldgemeente.nl', origin: 'https://elders.example');

		$headers = $controller->preflightedCors()->getHeaders();

		$this->assertSame('https://www.voorbeeldgemeente.nl', $headers['Access-Control-Allow-Origin']);
		$this->assertSame('GET, OPTIONS', $headers['Access-Control-Allow-Methods']);
		$this->assertSame('false', $headers['Access-Control-Allow-Credentials']);

	}//end testAPreflightFromAnUnlistedSiteDoesNotNameIt()

	/**
	 * A federation controller whose publication has a comment period with these dates.
	 *
	 * @param array<string, mixed>|null $period The stored period, or null for none.
	 *
	 * @return FederationController
	 */
	private function controllerWithPeriod(?array $period): FederationController {
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key): string => match ($key) {
				'publication_register' => '5',
				'comment_period_schema' => '9',
				default => '',
			}
		);
		$objects = new class ($period) {
			/** @var list<array<string, mixed>> */
			public array $queries = [];

			/**
			 * @param array<string, mixed>|null $period The period it holds.
			 */
			public function __construct(private ?array $period) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
				$this->queries[] = ['query' => $query, 'rbac' => $_rbac];
				return ['results' => ($this->period === null ? [] : [$this->period])];
			}
		};
		$container = $this->createMock(\Psr\Container\ContainerInterface::class);
		$container->method('get')->willReturn($objects);
		$this->objects = $objects;

		$periods = new \OCA\OpenCatalogi\Service\Publication\CommentPeriodService(
			$this->createMock(\OCA\OpenCatalogi\Service\Publication\TermRoll::class),
			$this->createMock(\OCP\IAppConfig::class),
			$this->createMock(\OCP\IURLGenerator::class)
		);
		$commentPeriods = new \OCA\OpenCatalogi\Service\Publication\PublicationCommentPeriod(
			$periods,
			$config,
			$container,
			$this->createMock(\Psr\Log\LoggerInterface::class)
		);

		$this->publicationService->method('getFederatedPublication')
			->willReturn(['status' => 200, 'data' => ['id' => 'pub-1', 'title' => 'Besluit']]);
		$this->request->method('getParams')->willReturn([]);

		return new FederationController(
			$this->request,
			$this->publicationService,
			$this->l10n,
			null,
			new \OCA\OpenCatalogi\Service\Publication\LocalPublicationState(null, $commentPeriods)
		);
	}

	/** @var object|null The object service double of the last controllerWithPeriod(). */
	private ?object $objects = null;

	/**
	 * REQ-PDP-003: an open period on the federation endpoint carries its end and the reaction form.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-the-publication-carries-its-comment-period-s-state-req-pdp-003
	 */
	public function testThePublicationCarriesItsOpenCommentPeriod(): void {
		$end = (new \DateTimeImmutable('+7 days', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
		$controller = $this->controllerWithPeriod([
			'publication' => 'pub-1',
			'startDate' => (new \DateTimeImmutable('-1 day', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
			'endDate' => $end,
			'termDays' => 14,
			'legalRemedy' => 'zienswijze',
			'reactionFormUrl' => 'https://example.org/reageer',
		]);

		$data = $controller->publication('pub-1')->getData();

		$this->assertSame('open', $data['commentPeriod']['state']);
		$this->assertSame($end, $data['commentPeriod']['endDate']);
		$this->assertSame('https://example.org/reageer', $data['commentPeriod']['reactionFormUrl']);
		$this->assertArrayNotHasKey('commentPeriodError', $data);
		$this->assertSame('pub-1', $this->objects->queries[0]['query']['publication']);
		$this->assertSame(['register' => '5', 'schema' => '9'], $this->objects->queries[0]['query']['@self']);
	}

	/**
	 * REQ-PDP-003: dates that cannot be read give an error, not a state.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-the-publication-carries-its-comment-period-s-state-req-pdp-003
	 */
	public function testUnreadableDatesGiveAnErrorNotAState(): void {
		$controller = $this->controllerWithPeriod([
			'publication' => 'pub-1',
			'startDate' => 'not a date',
			'endDate' => 'also not',
		]);

		$data = $controller->publication('pub-1')->getData();

		$this->assertSame('unreadable-dates', $data['commentPeriodError']);
		$this->assertArrayNotHasKey('commentPeriod', $data);
	}

	/**
	 * A closed period carries no reaction form, and a publication without a period carries no key.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-the-publication-carries-its-comment-period-s-state-req-pdp-003
	 */
	public function testAClosedPeriodHasNoFormAndNoPeriodHasNoKey(): void {
		$controller = $this->controllerWithPeriod([
			'publication' => 'pub-1',
			'startDate' => '2020-01-01T00:00:00Z',
			'endDate' => '2020-01-15T00:00:00Z',
			'reactionFormUrl' => 'https://example.org/reageer',
		]);
		$closed = $controller->publication('pub-1')->getData();
		$this->assertSame('closed', $closed['commentPeriod']['state']);
		$this->assertNull($closed['commentPeriod']['reactionFormUrl']);

		$this->setUp();
		$none = $this->controllerWithPeriod(null)->publication('pub-1')->getData();
		$this->assertArrayNotHasKey('commentPeriod', $none);
		$this->assertArrayNotHasKey('commentPeriodError', $none);
	}

	/**
	 * REQ-PDP-002: the federation attachment list carries each document's id and links, the catalogue found by the service.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-document-has-a-stable-id-and-its-own-metadata-req-pdp-002
	 */
	public function testTheFederationAttachmentListIsDescribed(): void {
		$this->request->method('getParams')->willReturn([]);
		$listed = new JSONResponse(['results' => [['id' => 42, 'title' => 'besluit.pdf']], 'total' => 1]);
		$described = new JSONResponse(['results' => [['id' => 42, 'documentId' => '42']], 'total' => 1]);
		$this->publicationService->method('getFederatedAttachments')->willReturn($listed);
		$documents = $this->createMock(\OCA\OpenCatalogi\Contract\PublicDocumentsInterface::class);
		$documents->expects($this->once())->method('describe')
			->with($listed, null, 'pub-1')
			->willReturn($described);

		$controller = new FederationController(
			request: $this->request,
			publicationService: $this->publicationService,
			l10n: $this->l10n,
			container: $this->containerWith($documents, \OCA\OpenCatalogi\Contract\PublicDocumentsInterface::class)
		);

		$this->assertSame('42', $controller->publicationAttachments('pub-1')->getData()['results'][0]['documentId']);
	}//end testTheFederationAttachmentListIsDescribed()

	/**
	 * A container that holds one service.
	 *
	 * @param object $service The service.
	 * @param string $class   The id it is resolved by.
	 *
	 * @return \Psr\Container\ContainerInterface The container.
	 */
	private function containerWith(object $service, string $class): \Psr\Container\ContainerInterface {
		$container = $this->createMock(originalClassName: \Psr\Container\ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($service, $class): object {
				if ($id === $class) {
					return $service;
				}

				throw new class ('No ' . $id) extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
				};
			}
		);

		return $container;
	}//end containerWith()
}
