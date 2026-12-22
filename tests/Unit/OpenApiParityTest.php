<?php

/**
 * OpenCatalogi OpenAPI/routes parity test.
 *
 * Guards against `openapi.json` rotting: every `@PublicPage`/`#[PublicPage]`
 * route registered in `appinfo/routes.php` (for controllers owned by this
 * app) must appear as a documented `(verb, path)` pair in `openapi.json`,
 * and vice versa, modulo the explicit reason-bearing allowlists below.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/public-api-openapi-document/specs/api-documentation/spec.md#requirement-public-routes-and-documented-paths-cannot-drift-api-doc-002
 */

declare(strict_types=1);

namespace Unit;

use OCA\OpenCatalogi\Middleware\Support\StandardProtocolPaths;
use OCA\OpenCatalogi\Service\AppliedFilters;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Bidirectional parity test between `appinfo/routes.php` and `openapi.json`.
 *
 * @spec openspec/changes/public-api-openapi-document/specs/api-documentation/spec.md#requirement-public-routes-and-documented-paths-cannot-drift-api-doc-002
 */
class OpenApiParityTest extends TestCase {
	/**
	 * The route prefix that the document's server URL carries.
	 *
	 * @var string
	 */
	private const SERVER_BASE = '/api';

	/**
	 * `appinfo/routes.php` entries whose `name` is a fully-qualified,
	 * non-app-owned controller class (the OpenRegister AppHost engine
	 * generics — dashboard SPA shell, per-user preferences, Prometheus
	 * metrics, health check; ADR-040). These are not `OCA\OpenCatalogi\
	 * Controller\*` classes, are not composer-loadable from this app's test
	 * process (OpenRegister is a sibling app, not a dependency — see
	 * `tests/bootstrap-unit.php`), and are documented as part of the
	 * engine's own observability contract, not this app's bespoke public
	 * API. Every routes.php entry whose `name` contains a namespace
	 * separator MUST be listed here with a reason, or the test fails —
	 * this keeps a future engine-route addition from silently vanishing
	 * from parity coverage.
	 *
	 * @var array<string, string> Route `name` => reason.
	 */
	private const ENGINE_OWNED_ROUTES = [
		'OCA\OpenCatalogi\AppHost\Controller\GenericDashboard#page' => self::REASON_ENGINE_DASHBOARD,
		'OCA\OpenCatalogi\AppHost\Controller\GenericDashboard#catchAll' => self::REASON_ENGINE_DASHBOARD_CATCHALL,
		'OCA\OpenCatalogi\AppHost\Controller\GenericPreferences#getPreference' => self::REASON_ENGINE_PREFERENCES,
		'OCA\OpenCatalogi\AppHost\Controller\GenericPreferences#setPreference' => self::REASON_ENGINE_PREFERENCES,
		'OCA\OpenCatalogi\AppHost\Controller\GenericMetrics#index' => self::REASON_ENGINE_METRICS,
		'OCA\OpenCatalogi\AppHost\Controller\GenericHealth#index' => self::REASON_ENGINE_HEALTH,
		'OCA\OpenCatalogi\AppHost\Controller\GenericStore#search' => self::REASON_ENGINE_STORE,
		'OCA\OpenCatalogi\AppHost\Controller\GenericStore#install' => self::REASON_ENGINE_STORE,
	];

	/**
	 * Reason: engine-owned store search and install.
	 *
	 * @var string
	 */
	private const REASON_ENGINE_STORE = 'Marketplace store search and install served by OpenRegister\'s GenericStoreController '
		. '(ADR-080, ADR-114 Decision 4); the engine documents the store contract, not this app.';

	/**
	 * Reason: engine-owned dashboard SPA shell.
	 *
	 * @var string
	 */
	private const REASON_ENGINE_DASHBOARD = 'Dashboard SPA shell served by OpenRegister\'s shared AppHost engine '
		. '(ADR-040); an HTML template response, not a JSON API endpoint, and not app-owned code.';

	/**
	 * Reason: engine-owned SPA history-mode catch-all.
	 *
	 * @var string
	 */
	private const REASON_ENGINE_DASHBOARD_CATCHALL = 'SPA history-mode catch-all delegating to the same '
		. 'engine-owned page() action as GenericDashboard#page.';

	/**
	 * Reason: engine-owned per-user preferences.
	 *
	 * @var string
	 */
	private const REASON_ENGINE_PREFERENCES = 'Generic per-user preference storage (shared nextcloud-vue widgets) '
		. 'served by the AppHost engine; not this app\'s own controller.';

