<?php

/**
 * Service for generating DIWOO-compliant sitemaps.
 *
 * Provides functionality for building sitemap indexes and publication sitemaps
 * following the DIWOO metadata standard for Dutch government document publication.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md
 * @spec openspec/specs/woo-compliance/spec.md
 * @spec openspec/specs/woo-compliance/spec.md
 * @spec openspec/specs/woo-compliance/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;
use OCA\OpenCatalogi\Contract\SitemapServiceInterface;
use OCA\OpenCatalogi\Http\XMLResponse;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Service for generating DIWOO-compliant sitemaps.
 *
 * Provides functionality for building sitemap indexes and publication sitemaps
 * following the DIWOO metadata standard.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 *
 * @spec openspec/specs/woo-compliance/spec.md
 *
 * @SuppressWarnings(PHPMD.TooManyMethods) The sitemap, its validator and the register side of the reconciliation share one request resolution.
 */
class SitemapService implements SitemapServiceInterface {

	/**
	 * The namespace attributes of the sitemap `urlset` root, in output order; the schema
	 * location is filled in from StandardsVersionService.
	 *
	 * @var array<string, string|null>
	 */
	private const DOCUMENTS_ATTRIBUTES = [
		'xmlns' => StandardsVersionService::SITEMAP_NAMESPACE,
		'xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance',
		'xmlns:diwoo' => StandardsVersionService::DIWOO_NAMESPACE,
		'xsi:schemaLocation' => null,
		'xmlns:xhtml' => 'http://www.w3.org/1999/xhtml',
		'xmlns:image' => 'http://www.google.com/schemas/sitemap-image/1.1',
		'xmlns:video' => 'http://www.google.com/schemas/sitemap-video/1.1',
		'xmlns:news' => 'http://www.google.com/schemas/sitemap-news/0.9',
	];

	/**
	 * Default maximum number of publications fetched per sitemap page.
	 *
	 * Overridable via the `sitemap_max_per_page` app-config key (see
	 * getMaxPerPage()). The constant is the shipped default only — operators
	 * tune the live value without a code change (audit Stream 4).
	 *
	 * @var int
	 */
	private const DEFAULT_MAX_PER_PAGE = 1000;

	/**
	 * App-config key that overrides DEFAULT_MAX_PER_PAGE.
	 *
	 * @var string
	 */
	private const CONFIG_MAX_PER_PAGE = 'sitemap_max_per_page';

	/**
	 * The reason a document the shipped DiWoo XSD refuses is reported with (REQ-WNO-002).
	 *
	 * @var string
	 */
	public const XSD_INVALID = 'xsd-invalid';

	/**
	 * Validates each rendered document against the shipped DiWoo XSD.
	 *
	 * @var DiwooXsdValidator
	 */
	private readonly DiwooXsdValidator $xsdValidator;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface
	 */
	private readonly LoggerInterface $logger;


	/**
	 * Constructor for SitemapService.
	 *
	 * @param OpenRegisterLookup $openRegister The guarded OpenRegister services
	 * @param SettingsService $settingsService The settings service
	 * @param InstanceSettings $instance The base URL and app configuration (operator-tunable page size)
	 * @param SitemapDocumentMapper $documentMapper Maps a file of a publication to its DiWoo document
	 * @param PublicationQueryService $queryService The SCH-PFTS-CAT-002 read-rule guard
	 * @param WooCategoryRegistry $categories The information categories, bundled plus local
	 * @param DiwooXsdValidator|null $xsdValidator Validates each rendered document against the shipped XSD (REQ-WNO-002)
	 * @param LoggerInterface|null $logger Logs a document held back for its XSD errors
	 * @param PipelineIncidents|null $incidents Tells the incident group about a refused sitemap or document (REQ-WNO-004)
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
		private readonly SettingsService $settingsService,
		private readonly InstanceSettings $instance,
		private readonly SitemapDocumentMapper $documentMapper,
		private readonly PublicationQueryService $queryService,
		private readonly WooCategoryRegistry $categories,
		?DiwooXsdValidator $xsdValidator = null,
		?LoggerInterface $logger = null,
		private readonly ?PipelineIncidents $incidents = null,
	) {
		$this->xsdValidator = ($xsdValidator ?? new DiwooXsdValidator());
		$this->logger = ($logger ?? new NullLogger());
	}//end __construct()

	/**
	 * The sitemap file names this instance serves, and the title each one carries.
	 *
	 * The categories are data (REQ-WIC-001), so this is a method over
	 * {@see WooCategoryRegistry} rather than the former `INFO_CAT` constant. A
	 * category an operator added appears here without a code change, and one the
	 * registry refused does not appear at all.
	 *
	 * @return array<string, string> File name → category title.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-information-categories-are-data-not-code-req-wic-001
	 */
	public function sitemapFiles(): array {
		return $this->categories->sitemapFiles();
	}//end sitemapFiles()

	/**
	 * Resolve the operator-configured maximum publications per sitemap page.
	 *
	 * Reads `sitemap_max_per_page` from IAppConfig, falling back to
	 * DEFAULT_MAX_PER_PAGE. Values below 1 are clamped to 1.
	 *
	 * @return int The effective per-page limit.
	 *
	 * @spec openspec/specs/opencatalogi-adopt-or-abstractions/spec.md (Requirement: Promote hardcoded constants)
	 */
	private function getMaxPerPage(): int {
		$value = $this->instance->intValue(self::CONFIG_MAX_PER_PAGE, self::DEFAULT_MAX_PER_PAGE);
		return max(1, $value);
	}//end getMaxPerPage()

