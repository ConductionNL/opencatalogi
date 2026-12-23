<?php

/**
 * OpenCatalogi Listings Controller.
 *
 * Controller for handling listing-related operations in the OpenCatalogi app.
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
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\DirectoryServiceInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Settings\OpenCatalogiAdmin;
use OCA\OpenRegister\Exception\ValidationException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * Controller for handling Listing-related operations.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyMethods) one cohesive class; splitting it is its own change (opencatalogi main-green 2026-12-23)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) one cohesive class; the units are already small (opencatalogi main-green 2026-12-23)
 */
class ListingsController extends Controller {
	use AnswersCrossOriginListRequests;
	use ResolvesRegisterConfiguration;

	/**
	 * Constructor for ListingsController.
	 *
	 * @param string $appName The name of the app
	 * @param IRequest $request The request object
	 * @param IAppConfig $config The app configuration
	 * @param OpenRegisterLookupInterface $registers Resolves the configured register pair and OpenRegister's ObjectService.
	 * @param DirectoryServiceInterface $directoryService The directory service
	 * @param IL10N $l10n Localization service
	 * @param IUserSession $userSession The user session
	 * @param LoggerInterface $logger PSR-3 logger
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IAppConfig $config,
		private readonly OpenRegisterLookupInterface $registers,
		private readonly DirectoryServiceInterface $directoryService,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly ?LoggerInterface $logger = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Attempts to retrieve the OpenRegister ObjectService from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The OpenRegister ObjectService if available, null otherwise.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		return $this->registers->installedObjectService();
	}//end getObjectService()

	/**
	 * Get the register and schema configuration for listings.
	 *
	 * Resolved through the shared trait, which raises MissingConfigException when
	 * either key is unconfigured instead of handing back `''`. That distinction is
	 * the whole point: an empty string is not "no scope requested", it is "scope
	 * requested and lost", and every caller below treats it as fatal.
	 *
	 * @return array<string, string> Array containing register and schema configuration.
	 *
	 * @throws \RuntimeException When OpenRegister is unavailable.
	 * @throws \OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException When a context key is unconfigured.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md (Requirement: Adopt RegisterResolverService)
	 */
	private function getListingConfiguration(): array {
		return $this->resolveRegisterConfiguration(registerKey: 'listing_register', schemaKey: 'listing_schema');
	}//end getListingConfiguration()

	/**
	 * The listing register and schema, or the 503 answer when they are not configured.
	 *
	 * @return array<string, string>|JSONResponse The configuration, or the refusal.
	 */
	private function listingConfigurationOrRefusal(): array|JSONResponse {
		try {
			return $this->getListingConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}
	}//end listingConfigurationOrRefusal()

	/**
	 * The 404 answer for a listing id that is not in the listing register and schema.
	 *
	 * @return JSONResponse The not-found response.
	 */
	private function listingNotFoundResponse(): JSONResponse {
		return new JSONResponse(
			data: ['success' => false, 'message' => $this->l10n->t('Listing not found in scope')],
			statusCode: Http::STATUS_NOT_FOUND
		);
	}//end listingNotFoundResponse()

	/**
	 * Implements a preflighted CORS response for OPTIONS requests.
	 *
	 * @return Response The CORS response.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/cross-origin-api-access/spec.md
	 */
	#[AnonRateLimit(limit: 240, period: 60)]
	public function preflightedCors(): Response {
		$response = new Response();
		$this->addAllowedOriginHeaders(response: $response);
		$response->addHeader('Access-Control-Allow-Methods', 'PUT, POST, GET, DELETE, PATCH');
		$response->addHeader('Access-Control-Max-Age', '1728000');
		$response->addHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept');
		$response->addHeader('Access-Control-Allow-Credentials', 'false');

		return $response;
	}//end preflightedCors()

