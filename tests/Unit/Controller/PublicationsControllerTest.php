<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\PublicationsController;
use OCA\OpenCatalogi\Controller\PublicationsControllerOptions;
use OCA\OpenCatalogi\Service\CatalogiService;
use OCA\OpenCatalogi\Service\Publication\PublicationLinks;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenCatalogi\Service\PublicationService;
use OCA\OpenRegister\Kernel\Contracts\RenderSelection;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Unit\Support\ServerAwareRequest;

/**
 * Unit tests for PublicationsController.
 */
class PublicationsControllerTest extends TestCase {

	/** What renderEntity() answers in the show() cache cases. */
	private const SHOWN_PUBLICATION = ['id' => 'pub-123', 'title' => 'Test Publication'];

	/** What the schema.org service answers in the show() cache cases. */
	private const SHOWN_NODE = ['@type' => 'Dataset', 'name' => 'Test Publication'];

	private IRequest|MockObject $request;
	private PublicationService|MockObject $publicationService;
	private CatalogiService|MockObject $catalogiService;
	private PublicationQueryService|MockObject $queryService;

	/** @var \Closure(array): array What applyReadRuleGuardToRows() returns; pass-through by default. */
	private ?\Closure $rowsGuard = null;
	private ContainerInterface|MockObject $container;
	private IAppManager|MockObject $appManager;
	private LoggerInterface|MockObject $logger;
	private IDBConnection|MockObject $db;
	private IL10N|MockObject $l10n;
	private IAppConfig|MockObject $appConfig;
	private \OCA\OpenCatalogi\Service\UsageCounterService|MockObject $usageCounterService;
	private PublicationsController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(ServerAwareRequest::class);
		$this->publicationService = $this->createMock(PublicationService::class);
		$this->catalogiService = $this->createMock(CatalogiService::class);
		$this->queryService = $this->newQueryServiceDouble();
		$this->container = $this->createMock(ContainerInterface::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->usageCounterService = $this->createMock(\OCA\OpenCatalogi\Service\UsageCounterService::class);

		$this->l10n->method('t')
			->willReturnCallback(fn (string $text, array $params = []) => $text);

		// CORS allowlist defaults to '*' (wildcard) unless a test overrides it.
		$this->appConfig->method('getValueString')
			->willReturnCallback(fn (string $app, string $key, string $default = '') => $default);

		// Default query-service behaviour: the search query and result shaping are
		// pass-throughs and schema/register resolution is empty. Object visibility is
		// enforced by OpenRegister RBAC (not by the controller), so there is no
		// published-predicate collaborator to stub here.
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $data) => $data);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);
		$this->queryService->method('findObjectLocation')->willReturn(null);
		// findObjectInCatalog defaults to "found" so the attachments/download happy
		// paths proceed; the not-found/exception tests rebuild the controller with a
		// query service that returns null (or whose collaborators throw).
		$this->queryService->method('findObjectInCatalog')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));

		$this->controller = new PublicationsController(
			'opencatalogi',
			$this->request,
			$this->publicationService,
			$this->catalogiService,
			$this->queryService,
			$this->container,
			$this->appManager,
			$this->logger,
			$this->l10n,
			$this->usageCounterService,
			options: new PublicationsControllerOptions(appConfig: $this->appConfig)
		);
	}

	/**
	 * A PublicationQueryService double with the collaborations every route needs.
	 *
	 * WOO-580 put a read-rule guard in front of all six per-catalog routes: each
	 * one hands its catalog to `applyCatalogReadRuleGuard()` and uses what comes
	 * back. A bare `createMock()` answers null there, which empties the catalog
	 * and turns every route into a 404 — so the double has to know about the
	 * call. It hands the catalog back unchanged, keeping these tests about the
	 * routes; the guard's own behaviour is covered in PublicationQueryServiceTest.
	 *
	 * @return PublicationQueryService|MockObject
	 */
	private function newQueryServiceDouble(): PublicationQueryService|MockObject {
		$queryService = $this->createMock(PublicationQueryService::class);
		$queryService->method('applyCatalogReadRuleGuard')
			->willReturnCallback(fn (array $catalog) => $catalog);
		// The row guard on /uses and /used (WOO-581): pass-through unless a test swaps it.
		$queryService->method('applyReadRuleGuardToRows')
			->willReturnCallback(fn (array $result, ?array $page = null) => ($this->rowsGuard ?? static fn (array $r): array => $r)($result, $page));

		return $queryService;
	}//end newQueryServiceDouble()

	/**
	 * Rebuilds $this->queryService and the controller so findObjectInCatalog either
	 * returns null (object not in catalog) or throws the supplied exception. Used by
	 * the attachments/download not-found and error-path tests, whose object lookup
	 * now lives in PublicationQueryService rather than the controller.
	 *
	 * @param \Throwable|null $throw When set, findObjectInCatalog throws it; otherwise it returns null.
	 */
	private function stubFindObjectInCatalog(?\Throwable $throw = null): void {
		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $data) => $data);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);
		$this->queryService->method('findObjectLocation')->willReturn(null);
		if ($throw !== null) {
			$this->queryService->method('findObjectInCatalog')->willThrowException($throw);
		} else {
			$this->queryService->method('findObjectInCatalog')->willReturn(null);
		}

		$this->controller = $this->newControllerWithQueryService();
	}

	/**
	 * Place the requested object INSIDE the catalog's configured scope.
	 *
	 * setUp() stubs `findObjectLocation` to null, i.e. "this identifier cannot be placed
	 * in this catalog" — which since #857 is a refusal on uses()/used(). Any test that
	 * wants the relation path must say that the object really is in the catalog, and this
	 * is the only place that says it. It rebuilds the controller because setUp()'s stub is
	 * registered first and would otherwise win.
	 */
	private function stubObjectInsideCatalogScope(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test Catalog',
				'schemas' => [1],
				'registers' => [1],
			]);

		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $data) => $data);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);
		$this->queryService->method('findObjectLocation')
			->willReturn(['register' => 1, 'schema' => 1]);
		$this->queryService->method('findObjectInCatalog')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));

		$this->controller = $this->newControllerWithQueryService();
	}

	/**
	 * Rebuilds the controller using the current $this->queryService mock. Used by
	 * tests that need to re-stub query-service behaviour after setUp().
	 */
	private function controllerWithTables(
		\OCA\OpenCatalogi\Contract\PublishedTableServiceInterface $tables,
		?\OCA\OpenCatalogi\Contract\DatasetViewServiceInterface $views = null,
	): PublicationsController {
		return new PublicationsController(
			appName: 'opencatalogi',
			request: $this->request,
			publicationService: $this->publicationService,
			catalogiService: $this->catalogiService,
			queryService: $this->queryService,
			container: $this->container,
			appManager: $this->appManager,
			logger: $this->logger,
			l10n: $this->l10n,
			usageCounterService: $this->usageCounterService,
			options: new PublicationsControllerOptions(appConfig: $this->appConfig, tables: $tables, views: $views)
		);
	}

	private function newControllerWithQueryService(): PublicationsController {
		return new PublicationsController(
			'opencatalogi',
			$this->request,
			$this->publicationService,
			$this->catalogiService,
			$this->queryService,
			$this->container,
			$this->appManager,
			$this->logger,
			$this->l10n,
			$this->usageCounterService,
			options: new PublicationsControllerOptions(appConfig: $this->appConfig)
		);
	}

	private function mockObjectService(): MockObject {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);

		$this->appManager->method('getInstalledApps')
			->willReturn(['openregister']);

		$this->container->method('get')
			->with('OCA\OpenRegister\Service\ObjectService')
			->willReturn($mockObjService);

		return $mockObjService;
	}

	public function testPreflightedCorsReturnsResponse(): void {
		$this->request->method('getHeader')
			->with('Origin')
			->willReturn('https://example.com');

		$response = $this->controller->preflightedCors();

		$this->assertInstanceOf(Response::class, $response);
	}

	public function testPreflightedCorsWildcardWhenNoOrigin(): void {
		$this->request->method('getHeader')
			->with('Origin')
			->willReturn('');

		$response = $this->controller->preflightedCors();

		$this->assertInstanceOf(Response::class, $response);
	}

	public function testIndexReturns404WhenCatalogNotFound(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->with('nonexistent')
			->willReturn(null);

		$response = $this->controller->index('nonexistent');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testIndexReturnsPublicationsForCatalog(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->with('test-catalog')
			->willReturn([
				'title' => 'Test Catalog',
				'schemas' => [1, 2],
				'registers' => [1],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [['id' => 'pub-1']], 'total' => 1]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('test-catalog');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * Publication-lifecycle-on-or REQ-PLC-002: a signed-in caller gets the server-computed state on every row.
	 *
	 * @return void
	 */
	public function testIndexAddsTheStateToEveryRowForASignedInCaller(): void {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id): object => $id === \OCA\OpenCatalogi\Contract\PublicationStateServiceInterface::class
				? new \OCA\OpenCatalogi\Service\Publication\PublicationStateService()
				: $mockObjService
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Test Catalog', 'schemas' => [1], 'registers' => [1]]);
		$this->queryService->method('isAnonymous')->willReturn(false);
		$mockObjService->method('searchObjectsPaginated')->willReturn([
			'results' => [
				['id' => 'a', 'status' => 'draft', 'publicationDate' => '2020-01-01T00:00:00+00:00'],
				['id' => 'b', 'status' => 'in_review'],
				['id' => 'c', 'status' => 'published', 'publicationDate' => '2020-01-01T00:00:00+00:00'],
				['id' => 'd', 'status' => 'published', 'publicationDate' => '2099-01-01T00:00:00+00:00'],
			],
			'total' => 4,
		]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$rows = $this->controller->index('test-catalog')->getData()['results'];

		$this->assertSame(['draft', 'in_review', 'public', 'scheduled'], array_column($rows, 'state'));
	}

	/**
	 * An anonymous caller's page carries no state key: it only ever sees public rows.
	 *
	 * @return void
	 */
	public function testIndexLeavesAnAnonymousPageWithoutState(): void {
		$queryService = $this->createMock(\OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface::class);
		$queryService->method('isAnonymous')->willReturn(true);
		$state = $this->createMock(\OCA\OpenCatalogi\Contract\PublicationStateServiceInterface::class);
		$state->expects($this->never())->method('stateOf');
		$method = new \ReflectionMethod(PublicationsController::class, 'withStates');
		$controller = (new \ReflectionClass(PublicationsController::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(PublicationsController::class, 'queryService'))->setValue($controller, $queryService);

		$page = ['results' => [['id' => 'c', 'status' => 'published']]];

		$this->assertSame($page, $method->invoke($controller, $page));
	}

	public function testIndexReturns500OnException(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->willThrowException(new \Exception('DB error'));

		$response = $this->controller->index('test-catalog');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testShowReturns404WhenCatalogNotFound(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->with('nonexistent')
			->willReturn(null);

		$response = $this->controller->show('nonexistent', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testShowReturns404WhenPublicationNotFound(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObjService->method('searchObjects')
			->willReturn([]);

		// Mock findObjectLocation returning null (no magic tables found)
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetch')->willReturn(false);
		$result->method('closeCursor')->willReturn(true);

		$this->db->method('executeQuery')
			->willReturn($result);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'nonexistent-id');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testShowReturns500OnGenericException(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->willThrowException(new \Exception('Unexpected error'));

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testAttachmentsReturns404WhenCatalogNotFound(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(null);

		$response = $this->controller->attachments('nonexistent', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testAFileReadOfAMissingPublicationNamesTheIdAndTheCatalogue(): void {
		$this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$this->stubFindObjectInCatalog();

		$response = $this->controller->download('test-catalog', 'pub-123');

		$this->assertEquals(404, $response->getStatus());
		$body = $response->getData();
		$this->assertSame('pub-123', $body['id']);
		$this->assertSame('test-catalog', $body['catalogSlug']);
		$this->assertSame('The publication with ID "%s" does not exist.', $body['message']);
		$this->assertSame('Publication not found', $body['error']);
	}

	public function testDownloadReturns404WhenCatalogNotFound(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(null);

		$response = $this->controller->download('nonexistent', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	/**
	 * uses() and used() must refuse an identifier the catalog cannot place (#857).
	 *
	 * Before this, failing to locate the object inside the catalog fell through to a
	 * find() with no register and no schema — OpenRegister's every-magic-table path — on a
	 * route that is @PublicPage. The assertion that find() is never reached is the
	 * load-bearing one.
	 *
	 * @dataProvider relationEndpointProvider
	 */
	public function testRelationEndpointsRefuseAnObjectOutsideTheCatalogScope(string $method): void {
		$mockObjService = $this->mockObjectService();

		// A catalog with a real scope — so the refusal cannot be attributed to an
		// unconfigured catalog. setUp() leaves findObjectLocation returning null, which is
		// "this identifier is not in this catalog".
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test Catalog',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObjService->expects($this->never())->method('find');

		$this->request->server = [];

		$response = $this->controller->$method('test-catalog', 'an-object-in-another-register');

		$this->assertEquals(404, $response->getStatus());
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function relationEndpointProvider(): array {
		return [
			'uses' => ['uses'],
			'used' => ['used'],
		];
	}

	public function testUsesReturnsJsonResponse(): void {
		$mockObjService = $this->mockObjectService();

		// The object is inside the catalog's scope (#857), so the relation path runs.
		$this->stubObjectInsideCatalogScope();

		// WF2 guard (wave-12): find() must return a non-null, public object so the
		// published-predicate check passes and control reaches getObjectUses().
		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')
			->willReturn($rootObject);

		$mockObjService->method('getObjectUses')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->uses('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * WOO-581 review round 2: the related rows come from every register × schema
	 * under schema RBAC only, so they go through the read-rule guard before they
	 * leave. The controller answers with what the guard returns, not with OR's
	 * raw result.
	 *
	 * @return void
	 */
	public function testUsesAndUsedAnswerWithTheReadRuleGuardedRows(): void {
		$mockObjService = $this->mockObjectService();
		$this->stubObjectInsideCatalogScope();

		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);
		$raw = ['results' => [['id' => 'doc-ok', '@self' => ['schema' => '3']], ['id' => 'secret', '@self' => ['schema' => '56']]], 'total' => 2];
		$mockObjService->method('getObjectUses')->willReturn($raw);
		$mockObjService->method('getObjectUsedBy')->willReturn($raw);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$seen = [];
		$this->rowsGuard = static function (array $result) use (&$seen): array {
			$seen[] = $result;
			$result['results'] = [$result['results'][0]];
			$result['total'] = 1;
			return $result;
		};

		foreach (['uses', 'used'] as $route) {
			$data = json_decode($this->controller->$route('test-catalog', 'pub-123')->render(), true);
			$this->assertSame(['doc-ok'], array_column($data['results'], 'id'), $route);
			$this->assertSame(1, $data['total'], $route);
		}

		$this->assertSame([$raw, $raw], $seen, 'the guard receives OR\'s raw relation result');
	}//end testUsesAndUsedAnswerWithTheReadRuleGuardedRows()

	/**
	 * REQ-PRS-003: a related publication in a /uses or /used answer carries only
	 * its public source identifiers, as show, index and search do.
	 *
	 * @return void
	 */
	public function testUsesAndUsedAnswerOnlyPublicSourceIdentifiers(): void {
		$mockObjService = $this->mockObjectService();
		$this->stubObjectInsideCatalogScope();

		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);
		$identifiers = [
			['system' => 'zaaksysteem', 'value' => 'Z-1', 'public' => true],
			['system' => 'dms', 'value' => 'INTERN-7', 'public' => false],
			['system' => 'dms', 'value' => 'INTERN-8'],
		];
		$raw = ['results' => [['id' => 'doc-ok', 'sourceIdentifiers' => $identifiers], ['id' => 'no-ids']], 'total' => 2];
		$mockObjService->method('getObjectUses')->willReturn($raw);
		$mockObjService->method('getObjectUsedBy')->willReturn($raw);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		foreach (['uses', 'used'] as $route) {
			$data = json_decode($this->controller->$route('test-catalog', 'pub-123')->render(), true);
			$this->assertSame(['Z-1'], array_column($data['results'][0]['sourceIdentifiers'], 'value'), $route);
			$this->assertArrayNotHasKey('sourceIdentifiers', $data['results'][1], $route);
			$this->assertSame(2, $data['total'], $route);
		}
	}//end testUsesAndUsedAnswerOnlyPublicSourceIdentifiers()

	/**
	 * WOO-581 review round 3 (f2): OR's getUses() counts every related object
	 * and then cuts the page, so a guard over one page left the hidden rows of
	 * the other pages in `total`. /uses now fetches the whole list and hands the
	 * caller's page to the guard, which cuts it after filtering. /used keeps
	 * OR's page (its `total` is page-local) and passes no page.
	 *
	 * @return void
	 */
	public function testUsesFetchesTheWholeListAndLetsTheGuardCutThePage(): void {
		$mockObjService = $this->mockObjectService();
		$this->stubObjectInsideCatalogScope();

		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);
		$this->request->method('getParams')->willReturn(['_limit' => '5', '_offset' => '10', 'id' => 'pub-123']);
		$this->request->server = [];

		$mockObjService->expects($this->once())
			->method('getObjectUses')
			->with('pub-123', $this->callback(static fn (array $q): bool => $q['_limit'] === PHP_INT_MAX && $q['_offset'] === 0 && isset($q['id']) === false))
			->willReturn(['results' => [], 'total' => 0]);
		$mockObjService->expects($this->once())
			->method('getObjectUsedBy')
			->with('pub-123', $this->callback(static fn (array $q): bool => $q['_limit'] === '5' && $q['_offset'] === '10'))
			->willReturn(['results' => [], 'total' => 0]);

		$pages = [];
		$this->rowsGuard = static function (array $result, ?array $page) use (&$pages): array {
			$pages[] = $page;
			return $result;
		};

		$this->controller->uses('test-catalog', 'pub-123');
		$this->controller->used('test-catalog', 'pub-123');

		$this->assertSame([['limit' => 5, 'offset' => 10], null], $pages);
	}//end testUsesFetchesTheWholeListAndLetsTheGuardCutThePage()

	public function testUsesReturnsNotFoundWhenObjectIsNull(): void {
		$mockObjService = $this->mockObjectService();

		// find() returns null → guard returns 404 before reaching getObjectUses().
		$mockObjService->method('find')->willReturn(null);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->controller->uses('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testUsesReturnsNotFoundWhenAnonymousAndUnpublished(): void {
		$mockObjService = $this->mockObjectService();

		// find() returns an unpublished object; caller is anonymous.
		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => []]);
		$mockObjService->method('find')->willReturn($rootObject);

		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('findObjectLocation')->willReturn(null);
		$this->queryService->method('isAnonymous')->willReturn(true);
		$this->queryService->method('isObjectPublic')->willReturn(false);
		$controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')->willReturn([]);

		$response = $controller->uses('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	/**
	 * Placed inside the catalog, an object that is not public is refused to an
	 * anonymous caller and served to a signed-in one; its relations are read
	 * only in the second case.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 *
	 * @return void
	 */
	public function testAPlacedUnpublishedRootIsRefusedOnlyToAnAnonymousCaller(): void {
		foreach ([[true, 404], [false, 200]] as [$anonymous, $status]) {
			$this->setUp();
			$mockObjService = $this->mockObjectService();
			$this->stubObjectInsideCatalogScope();
			$this->queryService->method('isAnonymous')->willReturn($anonymous);
			$this->queryService->method('isObjectPublic')->willReturn(false);
			$mockObjService->method('find')->willReturn($this->createFindResultMock(payload: ['id' => 'pub-123', '@self' => []]));
			$mockObjService->expects($this->exactly(count: (int)($status === 200)))->method('getObjectUses')
				->willReturn(['results' => [], 'total' => 0]);
			$this->request->method('getParams')->willReturn([]);
			$this->request->server = [];

			$this->assertSame(expected: $status, actual: $this->controller->uses(catalogSlug: 'test-catalog', id: 'pub-123')->getStatus());
		}
	}//end testAPlacedUnpublishedRootIsRefusedOnlyToAnAnonymousCaller()

	/**
	 * A catalog without registers has no scope to place an object in: 404, and nothing is read.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 *
	 * @return void
	 */
	public function testACatalogWithoutRegistersPlacesNothing(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Leeg', 'schemas' => [1], 'registers' => []]);
		$mockObjService->expects($this->never())->method('find');
		$this->request->method('getParams')->willReturn([]);

		$this->assertSame(expected: 404, actual: $this->controller->used(catalogSlug: 'test-catalog', id: 'pub-123')->getStatus());
	}//end testACatalogWithoutRegistersPlacesNothing()

	public function testUsesReturns500OnException(): void {
		$mockObjService = $this->mockObjectService();

		// The object is inside the catalog's scope (#857), so the relation path runs.
		$this->stubObjectInsideCatalogScope();

		// find() returns a valid object so the guard passes; getObjectUses throws.
		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);

		$mockObjService->method('getObjectUses')
			->willThrowException(new \Exception('Error'));

		$this->request->method('getParams')
			->willReturn([]);

		$response = $this->controller->uses('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testUsedReturnsJsonResponse(): void {
		$mockObjService = $this->mockObjectService();

		// The object is inside the catalog's scope (#857), so the relation path runs.
		$this->stubObjectInsideCatalogScope();

		// WF2 guard (wave-12): find() must return a non-null, public object so the
		// published-predicate check passes and control reaches getObjectUsedBy().
		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')
			->willReturn($rootObject);

		$mockObjService->method('getObjectUsedBy')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->used('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * The relation reads forward the caller's own query: the routing keys are stripped, and
	 * /uses fetches the whole list (the guard cuts the caller's page afterwards).
	 *
	 * @return void
	 */
	public function testUsesAndUsedForwardOnlyTheCallersOwnQuery(): void {
		$mockObjService = $this->mockObjectService();
		$this->stubObjectInsideCatalogScope();

		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);

		$usesQuery = null;
		$usedQuery = null;
		$mockObjService->method('getObjectUses')->willReturnCallback(
			function (string $objectId, array $query) use (&$usesQuery): array {
				$usesQuery = $query;
				return ['results' => [], 'total' => 0];
			}
		);
		$mockObjService->method('getObjectUsedBy')->willReturnCallback(
			function (string $objectId, array $query) use (&$usedQuery): array {
				$usedQuery = $query;
				return ['results' => [], 'total' => 0];
			}
		);
		$this->request->method('getParams')->willReturn(
			['id' => 'pub-123', '_route' => 'x', 'catalogSlug' => 'test-catalog', 'q' => 'zoek', '_limit' => '5', '_offset' => '10']
		);
		$this->request->server = [];

		$pages = [];
		$this->rowsGuard = static function (array $result, ?array $page = null) use (&$pages): array {
			$pages[] = $page;
			return $result;
		};

		$this->controller->uses('test-catalog', 'pub-123');
		$this->controller->used('test-catalog', 'pub-123');

		$this->assertSame(['q' => 'zoek', '_limit' => PHP_INT_MAX, '_offset' => 0], $usesQuery);
		$this->assertSame(['q' => 'zoek', '_limit' => '5', '_offset' => '10'], $usedQuery);
		$this->assertSame([['limit' => 5, 'offset' => 10], null], $pages);
	}//end testUsesAndUsedForwardOnlyTheCallersOwnQuery()

	/**
	 * Without a `_limit` or `_offset` the /uses page is the first thirty rows.
	 *
	 * @return void
	 */
	public function testUsesDefaultsToTheFirstThirtyRows(): void {
		$mockObjService = $this->mockObjectService();
		$this->stubObjectInsideCatalogScope();

		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);
		$mockObjService->method('getObjectUses')->willReturn(['results' => [], 'total' => 0]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$page = null;
		$this->rowsGuard = static function (array $result, ?array $given = null) use (&$page): array {
			$page = $given;
			return $result;
		};

		$this->controller->uses('test-catalog', 'pub-123');

		$this->assertSame(['limit' => 30, 'offset' => 0], $page);
	}//end testUsesDefaultsToTheFirstThirtyRows()

	public function testUsedReturnsNotFoundWhenObjectIsNull(): void {
		$mockObjService = $this->mockObjectService();

		// find() returns null → guard returns 404 before reaching getObjectUsedBy().
		$mockObjService->method('find')->willReturn(null);

		$this->request->method('getParams')->willReturn([]);

		$response = $this->controller->used('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testUsedReturnsNotFoundWhenAnonymousAndUnpublished(): void {
		$mockObjService = $this->mockObjectService();

		// find() returns an unpublished object; caller is anonymous.
		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => []]);
		$mockObjService->method('find')->willReturn($rootObject);

		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('findObjectLocation')->willReturn(null);
		$this->queryService->method('isAnonymous')->willReturn(true);
		$this->queryService->method('isObjectPublic')->willReturn(false);
		$controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')->willReturn([]);

		$response = $controller->used('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testUsedReturns500OnException(): void {
		$mockObjService = $this->mockObjectService();

		// The object is inside the catalog's scope (#857), so the relation path runs.
		$this->stubObjectInsideCatalogScope();

		// find() returns a valid object so the guard passes; getObjectUsedBy throws.
		$rootObject = $this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]);
		$mockObjService->method('find')->willReturn($rootObject);

		$mockObjService->method('getObjectUsedBy')
			->willThrowException(new \Exception('Error'));

		$this->request->method('getParams')
			->willReturn([]);

		$response = $this->controller->used('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testIndexWithSingleSchemaCatalog(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Single Schema Catalog',
				'schemas' => [5],
				'registers' => [1],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('single-schema');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testIndexWithMultiSchemaCatalog(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Multi Schema Catalog',
				'schemas' => [1, 2, 3],
				'registers' => [1, 2],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('multi-schema');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	// =======================================================================
	// index() — additional branches
	// =======================================================================

	public function testIndexWithJsonStringSchemas(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'JSON String Schemas',
				'schemas' => '[1, 2]',
				'registers' => '[1]',
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('json-schemas');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testIndexWithOrderStrippedForMultiRegister(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Multi Register',
				'schemas' => [1],
				'registers' => [1, 2],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([
				'_order' => ['custom_field' => 'ASC', 'published' => 'DESC'],
			]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('multi-reg');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testIndexWithEmptyOrderAfterStripping(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Multi Register',
				'schemas' => [1],
				'registers' => [1, 2],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([
				'_order' => ['non_universal_field' => 'ASC'],
			]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('multi-reg-empty-order');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * PINS THE WOO-580 EMPTY-ENVELOPE BRANCH. Read this together with
	 * `testIndexWithEmptySchemas()` below, which predates the branch and asserts
	 * only the status code — it stays green with the branch deleted, because the
	 * stubbed OpenRegister call answers an empty result either way. That makes it
	 * a test of the route, not of the guard's consequence.
	 *
	 * The consequence is the thing worth pinning. `buildCatalogSearchQuery()`
	 * sets `_schemas` only when the list is non-empty, and an UNSET scope makes
	 * OpenRegister search every magic table — the exact opposite of what the
	 * guard just decided. So the branch has to answer before any OR call, and the
	 * assertion that proves it is a negative one: `searchObjectsPaginated` is
	 * never reached.
	 *
	 * Mutation-checked 2026-09-22: delete the branch and this test goes red, with
	 * exactly one failure — `Failed asserting that 500 matches expected 200`.
	 *
	 * The route falls through to the OpenRegister call the guard had ruled out;
	 * the `never()` matcher throws at that moment, the controller's own
	 * `catch (\Exception)` swallows it into a generic 500, and the status
	 * assertion then fails. The `never()` expectations do NOT also report: PHPUnit
	 * calls `verifyMockObjects()` on the line AFTER `runTest()`
	 * (TestCase::runBare), so once the test body has thrown, mock verification is
	 * never reached. An earlier version of this docblock claimed they failed
	 * "alongside it at teardown"; they do not, and the mutation output said so —
	 * one failure, not two.
	 *
	 * Which is worth spelling out, because it means the status assertion is the
	 * ONLY thing standing between a deleted branch and a green suite here. The
	 * `never()` expectations are still worth keeping — they are what makes the
	 * intent readable, and they would report on a mutation that does not throw —
	 * but they are not the safety net in this particular case.
	 *
	 * Here the catalog arrives WITH schemas and the guard drops them all, which
	 * is the real shape — a catalog configured with nothing at all is the less
	 * interesting case.
	 *
	 * @return void
	 */
	public function testIndexAnswersTheEmptyEnvelopeWithoutQueryingWhenTheGuardDropsEverySchema(): void {
		$mockObjService = $this->mockObjectService();

		// THE point of this test: the guard decided the anonymous scope is empty,
		// so nothing may be asked of OpenRegister at all.
		$mockObjService->expects($this->never())->method('searchObjectsPaginated');
		$mockObjService->expects($this->never())->method('buildSearchQuery');

		$this->queryService = $this->createMock(PublicationQueryService::class);
		$this->queryService->method('applyCatalogReadRuleGuard')
			->willReturnCallback(
				static function (array $catalog): array {
					// Every schema carried no read rules and was dropped.
					$catalog['schemas'] = [];
					return $catalog;
				}
			);
		$this->queryService->expects($this->never())->method('buildCatalogSearchQuery');
		$this->controller = $this->newControllerWithQueryService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Guarded Catalog',
				'schemas' => [1, 2, 3],
				'registers' => [7],
			]);

		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->index('guarded');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());

		$body = $response->getData();
		$this->assertSame([], $body['results'], 'nothing survives the guard, so nothing is returned');
		$this->assertSame(0, $body['total'], 'and the envelope may not advertise rows it cannot deliver');
		$this->assertSame(
			[],
			$body['@catalog']['schemas'],
			'the metadata must not name a schema the caller may not read'
		);
		$this->assertSame([7], $body['@catalog']['registers'], 'the rest of the catalog block is untouched');
	}//end testIndexAnswersTheEmptyEnvelopeWithoutQueryingWhenTheGuardDropsEverySchema()

	/**
	 * A catalog that names its registers by a word, not an id, has no scope the
	 * search route can use (`CatalogScopeIds::forCatalog()` fails closed), so the
	 * list route answers the empty envelope instead of building a query whose
	 * register would cast to 0.
	 *
	 * @return void
	 */
	public function testIndexAnswersTheEmptyEnvelopeWhenTheCatalogNamesNoRegisterId(): void {
		$mockObjService = $this->mockObjectService();
		$mockObjService->expects($this->never())->method('searchObjectsPaginated');

		$this->queryService = $this->createMock(PublicationQueryService::class);
		$this->queryService->method('applyCatalogReadRuleGuard')->willReturnArgument(0);
		$this->queryService->expects($this->never())->method('buildCatalogSearchQuery');
		$this->controller = $this->newControllerWithQueryService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Word Catalog',
				'schemas' => [1],
				'registers' => ['publication'],
			]);

		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->index('word');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([], $response->getData()['results']);
		$this->assertSame(0, $response->getData()['total']);
	}//end testIndexAnswersTheEmptyEnvelopeWhenTheCatalogNamesNoRegisterId()

	public function testIndexWithEmptySchemas(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'No Schema Catalog',
				'schemas' => [],
				'registers' => [],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->index('no-schema');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testIndexWithHttpOriginHeader(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObjService->method('buildSearchQuery')
			->willReturn([]);

		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = ['HTTP_ORIGIN' => 'https://custom-origin.com'];

		$response = $this->controller->index('test');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	// =======================================================================
	// show() — success path with object found
	// =======================================================================

	/**
	 * Helper to create an ObjectEntity mock whose jsonSerialize() returns a given payload.
	 *
	 * ObjectService::find() declares a return type of ?ObjectEntity, so the WF2
	 * published-predicate guard in uses()/used() receives an ObjectEntity (not a raw
	 * array). The controller calls jsonSerialize() on it before passing it to the
	 * isObjectPublic() check, so the mock must surface the desired array there.
	 *
	 * @param array $payload The array jsonSerialize() should return.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity
	 */
	private function createFindResultMock(array $payload): \OCA\OpenRegister\Db\ObjectEntity {
		$mockObj = $this->getMockBuilder(\OCA\OpenRegister\Db\ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['jsonSerialize'])
			->getMock();
		$mockObj->method('jsonSerialize')->willReturn($payload);
		return $mockObj;
	}

	/**
	 * Helper to create an ObjectEntity mock that supports magic __call getters.
	 */
	private function createObjectEntityMock(int $id = 42, int $schema = 1, int $register = 1): \OCA\OpenRegister\Db\ObjectEntity {
		// getSchema()/getRegister() became really-declared methods when OpenRegister
		// published its ObjectService/ObjectEntity interfaces, so they need
		// onlyMethods(). getId() is still served by OCP\AppFramework\Db\Entity::__call()
		// and still needs addMethods(), which generates a parameterless method — correct
		// here because no call site, in lib/ or in this file, passes it an argument.
		//
		// The two real getters are typed `?string`, so their return values are cast.
		// The ids stay int parameters because every caller passes ints, but a double
		// that returned them untyped would be looser than the class it stands for: the
		// magic surface used to accept anything, and the tests leaned on that.
		$mockObj = $this->getMockBuilder(\OCA\OpenRegister\Db\ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['getSchema', 'getRegister'])
			->addMethods(['getId'])
			->getMock();
		$mockObj->method('getId')->willReturn($id);
		$mockObj->method('getSchema')->willReturn((string)$schema);
		$mockObj->method('getRegister')->willReturn((string)$register);
		return $mockObj;
	}

	public function testShowReturnsPublicationWhenFound(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createObjectEntityMock();

		$mockObjService->method('searchObjects')
			->willReturn([$mockObj]);

		$mockObjService->method('renderEntity')
			->willReturn(['id' => 'pub-123', 'title' => 'Test Publication']);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = ['HTTP_ORIGIN' => 'https://example.com'];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * Publication-lifecycle-on-or REQ-PLC-006: an unlisted publication still opens at its own link.
	 *
	 * @return void
	 */
	public function testShowStillAnswersAnUnlistedPublication(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('searchObjects')->willReturn([$this->createObjectEntityMock()]);
		$mockObjService->method('renderEntity')->willReturn(['id' => 'pub-123', 'title' => 'Niet in de lijst', 'unlisted' => true]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertEquals(200, $response->getStatus());
		$this->assertSame('pub-123', $response->getData()['id']);
	}

	/**
	 * An anonymous catalogue page leaves unlisted publications out and lowers its total.
	 *
	 * @return void
	 */
	public function testAnAnonymousListLeavesUnlistedPublicationsOut(): void {
		$queryService = $this->createMock(\OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface::class);
		$queryService->method('isAnonymous')->willReturn(true);
		$view = $this->createMock(\OCA\OpenCatalogi\Contract\PublishedRecordViewInterface::class);
		$view->method('viewList')->willReturnArgument(0);
		$container = $this->createMock(\Psr\Container\ContainerInterface::class);
		$container->method('get')->willReturn($view);
		$controller = (new \ReflectionClass(PublicationsController::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(PublicationsController::class, 'queryService'))->setValue($controller, $queryService);
		(new \ReflectionProperty(PublicationsController::class, 'container'))->setValue($controller, $container);

		$page = (new \ReflectionMethod(PublicationsController::class, 'anonymousResults'))->invoke(
			$controller,
			['results' => [['id' => 'a'], ['id' => 'b', 'unlisted' => true], ['id' => 'c', 'unlisted' => false]], 'total' => 3]
		);

		$this->assertSame(['a', 'c'], array_column($page['results'], 'id'));
		$this->assertSame(2, $page['total']);
	}

	/**
	 * A publication with a published table lists it, with its rows and dictionary URLs (REQ-ODT-003).
	 *
	 * @return void
	 */
	public function testShowListsThePublishedTables(): void {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$tables = $this->createMock(\OCA\OpenCatalogi\Contract\PublishedTableServiceInterface::class);
		$entry = ['id' => 't1', 'title' => 'speeltuinen.csv', 'file' => '77', 'rowCount' => 2, 'rowsUrl' => 'https://h/rows', 'dictionaryUrl' => 'https://h/dictionary'];
		$listing = $this->createMock(\OCA\OpenCatalogi\Service\Table\PublishedTableListing::class);
		$tables->method('getListing')->willReturn($listing);
		$listing->expects($this->once())->method('tablesOf')->with('pub-123', 'test-catalog')->willReturn([$entry]);
		$this->container->method('get')->with('OCA\OpenRegister\Service\ObjectService')->willReturn($mockObjService);
		$controller = $this->controllerWithTables(tables: $tables);

		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('searchObjects')->willReturn([$this->createObjectEntityMock()]);
		$mockObjService->method('renderEntity')->willReturn(['id' => 'pub-123', 'title' => 'Test Publication']);
		$this->request->method('getParams')->willReturn([]);

		$response = $controller->show('test-catalog', 'pub-123');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['id' => 'pub-123', 'title' => 'Test Publication', 'tables' => [$entry], 'relations' => []], $response->getData());
	}

	/**
	 * Each listed table carries its views with their data URLs (REQ-DSV-002).
	 *
	 * @return void
	 */
	public function testThePublicAnswerListsTheViewsOfEachTable(): void {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$tables = $this->createMock(\OCA\OpenCatalogi\Contract\PublishedTableServiceInterface::class);
		$entry = ['id' => 't1', 'title' => 'speeltuinen.csv'];
		$listing = $this->createMock(\OCA\OpenCatalogi\Service\Table\PublishedTableListing::class);
		$tables->method('getListing')->willReturn($listing);
		$listing->method('tablesOf')->willReturn([$entry]);
		$views = $this->createMock(\OCA\OpenCatalogi\Contract\DatasetViewServiceInterface::class);
		$withViews = [$entry + ['views' => [['id' => 'v1', 'kind' => 'bar', 'title' => 'Per wijk', 'dataUrl' => 'https://h/data']]]];
		$views->expects($this->once())->method('withViews')
			->with([$entry], ['catalogSlug' => 'test-catalog', 'publicationId' => 'pub-123'])
			->willReturn($withViews);
		$this->container->method('get')->with('OCA\OpenRegister\Service\ObjectService')->willReturn($mockObjService);
		$controller = $this->controllerWithTables(tables: $tables, views: $views);

		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('searchObjects')->willReturn([$this->createObjectEntityMock()]);
		$mockObjService->method('renderEntity')->willReturn(['id' => 'pub-123', 'title' => 'Test Publication']);
		$this->request->method('getParams')->willReturn([]);

		$this->assertSame(['id' => 'pub-123', 'title' => 'Test Publication', 'tables' => $withViews, 'relations' => []], $controller->show('test-catalog', 'pub-123')->getData());
	}

	/**
	 * Without tables, or when the table service fails, the publication answers as before.
	 *
	 * @return void
	 */
	public function testShowWithoutTablesAnswersAsBefore(): void {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$tables = $this->createMock(\OCA\OpenCatalogi\Contract\PublishedTableServiceInterface::class);
		$listing = $this->createMock(\OCA\OpenCatalogi\Service\Table\PublishedTableListing::class);
		$tables->method('getListing')->willReturn($listing);
		$listing->method('tablesOf')->willReturnOnConsecutiveCalls([], $this->throwException(new \RuntimeException('down')));
		$this->container->method('get')->with('OCA\OpenRegister\Service\ObjectService')->willReturn($mockObjService);
		$controller = $this->controllerWithTables(tables: $tables);

		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('searchObjects')->willReturn([$this->createObjectEntityMock()]);
		$mockObjService->method('renderEntity')->willReturn(['id' => 'pub-123', 'title' => 'Test Publication']);
		$this->request->method('getParams')->willReturn([]);

		$debugged = [];
		$this->logger->method('debug')->willReturnCallback(
			static function (string $message, array $context = []) use (&$debugged): void {
				$debugged[$message] = $context;
			}
		);

		$this->assertSame(['id' => 'pub-123', 'title' => 'Test Publication', 'relations' => []], $controller->show('test-catalog', 'pub-123')->getData());
		$this->assertSame(['id' => 'pub-123', 'title' => 'Test Publication', 'relations' => []], $controller->show('test-catalog', 'pub-123')->getData());
		$this->assertSame(['id' => 'pub-123', 'error' => 'down'], $debugged['[PublicationsController::show] Could not list the published tables'] ?? null);
	}

	/**
	 * REQ-PTS-001: the show answer carries the public and officer pages computed now, over the stored values.
	 */
	public function testShowCarriesThePublicAndOfficerPages(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Woo', 'schemas' => [1], 'registers' => [1]]);

		$mockObj = $this->getMockBuilder(\OCA\OpenRegister\Db\ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['getSchema', 'getRegister', 'getUuid'])
			->addMethods(['getId'])
			->getMock();
		$mockObj->method('getId')->willReturn(42);
		$mockObj->method('getUuid')->willReturn('pub-123');
		$mockObj->method('getSchema')->willReturn('1');
		$mockObj->method('getRegister')->willReturn('1');
		$mockObjService->method('searchObjects')->willReturn([$mockObj]);
		$mockObjService->method('renderEntity')->willReturn(
			['id' => 'pub-123', 'title' => 'Besluit', 'publicUrl' => 'https://old.example/pub-123', 'officerUrl' => '']
		);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$links = $this->createMock(PublicationLinks::class);
		$links->expects($this->once())->method('for')->with('pub-123', '1')->willReturn(
			['publicUrl' => 'https://gemeente.nl/p/pub-123', 'officerUrl' => 'https://gemeente.nl/index.php/apps/opencatalogi/publications/woo/pub-123']
		);

		$response = $this->controllerWithLinks(links: $links)->show('woo', 'pub-123');

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('Besluit', $data['title']);
		$this->assertSame('https://gemeente.nl/p/pub-123', $data['publicUrl']);
		$this->assertSame('https://gemeente.nl/index.php/apps/opencatalogi/publications/woo/pub-123', $data['officerUrl']);
	}

	/**
	 * REQ-PTS-001: an object of another schema gets no pages, and a failing computation answers the stored values.
	 */
	public function testShowLeavesOtherSchemasAndAFailedComputationAlone(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['title' => 'Woo', 'schemas' => [1, 2], 'registers' => [1]]);
		$other = $this->createObjectEntityMock(schema: 2);
		$mockObjService->method('searchObjects')->willReturn([$other]);
		$mockObjService->method('renderEntity')->willReturn(['id' => 'pub-123', 'publicUrl' => 'https://stored.example/pub-123']);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$links = $this->createMock(PublicationLinks::class);
		$links->expects($this->never())->method('for');
		$this->assertSame(['id' => 'pub-123', 'publicUrl' => 'https://stored.example/pub-123', 'relations' => []], $this->controllerWithLinks(links: $links)->show('woo', 'pub-123')->getData());

		$failing = $this->createMock(PublicationLinks::class);
		$failing->method('for')->willThrowException(new \RuntimeException('no catalogue register'));
		$this->assertSame(
			['id' => 'pub-123', 'publicUrl' => 'https://stored.example/pub-123', 'relations' => []],
			$this->controllerWithLinks(links: $failing, schema: '2')->show('woo', 'pub-123')->getData()
		);
	}

	/**
	 * The controller with `publication_schema` set and a container holding these page builders.
	 *
	 * @param PublicationLinks $links  The page builders.
	 * @param string           $schema The publication schema id.
	 *
	 * @return PublicationsController The controller.
	 */
	private function controllerWithLinks(PublicationLinks $links, string $schema = '1'): PublicationsController {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'publication_schema' ? $schema : $default)
		);
		$objects = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): mixed => ($id === PublicationLinks::class ? $links : $objects)
		);

		return new PublicationsController(
			'opencatalogi',
			$this->request,
			$this->publicationService,
			$this->catalogiService,
			$this->queryService,
			$container,
			$this->appManager,
			$this->logger,
			$this->l10n,
			$this->usageCounterService,
			options: new PublicationsControllerOptions(appConfig: $config)
		);
	}

	public function testShowWithExtendParameter(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createObjectEntityMock();

		$mockObjService->method('searchObjects')
			->willReturn([$mockObj]);

		$mockObjService->method('renderEntity')
			->willReturn(['id' => 'pub-123']);

		$this->request->method('getParams')
			->willReturn(['extend' => '@self.files,@self.metadata']);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testShowWithExtendAsArray(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createObjectEntityMock();

		$mockObjService->method('searchObjects')
			->willReturn([$mockObj]);

		$mockObjService->method('renderEntity')
			->willReturn(['id' => 'pub-123']);

		$this->request->method('getParams')
			->willReturn(['_extend' => ['@self.files']]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testShowWithNonArrayExtend(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createObjectEntityMock();

		$mockObjService->method('searchObjects')
			->willReturn([$mockObj]);

		$mockObjService->method('renderEntity')
			->willReturn(['id' => 'pub-123']);

		// Provide non-string non-array extend (int)
		$this->request->method('getParams')
			->willReturn(['extend' => 123]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testShowFallsBackToFindObjectLocation(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createObjectEntityMock(42, 2, 2);

		// First searchObjects for catalog schemas returns empty
		// Second call (from findObjectLocation fallback) returns object
		$callCount = 0;
		$mockObjService->method('searchObjects')
			->willReturnCallback(function () use (&$callCount, $mockObj) {
				$callCount++;
				if ($callCount <= 1) {
					return [];  // Not found in catalog schemas
				}
				return [$mockObj];
			});

		$mockObjService->method('renderEntity')
			->willReturn(['id' => 'pub-fallback']);

		// The query service resolves the object's register/schema across the magic
		// tables; the controller then re-queries ObjectService with that location.
		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $data) => $data);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);
		$this->queryService->method('findObjectLocation')
			->willReturn(['register' => 2, 'schema' => 3]);
		$this->controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-fallback');

		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	public function testShowReturns404OnDoesNotExistException(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObjService->method('searchObjects')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$this->request->method('getParams')
			->willReturn([]);

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testShowWithEmptyRegistersAndSchemas(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Empty Catalog',
				'schemas' => [],
				'registers' => [],
			]);

		// No catalog schemas, so goes to findObjectLocation
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetch')->willReturn(false);
		$result->method('closeCursor');

		$this->db->method('executeQuery')
			->willReturn($result);

		$mockObjService->method('searchObjects')
			->willReturn([]);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'missing-id');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	/**
	 * Security (#737): an anonymous caller must not be able to retrieve an object that
	 * OpenRegister RBAC does not grant them. Visibility is enforced inside the _rbac: true
	 * searches, so a denied object (e.g. an unpublished publication) resolves to an empty
	 * result and the controller reports 404 — it never discloses the object.
	 */
	public function testShowDeniesAnonymousAccessToRbacDeniedObject(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		// RBAC denies the object to this (anonymous) caller, so the _rbac: true search
		// returns nothing — the controller must treat it as not found.
		$mockObjService->method('searchObjects')
			->willReturn([]);

		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $data) => $data);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);
		$this->queryService->method('findObjectLocation')->willReturn(null);
		$this->controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-secret');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	// =======================================================================
	// attachments() — success path
	// =======================================================================

	public function testAttachmentsReturnsSuccessfully(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);

		$mockObjService->method('find')
			->willReturn($mockObj);

		$this->publicationService->method('attachments')
			->willReturn(new JSONResponse(['results' => [['name' => 'file.pdf']]], 200));

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * "Get publication attachments": the publication is verified in the catalog, then the
	 * file metadata the publication service lists is the body that comes back.
	 *
	 * @spec openspec/specs/publications/spec.md#scenario-get-publication-attachments
	 *
	 * @return void
	 */
	public function testAttachmentsAreListedOnlyAfterThePublicationIsVerifiedInTheCatalog(): void {
		$this->mockObjectService();
		$catalog = ['title' => 'Test', 'schemas' => [1], 'registers' => [1]];
		$this->catalogiService->method('getCatalogBySlug')->with('test-catalog')->willReturn($catalog);

		$queryService = $this->newQueryServiceDouble();
		$queryService->expects($this->once())
			->method('findObjectInCatalog')
			->with($catalog, 'pub-123')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));
		$this->queryService = $queryService;
		$this->controller = $this->newControllerWithQueryService();

		$this->publicationService->expects($this->once())
			->method('attachments')
			->with('pub-123')
			->willReturn(new JSONResponse(['results' => [['name' => 'file.pdf']]], 200));

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['results' => [['name' => 'file.pdf']]], $response->getData());
	}

	/**
	 * A publication that is not in the catalog never reaches the file listing.
	 *
	 * @spec openspec/specs/publications/spec.md#scenario-get-publication-attachments
	 *
	 * @return void
	 */
	public function testAPublicationOutsideTheCatalogHasNoAttachmentsListed(): void {
		$this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$this->stubFindObjectInCatalog();

		$this->publicationService->expects($this->never())->method('attachments');

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertSame(404, $response->getStatus());
	}

	public function testAttachmentsReturns404WhenObjectNotFound(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$this->stubFindObjectInCatalog(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testAttachmentsReturns500OnException(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$this->stubFindObjectInCatalog(new \Exception('Unexpected error'));

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testAttachmentsWithJsonStringSchemas(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => '[1, 2]',
				'registers' => '[1]',
			]);

		$mockObj = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);

		$mockObjService->method('find')
			->willReturn($mockObj);

		$this->publicationService->method('attachments')
			->willReturn(new JSONResponse(['results' => []], 200));

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testAttachmentsObjectNotFoundInAnySchema(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1, 2],
				'registers' => [1],
			]);

		// findObjectInCatalog throws DoesNotExist (object absent from every schema).
		$this->stubFindObjectInCatalog(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		// Caught by inner DoesNotExist catch - returns 404
		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testAttachmentsObjectNotFoundNoRegister(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [],
			]);

		$this->stubFindObjectInCatalog();

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	// =======================================================================
	// download() — success and error paths
	// =======================================================================

	public function testDownloadReturnsSuccessfully(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObj = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);

		$mockObjService->method('find')
			->willReturn($mockObj);

		$this->publicationService->method('download')
			->willReturn(new \OCP\AppFramework\Http\DataDownloadResponse(
				'zip-content',
				'files.zip',
				'application/zip'
			));

		$response = $this->controller->download('test-catalog', 'pub-123');

		$this->assertInstanceOf(\OCP\AppFramework\Http\DataDownloadResponse::class, $response);
	}

	/**
	 * A streamed download is counted once as a download; an error answer is not.
	 *
	 * @return void
	 */
	public function testOnlyASuccessfulDownloadIsCounted(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('find')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));
		$this->publicationService->method('download')
			->willReturn(new \OCP\AppFramework\Http\DataDownloadResponse('zip', 'files.zip', 'application/zip'));

		$this->usageCounterService->expects($this->once())
			->method('increment')
			->with($this->callback(
				static fn ($usage): bool => $usage->publicationId === 'pub-123'
					&& $usage->kind === \OCA\OpenCatalogi\Service\UsageCounterService::KIND_DOWNLOAD
					&& $usage->catalog === 'test-catalog'
			));

		$this->controller->download('test-catalog', 'pub-123');
	}

	public function testAFailedDownloadIsNotCounted(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('find')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));
		$this->publicationService->method('download')
			->willReturn(new JSONResponse(['error' => 'no file'], 404));

		$this->usageCounterService->expects($this->never())->method('increment');

		$this->controller->download('test-catalog', 'pub-123');
	}

	public function testDownloadReturns404WhenObjectNotFound(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$this->stubFindObjectInCatalog(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$response = $this->controller->download('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testDownloadReturns500OnException(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$this->stubFindObjectInCatalog(new \Exception('Unexpected'));

		$response = $this->controller->download('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	public function testDownloadWithJsonStringSchemas(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => '[1]',
				'registers' => '[1]',
			]);

		$mockObj = $this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class);

		$mockObjService->method('find')
			->willReturn($mockObj);

		$this->publicationService->method('download')
			->willReturn(new JSONResponse(['result' => 'ok'], 200));

		$response = $this->controller->download('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
	}

	public function testDownloadObjectNotFoundInAnySchema(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1, 2],
				'registers' => [1],
			]);

		$this->stubFindObjectInCatalog(new \OCP\AppFramework\Db\DoesNotExistException('Not found'));

		$response = $this->controller->download('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	// =======================================================================
	// preflightedCors() — origin=false
	// =======================================================================

	public function testPreflightedCorsWhenOriginIsFalse(): void {
		// IRequest::getHeader returns string, so false origin is not possible
		// Instead test with empty string (already covered) — this test verifies
		// the controller handles the false check in the source safely
		$this->request->method('getHeader')
			->with('Origin')
			->willReturn('');

		$response = $this->controller->preflightedCors();

		$this->assertInstanceOf(Response::class, $response);
	}

	// =======================================================================
	// findObjectLocation — private method via show()
	// =======================================================================

	public function testShowFindObjectLocationWithNoTables(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObjService->method('searchObjects')
			->willReturn([]);

		// findObjectLocation: no tables found
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetch')->willReturn(false);
		$result->method('closeCursor');

		$this->db->method('executeQuery')
			->willReturn($result);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'missing-uuid');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testShowFindObjectLocationWithNonMatchingTableName(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$mockObjService->method('searchObjects')
			->willReturn([]);

		// findObjectLocation: table found but name doesn't match pattern
		$tableResult = $this->createMock(\OCP\DB\IResult::class);
		$tableResult->method('fetch')
			->willReturnOnConsecutiveCalls(
				['table_name' => 'oc_openregister_table_invalid'],
				false
			);
		$tableResult->method('closeCursor');

		$this->db->method('executeQuery')
			->willReturn($tableResult);

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'missing-uuid');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	public function testShowFindObjectLocationFoundButObjectNotInTable(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		// searchObjects for catalog schemas returns empty
		// searchObjects for fallback also returns empty
		$mockObjService->method('searchObjects')
			->willReturn([]);

		// findObjectLocation: tables found, pattern matches, but UUID not in any table
		$tableResult = $this->createMock(\OCP\DB\IResult::class);
		$tableResult->method('fetch')
			->willReturnOnConsecutiveCalls(
				['table_name' => 'oc_openregister_table_5_6'],
				false
			);
		$tableResult->method('closeCursor');

		$locationResult = $this->createMock(\OCP\DB\IResult::class);
		$locationResult->method('fetch')->willReturn(false);
		$locationResult->method('closeCursor');

		$this->db->method('executeQuery')
			->willReturnOnConsecutiveCalls($tableResult, $locationResult);

		$this->db->method('quote')
			->willReturn("'missing-uuid'");

		$this->request->method('getParams')
			->willReturn([]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'missing-uuid');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(404, $response->getStatus());
	}

	// =======================================================================
	// getObjectService — when openregister not installed
	// =======================================================================

	public function testIndexReturns500WhenOpenRegisterNotInstalled(): void {
		$this->appManager->method('getInstalledApps')
			->willReturn(['files']);

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Test',
				'schemas' => [1],
				'registers' => [1],
			]);

		$this->request->method('getParams')
			->willReturn([]);

		$response = $this->controller->index('test-catalog');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
	}

	// =======================================================================
	// uses() — with query params filtering
	// =======================================================================

	public function testUsesStripsExtraParams(): void {
		$mockObjService = $this->mockObjectService();

		// The object is inside the catalog's scope (#857), so the relation path runs.
		$this->stubObjectInsideCatalogScope();

		// WF2 guard (wave-12): find() must return a published object so control
		// reaches getObjectUses() where the param stripping under test happens.
		$mockObjService->method('find')
			->willReturn($this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]));

		$mockObjService->method('getObjectUses')
			->willReturn(['results' => [['id' => 'related-1']], 'total' => 1]);

		$this->request->method('getParams')
			->willReturn([
				'id' => 'pub-123',
				'_route' => 'opencatalogi.publications.uses',
				'catalogSlug' => 'test-catalog',
				'custom_param' => 'value',
			]);

		$this->request->server = ['HTTP_ORIGIN' => 'https://custom.com'];

		$response = $this->controller->uses('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	// =======================================================================
	// used() — with query params filtering
	// =======================================================================

	public function testUsedStripsExtraParams(): void {
		$mockObjService = $this->mockObjectService();

		// The object is inside the catalog's scope (#857), so the relation path runs.
		$this->stubObjectInsideCatalogScope();

		// WF2 guard (wave-12): find() must return a published object so control
		// reaches getObjectUsedBy() where the param stripping under test happens.
		$mockObjService->method('find')
			->willReturn($this->createFindResultMock(['id' => 'pub-123', '@self' => ['published' => '2024-01-01T00:00:00+00:00']]));

		$mockObjService->method('getObjectUsedBy')
			->willReturn(['results' => [['id' => 'parent-1']], 'total' => 1]);

		$this->request->method('getParams')
			->willReturn([
				'id' => 'pub-123',
				'_route' => 'opencatalogi.publications.used',
				'catalogSlug' => 'test-catalog',
			]);

		$this->request->server = ['HTTP_ORIGIN' => 'https://custom.com'];

		$response = $this->controller->used('test-catalog', 'pub-123');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	// =======================================================================
	// Custom CORS parameters
	// =======================================================================

	public function testCustomCorsParameters(): void {
		$controller = new PublicationsController(
			'opencatalogi',
			$this->request,
			$this->publicationService,
			$this->catalogiService,
			$this->queryService,
			$this->container,
			$this->appManager,
			$this->logger,
			$this->l10n,
			$this->usageCounterService,
			options: new PublicationsControllerOptions(appConfig: $this->appConfig, cors: new \OCA\OpenCatalogi\Controller\CorsSettings('GET, POST', 'Authorization', 3600))
		);

		$this->request->method('getHeader')
			->with('Origin')
			->willReturn('https://example.com');

		$response = $controller->preflightedCors();

		$this->assertInstanceOf(Response::class, $response);
	}

	// =======================================================================
	// #732 — extend allowlist + breadth cap on public show()
	// =======================================================================

	/**
	 * Security (#732): a non-'@self.'-prefixed extend entry must be stripped before
	 * reaching ObjectService::renderEntity. The public endpoint must only traverse
	 * relations under @self.* — never arbitrary properties.
	 */
	public function testShowStripsNonSelfExtendOnPublicEndpoint(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'T', 'schemas' => [1], 'registers' => [1]]);

		$mockObj = $this->createObjectEntityMock(register: 1, schema: 1);
		$mockObjService->method('searchObjects')->willReturn([$mockObj]);

		$captured = [];
		$mockObjService->method('renderEntity')
			->willReturnCallback(function (...$args) use (&$captured) {
				// Named args land as a single assoc array on PHP positional call.
				$captured[] = func_get_args();
				return ['id' => 'pub-123'];
			});

		$this->request->method('getParams')
			->willReturn(['_extend' => ['@self.files', 'parent', 'children', '@self.metadata']]);

		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertEquals(200, $response->getStatus());
		// Inspect the rendered-entity call: only '@self.'-prefixed entries should survive.
		$this->assertGreaterThan(0, count($captured));
		$renderArgs = $captured[0];
		// The extend list travels on the RenderSelection, the 2nd argument.
		$this->assertInstanceOf(RenderSelection::class, $renderArgs[1]);
		$extendArg = $renderArgs[1]->extend;
		$this->assertContains('@self.files', $extendArg);
		$this->assertContains('@self.metadata', $extendArg);
		$this->assertNotContains('parent', $extendArg);
		$this->assertNotContains('children', $extendArg);
	}

	/**
	 * opt-in-files-extend: the `_files` shorthand reaches OpenRegister as `@self.files`,
	 * so both spellings answer the same; before, the '@self.' allowlist dropped it.
	 *
	 * @return void
	 */
	public function testShowReadsTheFilesShorthandAsSelfFiles(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'T', 'schemas' => [1], 'registers' => [1]]);

		$mockObj = $this->createObjectEntityMock(register: 1, schema: 1);
		$mockObjService->method('searchObjects')->willReturn([$mockObj]);

		$captured = [];
		$mockObjService->method('renderEntity')
			->willReturnCallback(function (...$args) use (&$captured) {
				$captured[] = $args;
				return ['id' => 'pub-123'];
			});

		$this->request->method('getParams')->willReturn(['_extend' => ['_files']]);
		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertEquals(expected: 200, actual: $response->getStatus());
		$this->assertInstanceOf(expected: RenderSelection::class, actual: $captured[0][1]);
		$this->assertSame(expected: ['@self.files'], actual: $captured[0][1]->extend);
	}

	/**
	 * Security (#732): extend breadth is capped to MAX_PUBLIC_EXTEND (5) to prevent
	 * N+1 amplification on the public endpoint.
	 */
	public function testShowCapsExtendBreadthAtFive(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'T', 'schemas' => [1], 'registers' => [1]]);

		$mockObj = $this->createObjectEntityMock(register: 1, schema: 1);
		$mockObjService->method('searchObjects')->willReturn([$mockObj]);

		$captured = [];
		$mockObjService->method('renderEntity')
			->willReturnCallback(function (...$args) use (&$captured) {
				$captured[] = $args;
				return ['id' => 'pub-123'];
			});

		// Twelve valid '@self.' entries — only five should survive the cap.
		$extend = [];
		for ($i = 0; $i < 12; $i++) {
			$extend[] = '@self.field' . $i;
		}

		$this->request->method('getParams')->willReturn(['_extend' => $extend]);
		$this->request->server = [];

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertEquals(200, $response->getStatus());
		$this->assertInstanceOf(RenderSelection::class, $captured[0][1]);
		$this->assertCount(5, $captured[0][1]->extend);
	}

	// =======================================================================
	// #733 — catalog-membership validation on show()
	// =======================================================================

	/**
	 * Security (#733): when the resolved object's register/schema is NOT in the
	 * requested catalog's scope, show() MUST return 404 — never disclose the object.
	 */
	public function testShowReturns404WhenObjectOutsideCatalogScope(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Catalog A',
				'schemas' => [10],
				'registers' => [20],
			]);

		// Object belongs to a DIFFERENT register/schema than the catalog's scope.
		$foreignObject = $this->createObjectEntityMock(register: 99, schema: 99);

		// Fast-path searchObjects returns nothing (since the catalog scope is 20/10).
		// The fallback then finds the foreign object via findObjectLocation.
		$callCount = 0;
		$mockObjService->method('searchObjects')
			->willReturnCallback(function () use (&$callCount, $foreignObject) {
				$callCount++;
				// Fast path empty; fallback returns the foreign-scope object.
				return ($callCount === 1 ? [] : [$foreignObject]);
			});

		// Stub findObjectLocation to claim the object is in the catalog's scope so we
		// exercise the post-lookup membership check (not the upstream constraint).
		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $d) => $d);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);
		$this->queryService->method('findObjectLocation')
			->willReturn(['register' => 20, 'schema' => 10]);
		$this->controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->show('catalog-a', 'foreign-uuid');

		$this->assertEquals(404, $response->getStatus());
	}

	// =======================================================================
	// #734 — findObjectLocation must NOT be called platform-wide on show()
	// =======================================================================

	/**
	 * Security (#734): findObjectLocation must be invoked WITH catalog-scope
	 * constraints, never as an unbounded platform-wide lookup.
	 */
	public function testShowCallsFindObjectLocationWithCatalogScope(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Catalog',
				'schemas' => [11, 12],
				'registers' => [21],
			]);

		$mockObjService->method('searchObjects')->willReturn([]);

		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $d) => $d);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);

		// The controller MUST call findObjectLocation with the catalog's scope
		// (allowedRegisters + allowedSchemas), never with just $uuid alone.
		$this->queryService->expects($this->atLeastOnce())
			->method('findObjectLocation')
			->with(
				$this->equalTo('missing-id'),
				$this->equalTo([21]),
				$this->equalTo([11, 12])
			)
			->willReturn(null);

		$this->controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->show('any-slug', 'missing-id');

		// Object not found — 404. The point is the call-shape assertion above.
		$this->assertEquals(404, $response->getStatus());
	}

	/**
	 * Security (#734): show() must NOT invoke findObjectLocation at all when the
	 * catalog has no configured registers/schemas — an unscoped catalog cannot be
	 * used as a platform-wide namespace.
	 */
	public function testShowSkipsFindObjectLocationForUnscopedCatalog(): void {
		$mockObjService = $this->mockObjectService();

		$this->catalogiService->method('getCatalogBySlug')
			->willReturn([
				'title' => 'Empty',
				'schemas' => [],
				'registers' => [],
			]);

		$mockObjService->method('searchObjects')->willReturn([]);

		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$pruner = $this->createMock(\OCA\OpenCatalogi\Service\EmptyValuePruner::class);
		$this->queryService->method('getEmptyValuePruner')->willReturn($pruner);
		$pruner->method('stripEmptyValues')
			->willReturnCallback(fn (array $d) => $d);
		$this->queryService->method('resolveSchemaAndRegisterObjects')
			->willReturn(['schemas' => [], 'registers' => []]);

		// findObjectLocation MUST NOT be called for an unscoped catalog.
		$this->queryService->expects($this->never())
			->method('findObjectLocation');

		$this->controller = $this->newControllerWithQueryService();

		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$response = $this->controller->show('unscoped-catalog', 'any-uuid');

		$this->assertEquals(404, $response->getStatus());
	}

	// =======================================================================
	// #735 — CORS Origin allowlist + generic error responses
	// =======================================================================

	/**
	 * Security (#735): when the allowlist is configured (non-'*'), an attacker-
	 * controlled Origin must NOT be reflected back in Access-Control-Allow-Origin.
	 */
	public function testIndexDoesNotReflectArbitraryOriginWhenAllowlistConfigured(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')
			->willReturnCallback(function (string $app, string $key, string $default = '') {
				return match ($key) {
					'cors_allowed_origins' => 'https://trusted.example',
					default => $default,
				};
			});
		$this->controller = $this->newControllerWithQueryService();

		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'T', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('buildSearchQuery')->willReturn([]);
		$mockObjService->method('searchObjectsPaginated')
			->willReturn(['results' => [], 'total' => 0]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getHeader')
			->with('Origin')
			->willReturn('https://evil.attacker.test');
		$this->request->server = ['HTTP_ORIGIN' => 'https://evil.attacker.test'];

		$response = $this->controller->index('test');

		$this->assertSame(
			'https://trusted.example',
			$response->getHeaders()['Access-Control-Allow-Origin']
		);
	}

	/**
	 * Security (#735): a public 500 response must NOT leak the raw exception message.
	 */
	public function testShowReturns500WithoutLeakingExceptionMessage(): void {
		$secretMessage = 'PDOException: SQLSTATE[42S22] internal_table.column at /var/www/secret.php:99';

		$this->catalogiService->method('getCatalogBySlug')
			->willThrowException(new \Exception($secretMessage));

		$response = $this->controller->show('test-catalog', 'pub-123');

		$this->assertSame(500, $response->getStatus());
		$body = json_encode($response->getData());
		$this->assertStringNotContainsString($secretMessage, (string)$body);
		$this->assertStringNotContainsString('PDOException', (string)$body);
		$this->assertStringNotContainsString('/var/www', (string)$body);
	}

	/**
	 * Security (#735): a public 500 on index() must NOT leak the raw exception message.
	 */
	public function testIndexReturns500WithoutLeakingExceptionMessage(): void {
		$secretMessage = 'PDOException: internal-server-hostname:1234 leaked';

		$this->catalogiService->method('getCatalogBySlug')
			->willThrowException(new \Exception($secretMessage));

		$response = $this->controller->index('test-catalog');

		$this->assertSame(500, $response->getStatus());
		$body = json_encode($response->getData());
		$this->assertStringNotContainsString($secretMessage, (string)$body);
		$this->assertStringNotContainsString('internal-server-hostname', (string)$body);
	}
	/**
	 * An ObjectService double plus a session and a config the cache headers read.
	 *
	 * @param boolean $signedIn Whether the caller is signed in.
	 *
	 * @return MockObject The ObjectService double.
	 */
	private function mockObjectServiceForCaller(bool $signedIn): MockObject {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('isLoggedIn')->willReturn($signedIn);
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueString')->willReturnArgument(2);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				\OCP\IUserSession::class => $session,
				\OCP\IAppConfig::class => $config,
				default => $mockObjService,
			}
		);

		return $mockObjService;
	}

	/**
	 * The attachments of a publication, as a given caller.
	 *
	 * @param boolean $signedIn Whether the caller is signed in.
	 *
	 * @return JSONResponse The answer.
	 */
	private function attachmentsAs(bool $signedIn): JSONResponse {
		$mockObjService = $this->mockObjectServiceForCaller(signedIn: $signedIn);
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('find')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));
		$this->publicationService->method('attachments')
			->willReturn(new JSONResponse(['results' => [['name' => 'file.pdf']]], 200));

		return $this->controller->attachments('test-catalog', 'pub-123');
	}

	/**
	 * REQ-PDP-002: the catalogue attachment list is described through the catalogue it was read through.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-document-has-a-stable-id-and-its-own-metadata-req-pdp-002
	 */
	public function testTheCatalogueAttachmentListIsDescribed(): void {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$listed = new JSONResponse(['results' => [['id' => 42]]], 200);
		$documents = $this->createMock(\OCA\OpenCatalogi\Contract\PublicDocumentsInterface::class);
		$documents->expects($this->once())->method('describe')
			->with($listed, 'test-catalog', 'pub-123')
			->willReturn(new JSONResponse(['results' => [['id' => 42, 'documentId' => '42']]], 200));
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				\OCA\OpenCatalogi\Contract\PublicDocumentsInterface::class => $documents,
				default => $mockObjService,
			}
		);
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('find')
			->willReturn($this->createMock(\OCA\OpenRegister\Db\ObjectEntity::class));
		$this->publicationService->method('attachments')->willReturn($listed);

		$response = $this->controller->attachments('test-catalog', 'pub-123');

		$this->assertSame('42', $response->getData()['results'][0]['documentId']);
	}//end testTheCatalogueAttachmentListIsDescribed()

	/**
	 * An anonymous attachments answer may be cached publicly (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	public function testAnAnonymousAttachmentsAnswerIsPubliclyCacheable(): void {
		$headers = $this->attachmentsAs(signedIn: false)->getHeaders();

		$this->assertSame('public, max-age=60, must-revalidate', $headers['Cache-Control']);
		$this->assertArrayHasKey('ETag', $headers);
	}

	/**
	 * A signed-in attachments answer stays private (REQ-PAC-002).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-answers-to-a-signed-in-user-stay-private-req-pac-002
	 */
	public function testASignedInAttachmentsAnswerStaysPrivate(): void {
		$headers = $this->attachmentsAs(signedIn: true)->getHeaders();

		$this->assertSame('private, no-store', $headers['Cache-Control']);
		$this->assertArrayNotHasKey('ETag', $headers);
	}

	/**
	 * A publication detail read, as a given caller and with a given Accept and If-None-Match header.
	 *
	 * @param boolean $signedIn Whether the caller is signed in.
	 * @param string $accept The Accept header of the request.
	 * @param string $ifNoneMatch The If-None-Match header of the request.
	 *
	 * @return JSONResponse The answer.
	 */
	private function showAs(bool $signedIn, string $accept, string $ifNoneMatch = '', array $rendered = self::SHOWN_PUBLICATION): JSONResponse {
		$mockObjService = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$schemaOrg = $this->createMock(\OCA\OpenCatalogi\Service\SchemaOrgService::class);
		$schemaOrg->method('buildPublicationNode')->willReturn(self::SHOWN_NODE);
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('isLoggedIn')->willReturn($signedIn);
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueString')->willReturnArgument(2);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				\OCP\IUserSession::class => $session,
				\OCP\IAppConfig::class => $config,
				\OCA\OpenCatalogi\Contract\SchemaOrgServiceInterface::class => $schemaOrg,
				default => $mockObjService,
			}
		);
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('searchObjects')->willReturn([$this->createObjectEntityMock()]);
		$mockObjService->method('renderEntity')->willReturn($rendered);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => match ($name) {
				'Accept' => $accept,
				'If-None-Match' => $ifNoneMatch,
				default => '',
			}
		);
		$this->request->server = [];

		return $this->controller->show('test-catalog', 'pub-123');
	}

	/**
	 * show() answers JSON or JSON-LD on one URL, so both variants vary on Accept (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	public function testAnAnonymousShowAnswerVariesOnAcceptForJson(): void {
		$response = $this->showAs(signedIn: false, accept: 'application/json');
		$headers = $response->getHeaders();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('public, max-age=60, must-revalidate', $headers['Cache-Control']);
		$this->assertStringContainsString('Accept', $headers['Vary']);
		$this->assertArrayNotHasKey('@type', (array)$response->getData());
	}

	/**
	 * The schema.org JSON-LD variant of show() carries the same Vary (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	public function testAnAnonymousShowAnswerVariesOnAcceptForJsonLd(): void {
		$response = $this->showAs(signedIn: false, accept: 'application/ld+json');
		$headers = $response->getHeaders();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('Dataset', ((array)$response->getData())['@type']);
		$this->assertSame('public, max-age=60, must-revalidate', $headers['Cache-Control']);
		$this->assertStringContainsString('Accept', $headers['Vary']);
	}

	/**
	 * A signed-in detail read stays private in both variants, and a matching
	 * If-None-Match gets the full answer, not a 304 (REQ-PAC-002).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-answers-to-a-signed-in-user-stay-private-req-pac-002
	 */
	public function testASignedInShowAnswerStaysPrivateForJson(): void {
		$response = $this->showAs(
			signedIn: true,
			accept: 'application/json',
			ifNoneMatch: self::weakEtagOf(data: self::SHOWN_PUBLICATION + ['relations' => []])
		);
		$headers = $response->getHeaders();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('private, no-store', $headers['Cache-Control']);
		$this->assertArrayNotHasKey('ETag', $headers);
	}

	/**
	 * The schema.org JSON-LD variant of a signed-in detail read stays private too (REQ-PAC-002).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-answers-to-a-signed-in-user-stay-private-req-pac-002
	 */
	public function testASignedInShowAnswerStaysPrivateForJsonLd(): void {
		$response = $this->showAs(
			signedIn: true,
			accept: 'application/ld+json',
			ifNoneMatch: self::weakEtagOf(data: self::SHOWN_NODE)
		);
		$headers = $response->getHeaders();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('Dataset', ((array)$response->getData())['@type']);
		$this->assertSame('private, no-store', $headers['Cache-Control']);
		$this->assertArrayNotHasKey('ETag', $headers);
	}

	/**
	 * An anonymous catalogue page may be cached, an unknown catalogue may not (REQ-PAC-001).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-anonymous-answers-of-the-public-api-may-be-cached-req-pac-001
	 */
	public function testAnAnonymousCataloguePageIsCacheableAndAnUnknownCatalogueIsNot(): void {
		$mockObjService = $this->mockObjectServiceForCaller(signedIn: false);
		$this->catalogiService->method('getCatalogBySlug')->willReturnCallback(
			static fn (string $slug) => ($slug === 'test-catalog' ? ['title' => 'Test', 'schemas' => [1], 'registers' => [1]] : null)
		);
		$this->queryService->method('applyCatalogReadRuleGuard')->willReturnArgument(0);
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$this->queryService->method('resolveSchemaAndRegisterObjects')->willReturn(['schemas' => [], 'registers' => []]);
		$mockObjService->method('searchObjectsPaginated')->willReturn(['results' => [['id' => 'pub-1']], 'total' => 1]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$page = $this->controller->index('test-catalog');
		$this->assertSame(200, $page->getStatus());
		$this->assertSame('public, max-age=60, must-revalidate', $page->getHeaders()['Cache-Control']);

		$unknown = $this->controller->index('no-such-catalog');
		$this->assertSame(404, $unknown->getStatus());
		$this->assertArrayNotHasKey('ETag', $unknown->getHeaders());
		$this->assertStringNotContainsString('public', (string)($unknown->getHeaders()['Cache-Control'] ?? ''));
	}

	/**
	 * A catalogue page for a signed-in caller stays private (REQ-PAC-002).
	 *
	 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-answers-to-a-signed-in-user-stay-private-req-pac-002
	 */
	public function testASignedInCataloguePageStaysPrivate(): void {
		$mockObjService = $this->mockObjectServiceForCaller(signedIn: true);
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$this->queryService->method('applyCatalogReadRuleGuard')->willReturnArgument(0);
		$this->queryService->method('buildCatalogSearchQuery')->willReturn([]);
		$this->queryService->method('resolveSchemaAndRegisterObjects')->willReturn(['schemas' => [], 'registers' => []]);
		$mockObjService->method('searchObjectsPaginated')->willReturn(['results' => [['id' => 'pub-1']], 'total' => 1]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->server = [];

		$page = $this->controller->index('test-catalog');
		$headers = $page->getHeaders();

		$this->assertSame(200, $page->getStatus());
		$this->assertSame('private, no-store', $headers['Cache-Control']);
		$this->assertArrayNotHasKey('ETag', $headers);
	}

	/**
	 * The weak ETag the cache headers give an answer carrying these data.
	 *
	 * @param array $data The answer's data.
	 *
	 * @return string The weak tag.
	 */
	private static function weakEtagOf(array $data): string {
		return 'W/"' . sha1((string)json_encode($data)) . '"';
	}

	/**
	 * A revalidation that ends in a 304 is not a view (ANA-001).
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function testARevalidatedPublicationIsNotCountedAsAView(): void {
		$this->usageCounterService->expects($this->never())->method('increment');

		$response = $this->showAs(
			signedIn: false,
			accept: 'application/json',
			ifNoneMatch: self::weakEtagOf(data: self::SHOWN_PUBLICATION + ['relations' => []])
		);

		$this->assertSame(304, $response->getStatus());
	}

	/**
	 * A revalidation of the schema.org JSON-LD variant that ends in a 304 is not a view either (ANA-001).
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function testARevalidatedJsonLdPublicationIsNotCountedAsAView(): void {
		$this->usageCounterService->expects($this->never())->method('increment');

		$response = $this->showAs(
			signedIn: false,
			accept: 'application/ld+json',
			ifNoneMatch: self::weakEtagOf(data: self::SHOWN_NODE)
		);

		$this->assertSame(304, $response->getStatus());
	}

	/**
	 * A detail read that is answered in full still counts as one view (ANA-001).
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function testAFullPublicationAnswerIsCountedAsOneView(): void {
		$this->usageCounterService->expects($this->once())->method('increment');

		$response = $this->showAs(signedIn: false, accept: 'application/json');

		$this->assertSame(200, $response->getStatus());
	}

	/**
	 * The list read hands the visitor's language to OpenRegister before it
	 * searches, and the answer carries the language headers OpenRegister
	 * reports (publication-translations REQ-PTR-002).
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testIndexPassesTheVisitorsLanguageAndAnswersInIt(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'T', 'schemas' => [1], 'registers' => [1]]);
		$this->request->method('getParams')->willReturn(['_lang' => 'en']);
		$this->request->server = ['HTTP_ACCEPT_LANGUAGE' => 'de, en;q=0.5'];

		$order = [];
		$visitorLanguage = $this->createMock(\OCA\OpenCatalogi\Service\VisitorLanguage::class);
		$this->queryService->method('getVisitorLanguage')->willReturn($visitorLanguage);
		$visitorLanguage->expects($this->once())
			->method('applyVisitorLanguage')
			->with(['_lang' => 'en'], 'de, en;q=0.5')
			->willReturnCallback(function () use (&$order): string {
				$order[] = 'language';
				return 'en';
			});
		$mockObjService->method('searchObjectsPaginated')
			->willReturnCallback(function () use (&$order): array {
				$order[] = 'search';
				return ['results' => [], 'total' => 0];
			});
		$visitorLanguage->method('languageHeaders')->willReturn(
			['Content-Language' => 'en', 'X-Source-Language' => 'nl', 'X-Content-Language-Fallback' => 'true']
		);

		$response = $this->controller->index('test');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['language', 'search'], $order);
		$headers = $response->getHeaders();
		$this->assertSame('en', $headers['Content-Language']);
		$this->assertSame('nl', $headers['X-Source-Language']);
		$this->assertSame('true', $headers['X-Content-Language-Fallback']);
	}

	/**
	 * Fragments that would betray internals in a public error body.
	 *
	 * @return array<int, string>
	 */
	private function internalFragments(): array {
		return ['SELECT', 'oc_openregister', 'Stack trace', '#0 ', '.php', '/lib/'];
	}

	/**
	 * Assert a public 404 body names the problem and carries no internal detail.
	 *
	 * @param JSONResponse $response The answer.
	 *
	 * @return void
	 */
	private function assertCleanNotFound(JSONResponse $response): void {
		$this->assertSame(404, $response->getStatus());
		$data = $response->getData();
		$this->assertArrayHasKey('message', $data);
		$this->assertNotSame('', $data['message']);
		$body = json_encode($data);
		foreach ($this->internalFragments() as $fragment) {
			$this->assertStringNotContainsString($fragment, $body);
		}
	}

	/**
	 * An unknown catalogue slug answers 404 with a message and nothing internal (REQ-PUB-011).
	 *
	 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-9
	 *
	 * @return void
	 */
	public function testUnknownCatalogSlugAnswersACleanNotFound(): void {
		$this->catalogiService->method('getCatalogBySlug')->willReturn(null);

		$response = $this->controller->show('no-such-catalog', 'pub-1');

		$this->assertCleanNotFound($response);
		$this->assertSame('Catalog not found', $response->getData()['error']);
		$this->assertSame('no-such-catalog', $response->getData()['catalogSlug']);
	}

	/**
	 * The attachments of an unknown UUID answer the same 404 body as the
	 * publication itself, without the exception's class.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 *
	 * @return void
	 */
	public function testTheAttachmentsOfAnUnknownUuidAnswerTheSameNotFound(): void {
		$this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$this->queryService = $this->newQueryServiceDouble();
		$this->queryService->method('findObjectInCatalog')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$this->request->method('getParams')->willReturn([]);

		$response = $this->newControllerWithQueryService()->attachments(catalogSlug: 'test-catalog', id: 'pub-404');

		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertSame(expected: ['error', 'message', 'id', 'catalogSlug'], actual: array_keys($response->getData()));
		$this->assertSame(expected: 'pub-404', actual: $response->getData()['id']);
	}

	/**
	 * An unknown UUID answers 404 with a message, and the storage error text it came from stays out (REQ-PUB-011).
	 *
	 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-9
	 *
	 * @return void
	 */
	public function testUnknownUuidAnswersACleanNotFound(): void {
		$mockObjService = $this->mockObjectService();
		$this->catalogiService->method('getCatalogBySlug')
			->willReturn(['title' => 'Test', 'schemas' => [1], 'registers' => [1]]);
		$mockObjService->method('searchObjects')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('SELECT * FROM oc_openregister_table_1_1 WHERE _uuid = ?'));
		$this->request->method('getParams')->willReturn([]);

		$response = $this->controller->show('test-catalog', '0b6f3a3c-0000-4000-8000-000000000001');

		$this->assertCleanNotFound($response);
		$this->assertSame('Publication not found', $response->getData()['error']);
		$this->assertSame('0b6f3a3c-0000-4000-8000-000000000001', $response->getData()['id']);
	}

	/**
	 * A failing read answers a generic 500: the exception text goes to the log, not the body.
	 *
	 * @spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-9
	 *
	 * @return void
	 */
	public function testAFailedReadKeepsTheExceptionOutOfTheBody(): void {
		$this->catalogiService->method('getCatalogBySlug')
			->willThrowException(new \RuntimeException('SELECT * FROM oc_openregister_table_1_1 failed in /lib/Db/Mapper.php'));
		$this->logger->expects($this->once())->method('error');

		$response = $this->controller->show('test-catalog', 'pub-1');

		$this->assertSame(500, $response->getStatus());
		$body = json_encode($response->getData());
		foreach ($this->internalFragments() as $fragment) {
			$this->assertStringNotContainsString($fragment, $body);
		}
	}
	/**
	 * A miss with a feed consumer key goes to the trusted read, and its answer is private (REQ-PSR-003).
	 *
	 * @return void
	 */
	public function testAMissWithAConsumerKeyIsServedByTheTrustedReadAndNotCached(): void {
		$objects = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objects->method('searchObjects')->willReturn([]);
		$objects->method('renderEntity')->willReturn(['id' => 'pub-9', 'title' => 'Wijkplan Noord']);
		$trusted = $this->createObjectEntityMock();
		$trusted->setUuid('pub-9');

		$signedIn = $this->createMock(\OCA\OpenCatalogi\Service\Publication\SignedInReadService::class);
		$signedIn->expects($this->once())->method('read')
			->with('cat-1', [1], [1], 'pub-9', 'oc_c1.k1.secret', 'high')
			->willReturn($trusted);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id): object => match ($id) {
				'OCA\OpenRegister\Service\ObjectService' => $objects,
				\OCA\OpenCatalogi\Service\Publication\SignedInReadService::class => $signedIn,
			}
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'title' => 'Wijk', 'schemas' => [1], 'registers' => [1]]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ['Authorization' => 'Bearer oc_c1.k1.secret', 'X-Reader-Assurance' => 'high'][$name] ?? ''
		);
		$this->request->server = [];

		$response = $this->controller->show('wijk', 'pub-9');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
		$this->assertSame('Wijkplan Noord', $response->getData()['title']);
	}

	/**
	 * A miss without a consumer key never reaches the trusted read and answers 404.
	 *
	 * @return void
	 */
	public function testAMissWithoutAConsumerKeyAnswers404WithoutTheTrustedRead(): void {
		$objects = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objects->method('searchObjects')->willReturn([]);
		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$asked = [];
		$this->container->method('get')->willReturnCallback(
			static function (string $id) use ($objects, &$asked): object {
				$asked[] = $id;
				return $objects;
			}
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'title' => 'Wijk', 'schemas' => [1], 'registers' => [1]]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ['Authorization' => 'Bearer nc-app-token', 'X-Reader-Assurance' => 'high'][$name] ?? ''
		);
		$this->request->server = [];

		$this->assertSame(404, $this->controller->show('wijk', 'pub-9')->getStatus());
		$this->assertNotContains(\OCA\OpenCatalogi\Service\Publication\SignedInReadService::class, $asked);
	}

	/**
	 * REQ-PRS-003: the public detail answer carries only the public source identifiers.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function testAPrivateIdentifierIsNotReturnedOnThePublicDetail(): void {
		$response = $this->showAs(
			signedIn: false,
			accept: 'application/json',
			rendered: self::SHOWN_PUBLICATION + ['sourceIdentifiers' => [
				['system' => 'decos', 'identifier' => 'Z-2026-0412', 'public' => false],
				['system' => 'raad', 'identifier' => 'RB-2026-17', 'public' => true],
			]]
		);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([['system' => 'raad', 'identifier' => 'RB-2026-17', 'public' => true]], $response->getData()['sourceIdentifiers']);
		$this->assertSame([], $response->getData()['relations']);
	}

	/**
	 * REQ-PRS-003: a row of the public catalogue list keeps only its public source identifiers.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function testACatalogueListRowCarriesOnlyItsPublicSourceIdentifiers(): void {
		$method = new \ReflectionMethod(PublicationsController::class, 'withoutEmptyItemValues');

		$row = $method->invoke($this->controller, [
			'id' => 'p1',
			'sourceIdentifiers' => [
				['system' => 'decos', 'identifier' => 'Z-2026-0412', 'public' => false],
				['system' => 'raad', 'identifier' => 'RB-2026-17', 'public' => true],
			],
		]);

		$this->assertSame([['system' => 'raad', 'identifier' => 'RB-2026-17', 'public' => true]], $row['sourceIdentifiers']);
	}


	/**
	 * A usage counter that throws is logged and swallowed; the public read is unaffected.
	 *
	 * @return void
	 */
	public function testABrokenUsageCounterIsLoggedAndSwallowed(): void {
		$this->request->method('getMethod')->willReturn('GET');
		$this->request->method('getHeader')->willReturn('curl/8');
		$this->usageCounterService->expects($this->once())->method('increment')
			->willThrowException(new \RuntimeException('counter table locked'));
		$this->logger->expects($this->once())->method('warning')
			->with('[PublicationsController] usage count failed (swallowed)', ['error' => 'counter table locked']);

		$method = new \ReflectionMethod(PublicationsController::class, 'countReach');
		$this->assertNull($method->invoke($this->controller, new \OCA\OpenCatalogi\Contract\PublicationUsage(publicationId: 'pub-1', kind: 'view')));
	}

	/**
	 * A missing id list normalises to an empty list.
	 *
	 * @return void
	 */
	public function testANullIdListNormalisesToEmpty(): void {
		$method = new \ReflectionMethod(PublicationsController::class, 'normaliseIdList');

		$this->assertSame([], $method->invoke($this->controller, null));
	}

	/**
	 * An id list keeps its numeric entries as integers, from an array or a JSON string; anything else reads as empty.
	 *
	 * @return void
	 */
	public function testAnIdListKeepsItsNumericEntries(): void {
		$method = new \ReflectionMethod(PublicationsController::class, 'normaliseIdList');

		$this->assertSame([5, 6, 7], $method->invoke($this->controller, ['a' => '5', 'b' => 'x', 'c' => 6, 'd' => 7.9, 'e' => null]));
		$this->assertSame([1, 2, 3], $method->invoke($this->controller, '[1, "2", "x", 3.7]'));
		$this->assertSame([], $method->invoke($this->controller, 'not json'));
		$this->assertSame([], $method->invoke($this->controller, '"5"'));
	}

	/**
	 * The public extend list keeps trimmed `@self.` entries, reads `_files` as `@self.files`, drops duplicates and caps at five.
	 *
	 * @return void
	 */
	public function testThePublicExtendListIsFilteredAndCapped(): void {
		$method = new \ReflectionMethod(PublicationsController::class, 'sanitizePublicExtend');

		$this->assertSame(
			['@self.files', '@self.a'],
			$method->invoke($this->controller, [' _files ', 5, '', 'other', '@self.a', '@self.files', null, '@self'])
		);
		$this->assertSame(
			['@self.1', '@self.2', '@self.3', '@self.4', '@self.5'],
			$method->invoke($this->controller, ['@self.1', '@self.2', '@self.3', '@self.4', '@self.5', '@self.6'])
		);

	}//end testThePublicExtendListIsFilteredAndCapped()

	/**
	 * A catalogue without registers or schemas contains no object.
	 *
	 * @return void
	 */
	public function testAnObjectIsOutsideACatalogueWithoutRegistersOrSchemas(): void {
		$method = new \ReflectionMethod(PublicationsController::class, 'objectMatchesCatalogScope');
		$object = $this->createObjectEntityMock();

		$this->assertFalse($method->invoke($this->controller, $object, (object)['registers' => [], 'schemas' => [1]]));
		$this->assertFalse($method->invoke($this->controller, $object, (object)['registers' => [1], 'schemas' => []]));
	}

	/**
	 * A view listing that throws is logged at debug level and the tables come back unchanged.
	 *
	 * @return void
	 */
	public function testAFailingViewListingKeepsTheTables(): void {
		$tables = $this->createMock(\OCA\OpenCatalogi\Contract\PublishedTableServiceInterface::class);
		$views = $this->createMock(\OCA\OpenCatalogi\Contract\DatasetViewServiceInterface::class);
		$views->method('withViews')->willThrowException(new \RuntimeException('views down'));
		$this->logger->expects($this->once())->method('debug')
			->with('[PublicationsController::show] Could not list the dataset views', ['id' => 'pub-1', 'error' => 'views down']);

		$controller = $this->controllerWithTables($tables, $views);
		$method = new \ReflectionMethod(PublicationsController::class, 'withViews');
		$given = [['id' => 't1']];

		$this->assertSame($given, $method->invoke($controller, $given, ['publicationId' => 'pub-1']));
	}

	/**
	 * A relation root that does not exist is not readable.
	 *
	 * @return void
	 */
	public function testAMissingRelationRootIsNotReadable(): void {
		$objects = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objects->expects($this->once())->method('find')->with(id: 'gone')->willReturn(null);
		$method = new \ReflectionMethod(PublicationsController::class, 'isReadableRoot');

		$this->assertFalse($method->invoke($this->controller, $objects, 'gone'));
	}

	/**
	 * Relation rows that are entities are serialised; rows that are neither entity nor array pass through.
	 *
	 * @return void
	 */
	public function testRelationRowsAreSerialisedOrPassedThrough(): void {
		$entity = new class {
			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'p1', 'sourceIdentifiers' => [
					['system' => 'decos', 'identifier' => 'Z-1', 'public' => false],
					['system' => 'raad', 'identifier' => 'RB-1', 'public' => true],
				]];
			}
		};
		$method = new \ReflectionMethod(PublicationsController::class, 'relationsAnswer');

		$response = $method->invoke($this->controller, ['results' => [$entity, 'scalar-row']]);

		$this->assertSame(200, $response->getStatus());
		$rows = $response->getData()['results'];
		$this->assertSame([['system' => 'raad', 'identifier' => 'RB-1', 'public' => true]], $rows[0]['sourceIdentifiers']);
		$this->assertSame('scalar-row', $rows[1]);
	}

	/**
	 * A miss with a consumer key the trusted read refuses answers the plain 404 (REQ-PSR-003).
	 *
	 * @return void
	 */
	public function testAMissWithARefusedConsumerKeyAnswers404(): void {
		$objects = $this->createMock(\OCA\OpenRegister\Service\ObjectService::class);
		$objects->method('searchObjects')->willReturn([]);
		$signedIn = $this->createMock(\OCA\OpenCatalogi\Service\Publication\SignedInReadService::class);
		$signedIn->expects($this->once())->method('read')->willReturn(null);

		$this->appManager->method('getInstalledApps')->willReturn(['openregister']);
		$this->container->method('get')->willReturnCallback(
			static fn (string $id): object => match ($id) {
				'OCA\OpenRegister\Service\ObjectService' => $objects,
				\OCA\OpenCatalogi\Service\Publication\SignedInReadService::class => $signedIn,
			}
		);
		$this->catalogiService->method('getCatalogBySlug')->willReturn(['id' => 'cat-1', 'title' => 'Wijk', 'schemas' => [1], 'registers' => [1]]);
		$this->request->method('getParams')->willReturn([]);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ['Authorization' => 'Bearer oc_c1.k1.wrong', 'X-Reader-Assurance' => 'low'][$name] ?? ''
		);
		$this->request->server = [];

		$response = $this->controller->show('wijk', 'pub-9');

		$this->assertSame(404, $response->getStatus());
		$this->assertNotSame('private, no-store', $response->getHeaders()['Cache-Control'] ?? null);
	}
}
