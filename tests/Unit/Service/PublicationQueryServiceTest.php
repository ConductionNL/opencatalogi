<?php

/**
 * Unit tests for PublicationQueryService.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Covers the WOO-536 Fase-5 refactor of `assemblePublicSearchResults`
 * (catalog-derived scope, dynamic schema discriminator, N4a
 * document-transitive visibility), the M2 fast-path added 2026-08-31
 * that resolves document→publication via the document's OWN
 * `_relations` (bug 1 fix), the pure helpers
 * (`isCatalogPubliclyAvailable`, `stripEmptyValues`),
 * and `findObjectLocation` (the constrained object-location query).
 *
 * The service is thin over OpenRegister — most branches boil down to
 * "did the right query reach the right OR method with `_rbac: true`
 * and `_multitenancy: false`?". These tests mock the container and the
 * OR ObjectService surface via a stub; the SQL/RBAC pathway is out of
 * scope. The integration smoke script covers the wire-level behaviour
 * end-to-end.
 *
 * WOO-551: the `_rbacAsPublic` uniform-visibility primitive from
 * openregister PR #2855 has been removed on OR main
 * (commit `31687c6f3`). The fake surface below no longer accepts the
 * parameter; the "forwards Q1 Option B toggle" assertion has been
 * downgraded to just `_rbac` + `_multitenancy` forwarding. The
 * semantic drift on SCH-PFTS-001 is documented in
 * `PublicationQueryService::assemblePublicSearchResults()`.
 *
 * @spec openspec/specs/search/spec.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\AppliedFilters;
use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;

/**
 * Fake OpenRegister ObjectService double for `assemblePublicSearchResults`
 * tests. Captures the query and RBAC flags passed to
 * `searchObjectsPaginated` so scope-enforcement can be asserted. Serves
 * multiple queued response sets to cover per-request candidate +
 * document-refinement calls.
 *
 * WOO-551: signatures mirror the current OR API after commit `31687c6f3`
 * removed the `_rbacAsPublic` primitive — see the file docblock.
 */
/**
 * An OpenRegister WITHOUT `runAsAnonymous()` — the API before WOO-578. The
 * service must keep working against it (WOO-551 lesson) and say so in the log.
 */
class FakeLegacySearchObjectService {

	/**
	 * Anonymous-scope nesting depth, maintained by the subclass that implements
	 * `runAsAnonymous()`. Stays zero on this legacy fake, which has no such method.
	 */
	public int $scopeDepth = 0;

	/**
	 * Every read that ran with `scopeDepth === 0`. This is the real WOO-578
	 * assertion: counting scopes proves a method was called, this proves each
	 * READ was inside one. An unwrapped callsite lands here by name.
	 */
	public array $readsOutsideScope = [];

	/** @var array<int, array<string, mixed>> Captured (query, flags) per invocation. */
	public array $capturedCalls = [];

	/** @var array<int, array{results: array, total: int, facets: array, facetable: array}> Queued response payloads. */
	public array $queuedResponses = [];

	/** @var int Cursor into $queuedResponses. */
	private int $callCursor = 0;

	public function buildSearchQuery(array $requestParams): array {
		// Passes request params through unchanged so scope-override tests can
		// prove `assemblePublicSearchResults` strips scope-widening keys.
		return $requestParams;
	}

	public function searchObjectsPaginated(
		array $query,
		bool $_rbac = true,
		bool $_multitenancy = true,
	): array {
		if ($this->scopeDepth === 0) {
			$this->readsOutsideScope[] = 'searchObjectsPaginated';
		}

		$this->capturedCalls[] = [
			'query' => $query,
			'_rbac' => $_rbac,
			'_multitenancy' => $_multitenancy,
		];

		$response = $this->queuedResponses[$this->callCursor] ?? ['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []];
		$this->callCursor++;
		return $response;
	}

	/**
	 * Emulate the `find()` shape used by the UUID fast-path. Configure a
	 * fixed mapping id => row-array before use.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $findResponses = [];

	public function find(
		string $id,
		?ObjectFindOptions $options = null,
		bool $_rbac = true,
		bool $_multitenancy = true
	): ?array {
		$_extend = $options?->extend ?? [];
		$files = $options?->files ?? false;
		$register = $options?->register;
		$schema = $options?->schema;
		if ($this->scopeDepth === 0) {
			$this->readsOutsideScope[] = 'find';
		}

		return $this->findResponses[$id] ?? null;
	}
}

/**
 * Fake OC CatalogiService double so `resolveCatalogScope` can enumerate
 * a canned catalog set without touching the DB.
 */
/**
 * An OpenRegister WITH `runAsAnonymous()` (WOO-578): counts how often the
 * service asked for an anonymous evaluation and runs the read inside it.
 */
class FakeSearchObjectService extends FakeLegacySearchObjectService {
	public int $anonymousScopes = 0;

	public function runAsAnonymous(callable $operation): mixed {
		$this->anonymousScopes++;
		$this->scopeDepth++;
		try {
			return $operation();
		} finally {
			$this->scopeDepth--;
		}
	}
}

class FakeCatalogiService {

	/** @var array<string, array<string, mixed>> Catalogs to return, keyed by slug. */
	public array $catalogsBySlug = [];

	public function getCatalogBySlug(string $slug): ?array {
		return ($this->catalogsBySlug[$slug] ?? null);
	}

	public function getObjectService(): FakeCatalogObjectService {
		$svc = new FakeCatalogObjectService();
		$svc->catalogs = array_values($this->catalogsBySlug);
		return $svc;
	}
}

class FakeCatalogObjectService {

	/** @var array<int, array<string, mixed>> */
	public array $catalogs = [];

	public function searchObjects(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
		return $this->catalogs;
	}

	public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
		return $this->catalogs;
	}
}

/**
 * Fake OR SchemaMapper double so the dynamic-schema-discriminator step
 * (Fase-5 Stap 3) can resolve slug from id.
 */
class FakeSchemaMapper {

	/** @var array<int, string> id => slug map. */
	public array $slugById = [];

	/**
	 * id => authorization block. Ids not listed get a non-empty public read rule so
	 * the WOO-574 read-rule guard keeps them in the anonymous scope by default.
	 *
	 * @var array<int, array|null>
	 */
	public array $authorizationById = [];

	public function find(int|string $id): object {
		$slug = ($this->slugById[(int)$id] ?? "schema-{$id}");
		$authorization = array_key_exists((int)$id, $this->authorizationById)
			? $this->authorizationById[(int)$id]
			: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]]]];
		return new class((int)$id, $slug, $authorization) {
			public function __construct(
				private int $id,
				private string $slug,
				private ?array $authorization,
			) {
			}
			public function getId(): int {
				return $this->id;
			}
			public function getSlug(): string {
				return $this->slug;
			}
			public function getTitle(): string {
				return ucfirst($this->slug);
			}
			public function getAuthorization(): ?array {
				return $this->authorization;
			}
		};
	}
}

/**
 * Unit tests for the WOO-536 Fase-5 refactor.
 */
class PublicationQueryServiceTest extends TestCase {