	/**
	 * Retrieve a list of listings based on provided filters and parameters.
	 *
	 * @return JSONResponse JSON response containing the list of listings and total count
	 * @throws DoesNotExistException|MultipleObjectsReturnedException|ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-11-28-file-management/tasks.md#task-6.5
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function index(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['message' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		// Retrieve all request parameters.
		$requestParams = $this->request->getParams();

		// FAIL-CLOSED, and this is the reason the endpoint is written this way.
		//
		// This method used to read both keys with an `''` default and then build
		// the `@self` filter under `if (empty($schema) === false || empty($register)
		// === false)`. When BOTH keys were unset that condition was false, so no
		// `@self` key was added at all and searchObjectsPaginated() ran with an
		// unconstrained query — returning every object the caller may read across
		// EVERY register and schema on the instance, served from /api/listings as
		// though they were listings. The partial case leaked too: register set,
		// schema empty scoped to the register and ignored the schema entirely.
		//
		// The endpoint is #[NoAdminRequired], so that is a scope loss available to
		// any authenticated user on a not-yet-configured instance. destroy() below
		// already refuses to run scope-less for exactly this reason ("OR's
		// $hasScope check silently disables scoping"); index() was the same defect
		// on the read side, unguarded.
		//
		// Resolving through the trait makes an unconfigured context a 503 that
		// names the missing key, so the unscoped branch is unreachable rather than
		// merely unlikely.
		try {
			$listingConfig = $this->getListingConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		$query = $this->listingQuery(listingConfig: $listingConfig, requestParams: $requestParams);

		// Fetch listing objects using searchObjectsPaginated (handles pagination internally).
		$data = $this->getObjectService()->searchObjectsPaginated($query);

		// Return JSON response.
		return new JSONResponse($data);
	}//end index()

	/**
	 * The listing search, always scoped to the configured listing register and
	 * schema, with the caller's other filters and its pagination.
	 *
	 * @param array{register: mixed, schema: mixed} $listingConfig The configured listing register and schema.
	 * @param array<string, mixed>                  $requestParams The request parameters.
	 *
	 * @return array<string, mixed> The query for searchObjectsPaginated.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function listingQuery(array $listingConfig, array $requestParams): array {
		// Build query for searchObjectsPaginated, always scoped.
		$query = [
			'@self' => [
				'schema' => $listingConfig['schema'],
				'register' => $listingConfig['register'],
			],
		];

		$query = array_merge($query, $this->requestedFilters(requestParams: $requestParams));

		// Add pagination and other params.
		if (isset($requestParams['limit']) === true) {
			$query['_limit'] = (int)$requestParams['limit'];
		}

		if (isset($requestParams['offset']) === true) {
			$query['_offset'] = (int)$requestParams['offset'];
		}

		return $query;
	}//end listingQuery()

	/**
	 * Retrieve a specific listing by its ID.
	 *
	 * @param string|integer $id The ID of the listing to retrieve
	 *
	 * @return JSONResponse JSON response containing the requested listing
	 * @throws DoesNotExistException|MultipleObjectsReturnedException|ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/changes/archive/2026-11-20-dashboard/specs/dashboard/spec.md#requirement-cors-must-be-supported-on-listing-and-directory-endpoints-dir-008
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function show(string|int $id): JSONResponse {
		// DIR-008: an external OpenCatalogi frontend reads this answer from another
		// origin, so every answer carries the CORS headers, the 404 and 503 too.
		return $this->withShowCorsHeaders(response: $this->listing(id: $id));
	}//end show()

	/**
	 * The answer of show(): the listing, a 404 out of scope, or a 503 when unconfigured.
	 *
	 * @param string|integer $id The ID of the listing to retrieve
	 *
	 * @return JSONResponse The answer, without CORS headers.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function listing(string|int $id): JSONResponse {
		// Get listing register/schema from configuration; 503 if unconfigured.
		// An `''` here would reach OR's setRegister('') and surface as an uncaught
		// DoesNotExistException — a 500 that tells an operator nothing.
		try {
			$listingConfig = $this->getListingConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		// Fetch the listing object by its ID with register/schema context.
		$options = new ObjectFindOptions(register: $listingConfig['register'], schema: $listingConfig['schema']);
		try {
			$object = $this->getObjectService()->find($id, $options);
		} catch (DoesNotExistException $e) {
			return $this->listingNotFoundResponse();
		}

		// Convert to array if it is an Entity.
		$data = $object;
		if ($object instanceof \OCP\AppFramework\Db\Entity) {
			$data = $object->jsonSerialize();
		}

		// Return the listing as a JSON response.
		return new JSONResponse($data);
	}//end listing()

	/**
	 * Add the CORS headers of the public listing read to an answer (DIR-008).
	 *
	 * The origin follows the `cors_allowed_origins` allowlist, as the preflight
	 * does; an arbitrary Origin is never reflected.
	 *
	 * @param JSONResponse $response The answer.
	 *
	 * @return JSONResponse The answer with the CORS headers.
	 *
	 * @spec openspec/changes/archive/2026-11-20-dashboard/specs/dashboard/spec.md#requirement-cors-must-be-supported-on-listing-and-directory-endpoints-dir-008
	 */
	private function withShowCorsHeaders(JSONResponse $response): JSONResponse {
		$response->addHeader('Access-Control-Allow-Origin', $this->resolveAllowedOrigin());
		$response->addHeader('Access-Control-Allow-Methods', 'GET, OPTIONS');
		$response->addHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept');
		$response->addHeader('Access-Control-Allow-Credentials', 'false');

		return $response;
	}//end withShowCorsHeaders()

