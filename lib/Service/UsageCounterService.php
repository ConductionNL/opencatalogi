<?php

/**
 * OpenCatalogi Usage Counter Service.
 *
 * Privacy-safe, aggregate-only usage counting for publications. Records daily
 * view/download counts as OpenRegister objects in a `usageCounter` schema —
 * one object per (publication, date, kind). NO IP address, user agent, session
 * id, referrer, or any other request attribute is ever persisted. Aggregation,
 * roll-ups, and top-N ranking are computed by querying those counter objects
 * through OpenRegister object search (hydra ADR-022 — no bespoke tables/SQL).
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use OCA\OpenCatalogi\Contract\PublicationUsage;
use OCA\OpenCatalogi\Contract\UsageCounterServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Aggregate-only usage counting and statistics for publications.
 *
 * @spec openspec/specs/publication-usage-analytics/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class UsageCounterService implements UsageCounterServiceInterface {

	/**
	 * IAppConfig key holding the OpenRegister register id for counter objects.
	 *
	 * @var string
	 */
	private const CONFIG_REGISTER = 'usageCounter_register';

	/**
	 * IAppConfig key holding the OpenRegister schema id for counter objects.
	 *
	 * @var string
	 */
	private const CONFIG_SCHEMA = 'usageCounter_schema';

	/**
	 * IAppConfig key holding the configurable known-crawler user-agent list (CSV).
	 *
	 * The shipped default below is applied when the key is unset, so operators
	 * can extend the list without a code release (ANA-003).
	 *
	 * @var string
	 */
	private const CONFIG_CRAWLERS = 'usage_counter_crawlers';

	/**
	 * The series column each counted kind adds to.
	 *
	 * @var array<string, string>
	 */
	private const KIND_COLUMNS = [
		self::KIND_VIEW => 'views',
		self::KIND_DOWNLOAD => 'downloads',
	];

	/**
	 * Shipped default known-crawler substrings (case-insensitive match on UA).
	 *
	 * Search engines, monitoring probes, and the DCAT/sitemap harvesters whose
	 * automated reads are not citizen "reach". Evaluated in memory only; the
	 * user agent itself is never stored, hashed, or logged (ANA-003).
	 *
	 * @var array<int, string>
	 */
	private const DEFAULT_CRAWLERS = [
		'bot',
		'crawl',
		'spider',
		'slurp',
		'googlebot',
		'bingbot',
		'duckduckbot',
		'yandex',
		'baiduspider',
		'facebookexternalhit',
		'monitoring',
		'pingdom',
		'uptimerobot',
		'curl',
		'wget',
		'python-requests',
		'go-http-client',
		'headlesschrome',
	];

	/**
	 * UsageCounterService constructor.
	 *
	 * @param IAppConfig $appConfig App config (register/schema/crawler list).
	 * @param IAppManager $appManager Detects whether OpenRegister is installed.
	 * @param ContainerInterface $container DI container for the OR ObjectService.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resolve the OpenRegister ObjectService, or null when it is unavailable.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService|null The ObjectService, or null.
	 *
	 * @spec exclude Lazy dependency-injection accessor — resolves the OpenRegister
	 *       ObjectService from the container; pure framework plumbing, no domain behaviour.
	 */
	public function getObjectService(): ?\OCA\OpenRegister\Service\ObjectService {
		if (in_array(needle: 'openregister', haystack: $this->appManager->getInstalledApps()) === true) {
			return $this->container->get('OCA\OpenRegister\Service\ObjectService');
		}

		return null;
	}//end getObjectService()

	/**
	 * Determine whether a request's user agent matches the known-crawler list.
	 *
	 * The user agent is evaluated in memory only — it is NEVER stored, hashed,
	 * or logged from this path (ANA-003). An empty UA is treated as a crawler
	 * (automated clients commonly omit it).
	 *
	 * @param string|null $userAgent The raw User-Agent header value, or null.
	 *
	 * @return boolean True when the request should NOT be counted.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function isCrawler(?string $userAgent): bool {
		$userAgent = trim((string)$userAgent);
		return $userAgent === '' || $this->matchesCrawler(agent: strtolower($userAgent)) === true;
	}//end isCrawler()

	/**
	 * Whether a lower-cased user agent contains one of the crawler substrings.
	 *
	 * @param string $agent The trimmed, lower-cased user agent.
	 *
	 * @return boolean True when a non-empty crawler substring occurs in it.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function matchesCrawler(string $agent): bool {
		foreach ($this->getCrawlerList() as $pattern) {
			if ($pattern !== '' && str_contains($agent, $pattern) === true) {
				return true;
			}
		}

		return false;
	}//end matchesCrawler()

	/**
	 * Resolve the configured crawler substring list (shipped default + config).
	 *
	 * @return array<int, string> Lower-cased crawler substrings.
	 *
	 * @spec exclude Config plumbing — merges the shipped default crawler list with the
	 *       operator-configurable CSV; no counting/aggregation behaviour of its own.
	 */
	private function getCrawlerList(): array {
		$configured = (string)$this->appConfig->getValueString('opencatalogi', self::CONFIG_CRAWLERS, '');
		if (trim($configured) === '') {
			return self::DEFAULT_CRAWLERS;
		}

		$extra = array_filter(
			array_map(
				static fn (string $item): string => strtolower(trim($item)),
				explode(',', $configured)
			)
		);

		return array_values(array_unique(array_merge(self::DEFAULT_CRAWLERS, $extra)));
	}//end getCrawlerList()

	/**
	 * Increment today's usage counter for a publication, fire-and-forget.
	 *
	 * Performs a read-modify-write upsert on today's `(publication, date, kind)`
	 * counter object in OpenRegister. A small lost-update tolerance is accepted
	 * by design: two concurrent increments may drop one count (documented in
	 * ANA-002). Any failure is logged and swallowed — counting MUST never break
	 * or slow the originating public read (ANA-001 / APB-014 posture).
	 *
	 * The stored object contains ONLY publication reference, date, kind, and
	 * count. No request-derived attribute is ever written (ANA-002).
	 *
	 * @param PublicationUsage $usage The publication, kind and catalog being counted.
	 * @param string|null $userAgent Request UA, evaluated for crawler-skip only.
	 *
	 * @return boolean True when a count was recorded; false when skipped/failed.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function increment(PublicationUsage $usage, ?string $userAgent = null): bool {
		try {
			return $this->record(usage: $usage, userAgent: $userAgent);
		} catch (\Throwable $e) {
			// ANA-001: a counting failure MUST be logged and swallowed, never
			// propagated. The user-agent is deliberately NOT included (ANA-003).
			$this->logger->warning(
				'[UsageCounterService] count failed (swallowed)',
				[
					'kind' => $usage->kind,
					'error' => $e->getMessage(),
				]
			);
			return false;
		}//end try

	}//end increment()

	/**
	 * Count one usage unless it is not countable, comes from a crawler, or has no counter store.
	 *
	 * @param PublicationUsage $usage The publication, kind and catalog being counted.
	 * @param string|null $userAgent Request UA, evaluated for crawler-skip only.
	 *
	 * @return boolean True when a count was recorded.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function record(PublicationUsage $usage, ?string $userAgent): bool {
		$count = new UsageCount(publicationId: $usage->publicationId, kind: $usage->kind);
		$count->catalog = $usage->catalog;

		// Best-effort bot filtering — evaluated in memory, UA discarded (ANA-003).
		if ($count->isCountable() === false
			|| $this->isCrawler(userAgent: $userAgent) === true
			|| $this->bindCounterStore(count: $count) === false
		) {
			return false;
		}

		$this->saveCount(count: $count);
		return true;
	}//end record()

	/**
	 * Point a count at the counter store: the object service, register and schema.
	 *
	 * @param UsageCount $count The count.
	 *
	 * @return bool False when OpenRegister is missing or the counter register or schema is unconfigured.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function bindCounterStore(UsageCount $count): bool {
		$count->objectService = $this->getObjectService();
		if ($count->objectService === null) {
			return false;
		}

		$register = $this->getRegisterId();
		$schema = $this->getSchemaId();
		if ($register === null || $schema === null) {
			$this->logger->info('[UsageCounterService] counter register/schema unconfigured; skipping count');
			return false;
		}

		$count->register = $register;
		$count->schema = $schema;
		return true;
	}//end bindCounterStore()

	/**
	 * Add the count to today's counter, or create that counter with a count of 1.
	 *
	 * The catalog is an optional roll-up label only (no personal data); it
	 * mirrors the publication's own catalog and never carries request-derived
	 * attributes.
	 *
	 * @param UsageCount $count The count, bound to the counter store.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function saveCount(UsageCount $count): void {
		$existing = $this->findCounter(count: $count);
		if ($existing === null) {
			$count->objectService->saveObject(
				object: $count->firstCounter(),
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $count->register, schema: $count->schema)),
				_rbac: false,
				_multitenancy: false
			);
			return;
		}

		$this->incrementCounter(count: $count, existing: $existing);
	}//end saveCount()

	/**
	 * Add one to an existing counter and save it in place.
	 *
	 * @param UsageCount                  $count    The count being recorded.
	 * @param array<string, mixed>|object $existing The stored counter.
	 *
	 * @return void
	 */
	private function incrementCounter(UsageCount $count, array|object $existing): void {
		$data = $this->normaliseCounter(row: $existing);
		$data['count'] = ((int)($data['count'] ?? 0) + 1);
		$count->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $count->register, schema: $count->schema),
				uuid: (string)($data['id'] ?? $data['uuid'] ?? '')
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end incrementCounter()

	/**
	 * Find today's counter object for a (publication, date, kind) tuple.
	 *
	 * @param UsageCount $count The count, bound to the counter store.
	 *
	 * @return array<string, mixed>|object|null The counter, or null if absent.
	 *
	 * @spec exclude Internal query helper for increment()/aggregate(); the public
	 *       counting + aggregation contract is covered by increment() and getPublicationStats().
	 */
	private function findCounter(UsageCount $count) {
		$results = $count->objectService->searchObjects(
			query: $count->counterQuery(),
			_rbac: false,
			_multitenancy: false,
		);

		if (is_array($results) === true && empty($results) === false) {
			return $results[0];
		}

		return null;
	}//end findCounter()

	/**
	 * Fetch all counter objects for a publication within a date range.
	 *
	 * @param string $publicationId Publication UUID.
	 * @param string|null $from Inclusive start day (Y-m-d), or null.
	 * @param string|null $to Inclusive end day (Y-m-d), or null.
	 *
	 * @return array<int, array<string, mixed>> Normalised counter rows.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function getCountersForPublication(string $publicationId, ?string $from = null, ?string $to = null): array {
		return $this->filterByRange(rows: $this->searchCounters(filter: ['publication' => $publicationId]), from: $from, to: $to);
	}//end getCountersForPublication()

	/**
	 * Fetch all counter objects for a catalog within a date range.
	 *
	 * @param string $catalog Catalog slug (roll-up label on the counter).
	 * @param string|null $from Inclusive start day (Y-m-d), or null.
	 * @param string|null $to Inclusive end day (Y-m-d), or null.
	 *
	 * @return array<int, array<string, mixed>> Normalised counter rows.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function getCountersForCatalog(string $catalog, ?string $from = null, ?string $to = null): array {
		return $this->filterByRange(rows: $this->searchCounters(filter: ['catalog' => $catalog]), from: $from, to: $to);
	}//end getCountersForCatalog()

	/**
	 * Fetch every counter object on the instance within a date range.
	 *
	 * Instance-wide reads feed the dashboard usage card: all publications, all
	 * catalogs. The rows are the same privacy-safe aggregates as the per-object
	 * queries (publication, date, kind, count), never request data.
	 *
	 * @param string|null $from Inclusive start day (Y-m-d), or null.
	 * @param string|null $to Inclusive end day (Y-m-d), or null.
	 *
	 * @return array<int, array<string, mixed>> Normalised counter rows.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
	 */
	public function getCountersForInstance(?string $from = null, ?string $to = null): array {
		return $this->filterByRange(rows: $this->searchCounters(filter: []), from: $from, to: $to);
	}//end getCountersForInstance()

	/**
	 * Search every counter object on the configured register and schema.
	 *
	 * @param array<string, string> $filter The fields the counters must match, next to the register and schema.
	 *
	 * @return array<int, mixed> The counter objects, or none when OpenRegister or the configuration is missing.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function searchCounters(array $filter): array {
		$objectService = $this->getObjectService();
		$register = $this->getRegisterId();
		$schema = $this->getSchemaId();
		if ($objectService === null || $register === null || $schema === null) {
			return [];
		}

		$query = ['@self' => ['register' => $register, 'schema' => $schema]] + $filter;
		$results = $objectService->searchObjects(query: $query, _rbac: false, _multitenancy: false);

		if (is_array($results) === false) {
			return [];
		}

		return $results;
	}//end searchCounters()

	/**
	 * Compute per-publication statistics: totals plus a daily timeseries.
	 *
	 * Pure aggregation over counter rows (no SQL) — the result is privacy-safe
	 * by construction because the inputs hold only (publication, date, kind,
	 * count). Returns the counting-start date so callers can distinguish "zero
	 * views" from "not yet measured" (ANA-004).
	 *
	 * @param string $publicationId Publication UUID.
	 * @param string|null $from Inclusive start day (Y-m-d), or null.
	 * @param string|null $to Inclusive end day (Y-m-d), or null.
	 *
	 * @return array{views:int,downloads:int,series:array<int,array{date:string,views:int,downloads:int}>,countingStart:?string}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function getPublicationStats(string $publicationId, ?string $from = null, ?string $to = null): array {
		$rows = $this->getCountersForPublication(publicationId: $publicationId, from: $from, to: $to);
		return $this->aggregateSeries(rows: $rows);
	}//end getPublicationStats()

	/**
	 * Compute catalog roll-up: totals plus top-N publications by views/downloads.
	 *
	 * @param string $catalog Catalog slug.
	 * @param string|null $from Inclusive start day (Y-m-d), or null.
	 * @param string|null $to Inclusive end day (Y-m-d), or null.
	 * @param integer $top Number of top publications to return (default 10).
	 *
	 * @return array{views:int,downloads:int,topViewed:array<int,array{publication:string,views:int,downloads:int}>,topDownloaded:array<int,array{publication:string,views:int,downloads:int}>}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function getCatalogStats(string $catalog, ?string $from = null, ?string $to = null, int $top = 10): array {
		$rows = $this->getCountersForCatalog(catalog: $catalog, from: $from, to: $to);
		return $this->aggregateCatalog(rows: $rows, top: $top);
	}//end getCatalogStats()

	/**
	 * Compute the instance-wide daily usage series for the dashboard card.
	 *
	 * Sums every counter object per day into one series of publication views
	 * and file downloads. The window defaults to the last 30 days (inclusive,
	 * UTC). The counting-start marker is taken from the FULL counter set, not
	 * the window, so a card showing an empty month can still say when
	 * measurement began (ANA-004 "zero" versus "not measured").
	 *
	 * These are request counts, never unique visitors, and they cover only the
	 * public publication and download reads that the usage counters record.
	 * Page views on a Portaliq-served portal are measured by Portaliq's traffic
	 * analytics, not here.
	 *
	 * @param string|null $from Inclusive start day (Y-m-d); null means 29 days before `$to`.
	 * @param string|null $to Inclusive end day (Y-m-d); null means today (UTC).
	 *
	 * @return array{views:int,downloads:int,series:array<int,array{date:string,views:int,downloads:int}>,countingStart:?string,from:string,to:string}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
	 */
	public function aggregateInstanceSeries(?string $from = null, ?string $to = null): array {
		$utc = new DateTimeZone('UTC');
		$to = $this->dayOr(value: $to, fallback: (new DateTimeImmutable('today', $utc))->format('Y-m-d'));
		$from = $this->dayOr(value: $from, fallback: (new DateTimeImmutable($to, $utc))->modify('-29 days')->format('Y-m-d'));

		// One OR query: the unfiltered set yields the counting start, the
		// windowed subset yields the series and totals.
		$rows = $this->getCountersForInstance(from: null, to: null);
		$countingStart = $this->aggregateSeries(rows: $rows)['countingStart'];
		$windowed = $this->aggregateSeries(rows: $this->filterByRange(rows: $rows, from: $from, to: $to));

		return array_replace($windowed, ['countingStart' => $countingStart, 'from' => $from, 'to' => $to]);
	}//end aggregateInstanceSeries()

	/**
	 * The value when it is a well-formed calendar day, otherwise the fallback.
	 *
	 * @param string|null $value The candidate day.
	 * @param string $fallback The day to use instead.
	 *
	 * @return string The day.
	 *
	 * @spec exclude Input-shape guard for aggregateInstanceSeries(); the window
	 *       contract is asserted through that method.
	 */
	private function dayOr(?string $value, string $fallback): string {
		if ($value === null || $this->isDay(value: $value) === false) {
			return $fallback;
		}

		return $value;
	}//end dayOr()

	/**
	 * Whether a string is a well-formed calendar day (Y-m-d).
	 *
	 * @param string $value The candidate.
	 *
	 * @return boolean True for a valid Y-m-d day.
	 *
	 * @spec exclude Input-shape guard for aggregateInstanceSeries(); the window
	 *       contract is asserted through that method.
	 */
	private function isDay(string $value): bool {
		if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value) !== 1) {
			return false;
		}

		try {
			// Round-trip so an overflowing day (2026-02-30) is refused too.
			$parsed = new DateTimeImmutable($value, new DateTimeZone('UTC'));
		} catch (Exception) {
			return false;
		}

		return $parsed->format('Y-m-d') === $value;
	}//end isDay()

	/**
	 * Aggregate counter rows into totals and a sorted daily series.
	 *
	 * Exposed as a pure function (no OR dependency) so the aggregation maths is
	 * independently unit-testable.
	 *
	 * @param array<int, array<string, mixed>> $rows Counter rows.
	 *
	 * @return array{views:int,downloads:int,series:array<int,array{date:string,views:int,downloads:int}>,countingStart:?string}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function aggregateSeries(array $rows): array {
		$byDate = $this->tally(rows: $rows, key: 'date');
		$countingStart = null;
		if ($byDate !== []) {
			$countingStart = min(array_column($byDate, 'date'));
		}

		ksort($byDate);

		return [
			'views' => array_sum(array_column($byDate, 'views')),
			'downloads' => array_sum(array_column($byDate, 'downloads')),
			'series' => array_values($byDate),
			'countingStart' => $countingStart,
		];

	}//end aggregateSeries()

	/**
	 * Sum the view and download counts of the rows per value of one field.
	 *
	 * Rows without a value for the field are skipped; a row of another kind
	 * still opens its bucket. Negative and non-numeric counts count as 0.
	 *
	 * @param array<int, mixed> $rows Counter rows (arrays or ObjectEntity).
	 * @param string $key The field to group by (`date`, `publication`).
	 *
	 * @return array<string, array<string, mixed>> One bucket per value, in first-seen order.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function tally(array $rows, string $key): array {
		$buckets = [];
		foreach ($rows as $row) {
			$row = $this->normaliseCounter(row: $row);
			$value = (string)($row[$key] ?? '');
			if ($value !== '') {
				$bucket = ($buckets[$value] ?? [$key => $value, 'views' => 0, 'downloads' => 0]);
				$buckets[$value] = $this->addCount(bucket: $bucket, row: $row);
			}
		}

		return $buckets;
	}//end tally()

	/**
	 * Add a row's count to the bucket column of its kind; other kinds add nothing.
	 *
	 * @param array<string, mixed> $bucket The bucket with `views` and `downloads`.
	 * @param array<string, mixed> $row The normalised counter row.
	 *
	 * @return array<string, mixed> The bucket.
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	private function addCount(array $bucket, array $row): array {
		$column = (self::KIND_COLUMNS[(string)($row['kind'] ?? '')] ?? null);
		if ($column !== null) {
			$bucket[$column] += max(0, (int)($row['count'] ?? 0));
		}

		return $bucket;
	}//end addCount()

	/**
	 * Aggregate catalog counter rows into totals and top-N rankings.
	 *
	 * Pure function (no OR dependency) for independent unit testing of the
	 * roll-up and ranking maths (ANA-005).
	 *
	 * @param array<int, array<string, mixed>> $rows Counter rows.
	 * @param integer $top Number of top entries (>= 1).
	 *
	 * @return array{views:int,downloads:int,topViewed:array<int,array{publication:string,views:int,downloads:int}>,topDownloaded:array<int,array{publication:string,views:int,downloads:int}>}
	 *
	 * @spec openspec/specs/publication-usage-analytics/spec.md
	 */
	public function aggregateCatalog(array $rows, int $top = 10): array {
		$top = max(1, $top);
		$entries = array_values($this->tally(rows: $rows, key: 'publication'));

		$byViews = $entries;
		usort($byViews, static fn (array $a, array $b): int => ($b['views'] <=> $a['views']));

		$byDownloads = $entries;
		usort($byDownloads, static fn (array $a, array $b): int => ($b['downloads'] <=> $a['downloads']));

		return [
			'views' => array_sum(array_column($entries, 'views')),
			'downloads' => array_sum(array_column($entries, 'downloads')),
			'topViewed' => array_slice($byViews, 0, $top),
			'topDownloaded' => array_slice($byDownloads, 0, $top),
		];

	}//end aggregateCatalog()

	/**
	 * Filter counter rows to those whose `date` falls within [from, to].
	 *
	 * @param array<int, mixed> $rows Counter rows (arrays or ObjectEntity).
	 * @param string|null $from Inclusive start day, or null for open start.
	 * @param string|null $to Inclusive end day, or null for open end.
	 *
	 * @return array<int, array<string, mixed>> Normalised, in-range rows.
	 *
	 * @spec exclude Pure date-range filter helper for the aggregation queries; the
	 *       range contract is asserted through getPublicationStats()/getCatalogStats().
	 */
	private function filterByRange(array $rows, ?string $from, ?string $to): array {
		$out = [];
		foreach ($rows as $row) {
			$row = $this->normaliseCounter(row: $row);
			if ($this->inDayRange(date: (string)($row['date'] ?? ''), range: [$from, $to]) === true) {
				$out[] = $row;
			}
		}

		return $out;
	}//end filterByRange()

	/**
	 * Whether a day lies within an inclusive range whose ends may be open.
	 *
	 * @param string $date The row's day; '' is never in range.
	 * @param array{0: ?string, 1: ?string} $range The start and end day, null for an open end.
	 *
	 * @return boolean True when the day is set and inside the range.
	 *
	 * @spec exclude Pure date-range predicate for filterByRange(); the range contract is
	 *       asserted through getPublicationStats()/getCatalogStats().
	 */
	private function inDayRange(string $date, array $range): bool {
		return $date !== ''
			&& ($range[0] === null || $date >= $range[0])
			&& ($range[1] === null || $date <= $range[1]);
	}//end inDayRange()

	/**
	 * Normalise an OR object (ObjectEntity or array) to a flat counter array.
	 *
	 * @param mixed $row The counter object as returned by OR search.
	 *
	 * @return array<string, mixed> Flat counter data.
	 *
	 * @spec exclude Shape-normalisation plumbing — flattens an OR ObjectEntity/array into
	 *       a plain counter array; no domain behaviour.
	 */
	private function normaliseCounter(mixed $row): array {
		if (is_array($row) === true) {
			return $row;
		}

		if (is_object($row) === true) {
			if (method_exists($row, 'jsonSerialize') === true) {
				$data = $row->jsonSerialize();
				if (is_array($data) === true) {
					return $data;
				}
			}

			return (array)$row;
		}

		return [];
	}//end normaliseCounter()

	/**
	 * Resolve the configured counter register id, or null when unset.
	 *
	 * @return string|null The register id.
	 *
	 * @spec exclude Config accessor for the counter register id; pure plumbing.
	 */
	public function getRegisterId(): ?string {
		$value = (string)$this->appConfig->getValueString('opencatalogi', self::CONFIG_REGISTER, '');
		if ($value === '') {
			return null;
		}

		return $value;
	}//end getRegisterId()

	/**
	 * Resolve the configured counter schema id, or null when unset.
	 *
	 * @return string|null The schema id.
	 *
	 * @spec exclude Config accessor for the counter schema id; pure plumbing.
	 */
	public function getSchemaId(): ?string {
		$value = (string)$this->appConfig->getValueString('opencatalogi', self::CONFIG_SCHEMA, '');
		if ($value === '') {
			return null;
		}

		return $value;
	}//end getSchemaId()
}//end class