	/**
	 * Attempts to retrieve the OpenRegister ObjectService from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The OpenRegister ObjectService if available, null otherwise.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		return $this->openRegister->installedService('OCA\OpenRegister\Service\ObjectService', 'OpenRegister service is not available.');
	}//end getObjectService()

	/**
	 * Attempts to retrieve the OpenRegister FileService from the container.
	 *
	 * @return \OCA\OpenRegister\Service\FileService|null The OpenRegister FileService if available, null otherwise.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function getFileService(): ?\OCA\OpenRegister\Service\FileService {
		return $this->openRegister->installedService('OCA\OpenRegister\Service\FileService', 'OpenRegister FileService is not available.');
	}//end getFileService()

	/**
	 * Build sitemap index based on woo category.
	 *
	 * Visibility is governed by RBAC in every search (_rbac: true): sitemaps
	 * expose only the published objects the public group may read.
	 *
	 * @param string $catalogSlug The catalog slug identifier.
	 * @param string $categoryCode The DIWOO category code.
	 *
	 * @return XMLResponse The sitemap index XML response.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function buildSitemapIndex(string $catalogSlug, string $categoryCode): XMLResponse {
		$objectService = $this->getObjectService();
		$request = new SitemapRequest(catalogSlug: $catalogSlug, categoryCode: $categoryCode);
		$error = $this->resolveSitemapRequest(request: $request, objectService: $objectService);
		if ($error !== null) {
			$this->raiseWhenRefused(request: $request, error: $error);
			return $error;
		}

		$request->queries = $this->sitemapQueries(request: $request);
		$builder = new SitemapIndexBuilder(objectService: $objectService, perPage: $this->getMaxPerPage());
		if ($request->queries === []) {
			return $builder->response(sitemaps: []);
		}

		return $builder->response(sitemaps: $builder->entries(queries: $request->queries, baseUri: $this->publicationsBaseUri(request: $request)));
	}//end buildSitemapIndex()

	/**
	 * The base URI of the category's paged publication sitemaps.
	 *
	 * @param SitemapRequest $request The resolved request, with its catalog.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function publicationsBaseUri(SitemapRequest $request): string {
		$baseUrl = $this->instance->baseUrl();
		return "$baseUrl/apps/opencatalogi/api/{$request->catalog->getSlug()}/sitemaps/{$request->categoryCode}/publications";
	}//end publicationsBaseUri()

	/**
	 * The mapped documents of the publications that pass the Woo-index XSD.
	 *
	 * A document the Woo-index would refuse is held back; validateDiwooOutput() reports it (REQ-DWP-004).
	 *
	 * @param iterable $publications The publications with their files.
	 * @param string   $catalogSlug  The catalog slug.
	 *
	 * @return array The documents to list.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SitemapDocumentRelations is a pure static helper.
	 */
	private function publishableDocuments(iterable $publications, string $catalogSlug): array {
		$documents = [];
		$apiBase = $this->instance->baseUrl() . '/apps/opencatalogi/api/' . rawurlencode($catalogSlug);
		foreach ($publications as $publication) {
			foreach (SitemapDocumentRelations::forPublication(publication: $publication, apiBase: $apiBase) as [$file, $relations]) {
				// A document the Woo-index would refuse is held back; validateDiwooOutput() reports it (REQ-DWP-004).
				$document = $this->documentMapper->mapComplete(publication: $publication, file: $file, relations: $relations);
				if ($document !== null && $this->passesXsd(entry: $document) === true) {
					$documents[] = $document;
				}
			}
		}

		return $documents;
	}//end publishableDocuments()

	/**
	 * Build sitemap based on woo publications.
	 *
	 * @param string $catalogSlug The catalog slug identifier.
	 * @param string $categoryCode The DIWOO category code.
	 * @param integer $page The page number to retrieve.
	 *
	 * @return XMLResponse The publications sitemap XML response.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SitemapDocumentRelations is a pure static helper.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md
	 */
	public function buildSitemap(string $catalogSlug, string $categoryCode, int $page): XMLResponse {
		$objectService = $this->getObjectService();
		$request = new SitemapRequest(catalogSlug: $catalogSlug, categoryCode: $categoryCode);
		$error = $this->resolveSitemapRequest(request: $request, objectService: $objectService);
		if ($error !== null) {
			$this->raiseWhenRefused(request: $request, error: $error);
			return $error;
		}

		// Fail closed: a schema the read-rule guard drops yields a valid, empty
		// document list, never a search (see isDroppedByReadRuleGuard()).
		$builder = new SitemapIndexBuilder(objectService: $objectService, perPage: $this->getMaxPerPage());
		$publications = $this->publicationsWithFiles(rows: $builder->page(queries: $this->sitemapQueries(request: $request), page: $page)['results']);

		$documents = $this->publishableDocuments(publications: $publications, catalogSlug: $catalogSlug);

		return new XMLResponse(data: self::documentsXml(documents: $documents));
	}//end buildSitemap()