	/**
	 * Reason: engine-owned admin-only Prometheus metrics.
	 *
	 * @var string
	 */
	private const REASON_ENGINE_METRICS = 'Admin-only Prometheus metrics endpoint served by the AppHost engine; '
		. 'observability contract, not the anonymous public API surface.';

	/**
	 * Reason: engine-owned anonymous health check.
	 *
	 * @var string
	 */
	private const REASON_ENGINE_HEALTH = 'Anonymous health check served by OpenRegister\'s shared AppHost engine '
		. '(ADR-040); documented as part of that engine\'s own observability contract, not this app\'s bespoke '
		. 'public API. Follow-up per the public-api-openapi-document proposal\'s "out of scope" section.';

	/**
	 * Documented `openapi.json` `(METHOD path)` pairs that intentionally have
	 * no directly-corresponding `@PublicPage` route entry — none at present;
	 * kept for the next drift that needs a reasoned exception rather than a
	 * silent one.
	 *
	 * @var array<string, string> `"METHOD path"` => reason.
	 */
	private const DOC_ONLY_ALLOWLIST = [];

	/**
	 * Load `appinfo/routes.php` and return its `routes` array.
	 *
	 * @return array<int, array<string, mixed>> The route entries.
	 */
	private function loadRoutes(): array {
		$routes = include __DIR__ . '/../../appinfo/routes.php';

		// The declared routes. Each one's /api/v1/ alias is the same route under
		// the document's versioned server, pinned by ApiPathAliasesTest.
		return array_values(
			array_filter(
				$routes['routes'],
				static fn (array $route): bool => str_ends_with((string) ($route['postfix'] ?? ''), 'v1') === false
			)
		);
	}//end loadRoutes()

	/**
	 * Load `openapi.json`, or another document beside it, as an associative array.
	 *
	 * @param string $file The document's file name in the repository root.
	 *
	 * @return array<string, mixed> The decoded document.
	 */
	private function loadOpenApiDocument(string $file = 'openapi.json'): array {
		$raw = file_get_contents(filename: __DIR__ . '/../../' . $file);
		$this->assertIsString(actual: $raw, message: $file . ' must be readable');

		$decoded = json_decode(json: $raw, associative: true);
		$this->assertIsArray(actual: $decoded, message: $file . ' must parse as JSON');

		return $decoded;
	}//end loadOpenApiDocument()

	/**
	 * Read the `<version>` from `appinfo/info.xml`.
	 *
	 * Deliberately reads the file itself and parses the resulting *string*, rather
	 * than calling `simplexml_load_file()`. When this suite runs inside a real
	 * Nextcloud tree (`phpunit.xml` → `tests/bootstrap.php` → `lib/base.php`),
	 * `OC::init()` installs a process-wide libxml external-entity loader that
	 * returns null for every resource (`lib/base.php`, "prevent any XML processing
	 * from loading external entities"). libxml routes the *main document* of
	 * `simplexml_load_file()` through that same loader, so the call fails with
	 * "Failed to load external entity because the resolver function returned null"
	 * and returns false — for an entirely well-formed local file. Parsing an
	 * already-read string uses libxml's in-memory path, which the loader does not
	 * intercept, so this works identically in a bare checkout and inside a booted
	 * Nextcloud.
	 *
	 * @return string The app version string.
	 */
	private function loadInfoXmlVersion(): string {
		$raw = file_get_contents(__DIR__ . '/../../appinfo/info.xml');
		$this->assertIsString($raw, 'appinfo/info.xml must be readable');

		$xml = simplexml_load_string($raw);
		$this->assertNotFalse($xml, 'appinfo/info.xml must parse as XML');

		return (string)$xml->version;
	}//end loadInfoXmlVersion()

	/**
	 * Convert an NC route path template to its OpenAPI path-template
	 * equivalent. NC's `{param}` route placeholders already use OpenAPI's
	 * own template syntax; the conversion only drops the `/api` prefix that
	 * the document's server URL already carries (design decision D1).
	 *
	 * @param string $ncUrl The NC route `url` value.
	 *
	 * @return string The OpenAPI path template.
	 */
	private function ncPathToOpenApiPath(string $ncUrl): string {
		if (str_starts_with($ncUrl, self::SERVER_BASE.'/') === true) {
			return substr($ncUrl, strlen(self::SERVER_BASE));
		}

		return $ncUrl;
	}//end ncPathToOpenApiPath()

