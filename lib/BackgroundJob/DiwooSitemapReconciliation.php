<?php

/**
 * Daily reconciliation of the DiWoo sitemaps against the register.
 *
 * @category BackgroundJob
 * @package  OCA\OpenCatalogi\BackgroundJob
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

declare(strict_types=1);

namespace OCA\OpenCatalogi\BackgroundJob;

use DOMDocument;
use DOMXPath;
use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Http\XMLResponse;
use OCA\OpenCatalogi\Service\SitemapService;
use OCA\OpenCatalogi\Contract\StandardsVersionServiceInterface;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCA\OpenCatalogi\Service\WooReadinessService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Per catalogue with `hasWooSitemap` and per category, compares the public documents
 * the register holds with the document locations every sitemap page of that
 * category lists, and stores `{catalog, category, expected, listed, missing, extra,
 * checkedAt, complete}`. A missing or extra entry raises a pipeline incident. A read
 * that fails makes the result incomplete with the reason, never a clean bill.
 *
 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A job wiring the sitemap, the readiness catalogues, the store and the incidents.
 */
class DiwooSitemapReconciliation extends TimedJob {

	/**
	 * The app config key that holds the last results.
	 *
	 * @var string
	 */
	public const CONFIG_KEY = WooReadinessService::RECONCILIATION_KEY;