	/**
	 * The location of every public document of a category, read the way the sitemap
	 * reads it but before any document is held back (REQ-WNO-003).
	 *
	 * The searches are the sitemap's own, with RBAC on, so from a background job they
	 * are the anonymous public read. Every page is read until the searches run dry.
	 * A document the sitemap holds back for a missing field or for its XSD errors is
	 * still listed here; that difference is what the reconciliation reports.
	 *
	 * @param string $catalogSlug The catalog slug.
	 * @param string $categoryCode The sitemap file of the category.
	 *
	 * @return array{publications: int, locations: list<string>} The public publications counted and their document locations.
	 *
	 * @throws \RuntimeException When the catalogue or the category cannot be read.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SitemapDocumentRelations is a pure static helper.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 */
	public function publicDocumentLocations(string $catalogSlug, string $categoryCode): array {
		$request = new SitemapRequest(catalogSlug: $catalogSlug, categoryCode: $categoryCode);
		$objectService = $this->resolvedForReconciliation(request: $request);
		$builder = new SitemapIndexBuilder(objectService: $objectService, perPage: $this->getMaxPerPage());
		$apiBase = $this->instance->baseUrl() . '/apps/opencatalogi/api/' . rawurlencode($catalogSlug);
		[$count, $locations] = $this->documentLocationsOf(
			reader: ['builder' => $builder, 'apiBase' => $apiBase],
			queries: $this->sitemapQueries(request: $request)
		);
		$locations = array_filter($locations, static fn (string $loc): bool => $loc !== '');

		return ['publications' => $count, 'locations' => array_values(array_unique($locations))];
	}//end publicDocumentLocations()

	/**
	 * OpenRegister's object service, with the request resolved to its
	 * catalogue and category.
	 *
	 * @param SitemapRequest $request The catalogue and category asked for.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService The object service.
	 *
	 * @throws \RuntimeException When OpenRegister or the category cannot be read.
	 */
	private function resolvedForReconciliation(SitemapRequest $request): \OCA\OpenRegister\Service\ObjectService {
		$objectService = $this->getObjectService();
		if ($objectService === null) {
			throw new RuntimeException('OpenRegister is not available');
		}

		$error = $this->resolveSitemapRequest(request: $request, objectService: $objectService);
		if ($error !== null) {
			throw new RuntimeException('the category cannot be read: HTTP ' . $error->getStatus());
		}

		return $objectService;
	}//end resolvedForReconciliation()

	/**
	 * Read every page of the sitemap searches and collect the document
	 * locations of the publications that hold files.
	 *
	 * @param array{builder: SitemapIndexBuilder, apiBase: string} $reader  The paged reader and the catalogue's public API base.
	 * @param array                                                $queries The sitemap searches.
	 *
	 * @return array{0: int, 1: list<string>} The publications counted and their document locations.
	 */
	private function documentLocationsOf(array $reader, array $queries): array {
		$count = 0;
		$locations = [];
		for ($page = 1; $queries !== []; $page++) {
			$batch = $reader['builder']->page(queries: $queries, page: $page);
			if ($batch['results'] === []) {
				break;
			}

			[$found, $pageLocations] = $this->pageLocations(rows: $batch['results'], apiBase: $reader['apiBase']);
			$count += $found;
			$locations = array_merge($locations, $pageLocations);
			$queries = $batch['continuing'];
		}

		return [$count, $locations];
	}//end documentLocationsOf()

	/**
	 * The publications with files on one page of search rows, and their
	 * document locations.
	 *
	 * @param array  $rows    The search rows.
	 * @param string $apiBase The catalogue's public API base.
	 *
	 * @return array{0: int, 1: list<string>} The publications counted and their document locations.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SitemapDocumentRelations is a pure static helper.
	 */
	private function pageLocations(array $rows, string $apiBase): array {
		$count = 0;
		$locations = [];
		foreach ($this->publicationsWithFiles(rows: $rows) as $publication) {
			$count++;
			foreach (SitemapDocumentRelations::forPublication(publication: $publication, apiBase: $apiBase) as [$file]) {
				$locations[] = (string)($file['downloadUrl'] ?? '');
			}
		}

		return [$count, $locations];
	}//end pageLocations()

	/**
	 * Whether a url entry's DiWoo document validates against the shipped XSD; a document
	 * that does not is logged with the XSD errors and left out of the page (REQ-WNO-002).
	 *
	 * @param array<string, mixed> $entry The url entry.
	 *
	 * @return bool True when the document is valid.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-diwoo-output-is-validated-as-it-is-generated-against-the-current-standard-req-wno-002
	 */
	private function passesXsd(array $entry): bool {
		$errors = $this->xsdValidator->entryErrors(entry: $entry);
		if ($errors === []) {
			return true;
		}

		$loc = (string)($entry['loc'] ?? '');
		$this->logger->warning(
			'DiWoo document left out of the sitemap: it does not validate against the DiWoo XSD',
			['documentLoc' => $loc, 'errors' => $errors]
		);
		$message = 'Left out of the sitemap, invalid against the DiWoo XSD: ' . implode('; ', $errors);
		$this->incidents?->raise(kind: self::XSD_INVALID, subject: $loc, message: $message);

		return false;
	}//end passesXsd()