	/**
	 * Determine whether a controller method is public (carries `@PublicPage`
	 * as a docblock tag, or `#[PublicPage]` as a PHP attribute).
	 *
	 * @param ReflectionMethod $method The method to inspect.
	 *
	 * @return boolean True when the method is publicly (anonymously) reachable.
	 */
	private function isPublicPageMethod(ReflectionMethod $method): bool {
		$docComment = $method->getDocComment();
		// Match `@PublicPage` only as an actual docblock tag (start of a `*`-prefixed
		// line), not as a substring of prose — e.g. ListingsController::add()'s
		// docblock explains it "Dropped @PublicPage and @NoCSRFRequired" in a
		// sentence, which a naive str_contains() would misread as the tag itself.
		if ($docComment !== false && preg_match('/^\s*\*\s*@PublicPage\b/m', $docComment) === 1) {
			return true;
		}

		foreach ($method->getAttributes() as $attribute) {
			$name = $attribute->getName();
			$lastBackslash = strrpos($name, '\\');
			$offset = 0;
			if ($lastBackslash !== false) {
				$offset = ($lastBackslash + 1);
			}

			$shortName = substr($name, $offset);
			if ($shortName === 'PublicPage') {
				return true;
			}
		}

		return false;
	}//end isPublicPageMethod()

	/**
	 * Build the set of `"METHOD path"` pairs that MUST be documented: every
	 * `appinfo/routes.php` entry for an app-owned controller (`name` without
	 * a namespace separator) whose target method carries `@PublicPage`.
	 *
	 * @return array<string, array{route: string, class: string, method: string}> Map of `"METHOD path"` => provenance.
	 */
	private function collectExpectedPublicRoutes(): array {
		$expected = [];

		foreach ($this->loadRoutes() as $route) {
			$name = $route['name'];

			if (str_contains($name, '\\') === true) {
				$this->assertArrayHasKey(
					key: $name,
					array: self::ENGINE_OWNED_ROUTES,
					message: 'Fully-qualified route "' . $name . '" is not app-owned and is missing a reason '
						. 'in OpenApiParityTest::ENGINE_OWNED_ROUTES — add one so it is either '
						. 'consciously excluded or (if it belongs to this app) reflected upon instead.'
				);
				continue;
			}

			[$shortName, $methodName] = explode('#', $name, 2);
			$className = 'OCA\\OpenCatalogi\\Controller\\' . ucfirst($shortName) . 'Controller';

			$this->assertTrue(
				class_exists($className) === true,
				'Controller class "' . $className . '" for route "' . $name . '" does not exist.'
			);

			$method = new ReflectionMethod($className, $methodName);

			if ($this->isPublicPageMethod($method) === false) {
				continue;
			}

			// An HTML page (the public value-lists page) is not part of the JSON API this
			// document describes; its JSON twin is documented on its own route.
			$returns = $method->getReturnType();
			if ($returns instanceof \ReflectionNamedType === true
				&& is_a($returns->getName(), \OCP\AppFramework\Http\TemplateResponse::class, true) === true
			) {
				continue;
			}

			$verb = strtoupper((string)$route['verb']);
			$path = $this->ncPathToOpenApiPath((string)$route['url']);
			$key = $verb . ' ' . $path;

			$expected[$key] = [
				'route' => $name,
				'class' => $className,
				'method' => $methodName,
			];
		}//end foreach

		return $expected;
	}//end collectExpectedPublicRoutes()

	/**
	 * Build the set of `"METHOD path"` pairs actually documented in
	 * `openapi.json`.
	 *
	 * @return array<string, true> Map of `"METHOD path"` => true.
	 */
	private function collectDocumentedRoutes(): array {
		$paths = array_merge(
			($this->loadOpenApiDocument()['paths'] ?? []),
			($this->loadOpenApiDocument(file: 'openapi.standards.json')['paths'] ?? [])
		);
		$documented = [];

		foreach ($paths as $path => $operations) {
			foreach (array_keys($operations) as $verb) {
				if (in_array($verb, ['get', 'post', 'put', 'patch', 'delete', 'options'], true) === false) {
					continue;
				}

				$documented[strtoupper($verb) . ' ' . $path] = true;
			}
		}

		return $documented;
	}//end collectDocumentedRoutes()

