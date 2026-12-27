<?php

/**
 * OpenCatalogi Themes Controller.
 *
 * Controller for handling theme-related operations in the OpenCatalogi app.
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
 * @spec openspec/specs/content-management/spec.md
 * @spec openspec/specs/content-management/spec.md
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\AppliedFilters;
use OCA\OpenCatalogi\Service\Subject\SubjectPublications;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Controller for handling theme-related operations.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *   Catching DoesNotExistException in show() takes the coupling count from 12 to 13.
 *   The six sibling controllers that resolve OpenRegister objects — including
 *   ListingsController and PublicationsController, whose scoped-find() shape show()
 *   now follows — already carry this suppression for the same reason. Dropping the
 *   catch to keep a design metric one point lower would leave a public JSON route
 *   answering an unknown identifier with an HTML 500.
 */
class ThemesController extends Controller {
	use ResolvesRegisterConfiguration;
	use ListsConfiguredObjects;

	/**
	 * ThemesController constructor.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request The request object.
	 * @param IAppConfig $config App configuration interface.
	 * @param OpenRegisterLookupInterface $registers Resolves the configured register pair and OpenRegister's ObjectService.
	 * @param CorsSettings $cors Allowed CORS methods, headers and max age.
	 * @param SubjectPublications|null $subjects Lists and counts the public publications under a subject.
	 * @param AppliedFilters|null $appliedFilters The request's collector of applied filters (REQ-ASF-001).
	 */
	public function __construct(
		$appName,
		IRequest $request,
		// Read by the cross-origin traits, which a file-scoped analysis does not load.
		// @phpstan-ignore property.onlyWritten
		private readonly IAppConfig $config,
		private readonly OpenRegisterLookupInterface $registers,
		// Read by the cross-origin traits, which a file-scoped analysis does not load.
		// @phpstan-ignore property.onlyWritten
		private readonly CorsSettings $cors = new CorsSettings(),
		?SubjectPublications $subjects = null,
		private readonly ?AppliedFilters $appliedFilters = null,
	) {
		parent::__construct(appName: $appName, request: $request);
		$this->subjects = ($subjects ?? new SubjectPublications(registers: $registers));

	}//end __construct()

	/**
	 * Lists and counts the public publications under a subject.
	 *
	 * @var SubjectPublications
	 */
	private readonly SubjectPublications $subjects;

	/**
	 * The keys a featured subject answers with (REQ-SUB-002).
	 */
	private const FEATURED_KEYS = ['id', 'slug', 'title', 'summary', 'description', 'image', 'url', 'isExternal', 'featuredOrder'];

	/**
	 * The most featured subjects one answer lists.
	 */
	private const FEATURED_LIMIT = 100;