	/**
	 * Raise a pipeline incident for a sitemap this instance cannot serve (REQ-WNO-004).
	 *
	 * A name nothing is served at (an unknown catalogue or category) is a reader's
	 * mistake and raises nothing. A server error, or a category a Woo catalogue
	 * names but cannot list, is the pipeline's.
	 *
	 * @param SitemapRequest $request The request, as far as it resolved.
	 * @param XMLResponse    $error   The refusal.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 */
	private function raiseWhenRefused(SitemapRequest $request, XMLResponse $error): void {
		if ($error->getStatus() < 500 && empty($request->catalog) === true) {
			return;
		}

		$body = $error->render();
		$this->incidents?->raise(
			kind: 'sitemap-refused',
			subject: $request->catalogSlug . '/' . $request->categoryCode,
			message: 'The sitemap answered HTTP ' . $error->getStatus() . ': ' . trim(strip_tags($body))
		);
	}//end raiseWhenRefused()

	/**
	 * The sitemap `urlset` around the mapped `url` entries.
	 *
	 * The emitted DiWoo version is declared once, on StandardsVersionService, so the
	 * readiness self-check can compare it with the version the publisher publishes.
	 *
	 * An empty page is a `urlset` without children, not one with an empty `url`.
	 *
	 * @param array<int, array<string, mixed>> $documents The mapped `url` entries.
	 *
	 * @return array<string, mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) StandardsVersionService::diwooSchemaLocation()
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private static function documentsXml(array $documents): array {
		$urlset = [
			'@root' => 'urlset',
			'@attributes' => array_replace(self::DOCUMENTS_ATTRIBUTES, ['xsi:schemaLocation' => StandardsVersionService::diwooSchemaLocation()]),
		];
		if ($documents !== []) {
			$urlset['url'] = $documents;
		}

		return $urlset;
	}//end documentsXml()

	/**
	 * Map one file of a publication to a DiWoo document; see SitemapDocumentMapper::map().
	 *
	 * @param array $publication The publication as returned from ObjectService.
	 * @param array $file The file metadata belonging to that publication.
	 * @param array<int, array<string, string>> $violations Per-document unresolved-axis report (by reference).
	 * @param array<string, array<string, mixed>> $relations The document's `isPartOf` or `hasParts` element, if any.
	 *
	 * @return array A DIWOO metadata array ready for XMLResponse.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function mapDiwooDocument(array $publication, array $file, array &$violations = [], array $relations = []): array {
		return $this->documentMapper->map(publication: $publication, file: $file, violations: $violations, relations: $relations);
	}//end mapDiwooDocument()

	/**
	 * Every file with a download URL, with the publication it belongs to; each becomes one DiWoo document.
	 *
	 * @param array<int, array<string, mixed>> $publications The publications, with their files under `@self.files`.
	 *
	 * @return \Generator<int, array{0: array<string, mixed>, 1: array<string, mixed>}>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private static function downloadableFiles(array $publications): \Generator {
		foreach ($publications as $publication) {
			foreach (($publication['@self']['files'] ?? []) as $file) {
				if (isset($file['downloadUrl']) === true) {
					yield [$publication, $file];
				}
			}
		}
	}//end downloadableFiles()

	/**
	 * The searches that feed one category sitemap (REQ-WPC-002).
	 *
	 * First the publications of the catalogue filed under the category: every
	 * register and schema of the catalogue, filtered on `wooCategory`. Then, on
	 * an instance that still runs a register titled `woo`, the schema whose title
	 * names the category, as before. Each schema passes the read-rule guard
	 * first; a source with nothing left is not searched.
	 *
	 * @param SitemapRequest $request The resolved request: the `woo` register and the title-matched
	 *                                schema in it (or null), the catalogue, and the sitemap file name.
	 *
	 * @return array<int, array<string, mixed>> The search queries, without paging.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::writeScope() is a pure static function.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-category-sitemap-lists-the-publications-filed-under-it-req-wpc-002
	 */
	private function sitemapQueries(SitemapRequest $request): array {
		$queries = [];
		$scope = $this->catalogScope(catalog: $request->catalog);
		$code = WooCategoryRegistry::codeOf(sitemapFile: $request->categoryCode);
		$schemas = $this->categorySchemas(schemaIds: $scope['schemas'], code: $code);
		if ($code !== null && $scope['registers'] !== [] && $schemas !== []) {
			$queries[] = CallerScope::writeScope(query: ['wooCategory' => $code], registers: $scope['registers'], schemas: $schemas);
		}

		if ($request->registerId !== null && $this->isDroppedByReadRuleGuard(schemaId: $request->schemaId) === false) {
			$queries[] = ['@self' => ['register' => $request->registerId, 'schema' => $request->schemaId]];
		}

		return $queries;
	}//end sitemapQueries()

