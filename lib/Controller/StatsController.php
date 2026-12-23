<?php

/**
 * OpenCatalogi Usage Statistics Controller.
 *
 * Authenticated, officer-facing usage analytics: per-publication timeseries +
 * totals, catalog roll-ups + top-N, and a per-catalog CSV export for WOO annual
 * reporting. All figures are aggregated from the privacy-safe `usageCounter`
 * objects via OpenRegister object search (no bespoke SQL, hydra ADR-022). These
 * surfaces are NOT public in this change.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\UsageCounterServiceInterface;
use OCA\OpenCatalogi\Service\MostViewedPublications;
use OCA\OpenCatalogi\Service\PublicationQuality;
use OCA\OpenCatalogi\Service\UsageCsvRollUp;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Controller exposing authenticated publication usage statistics.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) One endpoint per statistic, each a short guarded read.
 *
 * @spec openspec/specs/publication-quality/spec.md
 */
class StatsController extends Controller {

	/**
	 * StatsController constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The HTTP request.
	 * @param UsageCounterServiceInterface $usageCounterService Aggregation over counter objects.
	 * @param CatalogiServiceInterface $catalogiService Catalog resolution by slug.
	 * @param IAppManager $appManager Detects OpenRegister availability.
	 * @param ContainerInterface $container DI container for the OR ObjectService.
	 * @param IL10N $l10n Localization service.
	 * @param IUserSession $userSession Current-user session for the auth guard.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param MostViewedPublications|null $mostViewed The most viewed readable publications (ANA-005).
	 * @param PublicationQuality|null $publicationQuality One publication's metadata-quality score (PQM-001).
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) The last two are optional collaborators the container fills.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly UsageCounterServiceInterface $usageCounterService,
		private readonly CatalogiServiceInterface $catalogiService,
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private readonly ?MostViewedPublications $mostViewed = null,
		private readonly ?PublicationQuality $publicationQuality = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Return usage statistics for a single publication.
	 *
	 * Authenticated officer surface (NOT public). Authorization mirrors the
	 * publication's own OpenRegister RBAC: the publication is resolved with
	 * `_rbac: true`, so a caller who is not permitted on the underlying
	 * publication receives a 403 and never the stats — preventing IDOR
	 * (ANA-004, gate no-admin-idor).
	 *
	 * @param string $id The publication UUID.
	 *
	 * @return JSONResponse Timeseries + totals + counting-start date.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function publication(string $id): JSONResponse {
		[$from, $to, $granularity] = $this->readRange();

		// Per-object authorization (no IDOR): require an authenticated user AND
		// confirm the caller may read this publication under its own OR RBAC
		// rule before returning any stats.
		if ($this->requireAuthenticatedUser() === null || $this->canReadPublication(id: $id) === false) {
			return new JSONResponse(['error' => $this->l10n->t('You are not allowed to view statistics for this publication.')], Http::STATUS_FORBIDDEN);
		}

		try {
			$stats = $this->usageCounterService->getPublicationStats(publicationId: $id, from: $from, to: $to);
			$stats['publication'] = $id;
			$stats['granularity'] = $granularity;
			return new JSONResponse($stats, 200);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::publication] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not compute publication statistics.')], 500);
		}

	}//end publication()

	/**
	 * The statistics of a catalog over a range, with the top list as long as the request asks and the counting start.
	 *
	 * @param string $slug  The catalog slug.
	 * @param array  $range `from` and `to` of the window.
	 *
	 * @return array<string, mixed> The statistics.
	 */
	private function catalogStats(string $slug, array $range): array {
		$top = (int)($this->request->getParam('top', 10));
		if ($top < 1) {
			$top = 10;
		}

		$stats = $this->usageCounterService->getCatalogStats(catalog: $slug, from: $range['from'], to: $range['to'], top: $top);
		$stats['catalog'] = $slug;
		// Fetch the counting-start marker from the full series (ANA-005).
		// getCatalogStats uses aggregateCatalog which does not include countingStart.
		$series = $this->usageCounterService->getCountersForCatalog(catalog: $slug, from: null, to: null);
		$stats['countingStart'] = $this->usageCounterService->aggregateSeries($series)['countingStart'];

		return $stats;
	}//end catalogStats()

