<?php

/**
 * OpenCatalogi Catalogi Controller.
 *
 * Controller for handling catalog-related operations in the OpenCatalogi app.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/catalogs/spec.md
 * @spec openspec/specs/catalogs/spec.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Service\CallerScope;
use OCA\OpenCatalogi\Service\ObjectServiceBridge;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

/**
 * Controller for handling catalog-related operations.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) One over the limit since index() strips caller scope via CallerScope (WOO-581).
 */
class CatalogiController extends Controller {
	use AnswersCrossOriginListRequests;
	use ResolvesRegisterConfiguration;
	use SendsListCorsHeaders;

	/**
	 * CatalogiController constructor.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request The request object.
	 * @param CatalogiServiceInterface $catalogiService The catalogi service.
	 * @param IAppConfig $config App configuration interface.
	 * @param ContainerInterface $container Server container for DI.
	 * @param IAppManager $appManager App manager.
	 * @param CorsSettings $cors Allowed CORS methods, headers and max age.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly CatalogiServiceInterface $catalogiService,
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly CorsSettings $cors = new CorsSettings(),
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Attempts to retrieve the OpenRegister ObjectService from the container.
	 *
	 * @return ObjectServiceBridge The ObjectService.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function getObjectService(): ObjectServiceBridge {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return new ObjectServiceBridge(objectService: $this->container->get('OCA\OpenRegister\Service\ObjectService'));
		}

		throw new RuntimeException('OpenRegister service is not available.');
	}//end getObjectService()

	/**
	 * Get the schema and register configuration for catalogs.
	 *
	 * Resolved through OpenRegister's RegisterResolverService (no empty-string
	 * fallback); an unconfigured `catalog_register`/`catalog_schema` raises
	 * MissingConfigException which the caller converts to a 503.
	 *
	 * @return array<string, string> Array containing schema and register configuration.
	 *
	 * @throws \RuntimeException When OpenRegister is unavailable.
	 * @throws \OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException When a context key is unconfigured.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md (Requirement: Adopt RegisterResolverService)
	 */
	private function getCatalogConfiguration(): array {
		return $this->resolveRegisterConfiguration(registerKey: 'catalog_register', schemaKey: 'catalog_schema');
	}//end getCatalogConfiguration()

	// Generous, as for every preflightedCors() in this app: the browser sends
	// this OPTIONS request BEFORE each cross-origin call it makes. A ceiling
	// tight enough to bite here would break ordinary cross-origin use rather
	// than an attack.
	/**
	 * Implements a preflighted CORS response for OPTIONS requests.
	 *
	 * @return Response The CORS response.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/cross-origin-api-access/spec.md#requirement-answer-cors-preflight-requests-on-public-api-controllers-cor-001
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		return $this->withListPreflightHeaders(response: new Response());
	}//end preflightedCors()

	/**
	 * Retrieve a list of publications based on all available catalogs.
	 *
	 * @return JSONResponse JSON response containing the list of publications.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::strip() is a pure function over the query (WOO-581)
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function index(): JSONResponse {
		// Get catalog configuration from settings (resolved via OpenRegister; 503 if unconfigured).
		try {
			$catalogConfig = $this->getCatalogConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		// Retrieve all request parameters.
		$requestParams = $this->request->getParams();

		// Build search query for searchObjectsPaginated.
		$searchQuery = $this->getObjectService()->buildSearchQuery($requestParams);

		// The configured scope below wins for the rows, but OR's facet path reads
		// `@self.schemas ?? _schemas` first; drop every caller scope key (WOO-581).
		$searchQuery = CallerScope::strip(query: $searchQuery);

		// Constrain the query to the configured catalog register/schema.
		// Set the top-level _register/_schema keys directly: the @self keys produced
		// by buildSearchQuery are overwritten/normalized downstream, so the configured
		// scope must be pinned via the magic-mapper routing keys to actually take effect.
		if (empty($catalogConfig['schema']) === false) {
			$searchQuery['_schema'] = $catalogConfig['schema'];
			$searchQuery['@self']['schema'] = $catalogConfig['schema'];
		}

		if (empty($catalogConfig['register']) === false) {
			$searchQuery['_register'] = $catalogConfig['register'];
			$searchQuery['@self']['register'] = $catalogConfig['register'];
		}

		// An unlisted catalog (listed is not true) is reachable by link but not
		// advertised: anonymous callers only get listed ones, as on /api/search.
		// Signed-in users (the management UI) keep seeing every catalog RBAC allows.
		if ($this->isAnonymousCaller() === true) {
			$searchQuery['listed'] = true;
		}

		// Fetch catalog objects using searchObjectsPaginated.
		// _rbac: true enforces schema authorization rules (anonymous callers only see
		// what RBAC permits); multitenancy is left enabled so org scoping is not bypassed.
		$result = $this->getObjectService()->searchObjectsPaginated(
			query: $searchQuery,
			_rbac: true,
			deleted: false
		);

		// Visibility is governed by OpenRegister RBAC (the catalog schema grants the public
		// group read only when published <= $now); the search above runs with _rbac: true.
		// Add CORS headers for public API access (#735 — never reflect arbitrary Origin).
		$response = new JSONResponse($result);
		return $this->withListCorsHeaders(response: $response);
	}//end index()

	/**
	 * Whether the caller is anonymous. Fails closed: an unresolvable session counts as anonymous.
	 *
	 * @return bool True when no user is signed in.
	 *
	 * @spec exclude Visibility helper for the unlisted-catalog filter; no domain behaviour.
	 */
	private function isAnonymousCaller(): bool {
		try {
			return $this->container->get(\OCP\IUserSession::class)->getUser() === null;
		} catch (\Throwable $e) {
			return true;
		}

	}//end isAnonymousCaller()

	/**
	 * Retrieve a list of catalogs based on provided filters and parameters.
	 *
	 * @param string|integer $id The ID of the catalog to use as a filter.
	 *
	 * @return JSONResponse JSON response containing the list of catalogs.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function show(string|int $id): JSONResponse {
		// Get all objects using the catalog's registers and schemas as filters.
		$response = $this->catalogiService->index($id);

		// Add CORS headers for public API access (#735 — never reflect arbitrary Origin).
		return $this->withListCorsHeaders(response: $response);
	}//end show()
}//end class