	/**
	 * The catalog schemas a category's sitemap may list: the read-rule guard's survivors,
	 * narrowed to the schemas the category names when it names any.
	 *
	 * Whether a named slug RESOLVES is not the test: the test is whether the category
	 * named any. A slug no register declares resolves to no id and leaves the list
	 * empty, because reading "resolved to nothing" as "names nothing" would widen the
	 * sitemap back to the whole catalogue (REQ-WIC-003).
	 *
	 * @param array $schemaIds The catalog's schema ids.
	 * @param string|null $code The category code, or null for no known category.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function categorySchemas(array $schemaIds, ?string $code): array {
		$schemas = [];
		if ($schemaIds !== []) {
			$schemas = array_values($this->queryService->applySchemaScopeReadRuleGuard(schemaIds: $schemaIds));
		}

		if ($code !== null && $this->categories->schemasFor(code: $code) !== []) {
			$schemas = array_values(array_intersect($schemas, $this->declaredSchemaIds(code: $code)));
		}

		return $schemas;
	}//end categorySchemas()

	/**
	 * The schema ids a category names for its own sitemap (REQ-WIC-003).
	 *
	 * The category stores schema slugs, because a slug is what an operator writes
	 * and what survives a reinstall; the search needs ids. Every register in the
	 * settings carries its schemas as full objects, so the slugs resolve from data
	 * already loaded. A slug no register declares resolves to nothing and is
	 * therefore absent from the result. The caller asks this only of a category that
	 * named slugs, and treats an empty answer as "no schema to search", never as
	 * "every schema".
	 *
	 * @param string $code The category code.
	 *
	 * @return array<int, mixed> The schema ids the named slugs resolved to.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	private function declaredSchemaIds(string $code): array {
		$wanted = array_map('strtolower', $this->categories->schemasFor(code: $code));
		$ids = [];
		foreach (($this->settingsService->getSettings()['availableRegisters'] ?? []) as $register) {
			foreach (($register['schemas'] ?? []) as $schema) {
				$ids[] = self::wantedSchemaId(schema: $schema, wanted: $wanted);
			}
		}

		return array_values(array_filter($ids, static fn (mixed $id): bool => $id !== null));
	}//end declaredSchemaIds()

	/**
	 * The id of a register schema whose slug is one of the wanted slugs, or null.
	 *
	 * @param mixed $schema The register's schema entry.
	 * @param array<string> $wanted The lower-case slugs a category names.
	 *
	 * @return mixed
	 */
	private static function wantedSchemaId(mixed $schema, array $wanted): mixed {
		if (is_array($schema) === false) {
			return null;
		}

		$slug = strtolower(trim((string)($schema['slug'] ?? '')));
		if ($slug === '' || in_array($slug, $wanted, true) === false) {
			return null;
		}

		return ($schema['id'] ?? null);
	}//end wantedSchemaId()

	/**
	 * The registers and schemas a catalogue publishes from.
	 *
	 * @param object $catalog The catalogue object.
	 *
	 * @return array{registers: array<int, mixed>, schemas: array<int, mixed>}
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-category-sitemap-lists-the-publications-filed-under-it-req-wpc-002
	 */
	private function catalogScope(object $catalog): array {
		$object = [];
		if (method_exists($catalog, 'getObject') === true) {
			$object = $catalog->getObject();
		}

		$clean = static fn (mixed $ids): array => array_values(
			array_filter((array)$ids, static fn (mixed $id): bool => $id !== null && $id !== '')
		);

		return [
			'registers' => $clean($object['registers'] ?? []),
			'schemas' => $clean($object['schemas'] ?? []),
		];
	}//end catalogScope()

	/**
	 * Whether the SCH-PFTS-CAT-002 read-rule guard drops the sitemap's schema.
	 *
	 * The sitemap picks its schema by woo-register category, but admits it on
	 * membership of the catalog's `schemas` list ({@see resolveSitemapRequest()})
	 * — the same scope source as every other public catalog reader — and then
	 * searches it with `_rbac: true`. A schema without an `authorization` block
	 * is open to every non-private row there, and the sitemap also emits each
	 * row's document URLs to the national Woo index. So it gets the same
	 * anonymous-only guard as `/api/{catalogSlug}` (WOO-581 review). A signed-in
	 * caller is untouched; the admin-only diwooReport keeps session RBAC.
	 *
	 * @param int|string|null $schemaId The schema the request resolved to.
	 *
	 * @return bool True when the caller must get an empty sitemap.
	 *
	 * @spec openspec/changes/archive/2026-08-28-fix-fts-catalog-model-alignment/specs/search/spec.md
	 */
	private function isDroppedByReadRuleGuard(int|string|null $schemaId): bool {
		if ($schemaId === null) {
			return true;
		}

		return $this->queryService->applySchemaScopeReadRuleGuard(schemaIds: [$schemaId]) === [];
	}//end isDroppedByReadRuleGuard()