	/**
	 * The incident kind of a reconciliation gap.
	 *
	 * @var string
	 */
	public const INCIDENT_KIND = 'sitemap-reconciliation';

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory        $time      The clock.
	 * @param WooReadinessService $readiness Lists the catalogues with a Woo sitemap.
	 * @param SitemapService      $sitemaps  Reads the register and renders the sitemap pages.
	 * @param IAppConfig          $config    Stores the results.
	 * @param PipelineIncidents   $incidents Tells the incident group about a gap.
	 * @param LoggerInterface     $logger    The logger.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly WooReadinessService $readiness,
		private readonly SitemapService $sitemaps,
		private readonly IAppConfig $config,
		private readonly PipelineIncidents $incidents,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		$this->setInterval(seconds: 86400);
		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(allow: false);
	}//end __construct()

	/**
	 * Reconcile every category of every Woo catalogue and raise an incident per gap.
	 *
	 * @param mixed $argument Unused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The job signature; the job takes no argument.
	 */
	protected function run($argument): void {
		foreach ($this->reconcile() as $result) {
			$this->report(result: $result);
		}
	}//end run()

	/**
	 * Warn about an incomplete category, and raise an incident when documents are missing or extra.
	 *
	 * @param array<string, mixed> $result One category's result.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function report(array $result): void {
		$subject = $result['catalog'] . '/' . $result['category'];
		if ($result['complete'] === false) {
			$this->logger->warning('[DiwooSitemapReconciliation] ' . $subject . ' incomplete: ' . (string)$result['reason']);
		}

		if ($result['missing'] === [] && $result['extra'] === []) {
			return;
		}

		$this->incidents->raise(
			kind: self::INCIDENT_KIND,
			subject: $subject,
			message: count($result['missing']) . ' public document(s) missing from the sitemap, '
				. count($result['extra']) . ' listed that the register does not hold publicly'
		);
	}//end report()

	/**
	 * Reconcile every category of every Woo catalogue and store the results.
	 *
	 * @return list<array<string, mixed>> One result per catalogue and category.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 */
	public function reconcile(): array {
		$results = [];
		foreach ($this->readiness->getWooEnabledCatalogs() as $catalog) {
			$slug = self::slugOf(catalog: $catalog);
			if ($slug === '') {
				continue;
			}

			foreach (array_keys($this->sitemaps->sitemapFiles()) as $category) {
				$results[] = $this->reconcileCategory(catalog: $slug, category: (string)$category);
			}
		}

		$this->config->setValueString(AppIdentity::APP_ID, self::CONFIG_KEY, (string)json_encode($results));

		return $results;
	}//end reconcile()

	/**
	 * The stored results of the last run, or null when it has not run.
	 *
	 * @param IAppConfig $config The app config.
	 *
	 * @return list<array<string, mixed>>|null The results.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-the-sitemaps-are-reconciled-against-the-register-daily-req-wno-003
	 */
	public static function lastResults(IAppConfig $config): ?array {
		$decoded = json_decode($config->getValueString(AppIdentity::APP_ID, self::CONFIG_KEY, ''), true);
		if (is_array($decoded) === false) {
			return null;
		}

		return array_values($decoded);
	}//end lastResults()

	/**
	 * Compare one category's public documents with what its sitemap pages list.
	 *
	 * @param string $catalog  The catalogue slug.
	 * @param string $category The sitemap file of the category.
	 *
	 * @return array<string, mixed> The result.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function reconcileCategory(string $catalog, string $category): array {
		$result = $this->uncheckedResult(catalog: $catalog, category: $category);

		try {
			$register = $this->sitemaps->publicDocumentLocations(catalogSlug: $catalog, categoryCode: $category);
			$listed = $this->listedLocations(catalog: $catalog, category: $category);
		} catch (\Throwable $e) {
			$result['reason'] = $e->getMessage();
			return $result;
		}

		return array_merge($result, self::comparison(register: $register, listed: $listed));
	}//end reconcileCategory()

	/**
	 * The counts and differences between the register's public documents and what the sitemap lists.
	 *
	 * @param array{publications: int, locations: list<string>} $register The register's public document locations.
	 * @param list<string>                                     $listed   The locations the sitemap pages list.
	 *
	 * @return array<string, mixed> The compared part of the result, complete.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function comparison(array $register, array $listed): array {
		return [
			'publications' => $register['publications'],
			'expected' => count($register['locations']),
			'listed' => count($listed),
			'missing' => array_values(array_diff($register['locations'], $listed)),
			'extra' => array_values(array_diff($listed, $register['locations'])),
			'complete' => true,
		];
	}//end comparison()

	/**
	 * One category's result before anything is compared: nothing counted, not complete.
	 *
	 * @param string $catalog  The catalogue slug.
	 * @param string $category The sitemap file of the category.
	 *
	 * @return array<string, mixed> The result.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function uncheckedResult(string $catalog, string $category): array {
		return [
			'catalog' => $catalog,
			'category' => $category,
			'publications' => 0,
			'expected' => 0,
			'listed' => 0,
			'missing' => [],
			'extra' => [],
			'checkedAt' => $this->time->getTime(),
			'complete' => false,
			'reason' => null,
		];
	}//end uncheckedResult()

	/**
	 * The document locations of every page the category's sitemap index names.
	 *
	 * @param string $catalog  The catalogue slug.
	 * @param string $category The sitemap file of the category.
	 *
	 * @return list<string> The locations.
	 *
	 * @throws RuntimeException When the index or a page cannot be built or read.
	 */
	private function listedLocations(string $catalog, string $category): array {
		$index = $this->readXml(response: $this->sitemaps->buildSitemapIndex(catalogSlug: $catalog, categoryCode: $category), what: 'the sitemap index');
		$listed = [];
		foreach (self::locs(xpath: $index, path: '/s:sitemapindex/s:sitemap/s:loc') as $pageUrl) {
			$page = self::pageNumber(pageUrl: $pageUrl);
			$response = $this->sitemaps->buildSitemap(catalogSlug: $catalog, categoryCode: $category, page: $page);
			$xpath = $this->readXml(response: $response, what: 'sitemap page ' . $page);
			array_push($listed, ...self::locs(xpath: $xpath, path: '/s:urlset/s:url/s:loc'));
		}

		return array_values(array_unique($listed));
	}//end listedLocations()

	/**
	 * The page number a sitemap index entry points at.
	 *
	 * @param string $pageUrl The sitemap page address.
	 *
	 * @return int The page number, at least 1.
	 *
	 * @throws RuntimeException When the address carries no page number.
	 */
	private static function pageNumber(string $pageUrl): int {
		$query = [];
		parse_str((string)parse_url($pageUrl, PHP_URL_QUERY), $query);
		$page = (int)($query['page'] ?? 0);
		if ($page < 1) {
			throw new RuntimeException('the sitemap index names a page without a number: ' . $pageUrl);
		}

		return $page;
	}//end pageNumber()

	/**
	 * A rendered sitemap response as an XPath, refusing an error status or unreadable XML.
	 *
	 * @param XMLResponse $response The response.
	 * @param string                             $what     What it is, for the reason.
	 *
	 * @return DOMXPath The XPath, with `s` for the sitemap namespace.
	 *
	 * @throws RuntimeException When the response is an error or not XML.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function readXml(XMLResponse $response, string $what): DOMXPath {
		if ($response->getStatus() !== 200) {
			throw new RuntimeException($what . ' answered HTTP ' . $response->getStatus());
		}

		$xpath = new DOMXPath(self::parsedXml(xml: $response->render(), what: $what));
		$xpath->registerNamespace('s', StandardsVersionServiceInterface::SITEMAP_NAMESPACE);

		return $xpath;
	}//end readXml()

	/**
	 * Parse XML without letting libxml's errors leak into the request.
	 *
	 * @param string $xml  The rendered XML.
	 * @param string $what What it is, for the reason.
	 *
	 * @return DOMDocument
	 *
	 * @throws RuntimeException When it is not readable XML.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function parsedXml(string $xml, string $what): DOMDocument {
		$dom = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$parsed = $dom->loadXML($xml);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		if ($parsed === false) {
			throw new RuntimeException($what . ' is not readable XML');
		}

		return $dom;
	}//end parsedXml()

	/**
	 * The trimmed text of every node a path selects.
	 *
	 * @param DOMXPath $xpath The XPath.
	 * @param string    $path  The path.
	 *
	 * @return list<string> The texts.
	 */
	private static function locs(DOMXPath $xpath, string $path): array {
		$locs = [];
		$nodes = $xpath->query($path);
		if ($nodes === false) {
			return [];
		}

		foreach ($nodes as $node) {
			$locs[] = trim((string)$node->textContent);
		}

		return $locs;
	}//end locs()

	/**
	 * The slug of a catalogue row, an entity or an array.
	 *
	 * @param mixed $catalog The catalogue.
	 *
	 * @return string The slug, or '' when it has none.
	 */
	private static function slugOf(mixed $catalog): string {
		if (is_array($catalog) === true) {
			return (string)($catalog['slug'] ?? '');
		}

		if (is_object($catalog) === true) {
			$slug = $catalog->getSlug();
			if (is_string($slug) === true) {
				return $slug;
			}
		}

		return '';
	}//end slugOf()
}//end class