	/**
	 * Attempts to retrieve the OpenRegister ObjectService from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The ObjectService.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		return $this->registers->installedObjectService();
	}//end getObjectService()

	/**
	 * Get the schema and register configuration for themes.
	 *
	 * Resolved through OpenRegister's RegisterResolverService (no empty-string
	 * fallback); an unconfigured `theme_register`/`theme_schema` raises
	 * MissingConfigException which the caller converts to a 503.
	 *
	 * @return array<string, string> Array containing schema and register configuration.
	 *
	 * @throws \RuntimeException When OpenRegister is unavailable.
	 * @throws \OCA\OpenRegister\Service\Resolver\Exception\MissingConfigException When a context key is unconfigured.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md (Requirement: Adopt RegisterResolverService)
	 */
	private function getThemeConfiguration(): array {
		return $this->resolveRegisterConfiguration(registerKey: 'theme_register', schemaKey: 'theme_schema');
	}//end getThemeConfiguration()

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
	 * Get all themes with pagination support.
	 *
	 * @return JSONResponse The JSON response containing the list of themes.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppliedFilters::forResponse() is a pure fail-closed reader.
	 *
	 * @spec openspec/specs/content-management/spec.md
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function index(): JSONResponse {
		// Get theme configuration from settings (resolved via OpenRegister; 503 if unconfigured).
		try {
			$themeConfig = $this->getThemeConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		if ($this->request->getParam('featured') === 'true') {
			return $this->publicJsonResponse(data: $this->featuredSubjects(themeConfig: $themeConfig));
		}

		$query = $this->scopedSearchQuery(objectConfig: $themeConfig, appliedFilters: $this->appliedFilters);
		$result = $this->getObjectService()->searchObjectsPaginated($query, _rbac: true, _multitenancy: false);

		// Visibility governed by RBAC on the search above (_rbac: true); rbac=true
		// enforces schema authorization, multi=false allows public theme access.
		$responseData = $this->paginatedResponseData(result: $result);
		$responseData['appliedFilters'] = AppliedFilters::forResponse(appliedFilters: $this->appliedFilters);

		return $this->publicJsonResponse(data: $responseData);
	}//end index()

	/**
	 * Get a specific theme by its ID.
	 *
	 * @param string|integer $id The ID of the theme to retrieve.
	 *
	 * @return JSONResponse The JSON response containing the theme details.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/specs/content-management/spec.md
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function show(string|int $id): JSONResponse {
		// Get theme configuration from settings (resolved via OpenRegister; 503 if
		// unconfigured), exactly as index() does.
		try {
			$themeConfig = $this->getThemeConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		$data = $this->findSubject(id: $id, themeConfig: $themeConfig);

		// An identifier that is not a theme and one that does not exist at all are the
		// same answer here. Unhandled, the lookup surfaced as a 500 rendering Nextcloud's
		// HTML error page on a public JSON route.
		if ($data === null) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		$subjectId = $this->subjectId(subject: $data);
		$data['publicationsUrl'] = '/index.php/apps/opencatalogi/api/themes/'.rawurlencode($subjectId).'/publications';
		$data['publicationCount'] = $this->subjects->countPublic(subjectId: $subjectId);

		return $this->publicJsonResponse(data: $data);
	}//end show()

	/**
	 * The publications filed under a subject, as the anonymous public read returns them.
	 *
	 * @param string $id The subject's id, uuid or slug.
	 *
	 * @return JSONResponse The paginated publications, or 404 for an unknown subject.
	 *
	 * @NoCSRFRequired
	 * @PublicPage
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-a-subject-lists-what-is-filed-under-it-req-sub-003
	 */
	#[AnonRateLimit(limit: 120, period: 60)]
	public function publications(string $id): JSONResponse {
		try {
			$themeConfig = $this->getThemeConfiguration();
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		$subject = $this->findSubject(id: $id, themeConfig: $themeConfig);
		if ($subject === null) {
			return new JSONResponse(['error' => 'Not Found'], 404);
		}

		$limit = (int)($this->request->getParam('_limit') ?? 20);
		$page = (int)($this->request->getParam('_page') ?? 1);

		return $this->publicJsonResponse(data: $this->subjects->listPublic(subjectId: $this->subjectId(subject: $subject), limit: $limit, page: $page));
	}//end publications()

	/**
	 * The featured subjects, ordered by `featuredOrder` then `title`, each with
	 * the count of its public publications (REQ-SUB-002).
	 *
	 * @param array<string, string> $themeConfig The theme register and schema.
	 *
	 * @return array{results: array<int, array<string, mixed>>, total: int}
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-the-featured-subjects-are-served-for-the-portal-req-sub-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function featuredSubjects(array $themeConfig): array {
		$subjects = [];
		foreach ($this->featuredRows(themeConfig: $themeConfig) as $row) {
			$subject = $this->subjectData(row: $row);
			if (($subject['featured'] ?? false) === true) {
				$subjects[] = $this->featuredEntry(subject: $subject);
			}
		}

		usort(
			$subjects,
			static fn (array $left, array $right): int => [(int)($left['featuredOrder'] ?? PHP_INT_MAX), (string)($left['title'] ?? '')]
				<=> [(int)($right['featuredOrder'] ?? PHP_INT_MAX), (string)($right['title'] ?? '')]
		);

		return ['results' => $subjects, 'total' => count($subjects)];
	}//end featuredSubjects()

	/**
	 * The rows of the theme register and schema marked featured, at most the featured limit.
	 *
	 * @param array<string, string> $themeConfig The theme register and schema.
	 *
	 * @return array<int, mixed> The rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function featuredRows(array $themeConfig): array {
		$result = $this->getObjectService()->searchObjectsPaginated(
			[
				'@self' => ['register' => $themeConfig['register'], 'schema' => $themeConfig['schema']],
				'featured' => true,
				'_limit' => self::FEATURED_LIMIT,
			],
			_rbac: true,
			_multitenancy: false
		);

		return ($result['results'] ?? []);
	}//end featuredRows()

	/**
	 * A featured subject's card: its featured keys, its id and the count of its public publications.
	 *
	 * @param array<string, mixed> $subject The subject.
	 *
	 * @return array<string, mixed> The card.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function featuredEntry(array $subject): array {
		$featured = [];
		foreach (self::FEATURED_KEYS as $key) {
			$featured[$key] = ($subject[$key] ?? null);
		}

		$featured['id'] = $this->subjectId(subject: $subject);
		$featured['publicationCount'] = $this->subjects->countPublic(subjectId: $featured['id']);
		return $featured;
	}//end featuredEntry()

	/**
	 * A subject by id, uuid or slug, inside the theme register and schema, or null.
	 *
	 * @param string|integer        $id          The identifier.
	 * @param array<string, string> $themeConfig The theme register and schema.
	 *
	 * @return array<string, mixed>|null The subject.
	 *
	 * @spec openspec/changes/archive/2026-11-25-subjects-as-first-class-records/specs/subjects/spec.md#requirement-a-subject-lists-what-is-filed-under-it-req-sub-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function findSubject(string|int $id, array $themeConfig): ?array {
		$theme = $this->findById(id: $id, themeConfig: $themeConfig);
		if ($theme === null && self::isSlug(id: $id) === true) {
			$theme = $this->findBySlug(slug: $id, themeConfig: $themeConfig);
		}

		if ($theme === null) {
			return null;
		}

		return $this->subjectData(row: $theme);
	}//end findSubject()

	/**
	 * Whether the identifier has the shape of a slug: lowercase words joined by single hyphens.
	 *
	 * @param string|integer $id The identifier.
	 *
	 * @return bool
	 *
	 * @psalm-assert-if-true string $id
	 */
	private static function isSlug(string|int $id): bool {
		return is_string($id) === true && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id) === 1;
	}//end isSlug()

	/**
	 * A subject by id or uuid, inside the theme register and schema, or null.
	 *
	 * Scope the lookup to the theme register/schema. Without them, find() falls back
	 * to OpenRegister's findAcrossAllMagicTables() path and resolves the identifier in
	 * ANY register on the instance, and this route is @PublicPage, so that was an
	 * unauthenticated read of arbitrary objects.
	 *
	 * `_rbac: true` was never sufficient on its own: OpenRegister grants read by
	 * default on a schema that declares no authorization block, which is the state of
	 * most registers on a shared instance.
	 *
	 * @param string|integer        $id          The identifier.
	 * @param array<string, string> $themeConfig The theme register and schema.
	 *
	 * @return mixed The found object, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function findById(string|int $id, array $themeConfig): mixed {
		try {
			return $this->getObjectService()->find(
				$id,
				new ObjectFindOptions(register: $themeConfig['register'], schema: $themeConfig['schema']),
				_rbac: true,
				_multitenancy: false
			);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}//end findById()

	/**
	 * A subject by slug, inside the theme register and schema, or null.
	 *
	 * Only a row whose slug is exactly the identifier answers: a filter the
	 * register does not apply must never resolve another subject.
	 *
	 * @param string                $slug        The slug.
	 * @param array<string, string> $themeConfig The theme register and schema.
	 *
	 * @return array<string, mixed>|null The subject, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function findBySlug(string $slug, array $themeConfig): ?array {
		$query = ['@self' => ['register' => $themeConfig['register'], 'schema' => $themeConfig['schema']], 'slug' => $slug, '_limit' => 1];
		$bySlug = $this->getObjectService()->searchObjectsPaginated($query, _rbac: true, _multitenancy: false);
		$candidate = $this->subjectData(row: ($bySlug['results'][0] ?? null));
		if (($candidate['slug'] ?? null) !== $slug) {
			return null;
		}

		return $candidate;
	}//end findBySlug()

	/**
	 * A subject row as an array.
	 *
	 * @param mixed $row An OpenRegister row: an entity or an array.
	 *
	 * @return array<string, mixed> The subject.
	 */
	private function subjectData(mixed $row): array {
		if ($row instanceof \OCP\AppFramework\Db\Entity) {
			return $row->jsonSerialize();
		}

		if (is_array($row) === false) {
			return [];
		}

		return $row;
	}//end subjectData()

	/**
	 * The uuid publications file a subject under.
	 *
	 * @param array<string, mixed> $subject The subject.
	 *
	 * @return string The uuid, or an empty string when the row carries none.
	 */
	private function subjectId(array $subject): string {
		return (string)($subject['@self']['id'] ?? ($subject['id'] ?? ''));
	}//end subjectId()
}//end class