	/**
	 * Validates a sitemap request and resolves its catalog, schema and register.
	 *
	 * Ensures the requested category and catalog exist, resolves the Woo catalog
	 * and verifies the schema belongs to it. The catalog, register and schema are
	 * set on the request.
	 *
	 * @param SitemapRequest $request The request; receives the resolved catalog, register and schema.
	 * @param object $objectService The OpenRegister ObjectService
	 *
	 * @return XMLResponse|null Null when the request is valid, otherwise the error response.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function resolveSitemapRequest(SitemapRequest $request, $objectService): ?XMLResponse {
		$settings = $this->settingsService->getSettings();

		if (isset($settings['availableRegisters']) === false) {
			return new XMLResponse(data: 'Could net fetch settings', status: 500);
		}

		$wooRegister = $this->wooRegister(registers: $settings['availableRegisters']);
		$request->registerId = ($wooRegister['id'] ?? null);

		// The categories are data (REQ-WIC-001): a file name nothing is served at,
		// and a local category the registry refused for want of a waardelijst
		// member, are the same 400 here. That is the guarantee an unmapped local
		// category cannot reach a sitemap: it has no record, so it has no route.
		$category = $this->categories->findBySitemapFile(sitemapFile: $request->categoryCode);
		if ($category === null) {
			return new XMLResponse(data: 'Invalid category code', status: 400);
		}

		$request->schemaId = $this->titleMatchedSchemaId(schemas: ($wooRegister['schemas'] ?? []), category: $category);

		$request->catalog = self::firstVisible(objectService: $objectService, query: $request->catalogQuery(configuration: $settings['configuration']));

		return $this->catalogScopeError(request: $request);
	}//end resolveSitemapRequest()

	/**
	 * The first object a search finds, or an empty array; visibility is governed by RBAC on the search.
	 *
	 * @param mixed $objectService The OpenRegister ObjectService.
	 * @param array $query The search.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private static function firstVisible(mixed $objectService, array $query): mixed {
		$result = $objectService->searchObjectsPaginated(query: $query, _rbac: true, _multitenancy: false);
		return ($result['results'][0] ?? []);
	}//end firstVisible()

	/**
	 * Check the resolved catalog and keep the title-matched schema only inside it.
	 *
	 * @param SitemapRequest $request The request with its catalog; loses its schema
	 *                                and register when the schema lies outside the catalog.
	 *
	 * @return XMLResponse|null Null when the catalog can list the category, otherwise the error response.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function catalogScopeError(SitemapRequest $request): ?XMLResponse {
		if (empty($request->catalog) === true) {
			return new XMLResponse(data: 'Invalid Woo catalog', status: 400);
		}

		$scope = $this->catalogScope(catalog: $request->catalog);
		self::dropSchemaOutside(request: $request, scope: $scope);

		// With neither a filed-category source nor a title-matched schema there
		// is nothing this catalogue can list for the category.
		if ($request->schemaId === null && ($scope['registers'] === [] || $scope['schemas'] === [])) {
			return new XMLResponse(data: 'Schema not configured in catalog', status: 400);
		}

		return null;
	}//end catalogScopeError()

	/**
	 * Forget a title-matched schema (and its register) outside the catalogue: it contributes nothing.
	 *
	 * @param SitemapRequest $request The request.
	 * @param array $scope The catalogue's registers and schemas.
	 *
	 * @return void
	 */
	private static function dropSchemaOutside(SitemapRequest $request, array $scope): void {
		if (in_array(needle: $request->schemaId, haystack: $scope['schemas']) === false) {
			$request->schemaId = null;
			$request->registerId = null;
		}
	}//end dropSchemaOutside()

	/**
	 * The register titled `woo` (any case); the last one when there are several.
	 *
	 * @param array<int, array<string, mixed>> $registers The available registers.
	 *
	 * @return array<string, mixed>|null The register, or null when there is none.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function wooRegister(array $registers): ?array {
		$wooRegister = null;
		foreach ($registers as $register) {
			if (strcasecmp(($register['title'] ?? ''), 'woo') === 0) {
				$wooRegister = $register;
			}
		}

		return $wooRegister;
	}//end wooRegister()

	/**
	 * The `woo` register schema whose title matches the category label.
	 *
	 * Titles and label are compared trimmed, with `Jaarplan of jaarverslag` read as
	 * `Jaarplannen en jaarverslagen` because the schema does not follow the Woo
	 * category name. A category that names its own schemas (REQ-WIC-003) does not
	 * also get a title-matched schema: the named list is the whole answer.
	 *
	 * @param array<int, array<string, mixed>> $schemas The `woo` register schemas.
	 * @param array<string, mixed> $category The category.
	 *
	 * @return mixed The schema id, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function titleMatchedSchemaId(array $schemas, array $category): mixed {
		$haystack = array_map(self::schemaTitle(...), $schemas);

		$index = array_search(needle: trim($category['label']), haystack: $haystack);
		if ($index !== false && isset($schemas[$index]) === true && $category['schemas'] === []) {
			return $schemas[$index]['id'];
		}

		return null;
	}//end titleMatchedSchemaId()

	/**
	 * A schema's title as the category label it matches; one schema title differs from its label.
	 *
	 * @param mixed $schema The schema entry.
	 *
	 * @return string
	 */
	private static function schemaTitle(mixed $schema): string {
		$title = trim($schema['title']);
		if ($title === 'Jaarplan of jaarverslag') {
			return 'Jaarplannen en jaarverslagen';
		}

		return $title;
	}//end schemaTitle()