	private ContainerInterface|MockObject $container;
	private ObjectService|MockObject $objectService;
	private IAppConfig|MockObject $config;
	private LoggerInterface|MockObject $logger;
	private PublicationQueryService $service;

	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->service = new PublicationQueryService(
			container: $this->container,
			config: $this->config,
			logger: $this->logger,
		);
	}

	// -------------------------------------------------------------------------
	// Pure helpers — no container, no OR.
	// -------------------------------------------------------------------------

	public function testStripEmptyValuesDropsEmptyStringsNullsEmptyArrays(): void {
		$in = ['a' => 'x', 'b' => '', 'c' => null, 'd' => [], 'e' => 0];
		$this->assertSame(['a' => 'x', 'e' => 0], $this->service->getEmptyValuePruner()->stripEmptyValues($in));
	}

	public function testStripEmptyValuesRecursesIntoNestedArrays(): void {
		$in = ['outer' => ['keep' => 'x', 'drop' => '']];
		$this->assertSame(['outer' => ['keep' => 'x']], $this->service->getEmptyValuePruner()->stripEmptyValues($in));
	}

	/**
	 * REQ-SCF-002: a range bound that is neither a date nor a number is named.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	public function testMalformedRangeParameterNamesTheBadBound(): void {
		$this->assertSame(
			'meetingDate[gte]',
			\OCA\OpenCatalogi\Service\SearchRangeGuard::malformedParameter(['meetingDate' => ['gte' => 'tomorrow-ish', 'lte' => '2026-06-30']])
		);
		$this->assertSame(
			'meetingDate[lte]',
			\OCA\OpenCatalogi\Service\SearchRangeGuard::malformedParameter(['meetingDate' => ['gte' => '2026-04-01', 'lte' => '30-06-2026']])
		);
	}

	/**
	 * REQ-SCF-001/002: the council filters and a well-formed range pass.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	public function testWellFormedFiltersAndRangesPass(): void {
		$this->assertNull(\OCA\OpenCatalogi\Service\SearchRangeGuard::malformedParameter([
			'documentType' => 'minutes',
			'bodyName' => 'Gemeenteraad',
			'meetingDate' => ['gte' => '2026-04-01', 'lte' => '2026-06-30T23:59:59+02:00'],
			'count' => ['gt' => '3'],
			'_order' => ['updated' => 'desc'],
		]));
	}

	/**
	 * REQ-SCF-002: the scope strip keeps the three council filters.
	 *
	 * @spec openspec/specs/search/spec.md
	 */
	public function testTheScopeStripKeepsTheCouncilFilters(): void {
		$fake = $this->wireHappyPath();
		$this->service->assemblePublicSearchResults(
			queryParams: $this->withDefaultCatalog([
				'documentType' => 'minutes',
				'bodyName' => 'Gemeenteraad',
				'meetingDate' => ['gte' => '2026-04-01', 'lte' => '2026-06-30'],
			]),
			objectService: $fake
		);

		$query = $fake->capturedCalls[0]['query'];
		$this->assertSame('minutes', $query['documentType']);
		$this->assertSame('Gemeenteraad', $query['bodyName']);
		$this->assertSame(['gte' => '2026-04-01', 'lte' => '2026-06-30'], $query['meetingDate']);
	}

	public function testIsCatalogPubliclyAvailableAcceptsPublishedInPast(): void {
		$this->assertTrue($this->invokePrivate('isCatalogPubliclyAvailable', [['published' => '2020-01-01T00:00:00+00:00']]));
	}

	public function testIsCatalogPubliclyAvailableRejectsFuturePublished(): void {
		$future = (new \DateTimeImmutable('+1 year'))->format('c');
		$this->assertFalse($this->invokePrivate('isCatalogPubliclyAvailable', [['published' => $future]]));
	}

	public function testIsCatalogPubliclyAvailableRejectsMissingPublished(): void {
		$this->assertFalse($this->invokePrivate('isCatalogPubliclyAvailable', [[]]));
		$this->assertFalse($this->invokePrivate('isCatalogPubliclyAvailable', [['published' => null]]));
		$this->assertFalse($this->invokePrivate('isCatalogPubliclyAvailable', [['published' => '']]));
	}

	public function testIsCatalogPubliclyAvailableRejectsMalformedDate(): void {
		$this->assertFalse($this->invokePrivate('isCatalogPubliclyAvailable', [['published' => 'not-a-date']]));
	}

	// -------------------------------------------------------------------------
	// assemblePublicSearchResults — fail-closed empty scope path.
	// -------------------------------------------------------------------------

	public function testAssembleReturnsEmptyEnvelopeWhenScopeResolvesToNoSchemas(): void {
		// Container has no CatalogiService — resolveCatalogScope returns empty schemas.
		$this->container->method('get')->willThrowException(new \RuntimeException('no CatalogiService'));

		// Warning fires from either the CatalogiService-unavailable branch or the
		// outer fail-closed "empty envelope" branch. Both are acceptable observability
		// signals for the same downstream fact (scope resolves to nothing).
		$this->logger->expects($this->atLeastOnce())->method('warning');

		$fake = new FakeSearchObjectService();
		$result = $this->service->assemblePublicSearchResults(['_search' => 'anything'], $fake);

		$this->assertSame(['results' => [], 'total' => 0, 'facets' => ['resultType' => ['publication' => 0, 'document' => 0, 'subject' => 0]]], $result);
		$this->assertEmpty($fake->capturedCalls, 'searchObjectsPaginated MUST NOT run without a resolved scope.');
	}

	// -------------------------------------------------------------------------
	// assemblePublicSearchResults — happy path with mocked OR + catalog.
	// -------------------------------------------------------------------------

	/**
	 * SCH-PFTS-004: the endpoint MUST forward `_rbac: true` and
	 * `_multitenancy: false` to OR so schema-level RBAC and cross-tenant
	 * publication access work as intended.
	 *
	 * WOO-551 note: the pre-existing `_rbacAsPublic: true` forwarding was
	 * removed after OR commit `31687c6f3` deleted the primitive. See the
	 * Stap 1 comment in `PublicationQueryService::assemblePublicSearchResults()`
	 * for the semantic-drift context on Q1 Option B (admin/owner leak on
	 * this endpoint is now a documented follow-up).
	 */
	public function testAssembleForwardsRbacAndDisablesMultitenancyOnObjectService(): void {
		$fake = $this->wireHappyPath();
		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $fake);

		$this->assertNotEmpty($fake->capturedCalls, 'searchObjectsPaginated was not called');
		$first = $fake->capturedCalls[0];
		$this->assertTrue($first['_rbac'], '_rbac must be true');
		$this->assertFalse($first['_multitenancy'], 'multitenancy must be false on public endpoint');
		$this->assertArrayNotHasKey('_rbacAsPublic', $first, 'WOO-578: anonymity is a scope on OR, never a query key');
	}

	/**
	 * SCH-PFTS-001 / WOO-578: every OR read behind the public search runs inside
	 * OR's anonymous scope, so a signed-in administrator gets the same rows and
	 * the same `total` as an anonymous caller.
	 */
	public function testAssembleEvaluatesTheSearchAsAnAnonymousCaller(): void {
		$fake = $this->wireHappyPath();
		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $fake);
		$this->assertNotEmpty($fake->capturedCalls, 'searchObjectsPaginated was not called');
		$this->assertSame([], $fake->readsOutsideScope, 'every OR read must run inside runAsAnonymous()');
		$this->assertTrue($fake->capturedCalls[0]['_rbac'], '_rbac stays on: the public read rules ARE the filter');
	}

	/**
	 * A document row drives a further OR read (the relations refinement).
	 * Counting scopes cannot tell whether it ran inside one; `readsOutsideScope`
	 * can, and the row loop has to actually execute for it to be reached at all.
	 * Unwrap that callsite and this test names it.
	 */
	public function testEveryReadBehindADocumentRowAlsoRunsInsideTheScope(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-uuid-anon', 'schema' => 2, 'relations' => ['organization' => 'x']],
			'title' => 'A document',
		];
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
			// The per-document refinement: no publicly visible publication -> drop.
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $fake);

		$this->assertGreaterThan(1, count($fake->capturedCalls), 'the document row must drive a second OR read');
		$this->assertSame([], $fake->readsOutsideScope, 'the refinement read must run inside runAsAnonymous() too');
	}

	/**
	 * WOO-551 lesson: a hard dependency on an OR primitive took `/api/search`
	 * down with `Unknown named parameter`. Against an OpenRegister without
	 * `runAsAnonymous()` the search still answers — with the caller's session,
	 * and a warning that says so.
	 */
	public function testAssembleStillAnswersOnAnOpenRegisterWithoutTheAnonymousScope(): void {
		$legacy = new FakeLegacySearchObjectService();
		$legacy->queuedResponses = [['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []]];
		$this->wireHappyPath();
		// `error`, not `warning`: the contract is silently not being kept, and a
		// warning is routinely filtered on a busy public deployment.
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('runAsAnonymous'));
		$result = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $legacy);
		$this->assertNotEmpty($legacy->capturedCalls, 'the read must still reach OpenRegister');
		// And the tracker is not vacuously empty: on an OpenRegister WITHOUT the
		// scope the very same read is recorded as having run outside one. Without
		// this, `assertSame([], $fake->readsOutsideScope)` elsewhere would pass
		// even if the recording never fired.
		$this->assertSame(['searchObjectsPaginated'], $legacy->readsOutsideScope, 'the legacy path runs with the caller session, by design');
		$this->assertSame(0, $result['total']);
	}

	/**
	 * Q7 Interpretation A: client-supplied `_schema` / `_registers` / `fq` /
	 * `catalogSlug` / `_content` / OC-level `_catalog` / `_catalogi` MUST be
	 * stripped before the query reaches OR — a caller cannot widen scope
	 * past the resolved catalog boundary.
	 */
	public function testAssembleStripsClientScopeWideningParams(): void {
		$fake = $this->wireHappyPath();

		// Note: _catalog=default-catalog (present in fixture) is the OC-level scope
		// resolver; every other listed key MUST be stripped before reaching OR.
		$this->service->assemblePublicSearchResults([
			'_search' => 'x',
			'_schema' => 999,
			'_registers' => [999],
			'catalogSlug' => 'evil',
			'fq' => 'evil',
			'_content' => 'true',
			'_catalog' => 'default-catalog',
			'_catalogi' => ['a', 'b'],
		], $fake);

		$captured = $fake->capturedCalls[0]['query'];
		$this->assertArrayNotHasKey('_schema', $captured);
		$this->assertArrayNotHasKey('_registers', $captured);
		$this->assertArrayNotHasKey('catalogSlug', $captured);
		$this->assertArrayNotHasKey('fq', $captured);
		$this->assertArrayNotHasKey('_content', $captured);
		$this->assertArrayNotHasKey('_catalog', $captured);
		$this->assertArrayNotHasKey('_catalogi', $captured);
		// Scope-derived _schemas MUST be present, sourced from the catalog fixture.
		$this->assertArrayHasKey('_schemas', $captured);
		$this->assertContains(1, $captured['_schemas']);
	}

	/**
	 * The query OR's `buildSearchQuery()` makes of an anonymous
	 * `?schema=56&register=20&@self[owner]=alice&_register=99`: `schema` and
	 * `register` land in `@self`, where MagicMapper prefers them over `_schemas`.
	 *
	 * @return array<string, mixed>
	 */
	private function callerScopeOverride(): array {
		return [
			'@self' => ['schema' => 56, 'register' => 20, 'schemas' => [56], 'registers' => [20], 'owner' => 'alice'],
			'schema' => 56,
			'register' => 20,
			'_register' => 99,
			'_schemas' => [56],
		];
	}

	/**
	 * WOO-581 review f2: on `/api/search` a caller's `schema=` / `register=`
	 * reached OR as `@self.schema`, won the precedence chain over the guarded
	 * `_schemas` and read a schema without an `authorization` block — even one
	 * in no catalog. Every scope key goes; non-scope `@self` filters stay.
	 *
	 * @return void
	 */
	public function testAssembleStripsACallerSuppliedSchemaAndRegister(): void {
		$fake = $this->wireHappyPath();

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog($this->callerScopeOverride()), $fake);

		$captured = $fake->capturedCalls[0]['query'];
		$this->assertSame(['owner' => 'alice'], $captured['@self']);
		$this->assertArrayNotHasKey('schema', $captured);
		$this->assertArrayNotHasKey('register', $captured);
		$this->assertSame([1, 2], $captured['_schemas']);
		$this->assertSame(1, $captured['_register']);
	}//end testAssembleStripsACallerSuppliedSchemaAndRegister()

	/**
	 * WOO-581 review f2, `/api/{catalogSlug}`: the guarded catalog is the scope,
	 * whatever `schema=` / `register=` the caller sends.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryStripsACallerSuppliedSchemaAndRegister(): void {
		$fake = new FakeSearchObjectService();

		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => [28], 'registers' => [20]],
			queryParams: $this->callerScopeOverride(),
			objectService: $fake
		);

		$this->assertSame(['owner' => 'alice'], $query['@self']);
		$this->assertArrayNotHasKey('schema', $query);
		$this->assertArrayNotHasKey('register', $query);
		$this->assertSame([28], $query['_schemas']);
		$this->assertSame(28, $query['_schema']);
		$this->assertSame(20, $query['_register']);
	}//end testCatalogSearchQueryStripsACallerSuppliedSchemaAndRegister()

	/**
	 * REQ-CVS-002: the schemas saved on a catalogue decide what `GET /api/{catalogSlug}` lists.
	 * "Raadsstukken" holds agendas (31); adding decisions (32) lists both; taking agendas off lists only decisions.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-verify-scenarios/specs/catalogs/spec.md#requirement-an-administrator-chooses-the-kinds-of-publication-a-catalogue-holds-req-cvs-002
	 *
	 * @return void
	 */
	public function testTheCataloguesSavedSchemasDecideWhatItLists(): void {
		$listed = fn (array $schemas): array => $this->service->buildCatalogSearchQuery(
			catalog: ['slug' => 'raadsstukken', 'schemas' => $schemas, 'registers' => [20]],
			queryParams: [],
			objectService: new FakeSearchObjectService()
		)['_schemas'];

		$this->assertSame([31], $listed([31]));
		$this->assertSame([31, 32], $listed([31, 32]));
		$this->assertSame([32], $listed([32]));
	}//end testTheCataloguesSavedSchemasDecideWhatItLists()

	/**
	 * A scalar `@self` (`?@self=x`) is not a filter set; it goes rather than
	 * reaching OR, which would read `@self['schema']` off a string.
	 *
	 * @return void
	 */
	public function testStripCallerScopeDropsANonArraySelf(): void {
		$this->assertSame(['_limit' => 5], \OCA\OpenCatalogi\Service\CallerScope::strip(query: ['@self' => 'x', '_limit' => 5, '_schema' => 56]));
	}//end testStripCallerScopeDropsANonArraySelf()

	/**
	 * Catalog shapes for {@see testCatalogSearchQueryNeverEmitsAScalarSchemaWithoutAScalarRegister()}.
	 *
	 * @return array<string, array{0: array<int, int>|string, 1: bool}>
	 */
	public static function catalogRegisterShapes(): array {
		return [
			'one register' => [[20], true],
			'several registers' => [[20, 21], false],
			'no register' => [[], false],
			'JSON-string, several' => ['[20,21]', false],
		];
	}

	/**
	 * WOO-581 review round 2 (f1/f6): a scalar `_schema` without a scalar
	 * register takes neither OR's multi-schema route nor its single-schema one,
	 * and a caller's `_ids` then reaches the all-tables lookup. `_schema` is only
	 * set for ONE schema in ONE register; every other shape leaves the scope to
	 * `_schemas` (OR's multi-schema route resolves each schema's register).
	 *
	 * @dataProvider catalogRegisterShapes
	 *
	 * @param array<int, int>|string $registers The catalog's registers.
	 * @param bool $scalarSchema Whether `_schema` is expected.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryNeverEmitsAScalarSchemaWithoutAScalarRegister(array|string $registers, bool $scalarSchema): void {
		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => [28], 'registers' => $registers],
			queryParams: ['_ids' => ['uuid-x']],
			objectService: new FakeSearchObjectService()
		);

		$this->assertSame([28], $query['_schemas']);
		$this->assertSame($scalarSchema, array_key_exists('_schema', $query));
		if ($scalarSchema === true) {
			$this->assertSame(20, $query['_register']);
		}
	}//end testCatalogSearchQueryNeverEmitsAScalarSchemaWithoutAScalarRegister()

	/**
	 * The public catalog API (`/api/{catalogSlug}`) passes a caller's `_order` through untouched for a single-register catalog,
	 * metadata and schema-property keys alike, in the caller's priority order.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryKeepsTheOrderForASingleRegisterCatalog(): void {
		$order = ['@self.created' => 'DESC', 'title' => 'ASC'];

		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => [28], 'registers' => [20]],
			queryParams: ['_order' => $order],
			objectService: new FakeSearchObjectService()
		);

		$this->assertSame($order, $query['_order']);
		$this->assertSame(20, $query['_register']);
	}//end testCatalogSearchQueryKeepsTheOrderForASingleRegisterCatalog()

	/**
	 * A catalog holding the same id as string and int (`['19', 19]`) searches each schema
	 * once and keeps the single-register path, so its rows are not returned twice.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryDeduplicatesTheCatalogScope(): void {
		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => ['24', 24, 202], 'registers' => ['19', 19]],
			queryParams: ['_order' => ['@self.created' => 'desc']],
			objectService: new FakeSearchObjectService()
		);

		$this->assertSame([24, 202], $query['_schemas']);
		$this->assertSame(19, $query['_register']);
		$this->assertSame(['@self.created' => 'desc'], $query['_order']);
	}//end testCatalogSearchQueryDeduplicatesTheCatalogScope()

	/**
	 * The list route reads the catalog's ids the way the search route does: an id
	 * that is not a positive int drops out, and it never becomes register 0.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryDropsAReferenceThatIsNotAnId(): void {
		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => [24, 'publication'], 'registers' => [19, 'register']],
			queryParams: [],
			objectService: new FakeSearchObjectService()
		);

		$this->assertSame([24], $query['_schemas']);
		$this->assertSame(19, $query['_register']);
		$this->assertArrayNotHasKey('_registers', $query);
	}//end testCatalogSearchQueryDropsAReferenceThatIsNotAnId()

	/**
	 * A JSON-encoded `_order` is decoded, and a multi-register catalog keeps `@self.<field>`
	 * keys whose `_<field>` column exists in every table.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryKeepsUniversalSelfOrderKeysAcrossRegisters(): void {
		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => [24, 30], 'registers' => [19, 20]],
			queryParams: ['_order' => '{"@self.created":"desc","title":"asc"}'],
			objectService: new FakeSearchObjectService()
		);

		$this->assertSame(['@self.created' => 'desc'], $query['_order']);
	}//end testCatalogSearchQueryKeepsUniversalSelfOrderKeysAcrossRegisters()

	/**
	 * A multi-register catalog whose `_order` names only schema properties drops
	 * the whole `_order`, rather than sending OpenRegister an empty one.
	 *
	 * @return void
	 */
	public function testCatalogSearchQueryDropsAnOrderWithNoUniversalFieldAcrossRegisters(): void {
		$query = $this->service->buildCatalogSearchQuery(
			catalog: ['schemas' => [24, 30], 'registers' => [19, 20]],
			queryParams: ['_order' => ['title' => 'asc']],
			objectService: new FakeSearchObjectService()
		);

		$this->assertArrayNotHasKey('_order', $query);
		$this->assertSame([19, 20], $query['_registers']);
	}//end testCatalogSearchQueryDropsAnOrderWithNoUniversalFieldAcrossRegisters()

	/**
	 * WOO-581 review round 2 (f3): the rows of a relation result go through the
	 * read-rule guard for an anonymous caller. A row of a schema without an
	 * `authorization` block goes, a row without a numeric schema id goes (fail
	 * closed), a row of a ruled schema stays — whether or not that schema is in
	 * any catalog. `total` drops by the rows removed from this page.
	 *
	 * @return void
	 */
	public function testRowGuardDropsRowsOfSchemasWithoutReadRulesForAnAnonymousCaller(): void {
		$this->wireHappyPath(authorizationById: [56 => null]);
		$entity = new class {
			public function jsonSerialize(): array {
				return ['id' => 'doc-entity', '@self' => ['schema' => 3]];
			}
		};

		$out = $this->service->applyReadRuleGuardToRows(result: [
			'results' => [
				['id' => 'doc-ok', '@self' => ['schema' => '3']],
				['id' => 'secret', '@self' => ['schema' => '56']],
				['id' => 'no-schema', '@self' => []],
				$entity,
			],
			'total' => 10,
			'limit' => 30,
		]);

		$this->assertSame(['doc-ok', 'doc-entity'], array_map(static fn ($r) => is_array($r) ? $r['id'] : $r->jsonSerialize()['id'], $out['results']));
		$this->assertSame(8, $out['total']);
		$this->assertSame(30, $out['limit']);
	}//end testRowGuardDropsRowsOfSchemasWithoutReadRulesForAnAnonymousCaller()

	/**
	 * One hidden row lowers a page-local `total` by one; a page the guard leaves
	 * whole keeps OR's `total`, and a `total` that is no number is left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
	 */
	public function testRowGuardLowersAPageLocalTotalByEachHiddenRow(): void {
		$this->wireHappyPath(authorizationById: [56 => null]);

		$one = $this->service->applyReadRuleGuardToRows(result: [
			'results' => [['id' => 'a', '@self' => ['schema' => 3]], ['id' => 'secret', '@self' => ['schema' => 56]]],
			'total'   => 7,
		]);
		$none = $this->service->applyReadRuleGuardToRows(result: [
			'results' => [['id' => 'a', '@self' => ['schema' => 3]]],
			'total'   => 7,
		]);
		$unknown = $this->service->applyReadRuleGuardToRows(result: [
			'results' => [['id' => 'secret', '@self' => ['schema' => 56]]],
			'total'   => 'many',
		]);

		$this->assertSame(expected: ['a'], actual: array_column($one['results'], 'id'));
		$this->assertSame(expected: 6, actual: $one['total']);
		$this->assertSame(expected: 7, actual: $none['total']);
		$this->assertSame(expected: [], actual: $unknown['results']);
		$this->assertSame(expected: 'many', actual: $unknown['total']);
	}//end testRowGuardLowersAPageLocalTotalByEachHiddenRow()

	/**
	 * Anonymous-only: a signed-in caller gets OR's relation result untouched.
	 *
	 * @return void
	 */
	public function testRowGuardLeavesTheResultUntouchedForASignedInCaller(): void {
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(\OCP\IUser::class));
		$this->service = new PublicationQueryService(container: $this->container, userSession: $session, config: $this->config, logger: $this->logger);
		$this->wireHappyPath(authorizationById: [56 => null]);

		$result = ['results' => [['id' => 'secret', '@self' => ['schema' => '56']]], 'total' => 1];
		$this->assertSame($result, $this->service->applyReadRuleGuardToRows(result: $result));
	}//end testRowGuardLeavesTheResultUntouchedForASignedInCaller()

	/**
	 * WOO-581 review round 3 (f2): with `$page` the result is the caller's whole
	 * relation list. The guard runs over all of it, `total` is the number of rows
	 * kept — not OR's count, which included the hidden rows of every page — and
	 * the page is cut after the guard, so a hidden row never shifts or shortens it.
	 *
	 * @return void
	 */
	public function testRowGuardCutsThePageAfterFilteringTheWholeList(): void {
		$this->wireHappyPath(authorizationById: [56 => null]);

		$out = $this->service->applyReadRuleGuardToRows(
			result: [
				'results' => [
					['id' => 'a', '@self' => ['schema' => 3]],
					['id' => 'secret-1', '@self' => ['schema' => 56]],
					['id' => 'b', '@self' => ['schema' => 3]],
					['id' => 'secret-2', '@self' => ['schema' => 56]],
					['id' => 'c', '@self' => ['schema' => 3]],
				],
				'total' => 5,
				'limit' => PHP_INT_MAX,
				'offset' => 0,
			],
			page: ['limit' => 1, 'offset' => 1]
		);

		$this->assertSame(['b'], array_column($out['results'], 'id'));
		$this->assertSame(3, $out['total']);
		$this->assertSame(1, $out['limit']);
		$this->assertSame(1, $out['offset']);
	}//end testRowGuardCutsThePageAfterFilteringTheWholeList()

	/**
	 * A signed-in caller keeps every row; with `$page` only the page is cut, and
	 * `total` is the whole list.
	 *
	 * @return void
	 */
	public function testRowGuardOnlyCutsThePageForASignedInCaller(): void {
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(\OCP\IUser::class));
		$this->service = new PublicationQueryService(container: $this->container, userSession: $session, config: $this->config, logger: $this->logger);
		$this->wireHappyPath(authorizationById: [56 => null]);

		$out = $this->service->applyReadRuleGuardToRows(
			result: ['results' => [['id' => 'a', '@self' => ['schema' => 3]], ['id' => 'secret', '@self' => ['schema' => 56]]], 'total' => 2],
			page: ['limit' => 1, 'offset' => 1]
		);

		$this->assertSame(['secret'], array_column($out['results'], 'id'));
		$this->assertSame(2, $out['total']);
	}//end testRowGuardOnlyCutsThePageForASignedInCaller()

	/**
	 * WOO-581 review round 2 (f5): `_content=true` widens the scope to the
	 * registers' document schemas AFTER the SCH-PFTS-CAT-002 guard ran, so the
	 * widening gets the same guard: a document schema without an
	 * `authorization` block is not added; a ruled one is.
	 *
	 * @return void
	 */
	public function testContentSearchDoesNotWidenToADocumentSchemaWithoutReadRules(): void {
		$fake = $this->wireHappyPath(
			authorizationById: [7 => null],
			registerSchemas: [1 => [1, 2, 7, 8]],
			slugById: [7 => 'document', 8 => 'document']
		);

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x', '_content' => 'true']), $fake);

		$schemas = $fake->capturedCalls[0]['query']['_schemas'];
		$this->assertContains(8, $schemas);
		$this->assertNotContains(7, $schemas);
	}//end testContentSearchDoesNotWidenToADocumentSchemaWithoutReadRules()

	/**
	 * SCH-PFTS-CAT-002: default-scope catalog fixture in wireHappyPath declares
	 * schemas [1,2] on register 1. Those MUST propagate to the OR query.
	 */
	public function testAssembleAppliesResolvedScopeAsSchemas(): void {
		$fake = $this->wireHappyPath();
		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$captured = $fake->capturedCalls[0]['query'];
		$this->assertSame([1, 2], $captured['_schemas']);
		$this->assertSame(1, $captured['_register'], 'single-register scope should use _register fast-path');
		$this->assertFalse($captured['_includeDeleted'], 'deleted rows must be excluded on public endpoint');
	}

	// -------------------------------------------------------------------------
	// Envelope-shape (N2 / SCH-PFTS-002).
	// -------------------------------------------------------------------------

	public function testEnvelopeCarriesFacetsWhenOrProvidesThem(): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 0, 'facets' => ['theme' => []], 'facetable' => ['title']],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertArrayHasKey('results', $out);
		$this->assertArrayHasKey('total', $out);
		$this->assertArrayHasKey('facets', $out, 'facets pass-through when OR returned them');
		$this->assertArrayHasKey('facetable', $out, 'facetable pass-through when OR returned it');
	}

	// -------------------------------------------------------------------------
	// Envelope `total` — pagination signal + `total ≥ count(results)` invariant.
	// -------------------------------------------------------------------------

	/**
	 * Pagination signal: when OR's global `total` exceeds the current page's
	 * `_limit` and NOTHING is dropped in the row loop, the envelope MUST ship
	 * OR's global total so consumers can compute `has_more`.
	 */
	public function testEnvelopeTotalPreservesGlobalCountWhenNothingDropped(): void {
		$publicationRow = [
			'@self' => ['id' => 'pub-1', 'slug' => 'p1', 'schema' => 1],
			'title' => 'Page 1 publication',
		];
		$fake = $this->wireHappyPath();
		// OR reports total: 42 across all pages; this page has 1 row and nothing drops.
		$fake->queuedResponses = [
			['results' => [$publicationRow], 'total' => 42, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(1, $out['results'], 'row loop keeps the visible pub');
		$this->assertSame(42, $out['total'], 'total must reflect OR global count so pagination has_more works');
	}

	/**
	 * `total ≥ count(results)` invariant: when the row loop drops rows on this
	 * page (e.g. N4a transitive-visibility on a document whose linked pub isn't
	 * public), `total` is reduced by the drops but MUST NOT dip below the
	 * shipped `results` count. Guarantees `total: X, results: []` never happens.
	 */
	public function testEnvelopeTotalSubtractsPerPageDropsButFloorsAtResultsLength(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-orphan-page1', 'schema' => 2, 'relations' => ['organization' => 'x']],
			'title' => 'Orphan doc on page 1',
		];
		$fake = $this->wireHappyPath();
		// OR reports total: 5 globally; this page returns 1 candidate that N4a-drops.
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 5, 'facets' => [], 'facetable' => []],
			// _relations_contains refinement → 0 pubs → drops the doc.
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(0, $out['results'], 'orphan doc dropped');
		// 5 (or_total) - 1 (drop) = 4 → floored to max(0, 4) = 4. Pagination signal preserved.
		$this->assertSame(4, $out['total'], 'total = or_total - drops (floored at count(results))');
	}

	/**
	 * When `or_total == drops_on_this_page`, `total` MUST reach 0 (not
	 * remain at OR's pre-drop count). Guards against the SCH-PFTS-004
	 * `total: 1, results: []` bug pattern.
	 */
	public function testEnvelopeTotalGoesToZeroWhenAllOrCandidatesDrop(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-only-invisible', 'schema' => 2, 'relations' => ['organization' => 'x']],
			'title' => 'Only doc is invisible',
		];
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertSame(['results' => [], 'total' => 0], ['results' => $out['results'], 'total' => $out['total']]);
	}

	/**
	 * Dedup drops (same `@self.id` twice — metadata + chunk hit) MUST NOT
	 * count against `total`. OR reports these as separate candidates but
	 * the dedup collapses one logical hit; treating dedup as a drop would
	 * silently shrink pagination totals on `_content=true` pages.
	 */
	public function testEnvelopeTotalIgnoresDedupDrops(): void {
		$publicationRow = [
			'@self' => ['id' => 'pub-dup', 'slug' => 'dup', 'schema' => 1],
			'title' => 'Duplicate publication row',
		];
		$fake = $this->wireHappyPath();
		// OR returned same pub twice (metadata + content match); dedup collapses.
		$fake->queuedResponses = [
			['results' => [$publicationRow, $publicationRow], 'total' => 10, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(1, $out['results'], 'dedup collapses to one row');
		$this->assertSame(10, $out['total'], 'dedup drop must NOT be subtracted from total');
	}

	// -------------------------------------------------------------------------
	// M2 fast-path (bug 1 fix, 2026-08-31).
	// SCH-PFTS-004 transitive visibility with the legacy document seed shape.
	// -------------------------------------------------------------------------

	/**
	 * Document rows may store the linked publication as
	 * `_relations['publication.slug']` (denormalised WOO-506/517 seed shape).
	 * The M2 fast-path MUST resolve the linked publication by slug and keep
	 * the document row in the envelope with an embedded `publication` summary.
	 * Regression guard for the bug 1 undercount (total != results len).
	 */
	public function testDocumentWithPublicationSlugRelationIsResolvedAndKept(): void {
		$publicationRow = [
			'@self' => ['id' => 'pub-uuid-1', 'slug' => 'my-report', 'schema' => 1],
			'title' => 'My Report',
		];
		$documentRow = [
			'@self' => [
				'id' => 'doc-uuid-1',
				'schema' => 2,
				'relations' => ['publication.slug' => 'my-report'],
			],
			'title' => 'My Report (PDF)',
		];

		$fake = $this->wireHappyPath();
		// 1st call: initial candidate paginated search returns doc row.
		// 2nd call: M2 slug-scan on publication schema returns pub row.
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
			['results' => [$publicationRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(1, $out['results'], 'document must survive N4a because its slug-linked pub is public');
		$emitted = $out['results'][0];
		$this->assertSame('doc-uuid-1', $emitted['@self']['id']);
		$this->assertArrayHasKey('publication', $emitted, 'document row must carry embedded publication summary');
		$this->assertSame('my-report', $emitted['publication']['slug']);
		$this->assertSame('My Report', $emitted['publication']['title']);
	}

	/**
	 * THE SHAPE THE FLEET ACTUALLY WRITES, and the one that matched nothing.
	 *
	 * A document is created with `publication: {slug, title}` as a plain
	 * property — no id, and not inside `_relations`. Before M1b that resolved
	 * through no path at all: M1 reads `publication.id`, M2 reads the
	 * `_relations` array, and the refinement query asks the INVERSE question
	 * (a publication whose relations contain this document), which a
	 * document→publication write never answers.
	 *
	 * The row was then dropped by the `publicationSummary === null` guard, and
	 * an empty result set is indistinguishable from "nothing matched". It cost
	 * a body-text content search every one of its document hits.
	 */
	public function testDocumentCarryingPublicationSlugWithoutIdIsResolvedAndKept(): void {
		$publicationRow = [
			'@self' => ['id' => 'pub-uuid-3', 'slug' => 'content-search-publication', 'schema' => 1],
			'title' => 'Content Search Publication',
		];
		$documentRow = [
			'@self' => ['id' => 'doc-uuid-3', 'schema' => 2],
			'title' => 'Content Search Document',
			// No id, and no `_relations` — exactly what createDocument() writes.
			'publication' => [
				'slug' => 'content-search-publication',
				'title' => 'Content Search Publication',
			],
		];
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
			['results' => [$publicationRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(1, $out['results'], 'a document carrying only publication.slug must survive N4a');
		$emitted = $out['results'][0];
		$this->assertSame('doc-uuid-3', $emitted['@self']['id']);
		$this->assertSame('Content Search Document', $emitted['title'], 'the DOCUMENT is what surfaces, not its publication');
		$this->assertArrayHasKey('publication', $emitted);
		$this->assertSame('content-search-publication', $emitted['publication']['slug']);
	}

	/**
	 * Documents storing the linked publication as `_relations['publication']`
	 * (UUID form, canonical/new) MUST resolve via the M1 UUID fast-path
	 * (`ObjectService::find()`) without spending a slug scan.
	 */
	public function testDocumentWithPublicationUuidRelationUsesFastPathAndKeeps(): void {
		$publicationRow = [
			'@self' => ['id' => 'pub-uuid-2', 'slug' => 'kb-artikel', 'schema' => 1],
			'title' => 'Kennisbank artikel',
		];
		$documentRow = [
			'@self' => [
				'id' => 'doc-uuid-2',
				'schema' => 2,
				'relations' => ['publication' => 'pub-uuid-2'],
			],
			'title' => 'KB artikel (PDF)',
		];

		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];
		$fake->findResponses['pub-uuid-2'] = $publicationRow;

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(1, $out['results'], 'document must survive via UUID fast-path');
		$this->assertSame('kb-artikel', $out['results'][0]['publication']['slug']);
	}

	/**
	 * N4a: document without any resolvable publication link MUST be
	 * silent-dropped from the envelope (with an info log for observability).
	 * Envelope-shape (N2) preserved: no `publication: null` sentinel.
	 */
	public function testDocumentWithoutAnyPublicationRelationIsSilentDropped(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-orphan', 'schema' => 2, 'relations' => ['organization' => 'x']],
			'title' => 'Orphan PDF',
		];

		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$this->logger->expects($this->atLeastOnce())
			->method('info')
			->with($this->stringContains('no publicly-visible linked publication'), $this->anything());

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(0, $out['results'], 'orphan document must be silent-dropped (N4a)');
	}

	/**
	 * Publication-lifecycle-on-or REQ-PLC-006: search never finds an unlisted publication, and keeps a listed one.
	 */
	public function testSearchLeavesAnUnlistedPublicationOut(): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [
				['@self' => ['id' => 'pub-listed', 'schema' => 1], 'title' => 'Besluit gevonden', 'status' => 'published'],
				['@self' => ['id' => 'pub-unlisted', 'schema' => 1], 'title' => 'Besluit niet in de lijst', 'status' => 'published', 'unlisted' => true],
			], 'total' => 2, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertSame(['pub-listed'], array_map(static fn (array $row): string => $row['@self']['id'], $out['results']));
		$this->assertSame(1, $out['total']);
	}

	/**
	 * RET-006 belt-and-braces on the UUID fast-path: a document pointing at
	 * a publication with `status: 'archived'` MUST be dropped, even when
	 * a mis-configured schema RBAC would let the row through. The linked
	 * publication's terminal-hidden status is a second gate.
	 */
	public function testDocumentDroppedWhenUuidFastPathPublicationIsArchived(): void {
		$archivedPublication = [
			'@self' => ['id' => 'pub-archived-1', 'slug' => 'shelved-report', 'schema' => 1],
			'title' => 'Archived report',
			'status' => 'archived',
		];
		$documentRow = [
			'@self' => [
				'id' => 'doc-uuid-archived',
				'schema' => 2,
				'relations' => ['publication' => 'pub-archived-1'],
			],
			'title' => 'PDF pointing at archived pub',
		];

		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
			// After the UUID fast-path returns null (archived), the code falls through
			// to the `_relations_contains` refinement, which finds nothing either.
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];
		$fake->findResponses['pub-archived-1'] = $archivedPublication;

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(0, $out['results'], 'document with archived linked publication must drop (UUID fast-path RET-006)');
	}

	/**
	 * RET-006 belt-and-braces on the slug fast-path: a document whose
	 * `_relations['publication.slug']` resolves to an archived publication
	 * MUST be dropped. Same rule as the UUID fast-path.
	 */
	public function testDocumentDroppedWhenSlugFastPathPublicationIsArchived(): void {
		$archivedPublication = [
			'@self' => ['id' => 'pub-archived-2', 'slug' => 'shelved-slug', 'schema' => 1],
			'title' => 'Archived legacy report',
			'status' => 'archived',
		];
		$documentRow = [
			'@self' => [
				'id' => 'doc-slug-archived',
				'schema' => 2,
				'relations' => ['publication.slug' => 'shelved-slug'],
			],
			'title' => 'Legacy PDF pointing at archived pub',
		];

		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$documentRow],         'total' => 1, 'facets' => [], 'facetable' => []],
			['results' => [$archivedPublication], 'total' => 1, 'facets' => [], 'facetable' => []],
			// Slug fast-path returned null → fall through to `_relations_contains`, which finds nothing.
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(0, $out['results'], 'document with archived slug-linked publication must drop (slug fast-path RET-006)');
	}

	/**
	 * D2 slug cache: N documents in one page pointing at the same
	 * `_relations['publication.slug']` MUST trigger the slug scan exactly
	 * once — subsequent hits are memoised. Guards against the O(N × 500)
	 * regression on legacy-seed hot pages.
	 */
	public function testSlugFastPathIsCachedAcrossDocumentsInOnePage(): void {
		$sharedPublication = [
			'@self' => ['id' => 'pub-shared', 'slug' => 'shared-slug', 'schema' => 1],
			'title' => 'Shared publication',
		];
		$documentRows = [];
		for ($i = 1; $i <= 3; $i++) {
			$documentRows[] = [
				'@self' => [
					'id' => "doc-shared-{$i}",
					'schema' => 2,
					'relations' => ['publication.slug' => 'shared-slug'],
				],
				'title' => "Legacy PDF #{$i}",
			];
		}

		$fake = $this->wireHappyPath();
		// Only TWO responses queued: (1) the candidate page with 3 docs,
		// (2) the ONE slug-scan for 'shared-slug'. If the cache is broken,
		// the second and third docs would consume queued response slots
		// that don't exist and fall through to the `_relations_contains`
		// path with an empty default response — the test would still
		// pass results-count but capturedCalls would show > 2.
		$fake->queuedResponses = [
			['results' => $documentRows,         'total' => 3, 'facets' => [], 'facetable' => []],
			['results' => [$sharedPublication],  'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(3, $out['results'], 'all 3 docs must resolve via one cached slug lookup');
		// Exactly 2 OR calls: the initial candidate paginate + one slug scan.
		$this->assertCount(2, $fake->capturedCalls, 'slug scan must run exactly once for 3 docs sharing a slug (D2 cache)');
	}

	// -------------------------------------------------------------------------
	// findObjectLocation — constrained (register × schema) lookup (#734).
	// -------------------------------------------------------------------------

	/**
	 * Security (#734): findObjectLocation MUST return null without touching
	 * OpenRegister when no constraint is supplied.
	 */
	public function testFindObjectLocationFailsClosedWithoutConstraint(): void {
		$this->container->expects($this->never())->method('get');

		$this->assertNull($this->service->findObjectLocation('any-uuid'));
		$this->assertNull($this->service->findObjectLocation(uuid: 'any-uuid', allowedRegisters: [], allowedSchemas: []));
		$this->assertNull($this->service->findObjectLocation(uuid: 'any-uuid', allowedRegisters: [1], allowedSchemas: []));
		$this->assertNull($this->service->findObjectLocation(uuid: 'any-uuid', allowedRegisters: [], allowedSchemas: [1]));
	}

	/**
	 * Constrained lookup locates the object via ObjectService::find within the
	 * allowed (register × schema) pair — no raw SQL against OR storage internals.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md
	 */
	public function testFindObjectLocationLocatesViaObjectService(): void {
		$this->container->method('get')->willReturnCallback(
			fn (string $id) => $id === 'OCA\OpenRegister\Service\ObjectService' ? $this->objectService : null
		);

		$entity = $this->createMock(ObjectEntity::class);
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null) use ($entity) {
				$_extend = $options?->extend;
				$files = $options?->files;
				$register = $options?->register;
				$schema = $options?->schema;
				return ((int)$register === 21 && (int)$schema === 11) ? $entity : null;
			}
		);

		$location = $this->service->findObjectLocation(
			uuid: 'uuid-found',
			allowedRegisters: [20, 21],
			allowedSchemas: [10, 11],
		);
		$this->assertSame(['register' => 21, 'schema' => 11], $location);
	}

	public function testFindObjectLocationReturnsNullWhenNotFound(): void {
		$this->container->method('get')->willReturn($this->objectService);
		$this->objectService->method('find')->willReturn(null);

		$this->assertNull($this->service->findObjectLocation(uuid: 'uuid-missing', allowedRegisters: [1], allowedSchemas: [2]));
	}

	public function testFindObjectLocationContinuesPastMissingPair(): void {
		$this->container->method('get')->willReturn($this->objectService);

		$entity = $this->createMock(ObjectEntity::class);
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null) use ($entity) {
				$_extend = $options?->extend;
				$files = $options?->files;
				$register = $options?->register;
				$schema = $options?->schema;
				if ((int)$register === 1 && (int)$schema === 2) {
					throw new \OCP\AppFramework\Db\DoesNotExistException('missing table');
				}
				return ((int)$register === 1 && (int)$schema === 3) ? $entity : null;
			}
		);

		$location = $this->service->findObjectLocation(uuid: 'uuid-found', allowedRegisters: [1], allowedSchemas: [2, 3]);
		$this->assertSame(['register' => 1, 'schema' => 3], $location);
	}

	// -------------------------------------------------------------------------
	// Test scaffolding.
	// -------------------------------------------------------------------------

	/**
	 * Wire the DI container with the minimum services `assemblePublicSearchResults`
	 * needs to reach the row-loop: CatalogiService (default catalog with schemas
	 * [1,2] on register 1) + SchemaMapper (publication=1, document=2). Returns
	 * the FakeSearchObjectService that the test passes into the service call
	 * (also registered under the ObjectService key for the per-doc lookups).
	 */
	// -------------------------------------------------------------------------
	// WOO-574 — SCH-PFTS-CAT-002 read-rule guard.
	// -------------------------------------------------------------------------

	public function testAnonymousScopeDropsSchemaWithoutReadRulesAndWarns(): void {
		$fakeObjectService = $this->wireHappyPath(authorizationById: [2 => ['create' => ['authenticated']]]);
		$fakeObjectService->queuedResponses = [['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []]];

		$this->logger->expects($this->atLeastOnce())->method('warning')->with(
			$this->stringContains('no authorization.read rules'),
			$this->callback(fn (array $ctx) => ($ctx['schemaId'] ?? null) === 2 && ($ctx['schema'] ?? null) === 'document')
		);

		$this->service->assemblePublicSearchResults(['_search' => 'x', '_catalog' => 'default-catalog'], $fakeObjectService);

		$this->assertSame([1], $fakeObjectService->capturedCalls[0]['query']['_schemas'], 'schema 2 (no read rules) must be excluded from the anonymous scope');
	}

	public function testAnonymousScopeIsEmptyEnvelopeWhenEveryScopedSchemaLacksReadRules(): void {
		$fakeObjectService = $this->wireHappyPath(authorizationById: [1 => null, 2 => []]);

		$envelope = $this->service->assemblePublicSearchResults(['_search' => 'x', '_catalog' => 'default-catalog'], $fakeObjectService);

		$this->assertSame(['results' => [], 'total' => 0, 'facets' => ['resultType' => ['publication' => 0, 'document' => 0, 'subject' => 0]]], $envelope);
		$this->assertSame([], $fakeObjectService->capturedCalls, 'OR must not be queried at all when the anonymous scope is empty (fail-closed)');
	}

	/**
	 * WOO-578: the read behind this endpoint runs as an anonymous caller for
	 * every session, so the read-rule guard holds for a signed-in caller too.
	 * Before WOO-578 this test asserted the opposite ([1, 2]) under WOO-551.
	 */
	public function testSignedInCallerIsHeldToTheSameReadRuleGuard(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->service = new PublicationQueryService(
			container: $this->container,
			userSession: $session,
			config: $this->config,
			logger: $this->logger,
		);
		$fakeObjectService = $this->wireHappyPath(authorizationById: [2 => null]);
		$fakeObjectService->queuedResponses = [['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []]];

		$this->service->assemblePublicSearchResults(['_search' => 'x', '_catalog' => 'default-catalog'], $fakeObjectService);

		$this->assertSame([1], $fakeObjectService->capturedCalls[0]['query']['_schemas'], 'WOO-578: uniform visibility — the guard drops the rule-less schema for signed-in callers as well');
	}

	// -------------------------------------------------------------------------
	// WOO-580 — the same read-rule guard on the per-catalog routes.
	// -------------------------------------------------------------------------

	/**
	 * The leak this ticket closes. `/api/{catalogSlug}` and its siblings build
	 * their scope straight from the catalog, so the WOO-574 guard never reached
	 * them. A schema whose `authorization` block is EMPTY is filtered by
	 * OpenRegister down to owner-admits OR not-private only, so an anonymous
	 * caller read every non-private row of it here. (A non-empty block that
	 * merely omits `read` fails closed in OpenRegister; it is dropped too, for a
	 * uniform anonymous scope, not because it leaks.)
	 *
	 * @return void
	 */
	public function testCatalogGuardDropsSchemaWithoutReadRulesForAnonymousCaller(): void {
		$this->wireHappyPath(authorizationById: [2 => ['create' => ['authenticated']]]);

		$this->logger->expects($this->atLeastOnce())->method('warning')->with(
			$this->stringContains('no authorization.read rules'),
			$this->callback(fn (array $ctx) => ($ctx['schemaId'] ?? null) === 2 && ($ctx['schema'] ?? null) === 'document')
		);

		$guarded = $this->service->applyCatalogReadRuleGuard(catalog: ['schemas' => [1, 2], 'registers' => [1]]);

		$this->assertSame([1], $guarded['schemas'], 'schema 2 heeft geen leesregels en hoort niet in de anonieme scope');
		$this->assertSame([1], $guarded['registers'], 'de registers blijven ongemoeid');
	}//end testCatalogGuardDropsSchemaWithoutReadRulesForAnonymousCaller()

	/**
	 * A catalog in which nothing survives the guard hands back an empty scope.
	 * Every per-catalog route already refuses on an empty schema list, and
	 * index() turns it into the empty envelope rather than an unscoped search.
	 *
	 * @return void
	 */
	public function testCatalogGuardEmptiesTheScopeWhenNoSchemaHasReadRules(): void {
		$this->wireHappyPath(authorizationById: [1 => null, 2 => []]);

		$guarded = $this->service->applyCatalogReadRuleGuard(catalog: ['schemas' => [1, 2], 'registers' => [1]]);

		$this->assertSame([], $guarded['schemas']);
	}//end testCatalogGuardEmptiesTheScopeWhenNoSchemaHasReadRules()

	/**
	 * Anonymous-only, deliberately: these routes are where WOO-578 points staff
	 * when it narrows `/api/search`. A signed-in caller keeps normal RBAC
	 * evaluation (WOO-551 semantics) — which since WOO-578 is a DIFFERENCE from
	 * `/api/search`, not a match: that guard now drops rule-less schemas for
	 * every caller. This test pins the asymmetry, so it must not be read as
	 * asserting parity.
	 *
	 * @return void
	 */
	public function testCatalogGuardLeavesTheScopeAloneForASignedInCaller(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->service = new PublicationQueryService(
			container: $this->container,
			userSession: $session,
			config: $this->config,
			logger: $this->logger,
		);
		$this->wireHappyPath(authorizationById: [2 => null]);

		$guarded = $this->service->applyCatalogReadRuleGuard(catalog: ['schemas' => [1, 2], 'registers' => [1]]);

		$this->assertSame([1, 2], $guarded['schemas'], 'ingelogde callers worden door OR RBAC beoordeeld, de guard is anoniem-only');
	}//end testCatalogGuardLeavesTheScopeAloneForASignedInCaller()

	/**
	 * A catalog whose schema list arrives as a JSON string — the shape the
	 * catalog object carries in the database — is normalised to ints before the
	 * guard looks at it, so the guard cannot be sidestepped by the encoding.
	 *
	 * @return void
	 */
	public function testCatalogGuardNormalisesAJsonEncodedSchemaList(): void {
		$this->wireHappyPath(authorizationById: [2 => null]);

		$guarded = $this->service->applyCatalogReadRuleGuard(catalog: ['schemas' => '[1,2]', 'registers' => [1]]);

		$this->assertSame([1], $guarded['schemas']);
	}//end testCatalogGuardNormalisesAJsonEncodedSchemaList()

	/**
	 * The negative control: a catalog whose schemas all carry read rules comes
	 * back untouched, so the guard cannot be the reason a working catalog goes
	 * quiet.
	 *
	 * @return void
	 */
	public function testCatalogGuardKeepsEverySchemaThatCarriesReadRules(): void {
		$this->wireHappyPath();

		$guarded = $this->service->applyCatalogReadRuleGuard(catalog: ['schemas' => [1, 2], 'registers' => [1]]);

		$this->assertSame([1, 2], $guarded['schemas']);
	}//end testCatalogGuardKeepsEverySchemaThatCarriesReadRules()

	/**
	 * WOO-581: the union readers (`/api/federation/publications`,
	 * `/api/catalogi/{id}`) hand in a bare schema list, not a catalog. A schema
	 * without an `authorization` block — the shape that actually leaks — is
	 * dropped for an anonymous caller, with the same SCH-PFTS-CAT-002 warning.
	 *
	 * @return void
	 */
	public function testSchemaScopeGuardDropsSchemaWithoutAuthorizationBlockForAnonymousCaller(): void {
		$this->wireHappyPath(authorizationById: [2 => null]);

		$this->logger->expects($this->atLeastOnce())->method('warning')->with(
			$this->stringContains('no authorization.read rules'),
			$this->callback(fn (array $ctx) => ($ctx['schemaId'] ?? null) === 2)
		);

		$this->assertSame([1], $this->service->applySchemaScopeReadRuleGuard(schemaIds: [1, 2]));
	}//end testSchemaScopeGuardDropsSchemaWithoutAuthorizationBlockForAnonymousCaller()

	/**
	 * The unions arrive as whatever the catalog objects stored — numeric strings
	 * included. They are normalised before the guard looks, so the encoding
	 * cannot sidestep it.
	 *
	 * @return void
	 */
	public function testSchemaScopeGuardNormalisesNumericStringIds(): void {
		$this->wireHappyPath(authorizationById: [2 => null]);

		$this->assertSame([1], $this->service->applySchemaScopeReadRuleGuard(schemaIds: ['1', '2']));
	}//end testSchemaScopeGuardNormalisesNumericStringIds()

	/**
	 * Nothing survives → an empty scope. Every caller must read that as
	 * "nothing to search", which their own tests pin.
	 *
	 * @return void
	 */
	public function testSchemaScopeGuardEmptiesTheScopeWhenNoSchemaHasReadRules(): void {
		$this->wireHappyPath(authorizationById: [1 => null, 2 => []]);

		$this->assertSame([], $this->service->applySchemaScopeReadRuleGuard(schemaIds: [1, 2]));
	}//end testSchemaScopeGuardEmptiesTheScopeWhenNoSchemaHasReadRules()

	/**
	 * Anonymous-only, and for a signed-in caller the list comes back UNTOUCHED —
	 * not even normalised — so session RBAC on the union paths does not move.
	 * The non-numeric entry is the proof: normalising would have dropped it.
	 *
	 * @return void
	 */
	public function testSchemaScopeGuardLeavesTheListUntouchedForASignedInCaller(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->service = new PublicationQueryService(
			container: $this->container,
			userSession: $session,
			config: $this->config,
			logger: $this->logger,
		);
		$this->wireHappyPath(authorizationById: [2 => null]);

		$this->assertSame(['1', '2', 'legacy-slug'], $this->service->applySchemaScopeReadRuleGuard(schemaIds: ['1', '2', 'legacy-slug']));
	}//end testSchemaScopeGuardLeavesTheListUntouchedForASignedInCaller()

	/**
	 * Negative control: every schema carries read rules → nothing changes, so
	 * the guard cannot be why a working federation feed goes quiet.
	 *
	 * @return void
	 */
	public function testSchemaScopeGuardKeepsEverySchemaThatCarriesReadRules(): void {
		$this->wireHappyPath();

		$this->assertSame([1, 2], $this->service->applySchemaScopeReadRuleGuard(schemaIds: [1, 2]));
	}//end testSchemaScopeGuardKeepsEverySchemaThatCarriesReadRules()

	// -------------------------------------------------------------------------
	// add-document-content-search (WOO-517) — the `_content` opt-in.
	// SCH-PFTS-CONTENT-001 / -002 / -003 and the MODIFIED SCH-PFTS-002.
	// -------------------------------------------------------------------------

	/**
	 * SCH-PFTS-CONTENT-001 "default omits content search": without `_content`
	 * the forwarded query carries no chunk-search flag and keeps the catalog's
	 * publication-scoped schemas.
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsOmitsContentSearchFlagByDefault(): void {
		$fake = $this->wireHappyPath();

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $fake);

		$this->assertCount(1, $fake->capturedCalls);
		$query = $fake->capturedCalls[0]['query'];
		$this->assertArrayNotHasKey('_content_search', $query, 'no chunk-search fan-out without the opt-in');
		$this->assertArrayNotHasKey('_content', $query);
		$this->assertSame([1, 2], $query['_schemas']);
		$this->assertSame('x', $query['_search']);
	}//end testAssemblePublicSearchResultsOmitsContentSearchFlagByDefault()

	/**
	 * An explicit `_content=false` forwards exactly the query the default does.
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsOmitsContentSearchFlagWhenExplicitlyFalse(): void {
		$fake = $this->wireHappyPath();

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $fake);
		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x', '_content' => 'false']), $fake);

		$this->assertCount(2, $fake->capturedCalls);
		$this->assertArrayNotHasKey('_content_search', $fake->capturedCalls[1]['query']);
		$this->assertSame($fake->capturedCalls[0]['query'], $fake->capturedCalls[1]['query'], '_content=false must equal the baseline query');
	}//end testAssemblePublicSearchResultsOmitsContentSearchFlagWhenExplicitlyFalse()

	/**
	 * A `_content` value that is not a boolean word reads as off.
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsTreatsANonBooleanContentValueAsOff(): void {
		$fake = $this->wireHappyPath();

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x', '_content' => 'maybe']), $fake);

		$this->assertArrayNotHasKey('_content_search', $fake->capturedCalls[0]['query']);
		$this->assertArrayNotHasKey('_content', $fake->capturedCalls[0]['query']);
	}//end testAssemblePublicSearchResultsTreatsANonBooleanContentValueAsOff()

	/**
	 * The `_content` spellings the request can carry for "on".
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function contentOptInValues(): array {
		return [
			'string true' => ['true'],
			'string 1' => ['1'],
			'string on' => ['on'],
			'string yes' => ['yes'],
			'boolean true' => [true],
		];
	}//end contentOptInValues()

	/**
	 * SCH-PFTS-CONTENT-001 "opt-in cost is opt-in": `_content=true` forwards OR's
	 * `_content_search` flag, strips OC's own `_content` key, and the read still
	 * runs with schema RBAC on, multitenancy off and inside the anonymous scope —
	 * the gate that keeps depublished documents out (SCH-PFTS-CONTENT-003).
	 *
	 * @param mixed $value The `_content` value.
	 *
	 * @return void
	 *
	 * @dataProvider contentOptInValues
	 */
	public function testAssemblePublicSearchResultsForwardsContentSearchFlagWhenTrue(mixed $value): void {
		$fake = $this->wireHappyPath();

		$this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x', '_content' => $value]), $fake);

		$this->assertCount(1, $fake->capturedCalls);
		$call = $fake->capturedCalls[0];
		$this->assertTrue($call['query']['_content_search']);
		$this->assertArrayNotHasKey('_content', $call['query'], 'OC\'s own flag name must not reach OR');
		$this->assertSame('x', $call['query']['_search']);
		$this->assertTrue($call['_rbac']);
		$this->assertFalse($call['_multitenancy']);
		$this->assertSame([], $fake->readsOutsideScope);
	}//end testAssemblePublicSearchResultsForwardsContentSearchFlagWhenTrue()

	/**
	 * MODIFIED SCH-PFTS-002 / SCH-PFTS-CONTENT-002: a document OR surfaced through
	 * its body text ships in exactly the shape of the same document surfaced
	 * through its metadata — chunk fields OR might attach are not exposed.
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsContentMatchedDocumentRowShapeMatchesMetadataMatch(): void {
		$metadataRow = [
			'@self' => ['id' => 'doc-1', 'schema' => 2, 'relations' => ['publication' => 'pub-1']],
			'title' => 'Evaluatie.pdf',
		];
		$contentRow = $metadataRow + [
			'_snippet' => '…lorem-ipsum-woo517-marker…',
			'snippet' => 'marker',
			'chunk' => ['id' => 9],
			'chunk_id' => 9,
			'chunkId' => 9,
			'score' => 0.8,
			'_score' => 0.8,
		];
		$fake = $this->wireHappyPath();
		$fake->findResponses['pub-1'] = [
			'@self' => ['id' => 'pub-1', 'slug' => 'evaluatie', 'schema' => 1],
			'title' => 'Evaluatie',
		];
		$fake->queuedResponses = [
			['results' => [$metadataRow], 'total' => 1, 'facets' => [], 'facetable' => []],
			['results' => [$contentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$metadataOut = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'Evaluatie']), $fake);
		$contentOut = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'marker', '_content' => 'true']), $fake);

		$this->assertCount(1, $contentOut['results']);
		$this->assertSame($metadataOut, $contentOut, 'a content match must be indistinguishable from a metadata match');
		$row = $contentOut['results'][0];
		$this->assertSame('document', $row['@self']['schema']);
		$this->assertSame(['id' => 'pub-1', 'slug' => 'evaluatie', 'title' => 'Evaluatie'], $row['publication']);
		foreach (['_snippet', 'snippet', 'chunk', 'chunk_id', 'chunkId', 'score', '_score'] as $chunkField) {
			$this->assertArrayNotHasKey($chunkField, $row, "chunk field {$chunkField} must not reach the public envelope");
		}
	}//end testAssemblePublicSearchResultsContentMatchedDocumentRowShapeMatchesMetadataMatch()

	/**
	 * MODIFIED SCH-PFTS-002 "document matching both surfaces appears once".
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsDedupesDocumentMatchingBothSurfaces(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-both', 'schema' => 2, 'relations' => ['publication' => 'pub-1']],
			'title' => 'lorem-ipsum-woo517-marker.pdf',
		];
		$fake = $this->wireHappyPath();
		$fake->findResponses['pub-1'] = [
			'@self' => ['id' => 'pub-1', 'slug' => 'evaluatie', 'schema' => 1],
			'title' => 'Evaluatie',
		];
		$fake->queuedResponses = [
			['results' => [$documentRow, $documentRow + ['_snippet' => 'marker']], 'total' => 2, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'marker', '_content' => 'true']), $fake);

		$this->assertSame(['doc-both'], array_column(array_column($out['results'], '@self'), 'id'));
		$this->assertSame(2, $out['total'], 'a dedup drop is not subtracted from OR\'s total');
	}//end testAssemblePublicSearchResultsDedupesDocumentMatchingBothSurfaces()

	/**
	 * SCH-PFTS-CONTENT-003 "content match with depublished parent publication is
	 * dropped": OR's RBAC hides the depublished publication, so neither the UUID
	 * lookup nor the refinement finds it, and the content-matched document goes.
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsDropsContentMatchedDocumentWithDepublishedParent(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-orphaned', 'schema' => 2, 'relations' => ['publication' => 'pub-depublished']],
			'title' => 'Body text match',
		];
		$fake = $this->wireHappyPath();
		// No findResponses entry: the anonymous read of the depublished publication finds nothing.
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'marker', '_content' => 'true']), $fake);

		$this->assertSame([], $out['results']);
		$this->assertSame(0, $out['total']);
		$this->assertSame([], $fake->readsOutsideScope);
	}//end testAssemblePublicSearchResultsDropsContentMatchedDocumentWithDepublishedParent()

	/**
	 * SCH-PFTS-CONTENT-003 for an archived document: a content match on a row in
	 * the terminal-hidden `archived` state is dropped like a metadata match.
	 *
	 * @return void
	 */
	public function testAssemblePublicSearchResultsDropsContentMatchedArchivedDocument(): void {
		$documentRow = [
			'@self' => ['id' => 'doc-archived', 'schema' => 2, 'relations' => ['publication' => 'pub-1']],
			'title' => 'Body text match',
			'status' => 'archived',
		];
		$fake = $this->wireHappyPath();
		$fake->findResponses['pub-1'] = [
			'@self' => ['id' => 'pub-1', 'slug' => 'evaluatie', 'schema' => 1],
			'title' => 'Evaluatie',
		];
		$fake->queuedResponses = [
			['results' => [$documentRow], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'marker', '_content' => 'true']), $fake);

		$this->assertSame([], $out['results']);
		$this->assertSame(0, $out['total']);
	}//end testAssemblePublicSearchResultsDropsContentMatchedArchivedDocument()

	private function wireHappyPath(array $authorizationById = [], array $registerSchemas = [], array $slugById = []): FakeSearchObjectService {
		$fakeObjectService = new FakeSearchObjectService();

		$catalog = [
			'@self' => ['slug' => 'default-catalog'],
			'slug' => 'default-catalog',
			'listed' => true,
			'published' => '2020-01-01T00:00:00+00:00',
			'registers' => [1],
			'schemas' => [1, 2],
		];

		$fakeCatalogiService = new FakeCatalogiService();
		$fakeCatalogiService->catalogsBySlug = ['default-catalog' => $catalog];

		$fakeSchemaMapper = new FakeSchemaMapper();
		$fakeSchemaMapper->slugById = ($slugById + [1 => 'publication', 2 => 'document']);
		$fakeSchemaMapper->authorizationById = $authorizationById;

		// Config keys needed by the default-scope enumeration path; safe to set
		// even for _catalog=<slug> tests since that path doesn't consult them.
		$this->config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '') => match ($key) {
				'catalog_register' => '1',
				'catalog_schema' => '3',
				default => $default,
			}
		);

		$this->container->method('get')->willReturnCallback(
			function (string $key) use ($fakeCatalogiService, $fakeSchemaMapper, $fakeObjectService, $registerSchemas) {
				return match ($key) {
					'OCA\\OpenCatalogi\\Service\\CatalogiService' => $fakeCatalogiService,
					'OCA\\OpenRegister\\Db\\SchemaMapper' => $fakeSchemaMapper,
					'OCA\\OpenRegister\\Service\\ObjectService' => $fakeObjectService,
					'OCA\\OpenRegister\\Db\\RegisterMapper' => ($registerSchemas !== []
						? new class($registerSchemas) {
							public function __construct(
								private array $map,
							) {
							}
							public function find(int $id): object {
								return new class(($this->map[$id] ?? [])) {
									public function __construct(
										private array $schemas,
									) {
									}
									public function getSchemas(): array {
										return $this->schemas;
									}
								};
							}
						}
						: throw new \RuntimeException("Unmocked container key: {$key}")),
					default => throw new \RuntimeException("Unmocked container key: {$key}"),
				};
			}
		);

		return $fakeObjectService;
	}

	/**
	 * REQ-PRS-003: the public search matches `sourceIdentifier` on public
	 * entries only and drops the caller's own filter on the property.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function testThePublicSearchMatchesASourceIdentifierOnPublicEntriesOnly(): void {
		$fake = $this->wireHappyPath();
		$this->service->assemblePublicSearchResults(
			queryParams: $this->withDefaultCatalog([
				'sourceIdentifier' => 'decos:Z-2026-0412',
				'sourceIdentifiers' => ['contains' => ['system' => 'case', 'identifier' => 'Z-1']],
			]),
			objectService: $fake
		);

		$query = $fake->capturedCalls[0]['query'];
		$this->assertSame(['contains' => ['system' => 'decos', 'identifier' => 'Z-2026-0412', 'public' => true]], $query['sourceIdentifiers']);
		$this->assertArrayNotHasKey('sourceIdentifier', $query);
	}

	/**
	 * REQ-PRS-003: the catalogue list drops a caller's own filter on
	 * `sourceIdentifiers`, so a private identifier cannot be probed, and
	 * matches `sourceIdentifier` on public entries only.
	 *
	 * @spec openspec/changes/publication-relations-place-and-source-ids/specs/publications/spec.md#requirement-a-publication-carries-its-source-identifiers-searchable-req-prs-003
	 */
	public function testTheCatalogListMatchesASourceIdentifierOnPublicEntriesOnly(): void {
		$fake = new FakeSearchObjectService();
		$catalog = ['registers' => [3], 'schemas' => [7]];

		$probed = $this->service->buildCatalogSearchQuery(
			catalog: $catalog,
			queryParams: ['sourceIdentifiers' => ['contains' => ['system' => 'case', 'identifier' => 'Z-1']]],
			objectService: $fake
		);
		$this->assertArrayNotHasKey('sourceIdentifiers', $probed);

		$query = $this->service->buildCatalogSearchQuery(
			catalog: $catalog,
			queryParams: ['sourceIdentifier' => 'case:Z-1'],
			objectService: $fake
		);
		$this->assertSame(['contains' => ['system' => 'case', 'identifier' => 'Z-1', 'public' => true]], $query['sourceIdentifiers']);
		$this->assertArrayNotHasKey('sourceIdentifier', $query);
	}

	/**
	 * Add `_catalog=default-catalog` to a query params array so tests reliably
	 * hit the explicit-catalog scope resolution (bypassing the default-scope
	 * enumeration that requires additional config plumbing).
	 */
	private function withDefaultCatalog(array $params = []): array {
		return $params + ['_catalog' => 'default-catalog'];
	}

	// -------------------------------------------------------------------------
	// WOO-517 — content search must admit the document schema.
	//
	// A catalog is wired at the publication register + PUBLICATION schema, so the
	// resolved scope is publication-only. OR applies that same scope to every
	// chunk owner it resolves, and a body-text chunk belongs to a DOCUMENT, so
	// every document match was discarded inside OR before this assembler saw a
	// row. Measured on the dev instance: `{"results":[],"total":1}`.
	// -------------------------------------------------------------------------

	/**
	 * The document schema carried by a scope register is returned.
	 *
	 * @return void
	 */
	public function testDocumentSchemaOfAScopeRegisterIsReturned(): void {
		$this->wireMappers(registerSchemas: [31 => [1113, 1114]], slugs: [1113 => 'publication', 1114 => 'document']);

		$this->assertSame(
			[1114],
			$this->invokePrivate('resolveDocumentSchemaIds', [[31], [1113]])
		);

	}//end testDocumentSchemaOfAScopeRegisterIsReturned()

	/**
	 * A schema already in scope is not returned again, so the caller's
	 * array_merge cannot produce a duplicate `_schemas` entry.
	 *
	 * @return void
	 */
	public function testASchemaAlreadyInScopeIsNotReturnedAgain(): void {
		$this->wireMappers(registerSchemas: [31 => [1113, 1114]], slugs: [1113 => 'publication', 1114 => 'document']);

		$this->assertSame(
			[],
			$this->invokePrivate('resolveDocumentSchemaIds', [[31], [1113, 1114]])
		);

	}//end testASchemaAlreadyInScopeIsNotReturnedAgain()

	/**
	 * A register carrying no document schema contributes nothing. Widening past
	 * the catalog boundary is exactly what the caller's `unset()` of
	 * client-supplied `_schemas` exists to prevent.
	 *
	 * @return void
	 */
	public function testARegisterWithNoDocumentSchemaContributesNothing(): void {
		$this->wireMappers(registerSchemas: [31 => [1113]], slugs: [1113 => 'publication']);

		$this->assertSame(
			[],
			$this->invokePrivate('resolveDocumentSchemaIds', [[31], [1113]])
		);

	}//end testARegisterWithNoDocumentSchemaContributesNothing()

	/**
	 * Two registers each carrying a document schema yield both, deduped.
	 *
	 * @return void
	 */
	public function testDocumentSchemasAcrossSeveralRegistersAreCollectedOnce(): void {
		$this->wireMappers(
			registerSchemas: [31 => [1113, 1114], 32 => [1114, 2114]],
			slugs: [1113 => 'publication', 1114 => 'document', 2114 => 'document']
		);

		$this->assertSame(
			[1114, 2114],
			$this->invokePrivate('resolveDocumentSchemaIds', [[31, 32], [1113]])
		);

	}//end testDocumentSchemasAcrossSeveralRegistersAreCollectedOnce()

	/**
	 * An empty register scope short-circuits: no mapper is asked anything.
	 *
	 * @return void
	 */
	public function testAnEmptyRegisterScopeAsksTheMapperNothing(): void {
		$this->container->expects($this->never())->method('get');

		$this->assertSame([], $this->invokePrivate('resolveDocumentSchemaIds', [[], [1113]]));

	}//end testAnEmptyRegisterScopeAsksTheMapperNothing()

	/**
	 * A search must not fail because OR's mappers are unavailable: the widening
	 * is an enhancement, not a precondition.
	 *
	 * @return void
	 */
	public function testUnavailableMappersDegradeToNoWidening(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('no OR'));

		$this->assertSame([], $this->invokePrivate('resolveDocumentSchemaIds', [[31], [1113]]));

	}//end testUnavailableMappersDegradeToNoWidening()

	/**
	 * A register that cannot be read, and a schema whose slug cannot be
	 * resolved, each contribute nothing rather than failing the search.
	 *
	 * @return void
	 */
	public function testUnreadableRegisterAndUnresolvableSlugAreSkipped(): void {
		$registerMapper = new class {
			public function find(int $id): object {
				if ($id === 31) {
					throw new \RuntimeException('gone');
				}

				return new class {
					public function getSchemas(): array {
						return [1114, 9999];
					}
				};
			}
		};
		$schemaMapper = new class {
			public function find(int $id): object {
				if ($id === 9999) {
					throw new \RuntimeException('gone');
				}

				return new class {
					public function getSlug(): string {
						return 'document';
					}
				};
			}
		};
		$this->container->method('get')->willReturnCallback(
			fn (string $id) => str_contains($id, 'RegisterMapper') ? $registerMapper : $schemaMapper
		);

		// Register 31 throws; register 32 yields 1114 and skips the unresolvable 9999.
		$this->assertSame([1114], $this->invokePrivate('resolveDocumentSchemaIds', [[31, 32], [1113]]));

	}//end testUnreadableRegisterAndUnresolvableSlugAreSkipped()

	/**
	 * Wire container-resolved OR mappers from plain id maps.
	 *
	 * @param array<int, array<int, int>> $registerSchemas registerId => schema ids.
	 * @param array<int, string> $slugs schemaId => slug.
	 *
	 * @return void
	 */
	private function wireMappers(array $registerSchemas, array $slugs): void {
		$registerMapper = new class($registerSchemas) {
			/**
			 * @param array<int, array<int, int>> $map Register id to schema ids.
			 */
			public function __construct(
				private array $map,
			) {
			}

			public function find(int $id): object {
				return new class(($this->map[$id] ?? [])) {
					/**
					 * @param array<int, int> $schemas The schema ids.
					 */
					public function __construct(
						private array $schemas,
					) {
					}

					/**
					 * @return array<int, int>
					 */
					public function getSchemas(): array {
						return $this->schemas;
					}
				};
			}
		};

		$schemaMapper = new class($slugs) {
			/**
			 * @param array<int, string> $slugs Schema id to slug.
			 */
			public function __construct(
				private array $slugs,
			) {
			}

			public function find(int $id): object {
				return new class(($this->slugs[$id] ?? null)) {
					public function __construct(
						private ?string $slug,
					) {
					}

					public function getSlug(): ?string {
						return $this->slug;
					}
				};
			}
		};

		$this->container->method('get')->willReturnCallback(
			fn (string $id) => str_contains($id, 'RegisterMapper') ? $registerMapper : $schemaMapper
		);

	}//end wireMappers()

	// -------------------------------------------------------------------------
	// WOO-577 — pagination guards.
	//
	// The envelope is the only pagination contract the public FTS surface has:
	// there is no `has_more`, no `page`, no `pages` key, so a consumer derives
	// "is there another page" purely from `total` versus what it has collected.
	// That makes every one of these cheap to break and expensive to notice —
	// `_limit` silently swallowed by the scope stripper, or the DoS clamp
	// removed, both look fine in a smoke test and only show up as a UI that
	// pages forever or a public CPU amplifier. These tests pin the behaviour so
	// a regression fails here instead of on acato.
	// -------------------------------------------------------------------------

	/**
	 * `assemblePublicSearchResults()` deliberately strips scope-widening keys
	 * (`_schema`, `_registers`, `_catalog`, `fq`, …) before handing the query to
	 * OpenRegister. The pagination keys MUST survive that strip untouched —
	 * losing them collapses every page to OR's default window while `total`
	 * keeps advertising the global count, which is exactly the shape of a
	 * pagination outage that no unit test would otherwise catch.
	 */
	public function testPaginationParametersSurviveTheScopeStrip(): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$this->service->assemblePublicSearchResults(
			$this->withDefaultCatalog(['_search' => 'x', '_limit' => 25, '_page' => 3, '_offset' => 50]),
			$fake
		);

		$this->assertNotEmpty($fake->capturedCalls, 'OR must be called for a resolved scope');
		$query = $fake->capturedCalls[0]['query'];

		$this->assertSame(25, $query['_limit'], '_limit must reach OR unchanged');
		$this->assertSame(3, $query['_page'], '_page must reach OR unchanged');
		$this->assertSame(50, $query['_offset'], '_offset must reach OR unchanged');
	}

	/**
	 * The `_limit` clamp is a security control, not a nicety: review #147 found
	 * that an anonymous `?_limit=1000000&_content=true` fanned out unbounded
	 * into OR's chunk-search path. A regression here reads as "pagination got a
	 * bit more generous" while actually restoring a public CPU/memory
	 * amplifier, so the cap gets its own guard.
	 */
	public function testLimitAboveThePublicMaximumIsClampedBeforeReachingOpenRegister(): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$this->service->assemblePublicSearchResults(
			$this->withDefaultCatalog(['_search' => 'x', '_limit' => 1000000]),
			$fake
		);

		$this->assertSame(
			PublicationQueryService::PUBLIC_LIMIT_MAX,
			$fake->capturedCalls[0]['query']['_limit'],
			'_limit must be clamped to PUBLIC_LIMIT_MAX for anonymous callers'
		);
	}

	/**
	 * A `_limit` at or below the cap is the caller's choice and must not be
	 * rewritten — clamping everything to the maximum would quietly turn a
	 * five-row page into a hundred-row one.
	 */
	public function testLimitAtOrBelowThePublicMaximumIsLeftAlone(): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$this->service->assemblePublicSearchResults(
			$this->withDefaultCatalog(['_search' => 'x', '_limit' => PublicationQueryService::PUBLIC_LIMIT_MAX]),
			$fake
		);

		$this->assertSame(
			PublicationQueryService::PUBLIC_LIMIT_MAX,
			$fake->capturedCalls[0]['query']['_limit']
		);
	}

	/**
	 * `total >= count(results)` on every page, whatever combination of drops and
	 * dedups the row loop performed. A consumer that sees `total` dip below the
	 * rows it is holding cannot compute anything sensible, and the floor is the
	 * one guarantee the envelope comment promises unconditionally.
	 *
	 * @dataProvider provideEnvelopeShapes
	 *
	 * @param array $candidateRows Rows OR returns for the candidate call.
	 * @param int $orTotal Global total OR reports.
	 */
	public function testTotalIsNeverBelowTheNumberOfRowsShipped(array $candidateRows, int $orTotal): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => $candidateRows, 'total' => $orTotal, 'facets' => [], 'facetable' => []],
			['results' => [], 'total' => 0, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertGreaterThanOrEqual(
			count($out['results']),
			$out['total'],
			'total must never claim fewer items than the envelope actually ships'
		);
	}

	/**
	 * Envelope shapes for the floor invariant: a clean page, a page whose rows
	 * all collapse on dedup, and a page where OR reports a total it returns no
	 * rows for at all (the shape measured on the rig: total 8, results []).
	 *
	 * @return array<string, array{0: array, 1: int}>
	 */
	public static function provideEnvelopeShapes(): array {
		$pub = [
			'@self' => ['id' => 'pub-1', 'slug' => 'p1', 'schema' => 1],
			'title' => 'A publication',
		];

		return [
			'clean page' => [[$pub], 42],
			'every row dedups to one' => [[$pub, $pub, $pub], 10],
			'or reports rows it does not return' => [[], 8],
		];
	}

	/**
	 * KNOWN DEFECT — the measured WOO-577 case, kept in the suite so it is not
	 * forgotten and so the fix has a home to land in.
	 *
	 * Measured 2026-09-15 on the NC 32 rig (OpenCatalogi 1.0.9-woo-2 +
	 * OpenRegister 1.1.5, the acato combination): an anonymous
	 * `_search=Nextcloud&_content=true` answers `total: 8` with an EMPTY
	 * `results` array. Working back through this method, that is only reachable
	 * when OR returns no rows at all while reporting a non-zero total: with
	 * rows present the floor would have shown them, and with rows dropped
	 * `$droppedCount` would have pulled the total down. So OR's count query and
	 * its (deduplicated) row stream disagree, and the assembler forwards that
	 * disagreement untouched.
	 *
	 * The surrounding envelope comment already names this exact shape as "the
	 * SCH-PFTS-004 bug pattern" and guards against it for row-loop drops; the
	 * case where OR itself supplies the mismatch is not covered.
	 *
	 * An empty page is the end of the line: the caller has nothing to page
	 * towards and no consumer is helped by a count it can never reach, so the
	 * assembler reports 0 and logs a warning. Pages that DO carry rows keep OR's
	 * total untouched — whether THAT number should be deduplicated is the open
	 * question in WOO-577 and belongs in OR's count, not in a per-page guess.
	 */
	public function testTotalIsZeroWhenOpenRegisterReturnsNoRowsAtAll(): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 8, 'facets' => [], 'facetable' => []],
		];

		$this->logger->expects($this->atLeastOnce())
			->method('warning')
			->with($this->stringContains('WOO-577'), $this->anything());

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertSame([], $out['results'], 'nothing to ship');
		$this->assertSame(0, $out['total'], 'the envelope must not advertise results it cannot deliver');
	}

	/**
	 * The guard above must stay narrow: a page that carries rows keeps OR's
	 * global total, because that is the only "there are more pages" signal the
	 * envelope has. Guards against over-correcting WOO-577 into a pagination
	 * outage.
	 */
	public function testTotalOnAPageThatCarriesRowsIsLeftAlone(): void {
		$publicationRow = [
			'@self' => ['id' => 'pub-1', 'slug' => 'p1', 'schema' => 1],
			'title' => 'A publication',
		];
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [$publicationRow], 'total' => 42, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertCount(1, $out['results']);
		$this->assertSame(42, $out['total'], 'pagination signal must survive the WOO-577 guard');
	}

	/**
	 * WOO-577 follow-up: the guard must NOT fire on an ordinary page past the end
	 * of the results. A caller asking for `_offset=40` of 31 real matches gets
	 * `{results: [], total: 31}` from a perfectly healthy search — zeroing that
	 * would make `total` collapse on the last page of every paginated query, and a
	 * UI that redraws its count per response would show "0 results" for a search
	 * that found 31.
	 *
	 * @dataProvider provideLaterPageParams
	 *
	 * @param array $paginationParams The pagination params that place the request past page one.
	 */
	public function testTotalSurvivesAnEmptyPagePastTheEnd(array $paginationParams): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 31, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults(
			$this->withDefaultCatalog($paginationParams),
			$fake
		);

		$this->assertSame([], $out['results']);
		$this->assertSame(31, $out['total'], 'an empty page past the end is ordinary — total must not be zeroed');
	}

	/**
	 * Pagination params that place a request beyond the first page.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function provideLaterPageParams(): array {
		return [
			'explicit offset' => [['_offset' => 40, '_limit' => 10]],
			'page two' => [['_page' => 2, '_limit' => 10]],
			'page two, no limit' => [['_page' => 2]],
			'offset without limit' => [['_offset' => 5]],
		];
	}

	/**
	 * The guard still fires where it was written to: the FIRST page, where
	 * `results: []` with a non-zero total and no local drops cannot be explained
	 * by an offset. `_offset: 0` and `_page: 1` are the first page too.
	 *
	 * @dataProvider provideFirstPageParams
	 *
	 * @param array $paginationParams Params that still address page one.
	 */
	public function testTotalIsZeroedOnAnImpossibleFirstPage(array $paginationParams): void {
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [], 'total' => 8, 'facets' => [], 'facetable' => []],
		];

		$out = $this->service->assemblePublicSearchResults(
			$this->withDefaultCatalog($paginationParams),
			$fake
		);

		$this->assertSame([], $out['results']);
		$this->assertSame(0, $out['total'], 'OR reported rows it did not return on page one — report 0');
	}

	/**
	 * Params that all mean "start at the beginning".
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function provideFirstPageParams(): array {
		return [
			'no pagination params' => [[]],
			'explicit offset zero' => [['_offset' => 0]],
			'page one' => [['_page' => 1]],
			'page one with limit' => [['_page' => 1, '_limit' => 10]],
		];
	}

	/**
	 * Invoke a private/protected method by name via reflection.
	 *
	 * @param string $method Method name.
	 * @param array $args Positional arguments.
	 *
	 * @return mixed
	 */
	private function invokePrivate(string $method, array $args): mixed {
		$ref = new ReflectionClass($this->service);
		$m = $ref->getMethod($method);
		$m->setAccessible(true);
		return $m->invokeArgs($this->service, $args);
	}

	// -------------------------------------------------------------------------
	// publication-translations REQ-PTR-002: the visitor's language.
	// -------------------------------------------------------------------------

	/**
	 * A fake of OpenRegister's request-scoped LanguageService recording what
	 * it is told, wired into the container.
	 *
	 * @return object The fake.
	 */
	private function wireLanguageService(): object {
		$fake = new class {
			/** @var list<string> */
			public array $accepted = [];
			public ?string $preferred = null;
			public ?string $source = null;
			public bool $fallback = false;

			public function setAcceptedLanguages(array $languages): void {
				$this->accepted = $languages;
			}

			public function setPreferredLanguage(string $language): void {
				$this->preferred = $language;
			}

			public function setRequestedLanguageSource(string $source): void {
				$this->source = $source;
			}

			public function getPreferredLanguage(): string {
				return $this->preferred ?? 'nl';
			}

			public function isFallbackUsed(): bool {
				return $this->fallback;
			}
		};
		$this->container->method('get')->willReturnCallback(
			static function (string $id) use ($fake): object {
				if ($id === 'OCA\OpenRegister\Service\LanguageService') {
					return $fake;
				}

				throw new \RuntimeException('unexpected service ' . $id);
			}
		);

		return $fake;
	}

	/**
	 * `_lang` wins over Accept-Language, and the header's tags go to OpenRegister in q-order.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testTheVisitorsLanguageIsPassedToOpenRegister(): void {
		$fake = $this->wireLanguageService();

		$served = $this->service->getVisitorLanguage()->applyVisitorLanguage(
			queryParams: ['_lang' => 'en'],
			acceptLanguage: 'de;q=0.5, fr, *;q=0.1'
		);

		$this->assertSame('en', $served);
		$this->assertSame('en', $fake->preferred);
		$this->assertSame('query', $fake->source);
		$this->assertSame(['fr', 'de'], $fake->accepted);

		$headerOnly = $this->service->getVisitorLanguage()->applyVisitorLanguage(queryParams: [], acceptLanguage: 'en-GB,en;q=0.8');
		$this->assertSame('en-GB', $headerOnly);
		$this->assertSame('header', $fake->source);
		$this->assertSame(['en-GB', 'en'], $fake->accepted);

		$alias = $this->service->getVisitorLanguage()->visitorLanguage(queryParams: ['language' => 'de'], acceptLanguage: 'en');
		$this->assertSame(['language' => 'de', 'source' => 'query', 'accepted' => ['en']], $alias);
	}

	/**
	 * A nonsense tag is skipped, never refused: the read falls through to the
	 * header, and without one to Dutch.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testAnInvalidTagFallsBackToDutch(): void {
		$fake = $this->wireLanguageService();

		$served = $this->service->getVisitorLanguage()->applyVisitorLanguage(queryParams: ['_lang' => 'xx-!!'], acceptLanguage: '');

		$this->assertSame('nl', $served);
		$this->assertSame('nl', $fake->preferred);
		$this->assertSame('default', $fake->source);
		$this->assertSame([], $fake->accepted);

		$this->assertSame(
			'en',
			$this->service->getVisitorLanguage()->visitorLanguage(queryParams: ['_lang' => '!!'], acceptLanguage: 'en, ??')['language']
		);
		$this->assertSame(
			'nl',
			$this->service->getVisitorLanguage()->visitorLanguage(queryParams: [], acceptLanguage: '*, en;q=0')['language']
		);
	}

	/**
	 * The answer names the language OpenRegister served, Dutch as the source,
	 * and says when a field fell back to Dutch.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testTheLanguageHeadersComeFromOpenRegister(): void {
		$fake = $this->wireLanguageService();
		$this->service->getVisitorLanguage()->applyVisitorLanguage(queryParams: [], acceptLanguage: 'en');

		$this->assertSame(
			['Content-Language' => 'en', 'X-Source-Language' => 'nl'],
			$this->service->getVisitorLanguage()->languageHeaders()
		);

		$fake->fallback = true;
		$this->assertSame('true', $this->service->getVisitorLanguage()->languageHeaders()['X-Content-Language-Fallback']);
	}

	/**
	 * Without OpenRegister's language service the read stays Dutch and says so.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function testWithoutTheLanguageServiceTheReadStaysDutch(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('no openregister'));

		$this->assertSame('nl', $this->service->getVisitorLanguage()->applyVisitorLanguage(queryParams: ['_lang' => 'en'], acceptLanguage: 'en'));
		$this->assertSame(
			['Content-Language' => 'nl', 'X-Source-Language' => 'nl'],
			$this->service->getVisitorLanguage()->languageHeaders()
		);
	}
	// -------------------------------------------------------------------------
	// api-says-what-it-filtered — each filter records itself where it applies.
	// -------------------------------------------------------------------------

	/**
	 * The service over this test's container, with a collector.
	 *
	 * @param AppliedFilters $filters The collector.
	 *
	 * @return PublicationQueryService The service.
	 */
	private function serviceWithFilters(AppliedFilters $filters): PublicationQueryService {
		return new PublicationQueryService(
			container: $this->container,
			config: $this->config,
			logger: $this->logger,
			appliedFilters: $filters,
		);
	}

	/**
	 * The names recorded, in order.
	 *
	 * @param AppliedFilters $filters The collector.
	 *
	 * @return array<int, string> The names.
	 */
	private static function recordedNames(AppliedFilters $filters): array {
		return array_column($filters->all(), 'name');
	}

	/**
	 * Two archived publications dropped from the page are counted as archivedExcluded (REQ-ASF-001).
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function testTheArchivedDropIsRecorded(): void {
		$filters = new AppliedFilters();
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			[
				'results' => [
					['@self' => ['id' => 'a1', 'schema' => 1], 'status' => 'archived'],
					['@self' => ['id' => 'live', 'schema' => 1], 'status' => 'published'],
					['@self' => ['id' => 'a2', 'schema' => 1], 'status' => 'archived'],
				],
				'total' => 3,
				'facets' => [],
				'facetable' => [],
			],
		];

		$out = $this->serviceWithFilters($filters)->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);

		$this->assertSame(['live'], array_map(static fn (array $row): string => $row['@self']['id'], $out['results']));
		$entries = array_column($filters->all(), null, 'name');
		$this->assertSame(2, $entries['archivedExcluded']['value']);
		$this->assertSame('Archived publications are never shown on a public list.', $entries['archivedExcluded']['reason']);
	}

	/**
	 * A search with no archived rows and no caller scope keys claims only the
	 * anonymous evaluation and the catalogue scope.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function testAFilterThatDidNotApplyIsNotListed(): void {
		$filters = new AppliedFilters();
		$fake = $this->wireHappyPath();
		$fake->queuedResponses = [
			['results' => [['@self' => ['id' => 'live', 'schema' => 1], 'status' => 'published']], 'total' => 1, 'facets' => [], 'facetable' => []],
		];

		$this->serviceWithFilters($filters)->assemblePublicSearchResults($this->withDefaultCatalog(['_search' => 'x']), $fake);

		$this->assertSame(['publicOnly', 'catalogScope'], self::recordedNames($filters));
		$entries = array_column($filters->all(), null, 'name');
		$this->assertTrue($entries['publicOnly']['value']);
		// Without a RegisterMapper the scope falls back to the ids.
		$this->assertSame(['schemas' => ['1', '2'], 'registers' => ['1']], $entries['catalogScope']['value']);
	}

	/**
	 * A caller's scope keys on the search are named as callerScopeIgnored.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function testTheSearchReportsTheStrippedCallerScope(): void {
		$filters = new AppliedFilters();
		$fake = $this->wireHappyPath();

		$this->serviceWithFilters($filters)->assemblePublicSearchResults($this->withDefaultCatalog($this->callerScopeOverride()), $fake);

		$entries = array_column($filters->all(), null, 'name');
		$this->assertSame(
			['register', 'schema', '_register', '_schemas', '@self.register', '@self.registers', '@self.schema', '@self.schemas'],
			$entries['callerScopeIgnored']['value']
		);
	}

	/**
	 * On an OpenRegister without the anonymous scope, publicOnly is claimed only
	 * for an anonymous caller, because a signed-in read is not public-only.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function testWithoutTheAnonymousScopePublicOnlyFollowsTheCaller(): void {
		$fake = new FakeLegacySearchObjectService();
		$this->wireHappyPath();

		$signedIn = $this->createMock(\OCP\IUserSession::class);
		$signedIn->method('getUser')->willReturn($this->createMock(\OCP\IUser::class));
		$filters = new AppliedFilters();
		(new PublicationQueryService(container: $this->container, userSession: $signedIn, config: $this->config, logger: $this->logger, appliedFilters: $filters))
			->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);
		$this->assertNotContains('publicOnly', self::recordedNames($filters));

		$anonymous = $this->createMock(\OCP\IUserSession::class);
		$anonymous->method('getUser')->willReturn(null);
		$filters = new AppliedFilters();
		(new PublicationQueryService(container: $this->container, userSession: $anonymous, config: $this->config, logger: $this->logger, appliedFilters: $filters))
			->assemblePublicSearchResults($this->withDefaultCatalog(), $fake);
		$this->assertContains('publicOnly', self::recordedNames($filters));
	}

	/**
	 * The catalogue index query records its scope and the stripped caller keys,
	 * and the anonymous read-rule guard records publicOnly; a signed-in guard does not.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function testTheCatalogueQueryAndTheGuardRecordTheirFilters(): void {
		$filters = new AppliedFilters();
		$this->container->method('get')->willThrowException(new \RuntimeException('no mappers'));
		$service = $this->serviceWithFilters($filters);

		$service->buildCatalogSearchQuery(
			catalog: ['schemas' => [28, 29], 'registers' => [20]],
			queryParams: ['_schemas' => [56], 'q' => 'x'],
			objectService: new FakeSearchObjectService()
		);
		$this->assertSame(['callerScopeIgnored', 'catalogScope'], self::recordedNames($filters));
		$this->assertSame(['schemas' => ['28', '29'], 'registers' => ['20']], $filters->all()[1]['value']);

		$signedIn = $this->createMock(\OCP\IUserSession::class);
		$signedIn->method('getUser')->willReturn($this->createMock(\OCP\IUser::class));
		$signedInFilters = new AppliedFilters();
		(new PublicationQueryService(container: $this->container, userSession: $signedIn, appliedFilters: $signedInFilters))
			->applySchemaScopeReadRuleGuard(schemaIds: [28]);
		$this->assertSame([], $signedInFilters->all());

		$anonymousFilters = new AppliedFilters();
		(new PublicationQueryService(container: $this->container, appliedFilters: $anonymousFilters))
			->applySchemaScopeReadRuleGuard(schemaIds: []);
		$this->assertSame(['publicOnly'], self::recordedNames($anonymousFilters));
	}
}