	/**
	 * Every `@PublicPage` route must be documented, and every documented
	 * path must correspond to a real `@PublicPage` route (modulo
	 * `DOC_ONLY_ALLOWLIST`).
	 *
	 * @spec openspec/changes/public-api-openapi-document/specs/api-documentation/spec.md#requirement-public-routes-and-documented-paths-cannot-drift-api-doc-002
	 *
	 * @return void
	 */
	public function testPublicRoutesAndDocumentedPathsMatchBidirectionally(): void {
		$expected = $this->collectExpectedPublicRoutes();
		$documented = $this->collectDocumentedRoutes();

		$missingFromDoc = array_diff(array_keys($expected), array_keys($documented));
		$missingLines = array_map(
			static fn (string $key): string => '  - ' . $key . ' (route "' . $expected[$key]['route'] . '", '
				. $expected[$key]['class'] . '::' . $expected[$key]['method'] . '())',
			$missingFromDoc
		);
		$this->assertSame(
			expected: [],
			actual: array_values($missingFromDoc),
			message: "Public route(s) missing from openapi.json:\n" . implode("\n", $missingLines)
		);

		$extraInDoc = array_diff(array_keys($documented), array_keys($expected));
		$extraInDoc = array_values(
			array_filter(
				$extraInDoc,
				static fn (string $key): bool => array_key_exists($key, self::DOC_ONLY_ALLOWLIST) === false
			)
		);
		$extraLines = array_map(static fn (string $key): string => '  - ' . $key, $extraInDoc);
		$this->assertSame(
			expected: [],
			actual: $extraInDoc,
			message: "openapi.json documents path(s) with no corresponding @PublicPage route (and no allowlist reason):\n"
				. implode("\n", $extraLines)
		);

	}//end testPublicRoutesAndDocumentedPathsMatchBidirectionally()

	/**
	 * `openapi.json`'s `info.version` MUST equal `appinfo/info.xml`'s
	 * `<version>` (the shipped file's baseline; serve-time substitution in
	 * `ApiDocumentationController` covers installed-but-not-rebuilt
	 * instances — design decision D2).
	 *
	 * @spec openspec/changes/public-api-openapi-document/specs/api-documentation/spec.md#requirement-accurate-openapi-31-document-describes-the-public-api-api-doc-001
	 *
	 * @return void
	 */
	public function testDocumentVersionMatchesInfoXml(): void {
		$document = $this->loadOpenApiDocument();

		$this->assertSame($this->loadInfoXmlVersion(), $document['info']['version']);

	}//end testDocumentVersionMatchesInfoXml()

	/**
	 * The document must carry OpenCatalogi's real metadata — no leftover
	 * template content from another app.
	 *
	 * @spec openspec/changes/public-api-openapi-document/specs/api-documentation/spec.md#requirement-accurate-openapi-31-document-describes-the-public-api-api-doc-001
	 *
	 * @return void
	 */
	public function testDocumentMetadataIsAccurateAndForeignStubIsGone(): void {
		$document = $this->loadOpenApiDocument();

		$this->assertSame('OpenCatalogi', $document['info']['title']);
		$this->assertSame('EUPL-1.2', $document['info']['license']['name']);

		$raw = file_get_contents(__DIR__ . '/../../openapi.json');
		$this->assertStringNotContainsStringIgnoringCase('dsonextcloud', $raw);
		$this->assertStringNotContainsStringIgnoringCase('"agpl"', $raw);

		foreach (array_keys($document['paths']) as $path) {
			$this->assertStringNotContainsStringIgnoringCase('dsonextcloud', $path);
		}

	}//end testDocumentMetadataIsAccurateAndForeignStubIsGone()

	/**
	 * `openapi.json` must parse as valid JSON with a non-empty `paths` map —
	 * a cheap smoke test that fails loudly (rather than via a confusing
	 * downstream diff) if the file is ever hand-edited into invalid JSON.
	 *
	 * @return void
	 */
	public function testDocumentParsesAndHasPaths(): void {
		$document = $this->loadOpenApiDocument();

		$this->assertArrayHasKey('paths', $document);
		$this->assertNotEmpty($document['paths']);
		$this->assertSame(expected: '3.0.3', actual: $document['openapi']);

	}//end testDocumentParsesAndHasPaths()