	/**
	 * Dry-run the DIWOO mapping for a catalog and collect per-document violations.
	 *
	 * Runs the same {@see mapDiwooDocument()} path used to serve the sitemap, but discards the XML and returns only the unresolved-axis report, and
	 * each complete document the shipped XSD refuses with reason `xsd-invalid` and the
	 * XSD message (REQ-WNO-002). Advisory: it
	 * never prevents the sitemap from being served (WOO-TOOI-004).
	 *
	 * @param array<int, array<string, mixed>> $publications The catalog's publications (with `@self.files`).
	 *
	 * @return array<int, array<string, string>> The `{documentLoc, axis, reason}` violations.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SitemapDocumentRelations is a pure static helper.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function collectDiwooViolations(array $publications): array {
		$violations = [];
		foreach (self::downloadableFiles(publications: $publications) as [$publication, $file]) {
			// A complete document is also checked against the shipped XSD; an incomplete
			// one is held back already and reported by its gaps (REQ-WNO-002).
			$entry = $this->mapDiwooDocument(publication: $publication, file: $file, violations: $violations);
			if ($this->documentMapper->mapComplete(publication: $publication, file: $file) === null) {
				continue;
			}

			$violation = $this->xsdViolation(entry: $entry);
			if ($violation !== null) {
				$violations[] = $violation;
			}
		}

		return array_merge($violations, $this->mainDocumentViolations(publications: $publications));
	}//end collectDiwooViolations()

	/**
	 * The violation for a sitemap entry that fails the shipped XSD, or null when it validates.
	 *
	 * @param array $entry The mapped sitemap entry.
	 *
	 * @return array|null The violation, or null.
	 *
	 * @psalm-param   array<string, mixed> $entry
	 * @phpstan-param array<string, mixed> $entry
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function xsdViolation(array $entry): ?array {
		$errors = $this->xsdValidator->entryErrors(entry: $entry);
		if ($errors === []) {
			return null;
		}

		return [
			'documentLoc' => (string)$entry['loc'],
			'axis' => 'document',
			'reason' => self::XSD_INVALID,
			'message' => implode('; ', $errors),
		];
	}//end xsdViolation()

	/**
	 * The main-document violations of the publications, in publication order.
	 *
	 * @param array $publications The publications.
	 *
	 * @return array The violations.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function mainDocumentViolations(array $publications): array {
		$violations = [];
		foreach ($publications as $publication) {
			$violation = SitemapDocumentRelations::mainDocumentViolation(publication: $publication);
			if ($violation !== null) {
				$violations[] = $violation;
			}
		}

		return $violations;
	}//end mainDocumentViolations()

	/**
	 * The DiWoo report of one page of the category's publications: its violations and unreachable references.
	 *
	 * @param SitemapRequest                           $request The resolved request.
	 * @param array{objectService: object, page: int} $read    The OpenRegister ObjectService and the 1-based page number.
	 *
	 * @return array The report.
	 */
	private function diwooReport(SitemapRequest $request, array $read): array {
		$scope = ['register' => $request->registerId, 'schema' => $request->schemaId];
		$query = ['@self' => $scope, '_limit' => $this->getMaxPerPage(), '_page' => max(1, $read['page'])];
		$publicationResult = $read['objectService']->searchObjectsPaginated(query: $query, _rbac: true, _multitenancy: false);
		$publications = $this->publicationsWithFiles(rows: ($publicationResult['results'] ?? []));
		$violations = $this->collectDiwooViolations(publications: $publications);

		return self::reportOf(request: $request, found: ['violations' => $violations, 'publications' => $publications]);
	}//end diwooReport()

	/**
	 * The dry-run report: the request, whether the output is valid, the violations and any unreachable references.
	 *
	 * @param SitemapRequest                         $request The resolved request.
	 * @param array{violations: array, publications: array} $found The DiWoo violations found and the publications read, with their files.
	 *
	 * @return array The report.
	 */
	private static function reportOf(SitemapRequest $request, array $found): array {
		$report = [
			'catalogSlug' => $request->catalogSlug,
			'categoryCode' => $request->categoryCode,
			'valid' => ($found['violations'] === []),
			'violations' => $found['violations'],
		];
		$unreachable = self::unreachableReferences(publications: $found['publications']);
		if ($unreachable !== []) {
			$report['unreachableReferences'] = $unreachable;
		}

		return $report;
	}//end reportOf()

	/**
	 * Validate a catalog's DIWOO output in a dry run (WOO-TOOI-004).
	 *
	 * Fetches the catalog's publicly visible publications and their files exactly
	 * as {@see buildSitemap()} does, then reports every axis that could not resolve
	 * to an official TOOI/DiWoo value-list URI. Advisory only — it does not serve
	 * or block the sitemap.
	 *
	 * @param string $catalogSlug The catalog slug.
	 * @param string $categoryCode The DIWOO category code (e.g. `infocat014`).
	 * @param integer $page The 1-based page number.
	 *
	 * @return array{
	 *     catalogSlug: string,
	 *     categoryCode: string,
	 *     error?: string,
	 *     valid: bool,
	 *     violations: array<int, array<string, string>>
	 * } The report: catalogSlug, categoryCode, valid, violations, and
	 *                              unreachableReferences when there are any (or error).
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function validateDiwooOutput(string $catalogSlug, string $categoryCode, int $page = 1): array {
		$request = new SitemapRequest(catalogSlug: $catalogSlug, categoryCode: $categoryCode);
		try {
			$objectService = $this->getObjectService();
		} catch (\Throwable $e) {
			return $this->diwooError(request: $request, error: 'OpenRegister is not available');
		}

		if ($this->resolveSitemapRequest(request: $request, objectService: $objectService) !== null) {
			return $this->diwooError(request: $request, error: 'Unknown catalog or category');
		}

		return $this->diwooReport(request: $request, read: ['objectService' => $objectService, 'page' => $page]);
	}//end validateDiwooOutput()

	/**
	 * The document references whose last check found no answer, per publication (REQ-PBR-003).
	 *
	 * Advisory, like the violations: an unreachable reference stays in the
	 * sitemap, because the harvester decides what to do with it.
	 *
	 * @param array<int, array<string, mixed>> $publications The publications, with their files and references under `@self.files`.
	 *
	 * @return list<array{publication: string, title: string, url: string, lastStatus: int, lastCheckedAt: string}>
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-broken-references-are-shown-before-readers-find-them-req-pbr-003
	 */
	public static function unreachableReferences(array $publications): array {
		$unreachable = [];
		foreach (self::downloadableFiles(publications: $publications) as [$publication, $file]) {
			if (($file['kind'] ?? null) !== DocumentReferenceMapper::KIND || ($file['reachable'] ?? null) !== false) {
				continue;
			}

			$unreachable[] = self::unreachableRow(publication: $publication, file: $file);
		}

		return $unreachable;
	}//end unreachableReferences()