	/**
	 * Save the new listing object; a payload the listing schema refuses is the caller's error.
	 *
	 * @param array<string, mixed> $allowed       The allow-listed listing fields.
	 * @param array<string, mixed> $listingConfig The configured listing register and schema.
	 *
	 * @return mixed|JSONResponse The saved object, or the 400 answer.
	 */
	private function saveNewListing(array $allowed, array $listingConfig): mixed {
		try {
			$object = $this->getObjectService()->saveObject(
				object: $allowed,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $listingConfig['register'], schema: $listingConfig['schema']))
			);
		} catch (ValidationException $e) {
			return new JSONResponse(
				data: ['message' => $this->l10n->t('Invalid listing'), 'error' => $e->getMessage()],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return $object;
	}//end saveNewListing()

	/**
	 * The stored listing, or the 404 answer when there is none.
	 *
	 * @param string|integer       $id            The listing id.
	 * @param array<string, mixed> $listingConfig The configured listing register and schema.
	 *
	 * @return mixed|JSONResponse The stored listing, or the 404 answer.
	 */
	private function existingListing(string|int $id, array $listingConfig): mixed {
		try {
			return $this->getObjectService()->find(
				$id,
				new ObjectFindOptions(register: $listingConfig['register'], schema: $listingConfig['schema'])
			);
		} catch (DoesNotExistException $e) {
			return $this->listingNotFoundResponse();
		}
	}//end existingListing()

	/**
	 * The request's filters without the scope keys.
	 *
	 * @param array<string, mixed> $requestParams The request parameters.
	 *
	 * @return array<string, mixed> The filters that may join the query.
	 */
	private function requestedFilters(array $requestParams): array {
		$filters = [];
		// Add any additional filters from request params.
		//
		// `@self` IS ON THE DENYLIST, and leaving it off re-opened the exact scope
		// loss the comment above says was closed. The denylist used to name only
		// the top-level `schema` and `register` keys — but the scope built four
		// lines up lives under `@self`, and `$query[$key] = $value` ASSIGNS rather
		// than merges. So `?filters[@self][register]=7&filters[@self][schema]=12`
		// replaced the whole scope block, and /api/listings became an
		// arbitrary-register reader for any authenticated user. OpenRegister's own
		// RBAC still applies underneath, but it grants read by default on any
		// schema that declares no `authorization` block, so on a default instance
		// that is not a meaningful backstop.
		if (isset($requestParams['filters']) === true) {
			foreach ($requestParams['filters'] as $key => $value) {
				if (in_array($key, ['schema', 'register', '@self']) === false) {
					$filters[$key] = $value;
				}
			}
		}

		return $filters;
	}//end requestedFilters()

	/**
	 * The directory guard and sync of a listing.
	 *
	 * @return ListingDirectories The helper.
	 */
	private function directories(): ListingDirectories {
		return new ListingDirectories(directoryService: $this->directoryService, l10n: $this->l10n, logger: $this->logger);
	}//end directories()

	/**
	 * Create a new listing. Admin-only, allow-listed (LST-003 / harden-listings-admin-write-surface):
	 * mirrors update()'s posture — `#[AuthorizedAdminSetting]` gates entry and
	 * `CREATABLE_LISTING_FIELDS` gates the payload, so a non-admin cannot do via POST
	 * what the PUT hardening already forbids (registering a listing with an arbitrary
	 * `directory` URL is a federation-topology change).
	 *
	 * @return JSONResponse The response containing the created listing object.
	 * @throws DoesNotExistException|MultipleObjectsReturnedException|ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-1
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function create(): JSONResponse {
		// Allow-list: only CREATABLE_LISTING_FIELDS may be persisted (mirrors update()'s
		// UPDATABLE_LISTING_FIELDS posture) — off-list fields are silently dropped so the
		// response shows what stuck without leaking mass-assignment probes as errors.
		$allowed = $this->allowedFields(data: $this->request->getParams(), fields: self::CREATABLE_LISTING_FIELDS);

		// A listing must never be persisted with an outbound target that fails the
		// same SSRF guard syncDirectory() applies before fetching it (WOO-513).
		$refusal = $this->directories()->urlRefusal(listing: $allowed);
		if ($refusal !== null) {
			return $refusal;
		}

		// Get listing register/schema from configuration; 503 if unconfigured.
		// Writing with an empty pair would let OR resolve the target scope from
		// whatever its own defaults are, which is not the same thing as "the
		// listing register".
		$listingConfig = $this->listingConfigurationOrRefusal();
		if ($listingConfig instanceof JSONResponse) {
			return $listingConfig;
		}

		$object = $this->saveNewListing(allowed: $allowed, listingConfig: $listingConfig);
		if ($object instanceof JSONResponse) {
			return $object;
		}

		// Return the created object as a JSON response.
		return new JSONResponse($object);
	}//end create()

	/**
	 * The request fields on an allow-list; off-list fields are dropped.
	 *
	 * @param array<string, mixed> $data   The request parameters.
	 * @param list<string>         $fields The allow-list.
	 *
	 * @return array<string, mixed> The allow-listed fields.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function allowedFields(array $data, array $fields): array {
		return array_intersect_key($data, array_flip($fields));
	}//end allowedFields()

	/**
	 * A stored object as an array: an entity serialised, anything else cast.
	 *
	 * @param mixed $object The object OpenRegister returned.
	 *
	 * @return array<string, mixed> The object's data.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function objectData(mixed $object): array {
		if ($object instanceof \OCP\AppFramework\Db\Entity) {
			return $object->jsonSerialize();
		}

		return (array)$object;
	}//end objectData()

	/**
	 * PUT /api/listings/{id} allow-list. Directory-identity URLs and server-managed
	 * sync state (statusCode, lastSync, available) stay off deliberately: rebinding
	 * them would revive the federation-SSRF vector WOO-513 hardened. Widen with care.
	 *
	 * @var list<string>
	 */
	private const UPDATABLE_LISTING_FIELDS = [
		'title',
		'summary',
		'description',
		'integrationLevel',
		'default',
	];

	/**
	 * POST /api/listings allow-list (harden-listings-admin-write-surface). The
	 * UPDATABLE set plus the identity fields legitimately set at registration time:
	 * `directory` (validated against the SSRF guard below), `catalog`, `catalogusId` (the
	 * remote catalogue's UUID, required by the listing schema), `slug`, `status`.
	 *
	 * @var list<string>
	 */
	private const CREATABLE_LISTING_FIELDS = [
		'title',
		'summary',
		'description',
		'integrationLevel',
		'default',
		'directory',
		'catalog',
		'catalogusId',
		'slug',
		'status',
	];

	/**
	 * Save the stored listing with the allow-listed fields merged onto it, under the id as UUID.
	 *
	 * @param mixed                $existing      The stored listing.
	 * @param array<string, mixed> $allowed       The allow-listed fields of the request.
	 * @param array<string, mixed> $listingConfig The configured listing register and schema.
	 * @param string|integer       $id            The listing id.
	 *
	 * @return mixed The saved listing.
	 */
	private function saveMergedListing(mixed $existing, array $allowed, array $listingConfig, string|int $id): mixed {
		$merged = array_merge(self::objectData(object: $existing), $allowed);

		// Save the merged listing object with the id as UUID for update.
		$object = $this->getObjectService()->saveObject(
			object: $merged,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $listingConfig['register'], schema: $listingConfig['schema']),
				uuid: (string)$id
			)
		);

		return $object;
	}//end saveMergedListing()

	/**
	 * Update an existing listing. Admin-only (SB1/WF1 SSRF hardening, wave-12):
	 * `#[AuthorizedAdminSetting]` gates entry, `UPDATABLE_LISTING_FIELDS` gates the payload.
	 *
	 * @param string|integer $id The ID of the listing to update.
	 *
	 * @return JSONResponse The response containing the updated listing object.
	 * @throws DoesNotExistException|MultipleObjectsReturnedException|ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function update(string|int $id): JSONResponse {
		// Silently drops off-list keys — the response object shows what stuck so
		// callers see the delta without leaking mass-assignment probes as errors.
		$allowed = $this->allowedFields(data: $this->request->getParams(), fields: self::UPDATABLE_LISTING_FIELDS);

		// Get listing register/schema from configuration; 503 if unconfigured.
		$listingConfig = $this->listingConfigurationOrRefusal();
		if ($listingConfig instanceof JSONResponse) {
			return $listingConfig;
		}

		// Load the existing listing and merge the allow-listed PUT body onto
		// it. OR's saveObject() treats its input as the full record —
		// lifecycle hooks (e.g. "status must be a non-empty string") run
		// against the incoming payload, not against a server-side merge with
		// the stored object. A partial PUT therefore drops required fields
		// like `status` and trips HookStoppedException → 500. Pre-merging
		// here gives the endpoint real PATCH semantics: callers can send
		// only the fields they want to change without losing the rest of the
		// listing. The merge order is (existing, allowed) so allow-listed
		// fields win over stored values.
		$existing = $this->existingListing(id: $id, listingConfig: $listingConfig);
		if ($existing instanceof JSONResponse) {
			return $existing;
		}

		$object = $this->saveMergedListing(existing: $existing, allowed: $allowed, listingConfig: $listingConfig, id: $id);

		// Return the updated object as a JSON response.
		return new JSONResponse($object);
	}//end update()

	/**
	 * Delete a listing.
	 *
	 * Admin-only (SB1/WF1 SSRF hardening, wave-12): removing a peer is a
	 * federation-topology change; `#[AuthorizedAdminSetting]` also puts it on
	 * the delegated-admin audit trail.
	 *
	 * @param string|integer $id The ID of the listing to delete.
	 *
	 * @return JSONResponse The response indicating the result of the deletion.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface|\OCP\DB\Exception
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function destroy(string|int $id): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['message' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		// Scope the delete to (listing_register, listing_schema) so a UUID that
		// exists in the OpenRegister store under a DIFFERENT (register, schema)
		// pair — e.g. a catalog row whose UUID accidentally matches a listing's
		// UUID after a bad self-sync (see WOO-515 / WOO-516) — is NOT deleted
		// when the frontend clicks Remove on the Directory page. deleteObject()
		// scopes the DB delete AND the audit-trail entry to the caller's pair.
		//
		// FAIL-CLOSED: if either config key is empty, OR's `$hasScope` check
		// silently disables scoping (`register !== null && schema !== null`),
		// which reverts to the pre-fix behaviour. So we refuse the delete
		// outright rather than letting the defence quietly evaporate.
		[$listingRegister, $listingSchema] = $this->listingScope();
		if ($listingRegister === '' || $listingSchema === '') {
			return $this->scopelessDeleteRefusal(id: (string)$id);
		}

		// OR's ObjectService re-throws DoesNotExistException on scope-mismatch
		// to keep the "404 not in scope" contract; regular AppFramework
		// controllers don't get an auto-translation to HTTP 404 (verified
		// against OCS/Security/SameSiteCookie/RateLimiting middlewares), so
		// catch it here and return 404 explicitly.
		try {
			$removed = $this->deleteInScope(uuid: (string)$id, target: new ObjectFindTarget(register: $listingRegister, schema: $listingSchema)) === true;
			return $this->deletionResponse(removed: $removed);
		} catch (DoesNotExistException $e) {
			return $this->listingNotFoundResponse();
		}
	}//end destroy()

	/**
	 * The refusal of a delete when the listing register/schema are not configured.
	 *
	 * @param string $id The listing id the caller asked to delete.
	 *
	 * @return JSONResponse A 409 asking for the setup wizard.
	 */
	private function scopelessDeleteRefusal(string $id): JSONResponse {
		$this->logger?->warning(
			'[ListingsController::destroy] Refusing scope-less delete — listing_register/listing_schema not configured',
			['id' => $id]
		);
		return new JSONResponse(
			data: ['message' => $this->l10n->t('Listing register/schema is not configured. Run the setup wizard.')],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end scopelessDeleteRefusal()

	/**
	 * The configured listing register and schema; an empty string means not configured.
	 *
	 * @return array{0: string, 1: string} The register and the schema.
	 */
	private function listingScope(): array {
		return [
			$this->config->getValueString('opencatalogi', 'listing_register', ''),
			$this->config->getValueString('opencatalogi', 'listing_schema', ''),
		];
	}//end listingScope()

	/**
	 * Delete a listing object, scoped to the listing register and schema.
	 *
	 * @param string           $uuid   The listing uuid.
	 * @param ObjectFindTarget $target The listing register and schema the delete is scoped to.
	 *
	 * @return mixed The object service's answer; `true` when the object was removed.
	 *
	 * @throws DoesNotExistException When the uuid is not in the (register, schema) scope.
	 */
	private function deleteInScope(string $uuid, ObjectFindTarget $target): mixed {
		return $this->getObjectService()->deleteObject(
			new ObjectDeletion(
				uuid: $uuid,
				target: $target
			)
		);
	}//end deleteInScope()

	/**
	 * The answer to a delete. Both success and fall-through-404 carry a `message`
	 * field so consumers get a consistent shape across all exit paths of destroy()
	 * (the DoesNotExistException branch already does — PR #86 round-3 review).
	 *
	 * @param bool $removed Whether the listing was removed.
	 *
	 * @return JSONResponse 200 when removed, else 404.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function deletionResponse(bool $removed): JSONResponse {
		if ($removed === true) {
			return new JSONResponse(
				data: ['success' => true, 'message' => $this->l10n->t('Listing removed')],
				statusCode: Http::STATUS_OK
			);
		}

		return new JSONResponse(
			data: ['success' => false, 'message' => $this->l10n->t('Listing not found')],
			statusCode: Http::STATUS_NOT_FOUND
		);
	}//end deletionResponse()

	/**
	 * Synchronize a specific directory or all directories. Admin-only
	 * (harden-listings-admin-write-surface): on-demand outbound fetches against a
	 * caller-controllable URL are an admin operation; the hourly cron
	 * (`DirectoryService::doCronSync()`) covers everyone else and does not pass
	 * through this controller.
	 *
	 * When an ID is provided, the corresponding listing is looked up and its
	 * directory URL is synced. When no ID is provided, all known directories
	 * are synced (equivalent to a cron sync).
	 *
	 * @param string|null $id The ID of the listing whose directory to synchronize (optional).
	 *
	 * @return JSONResponse The response containing synchronization results.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function synchronise(?string $id = null): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['message' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			if ($id === null) {
				// Sync all known directories.
				return new JSONResponse($this->directoryService->doCronSync());
			}

			return $this->synchroniseListing(id: $id);
		} catch (\Exception $e) {
			return new JSONResponse(data: ['message' => $this->l10n->t('Synchronization failed') . ': ' . $e->getMessage()], statusCode: 500);
		}//end try
	}//end synchronise()

	/**
	 * The data of a stored listing, whether the store answers an entity or an array.
	 *
	 * @param string               $id            The listing id.
	 * @param array<string, mixed> $listingConfig The configured listing register and schema.
	 *
	 * @return array<string, mixed> The listing's own data.
	 */
	private function storedListingData(string $id, array $listingConfig): array {
		$object = $this->getObjectService()->find($id, new ObjectFindOptions(register: $listingConfig['register'], schema: $listingConfig['schema']));
		$objectData = $object;
		if ($object instanceof \OCP\AppFramework\Db\Entity) {
			$objectData = $object->jsonSerialize();
		}

		return ($objectData['object'] ?? $objectData);
	}//end storedListingData()

	/**
	 * Synchronise the directory of one listing.
	 *
	 * 503 if unconfigured, for the same reason as show(): an unscoped find() is
	 * not a narrower search, it is a different one.
	 *
	 * @param string $id The listing.
	 *
	 * @return JSONResponse The synchronisation result, or why it could not run.
	 *
	 * @throws \Exception When the lookup or the synchronisation fails.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function synchroniseListing(string $id): JSONResponse {
		try {
			$listingConfig = $this->getListingConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		$listingData = $this->storedListingData(id: $id, listingConfig: $listingConfig);
		$directoryUrl = $listingData['directory'] ?? null;
		if (empty($directoryUrl) === true) {
			return new JSONResponse(
				data: ['message' => $this->l10n->t('Listing has no directory URL configured')],
				statusCode: 400
			);
		}

		return new JSONResponse($this->directoryService->syncDirectory($directoryUrl));
	}//end synchroniseListing()

	/**
	 * Add a new listing from a URL. Admin-only (DIR-005 /
	 * harden-listings-admin-write-surface): `#[AuthorizedAdminSetting]` gates entry —
	 * the spec already declares this surface admin-only, and federation
	 * peer-registration must not be reachable by non-admins either, since an
	 * authenticated non-admin could otherwise register a hostile directory pointing
	 * to attacker-controlled URLs and chain it into the federation SSRF path (SB1 /
	 * WF1, wave-12). The explicit session guard below is kept as defence-in-depth.
	 * Dropped @PublicPage and @NoCSRFRequired.
	 *
	 * @return JSONResponse The response indicating the result of adding the listing.
	 *
	 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-2
	 */
	#[AuthorizedAdminSetting(settings: OpenCatalogiAdmin::class)]
	public function add(): JSONResponse {
		// Auth guard (SB1/WF1), kept as defence-in-depth alongside the admin gate
		// above: this endpoint registers a federation directory and must never be
		// anonymous — an unauthenticated caller could otherwise point it at an
		// attacker-controlled URL and chain it into the federation SSRF path.
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(
				data: ['message' => $this->l10n->t('Authentication required.')],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		// Get the URL parameter from the request.
		$url = $this->request->getParam('url');

		if (empty($url) === true) {
			return new JSONResponse(data: ['message' => $this->l10n->t('Property "url" is required')], statusCode: 400);
		}

		// Add the new listing by syncing the provided directory URL.
		return $this->directories()->register(url: $url);
	}//end add()
}//end class