	/**
	 * openapi.json names the versioned API root and describes no standard
	 * protocol path; openapi.standards.json names the unversioned base and
	 * describes only those.
	 *
	 * @return void
	 */
	public function testTheServerIsVersionedAndProtocolPathsKeepTheirBase(): void {
		$document  = $this->loadOpenApiDocument();
		$standards = $this->loadOpenApiDocument(file: 'openapi.standards.json');

		$this->assertStringEndsWith(suffix: '/apps/opencatalogi/api/v1', string: $document['servers'][0]['url']);
		$this->assertStringEndsWith(suffix: '/apps/opencatalogi/api', string: $standards['servers'][0]['url']);
		foreach (array_keys($document['paths']) as $path) {
			$this->assertFalse(condition: StandardProtocolPaths::matches(path: self::SERVER_BASE.$path), message: $path.' belongs in openapi.standards.json');
		}

		foreach (array_keys($standards['paths']) as $path) {
			$this->assertTrue(condition: StandardProtocolPaths::matches(path: self::SERVER_BASE.$path), message: $path.' is not a standard protocol path');
		}
	}//end testTheServerIsVersionedAndProtocolPathsKeepTheirBase()

	/**
	 * Every documented public list route of the four list controllers documents
	 * `appliedFilters` on its 200 response, as the shared `AppliedFilters` component,
	 * and that component names exactly the entries the collector can answer.
	 *
	 * The list routes are found the way AppliedFiltersResponseTest finds them: a GET
	 * of PublicationsController, SearchController, ThemesController or
	 * FederationController without `{id}` in its path, documented in `openapi.json`
	 * or, for the federation list, in `openapi.standards.json`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/api-documentation/spec.md#requirement-the-openapi-document-describes-appliedfilters-on-every-list-response-req-asf-004
	 */
	public function testEveryListResponseDocumentsAppliedFilters(): void {
		$documents = [$this->loadOpenApiDocument(), $this->loadOpenApiDocument(file: 'openapi.standards.json')];
		foreach ($documents as $document) {
			$schemas = ($document['components']['schemas'] ?? []);
			$this->assertArrayHasKey(key: 'AppliedFilters', array: $schemas);
			$entry = $schemas['AppliedFilters']['items'];
			$this->assertSame(expected: 'array', actual: $schemas['AppliedFilters']['type']);
			$this->assertSame(expected: ['name', 'value', 'reason'], actual: $entry['required']);
			$this->assertSame(
				expected: array_merge(AppliedFilters::NAMES, [AppliedFilters::UNKNOWN['name']]),
				actual: $entry['properties']['name']['enum']
			);
		}

		$checked = [];
		foreach ($this->collectExpectedPublicRoutes() as $key => $route) {
			[$controller] = explode('#', $route['route']);
			[$verb, $path] = explode(' ', $key, 2);
			if (in_array($controller, ['publications', 'search', 'themes', 'federation'], true) === false
				|| $verb !== 'GET'
				|| str_contains($path, '{id}') === true
			) {
				continue;
			}

			// The route is documented in one of the two documents; its refs resolve in that one.
			$document = $documents[0];
			if (isset($document['paths'][$path]) === false) {
				$document = $documents[1];
			}

			$schema = ($document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema'] ?? []);
			$this->assertTrue(
				condition: $this->documentsAppliedFilters(schema: $schema, schemas: ($document['components']['schemas'] ?? [])),
				message: $key . ' does not document appliedFilters on its 200 response'
			);
			$checked[] = $key;
		}//end foreach

		sort($checked);
		$this->assertSame(expected: ['GET /federation/publications', 'GET /search', 'GET /themes', 'GET /{catalogSlug}'], actual: $checked);
	}//end testEveryListResponseDocumentsAppliedFilters()

	/**
	 * Whether a response schema, following `$ref` and `allOf`, has a required
	 * `appliedFilters` property that is the `AppliedFilters` component.
	 *
	 * @param array<string, mixed> $schema  The schema.
	 * @param array<string, mixed> $schemas The document's component schemas.
	 *
	 * @return bool
	 */
	private function documentsAppliedFilters(array $schema, array $schemas): bool {
		if (isset($schema['$ref']) === true) {
			$name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
			return $this->documentsAppliedFilters(schema: ($schemas[$name] ?? []), schemas: $schemas);
		}

		$ref = ($schema['properties']['appliedFilters']['$ref'] ?? null);
		if ($ref === '#/components/schemas/AppliedFilters' && in_array('appliedFilters', ($schema['required'] ?? []), true) === true) {
			return true;
		}

		foreach (($schema['allOf'] ?? []) as $part) {
			if ($this->documentsAppliedFilters(schema: $part, schemas: $schemas) === true) {
				return true;
			}
		}

		return false;
	}//end documentsAppliedFilters()
}//end class