	/**
	 * One unreachable document reference as the report lists it.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param array<string, mixed> $file        The reference that did not answer.
	 *
	 * @return array{publication: string, title: string, url: string, lastStatus: int, lastCheckedAt: string} The row.
	 */
	private static function unreachableRow(array $publication, array $file): array {
		return [
			'publication' => (string)($publication['id'] ?? ''),
			'title' => (string)($file['title'] ?? ''),
			'url' => (string)($file['downloadUrl'] ?? ''),
			'lastStatus' => (int)($file['lastStatus'] ?? 0),
			'lastCheckedAt' => (string)($file['lastCheckedAt'] ?? ''),
		];
	}//end unreachableRow()

	/**
	 * The publications as arrays, each with its files under `@self.files`.
	 *
	 * The search does not return files, so they are fetched per publication.
	 *
	 * @param iterable<mixed> $rows The search rows, arrays or serialisable objects.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) UnlistedPublications::isUnlisted() is a pure predicate.
	 */
	private function publicationsWithFiles(iterable $rows): array {
		$fileService = $this->getFileService();
		$publications = [];
		foreach ($rows as $row) {
			$publication = $this->rowAsArray(row: $row);

			// REQ-PLC-006: an unlisted publication is left out of the DiWoo sitemaps.
			if (UnlistedPublications::isUnlisted(row: $publication) === false) {
				$publications[] = $this->withFilesOf(publication: $publication, fileService: $fileService);
			}
		}

		return $publications;
	}//end publicationsWithFiles()

	/**
	 * A search row as an array.
	 *
	 * @param array|object $row The search row, an array or a serialisable object
	 *
	 * @return array The row as an array
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function rowAsArray(array|object $row): array {
		if (is_array($row) === true) {
			return $row;
		}

		return $row->jsonSerialize();
	}//end rowAsArray()

	/**
	 * A publication with its files and their public document references under `@self.files`.
	 *
	 * @param array<string, mixed> $publication The publication row
	 * @param object               $fileService The file service
	 *
	 * @return array<string, mixed> The publication with its files
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function withFilesOf(array $publication, object $fileService): array {
		$files = ($fileService->formatFiles($fileService->getFiles(object: $publication['id']))['results'] ?? []);
		$publication['@self']['files'] = $this->withReferences(files: $files, publicationId: (string)$publication['id']);

		return $publication;
	}//end withFilesOf()

	/**
	 * A publication's files with its public document references after them (REQ-PBR-002).
	 *
	 * The references are resolved through the OpenRegister lookup, because they
	 * live in OpenRegister; without it, or when they cannot be resolved, the
	 * files are returned as they are.
	 *
	 * @param array<int, array<string, mixed>> $files The publication's file entries.
	 * @param string $publicationId The publication's id.
	 *
	 * @return array<int, array<string, mixed>> The files, then the references.
	 *
	 * @spec openspec/changes/integration-publish-by-reference/specs/publication-document-references/spec.md#requirement-a-reference-is-published-like-a-file-pointing-at-its-source-req-pbr-002
	 */
	private function withReferences(array $files, string $publicationId): array {
		try {
			$references = $this->openRegister->installedService(DocumentReferences::class, 'OpenRegister is not available.');
		} catch (\Throwable $e) {
			return $files;
		}

		if ($references instanceof DocumentReferences === false) {
			return $files;
		}

		return $references->appendTo(files: $files, publicationId: $publicationId);
	}//end withReferences()

	/**
	 * Build a DIWOO validator error report.
	 *
	 * @param SitemapRequest $request The catalog slug and category code asked for.
	 * @param string $error The error message.
	 *
	 * @return array{catalogSlug: string, categoryCode: string, valid: bool, violations: array<int, array<string, string>>, error: string}
	 *
	 * @spec exclude Error-shape plumbing for the DIWOO validator.
	 */
	private function diwooError(SitemapRequest $request, string $error): array {
		return [
			'catalogSlug' => $request->catalogSlug,
			'categoryCode' => $request->categoryCode,
			'valid' => false,
			'violations' => [],
			'error' => $error,
		];

	}//end diwooError()
}//end class