	/**
	 * Return usage roll-ups and top-N for a catalog.
	 *
	 * @param string $slug The catalog slug.
	 *
	 * @return JSONResponse Catalog totals + topViewed/topDownloaded lists.
	 *
	 * @NoAdminRequired
	 *
	 * @no-admin-idor-exempt requires a session user; the catalog is resolved by
	 *   CatalogiService::getCatalogBySlug() (OpenRegister searchObjects, RBAC on), so a catalog the
	 *   caller may not read is a 404. The catalog roll-up reads only usage counters labelled with that
	 *   catalog: aggregates (publication, day, kind, count) that PublicationsController records
	 *   when it serves a public read, never object data.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function catalog(string $slug): JSONResponse {
		// Officer-facing, never anonymous, and only for a catalog the caller may read.
		$catalog = $this->readableCatalog(slug: $slug);
		if ($catalog instanceof JSONResponse) {
			return $catalog;
		}

		[$from, $to] = $this->readRange();
		try {
			return new JSONResponse($this->catalogStats(slug: $slug, range: ['from' => $from, 'to' => $to]), 200);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::catalog] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not compute catalog statistics.')], 500);
		}

	}//end catalog()

	/**
	 * Return the instance-wide daily usage series for the dashboard card.
	 *
	 * Authenticated officer surface (never anonymous), the same posture as the
	 * catalog roll-up. Sums the privacy-safe usage counters of every publication
	 * per day: views and downloads, requests rather than unique visitors, over
	 * the requested window (default last 30 days). It never reads the
	 * OpenRegister audit trail, so back-office reads by officers are not
	 * reported as reach (ANA-009).
	 *
	 * @return JSONResponse Daily series + totals + counting-start date + window.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
	 */
	#[NoAdminRequired]
	public function series(): JSONResponse {
		// Auth guard: instance-wide usage is officer-facing, never anonymous.
		if ($this->requireAuthenticatedUser() === null) {
			return new JSONResponse(['error' => $this->l10n->t('Authentication required.')], Http::STATUS_FORBIDDEN);
		}

		[$from, $to] = $this->readRange();

		try {
			$stats = $this->usageCounterService->aggregateInstanceSeries(from: $from, to: $to);
			return new JSONResponse($stats, 200);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::series] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not compute usage statistics.')], 500);
		}

	}//end series()

	/**
	 * Return the most viewed publications across every catalogue the caller may read.
	 *
	 * Authenticated officer surface for the dashboard's most viewed widget: each
	 * entry has the publication's title, the catalogue it was counted in (for its
	 * link) and its views and downloads in the window (ANA-005).
	 *
	 * @return JSONResponse `{ results: [{ id, title, catalog, views, downloads }] }`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.3
	 *
	 * @no-admin-idor-exempt Takes no object id. MostViewedPublications::top() counts only the catalogues whose own object
	 *                       the caller may read (catalogReadable) and names only publications the caller may read, so the
	 *                       rows are scoped to the caller there.
	 */
	#[NoAdminRequired]
	public function top(): JSONResponse {
		if ($this->requireAuthenticatedUser() === null) {
			return new JSONResponse(['error' => $this->l10n->t('Authentication required.')], Http::STATUS_FORBIDDEN);
		}

		[$from, $to] = $this->readRange();

		try {
			$results = ($this->mostViewed?->top(from: $from, to: $to, top: $this->topCount()) ?? []);
			return new JSONResponse(['results' => $results], 200);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::top] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not compute usage statistics.')], 500);
		}
	}//end top()

	/**
	 * How many rows the top list asks for; 10 when the `top` parameter is missing or below 1.
	 *
	 * @return int The count.
	 */
	private function topCount(): int {
		$top = (int)($this->request->getParam('top', 10));
		if ($top < 1) {
			return 10;
		}

		return $top;
	}//end topCount()

	/**
	 * Return one publication's metadata-quality score, for its staff detail page.
	 *
	 * Authenticated, only for a catalogue and a publication the caller may read.
	 * The score is of the dataset the publication renders as in the catalogue's
	 * DCAT feed, so it shows what is missing before the publication goes public.
	 * Advisory: it never gates publishing (PQM-001, PQM-004).
	 *
	 * @param string $slug The catalog slug.
	 * @param string $id   The publication uuid.
	 *
	 * @return JSONResponse `{ total, dimensions, missing }`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.5
	 */
	#[NoAdminRequired]
	public function publicationQuality(string $slug, string $id): JSONResponse {
		$catalog = $this->readableCatalog(slug: $slug);
		if ($catalog instanceof JSONResponse) {
			return $catalog;
		}

		try {
			$score = $this->publicationQuality?->score(catalog: $catalog, catalogSlug: $slug, id: $id);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::publicationQuality] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not compute the metadata quality.')], 500);
		}

		return $this->qualityAnswer(score: $score);
	}//end publicationQuality()

	/**
	 * The answer for a publication's quality score: the score, or a 404 when the publication was not found.
	 *
	 * @param array<string, mixed>|null $score The score, or null.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.5
	 */
	private function qualityAnswer(?array $score): JSONResponse {
		if ($score === null) {
			return new JSONResponse(['error' => $this->l10n->t('Publication not found')], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse($score, 200);
	}//end qualityAnswer()

	/**
	 * Return the per-catalog metadata-quality roll-up (MQA/FAIR).
	 *
	 * Authenticated (never anonymous), mirroring the usage-analytics stats API.
	 * Aggregates the quality score of every publicly visible dataset the DCAT
	 * layer renders for the catalog: average, distribution, worst-N with their
	 * dimension breakdowns, and the aggregate missing-property breakdown. Advisory
	 * (PQM-003/PQM-004) — the score never gates publishing.
	 *
	 * @param string $slug The catalog slug.
	 *
	 * @return JSONResponse The quality roll-up.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/specs/publication-quality/spec.md
	 */
	public function quality(string $slug): JSONResponse {
		// Officer-facing, never anonymous, and only for a catalog the caller may read.
		$catalog = $this->readableCatalog(slug: $slug);
		if ($catalog instanceof JSONResponse) {
			return $catalog;
		}

		try {
			return new JSONResponse($this->qualityRollup(catalog: $catalog, slug: $slug), 200);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::quality] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not compute catalog quality.')], 500);
		}

	}//end quality()

	/**
	 * The quality rollup of a catalog's DCAT datasets, with the catalog slug last.
	 *
	 * @param array<string, mixed> $catalog The catalog.
	 * @param string               $slug    The catalog slug.
	 *
	 * @return array<string, mixed> The rollup.
	 */
	private function qualityRollup(array $catalog, string $slug): array {
		$worst = $this->worstCount();
		$dcatService = $this->container->get(\OCA\OpenCatalogi\Contract\DcatServiceInterface::class);
		$qualityService = $this->container->get(\OCA\OpenCatalogi\Contract\QualityServiceInterface::class);

		$document = $dcatService->buildCatalogDocument(catalog: $catalog, catalogSlug: $slug, page: 1);
		$rollup = $qualityService->rollup($this->datasetNodes(document: $document), $worst);
		$rollup['catalog'] = $slug;
		return $rollup;
	}//end qualityRollup()

	/**
	 * How many worst datasets the quality roll-up lists: the `worst` parameter, else 5.
	 *
	 * @return int
	 */
	private function worstCount(): int {
		$worst = (int)($this->request->getParam('worst', 5));
		if ($worst < 1) {
			return 5;
		}

		return $worst;
	}//end worstCount()

	/**
	 * The dataset nodes of a DCAT catalog document.
	 *
	 * @param array<string, mixed> $document The document.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function datasetNodes(array $document): array {
		$nodes = [];
		foreach (($document['@graph'] ?? []) as $node) {
			if (($node['@type'] ?? '') === 'dcat:Dataset') {
				$nodes[] = $node;
			}
		}

		return $nodes;
	}//end datasetNodes()

	/**
	 * Export per-catalog usage as a UTF-8 (BOM) CSV for WOO annual reporting.
	 *
	 * One row per publication with counted usage in the period: Publication,
	 * Category, Published date, Views, Downloads. Derived entirely from counter
	 * objects (no separate reporting store). Zero-usage publications that are
	 * present in the counter set are included with zeros (ANA-007).
	 *
	 * @param string $slug The catalog slug.
	 *
	 * @return DataDownloadResponse|JSONResponse The CSV download, or an error.
	 *
	 * @NoAdminRequired
	 *
	 * @no-admin-idor-exempt requires a session user; the catalog is resolved by
	 *   CatalogiService::getCatalogBySlug() (OpenRegister searchObjects, RBAC on), so a catalog the
	 *   caller may not read is a 404. The CSV export reads only usage counters labelled with that
	 *   catalog: aggregates (publication, day, kind, count) that PublicationsController records
	 *   when it serves a public read, never object data.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function export(string $slug): DataDownloadResponse|JSONResponse {
		// Officer-facing, never anonymous, and only for a catalog the caller may read.
		$catalog = $this->readableCatalog(slug: $slug);
		if ($catalog instanceof JSONResponse) {
			return $catalog;
		}

		$range = $this->readRange();

		try {
			return $this->csvDownload(slug: $slug, range: $range);
		} catch (\Throwable $e) {
			$this->logger->error('[StatsController::export] failed', ['error' => $e->getMessage()]);
			return new JSONResponse(['error' => $this->l10n->t('Could not export usage statistics.')], 500);
		}

	}//end export()

	/**
	 * The catalog's usage counters over the window as a CSV download.
	 *
	 * @param string                                $slug  The catalog slug.
	 * @param array{0:?string,1:?string,2?:string} $range The window start (Y-m-d, null for the default) and end
	 *                                                    (Y-m-d, null for today), as readRange() reads them.
	 *
	 * @return DataDownloadResponse The CSV download.
	 */
	private function csvDownload(string $slug, array $range): DataDownloadResponse {
		[$from, $to] = $range;
		$rows = $this->usageCounterService->getCountersForCatalog(catalog: $slug, from: $from, to: $to);
		$name = 'usage-' . preg_replace('/[^a-z0-9-]/i', '-', $slug) . '.csv';

		return new DataDownloadResponse($this->buildCsv(rows: $rows), $name, 'text/csv; charset=utf-8');
	}//end csvDownload()

	/**
	 * Build the UTF-8 (BOM) CSV body from counter rows.
	 *
	 * Exposed (public) so the column/BOM contract is independently testable.
	 *
	 * @param array<int, array<string, mixed>> $rows Counter rows.
	 *
	 * @return string The CSV document including a UTF-8 BOM.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) UsageCsvRollUp::rollUp() is a pure function
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function buildCsv(array $rows): string {
		$byPub = UsageCsvRollUp::rollUp(rows: $rows);

		$handle = fopen('php://temp', 'r+');
		fputcsv($handle, ['Publication', 'Category', 'Published date', 'Views', 'Downloads']);
		foreach ($byPub as $entry) {
			fputcsv($handle, $this->csvRow(entry: $entry));
		}

		rewind($handle);
		$body = (string)stream_get_contents($handle);
		fclose($handle);

		// UTF-8 BOM so spreadsheet apps detect the encoding (ANA-007).
		return "\xEF\xBB\xBF" . $body;
	}//end buildCsv()

	/**
	 * One publication's CSV row: publication, category, published date, views, downloads.
	 *
	 * @param array<string, mixed> $entry The rolled-up publication.
	 *
	 * @return array<int, mixed>
	 */
	private function csvRow(array $entry): array {
		return [
			$entry['publication'],
			$entry['category'],
			$entry['published'],
			$entry['views'],
			$entry['downloads'],
		];
	}//end csvRow()

	/**
	 * Read and normalise the from/to/granularity query parameters.
	 *
	 * @return array{0:?string,1:?string,2:string} [from, to, granularity].
	 *
	 * @spec exclude Request-parameter parsing helper for the stats endpoints; the
	 *       range/granularity contract is asserted through publication()/catalog().
	 */
	private function readRange(): array {
		$from = $this->textParam(name: 'from');
		$to = $this->textParam(name: 'to');

		return [$from, $to, $this->granularity()];
	}//end readRange()

	/**
	 * A request parameter as non-empty text, or null.
	 *
	 * @param string $name The parameter.
	 *
	 * @return string|null
	 */
	private function textParam(string $name): ?string {
		$value = $this->request->getParam($name);
		if (is_string($value) === false || $value === '') {
			return null;
		}

		return $value;
	}//end textParam()

	/**
	 * The requested granularity: day, week or month, else day.
	 *
	 * @return string
	 */
	private function granularity(): string {
		$granularity = (string)($this->request->getParam('granularity', 'day'));
		if (in_array($granularity, ['day', 'week', 'month'], true) === false) {
			return 'day';
		}

		return $granularity;
	}//end granularity()

	/**
	 * Require an authenticated user; return the user id, or null when absent.
	 *
	 * Defence-in-depth alongside the route's `@NoAdminRequired` posture and the
	 * OR RBAC on the counter schema — the stats surfaces are officer-facing and
	 * never anonymous (ANA-004/ANA-005).
	 *
	 * @return string|null The authenticated user id, or null.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function requireAuthenticatedUser(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return $user->getUID();
	}//end requireAuthenticatedUser()

	/**
	 * Check whether the current caller may read a publication under OR RBAC.
	 *
	 * Tries every register and schema of the configured catalogs, and reads the
	 * publication there under the caller's own RBAC. A publication outside every
	 * catalog is not readable.
	 *
	 * @param string $id The publication UUID.
	 *
	 * @return boolean True when the caller may read the publication.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function canReadPublication(string $id): bool {
		try {
			$filters = $this->catalogiService->getCatalogFilters();
		} catch (\Throwable $e) {
			$this->logger->warning('[StatsController] catalog scope lookup failed', ['error' => $e->getMessage()]);
			return false;
		}

		foreach (($filters['registers'] ?? []) as $register) {
			if ($this->readableIn(id: $id, location: ['register' => $register, 'schemas' => ($filters['schemas'] ?? [])]) === true) {
				return true;
			}
		}

		return false;
	}//end canReadPublication()

	/**
	 * Whether the caller can read the publication in one of these schemas of a register.
	 *
	 * @param string                                          $id       The publication id.
	 * @param array{register: mixed, schemas: array<int, mixed>} $location The register and the catalog's schemas.
	 *
	 * @return bool True when one schema holds a readable publication.
	 */
	private function readableIn(string $id, array $location): bool {
		$readable = array_filter(
			$location['schemas'],
			fn ($schema): bool => $this->canReadObject(id: $id, location: ['register' => $location['register'], 'schema' => $schema])
		);
		return $readable !== [];
	}//end readableIn()

	/**
	 * Resolve a catalog by slug for a signed-in caller who may read it.
	 *
	 * The resolved catalog is read again by its id, register and schema under
	 * the caller's own RBAC. A catalog missing any of the three is not readable.
	 *
	 * @param string $slug The catalog slug.
	 *
	 * @return array<string, mixed>|JSONResponse The catalog, or the 403/404 answer.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function readableCatalog(string $slug): array|JSONResponse {
		if ($this->requireAuthenticatedUser() === null) {
			return new JSONResponse(['error' => $this->l10n->t('Authentication required.')], Http::STATUS_FORBIDDEN);
		}

		$catalog = $this->catalogiService->getCatalogBySlug($slug);
		if ($catalog === null) {
			return new JSONResponse(['error' => $this->l10n->t('Catalog not found')], 404);
		}

		$location = ['register' => ($catalog['@self']['register'] ?? null), 'schema' => ($catalog['@self']['schema'] ?? null)];
		if ($this->canReadObject(id: (string)($catalog['id'] ?? ''), location: $location) === false) {
			$message = $this->l10n->t('You are not allowed to view statistics for this catalog.');
			return new JSONResponse(['error' => $message], Http::STATUS_FORBIDDEN);
		}

		return $catalog;
	}//end readableCatalog()

	/**
	 * Whether the object is found when the caller's own rights apply.
	 *
	 * @param array{register: string, schema: string, uuid: string} $location Where the object lives.
	 *
	 * @return bool True when the search finds it.
	 */
	private function isFoundUnderRbac(array $location): bool {
		/*
		 * OpenRegister object service.
		 *
		 * @var \OCA\OpenRegister\Service\ObjectService $objectService
		 */
		$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		$results = $objectService->searchObjects(
			query: ['@self' => $location],
			_rbac: true,
			_multitenancy: false,
		);

		return (is_array($results) === true && empty($results) === false);
	}//end isFoundUnderRbac()

	/**
	 * Check whether the current caller may read an object under OR RBAC.
	 *
	 * Searches the object's own register and schema for its uuid with
	 * `_rbac: true`. OpenRegister finds nothing without a register and schema,
	 * so the id, register and schema are all required. An empty result means the caller is not permitted
	 * on it (or it does not exist), which is treated as "not allowed" (ANA-004,
	 * no-IDOR).
	 *
	 * @param string $id The object UUID.
	 * @param array{register?: mixed, schema?: mixed} $location The object's register and schema.
	 *
	 * @return boolean True when the caller may read the object.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function canReadObject(string $id, array $location): bool {
		$register = (string)($location['register'] ?? '');
		$schema = (string)($location['schema'] ?? '');
		if (in_array(needle: '', haystack: [$id, $register, $schema], strict: true) === true) {
			return false;
		}

		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === false) {
			return false;
		}

		try {
			return $this->isFoundUnderRbac(location: ['register' => $register, 'schema' => $schema, 'uuid' => $id]);
		} catch (\Throwable $e) {
			// Fail closed: an authorization-resolution failure denies access
			// (never silently fall open — gate unsafe-auth-resolver).
			$this->logger->warning('[StatsController] object authorization check failed', ['error' => $e->getMessage()]);
			return false;
		}//end try

	}//end canReadObject()
}//end class
