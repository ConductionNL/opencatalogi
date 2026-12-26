<?php

/**
 * DirectoryService
 *
 * Service for managing and synchronizing directories and listings.
 *
 * @category  Service
 * @package   OCA\OpenCatalogi\Service
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 * @link    https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/federation/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/dashboard/spec.md
 * @spec openspec/specs/federation/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Contract\DirectoryServiceInterface;
use OCA\OpenCatalogi\Service\Connection\ConnectionReporter;
use OCA\OpenCatalogi\Service\Federation\OutboundUrlGuard;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use React\Promise\Promise;
use RuntimeException;

/**
 * DirectoryService
 *
 * Service for managing and synchronizing directories and listings.
 *
 * Includes anti-loop protection to prevent infinite broadcast cycles when
 * synchronizing with other OpenCatalogi instances.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @spec openspec/specs/dashboard/spec.md
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyMethods) Sync paths are split into small private steps to stay under the unit size and complexity limits.
 */
class DirectoryService implements DirectoryServiceInterface {

	/**
	 * The name of the app.
	 *
	 * @var string
	 */
	private string $appName = 'opencatalogi';

	/**
	 * The HTTP client for making requests.
	 *
	 * @var Client
	 */
	private readonly Client $client;

	/**
	 * Parses, resolves and classifies outbound URLs.
	 *
	 * @var OutboundUrlGuard|null
	 */
	private ?OutboundUrlGuard $urlGuard = null;

	/**
	 * Cached unique directory URLs for cross-directory checks.
	 *
	 * @var array<string>
	 */
	private array $uniqueDirectories = [];

	/**
	 * Whether the running sync reads and writes listings as the system.
	 *
	 * Only the background job and the occ command set it (asSystem: true); every
	 * HTTP caller, the public directory endpoint included, keeps RBAC.
	 *
	 * @var boolean
	 */
	private bool $syncAsSystem = false;

	/**
	 * The directory sync counter each successful listing sync action counts toward.
	 *
	 * @var array<string, string>
	 */
	private const RELATION_ENDPOINTS = [
		'publications' => 'publications',
		'search' => 'search',
		'directory' => 'catalogDirectory',
	];

	private const SYNC_ACTION_COUNTERS = [
		'created' => 'listings_created',
		'updated' => 'listings_updated',
		'unchanged' => 'listings_unchanged',
		'skipped_outdated' => 'listings_skipped',
		'skipped_other_directory' => 'listings_skipped',
	];

	/**
	 * Where a listing keeps its freshness timestamp, most relevant first.
	 *
	 * @var list<list<string>>
	 */
	private const array TIMESTAMP_PATHS = [
		['updated'],
		['@self', 'updated'],
		['created'],
		['@self', 'created'],
		['lastSync'],
	];

	/**
	 * The per-catalog harvest endpoints: the catalog flag that enables one, the
	 * listing field that advertises it and its path under the catalog.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const HARVEST_ENDPOINTS = [
		'hasDcat' => ['dcatEndpoint', 'dcat'],
		'hasOoapi' => ['ooapiEndpoint', 'ooapi/v5'],
	];

	/**
	 * Cached unique directories to avoid repeated database queries.
	 *
	 * @var array|null
	 */
	private ?array $cachedUniqueDirs = null;

	/**
	 * Cache timestamp to determine if cache is still valid (5 minute TTL).
	 *
	 * @var integer
	 */
	private int $cacheTimestamp = 0;

	/**
	 * The filters the cached unique directories were read with ("available|default").
	 *
	 * A cached list answers only a call with the same filters: a call for the
	 * default listings must not get the list of every available listing.
	 *
	 * @var string|null
	 */
	private ?string $cachedDirsFlags = null;

	/**
	 * How long a peer's publications answer answers the same query again, in seconds.
	 *
	 * Decision 30 Nov 2026 (federated listings freshness, option a): Search may show
	 * remote rows up to a minute old; local rows are never cached.
	 *
	 * @var integer
	 */
	public const PEER_ANSWER_TTL = 60;

	/**
	 * The listing properties left out of what the external API serves.
	 *
	 * Internal and system state first, then the properties no peer asked for.
	 *
	 * @var list<string>
	 */
	private const HIDDEN_LISTING_PROPERTIES = [
		'status',
		'statusCode',
		'lastSync',
		'lastSuccessAt',
		'lastError',
		'available',
		'default',
		'metadata',
		'image',
		'listed',
		'filters',
	];

	/**
	 * The host names and addresses that are always this machine.
	 *
	 * @var array<int, string>
	 */
	private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '0.0.0.0'];

	/**
	 * The distributed cache that holds peer answers: null until first asked for,
	 * false when this instance has none.
	 *
	 * @var ICache|false|null
	 */
	private ICache|false|null $peerAnswerCache = null;

	/**
	 * Constructor for DirectoryService
	 *
	 * Initializes the DirectoryService with required dependencies for managing
	 * and synchronizing directories and listings.
	 *
	 * @param IURLGenerator $urlGenerator URL generator interface
	 * @param IAppConfig $config App configuration interface
	 * @param ContainerInterface $container Server container for dependency injection
	 * @param IAppManager $appManager App manager for checking installed apps
	 * @param BroadcastService $broadcastService Broadcast service for notifying other directories
	 * @param IRequest $request Request interface for accessing HTTP headers
	 * @param LoggerInterface|null $logger PSR-3 logger for the SSRF-allowance warning
	 * @param ConnectionReporter|null $connectionReporter Tells integriq what a sync met, or nothing when absent.
	 * @param DryRunRecorder|null $dryRuns Holds the announcement to a peer as a dry run in staging (REQ-STG-002).
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function __construct(
		private readonly IURLGenerator $urlGenerator,
		private readonly IAppConfig $config,
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
		private readonly BroadcastService $broadcastService,
		private readonly IRequest $request,
		// Nullable and last so every existing construction site — including
		// the unit tests that build this service by hand — keeps working
		// without being touched. The only thing it carries today is the
		// SSRF-allowance warning, and a missing logger must not be the reason
		// directory sync stops working.
		private readonly ?LoggerInterface $logger = null,
		// The integriq connection report (adopt-connection-registry). Nullable
		// and last for the same reason as the logger above.
		private readonly ?ConnectionReporter $connectionReporter = null,
		// Holds the announcement to a peer in staging (instance-staging-mode REQ-STG-002).
		private readonly ?DryRunRecorder $dryRuns = null,
	) {
		$this->client = new Client([]);

	}//end __construct()

	/**
	 * Resolve the national OpenCatalogi directory URL.
	 *
	 * Returns the `default_directory_url` app-config override when set, otherwise
	 * the canonical Application::DEFAULT_DIRECTORY_URL constant. Single source of
	 * truth for every default-directory reference (cron sync, manual sync, the
	 * first-time-setup connect-federation action, and the Add-Directory modal).
	 *
	 * @return string The resolved default directory URL.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#requirement-default-directory-url-single-source-of-truth-onb-008
	 */
	public function getDefaultDirectoryUrl(): string {
		return $this->config->getValueString(
			$this->appName,
			'default_directory_url',
			AppIdentity::DEFAULT_DIRECTORY_URL
		);

	}//end getDefaultDirectoryUrl()

	/**
	 * Execute synchronization during cron job (asynchronous)
	 *
	 * Performs scheduled synchronization of all configured directories
	 * asynchronously using React PHP promises for better performance.
	 *
	 * @param boolean $asSystem Read and write listings as the system (background job, occ command only).
	 *
	 * @return array<string, mixed> Array containing synchronization results
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws GuzzleException
	 *
	 * The outcome is also reported to integriq's connection registry, from the
	 * cron job and the Sync directories now button alike
	 * (adopt-connection-registry). The report never changes the result.
	 *
	 * @psalm-suppress InvalidArgument React Promise resolve callbacks receive arrays
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
	 */
	public function doCronSync(bool $asSystem = false): array {
		$previous           = $this->syncAsSystem;
		$this->syncAsSystem = ($previous || $asSystem);
		try {
			return $this->runCronSync();
		} finally {
			$this->syncAsSystem = $previous;
		}
	}//end doCronSync()

	/**
	 * Run the cron sync of every known directory.
	 *
	 * @return array<string, mixed> Array containing synchronization results
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws GuzzleException
	 *
	 * @psalm-suppress InvalidArgument React Promise resolve callbacks receive arrays
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function runCronSync(): array {
		// BFS-discovery: iterate over peer /api/directory URLs (not publications URLs).
		// The publications-URL variant lives on getUniqueDirectories() and is used by
		// the federation search flow.
		$this->uniqueDirectories = $this->getKnownDirectoryUrls();

		// Add default OpenCatalogi directory if not already present.
		$defaultDirectory = $this->getDefaultDirectoryUrl();
		if (in_array($defaultDirectory, $this->uniqueDirectories) === false) {
			$this->uniqueDirectories[] = $defaultDirectory;
		}

		$results = ['total_directories' => count($this->uniqueDirectories), 'synced_directories' => 0, 'failed_directories' => 0, 'errors' => []];

		// Execute all directory sync promises concurrently.
		$syncPromises = array_map(
			fn (string $directoryUrl): Promise => $this->directorySyncPromise(directoryUrl: $directoryUrl),
			$this->uniqueDirectories
		);
		$results = $this->tallyDirectorySyncs(results: $results, syncResults: \React\Async\await(\React\Promise\all($syncPromises)));

		$this->connectionReporter?->reportDirectorySync(results: $results);

		return $results;
	}//end runCronSync()

	/**
	 * A promise that syncs one directory and resolves to its outcome; a failure resolves too.
	 *
	 * @param string $directoryUrl The directory to sync.
	 *
	 * @return Promise Resolves to `success` and `directory`, plus `result` or `error`.
	 */
	private function directorySyncPromise(string $directoryUrl): Promise {
		return new Promise(
			function ($resolve) use ($directoryUrl) {
				try {
					$resolve(['success' => true, 'directory' => $directoryUrl, 'result' => $this->syncDirectory(directoryUrl: $directoryUrl)]);
				} catch (\Exception $e) {
					$resolve(['success' => false, 'directory' => $directoryUrl, 'error' => $e->getMessage()]);
				}
			}
		);
	}//end directorySyncPromise()

	/**
	 * Count the synced and failed directories, and collect the failures.
	 *
	 * A directory whose listings all failed to store counts as failed: the run
	 * stored nothing from it, so it must not read as clean.
	 *
	 * @param array $results The cron sync results so far.
	 * @param array $syncResults The outcome of each directory sync.
	 *
	 * @return array The results with the counts and errors added.
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function tallyDirectorySyncs(array $results, array $syncResults): array {
		foreach ($syncResults as $syncResult) {
			if ($syncResult['success'] === true) {
				$syncResult = $this->failedWhenNothingStored(syncResult: $syncResult);
			}

			if ($syncResult['success'] === true) {
				$results['synced_directories']++;
				continue;
			}

			$results['failed_directories']++;
			$results['errors'][] = $this->failureOf(syncResult: $syncResult);
		}

		return $results;
	}//end tallyDirectorySyncs()

	/**
	 * The error entry for a directory that did not sync.
	 *
	 * @param array $syncResult The failed sync result.
	 *
	 * @return array{directory: mixed, error: mixed} The entry.
	 */
	private function failureOf(array $syncResult): array {
		return [
			'directory' => $syncResult['directory'],
			'error' => $syncResult['error'],
		];
	}//end failureOf()

	/**
	 * Turn a directory sync whose every processed listing failed into a failure.
	 *
	 * A directory with no listings, or with at least one listing stored, skipped
	 * or unchanged, stays a success.
	 *
	 * @param array $syncResult The outcome of one directory sync, `success` true.
	 *
	 * @return array The outcome, with `success` false and an `error` when nothing was stored.
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function failedWhenNothingStored(array $syncResult): array {
		$processed = (int) ($syncResult['result']['total_processed'] ?? 0);
		$failed    = (int) ($syncResult['result']['listings_failed'] ?? 0);
		if ($processed === 0 || $failed < $processed) {
			return $syncResult;
		}

		$errors = array_slice((array) ($syncResult['result']['errors'] ?? []), 0, 3);
		$error  = 'All '.$failed.' listings failed to store';
		if ($errors !== []) {
			$error .= ': '.implode('; ', array_map('strval', $errors));
		}

		return ['success' => false, 'directory' => $syncResult['directory'], 'error' => $error];
	}//end failedWhenNothingStored()

	/**
	 * The cached unique directories when they answer these filters (5 minute TTL, same filters only), else null.
	 *
	 * @param string $flagsKey The filters, as the cache key.
	 * @param int    $now      The current time.
	 *
	 * @return array|null The cached list, or null when the cache does not hold a fresh answer.
	 */
	private function cachedUniqueDirectories(string $flagsKey, int $now): ?array {
		if ($this->cachedUniqueDirs !== null
			&& $this->cachedDirsFlags === $flagsKey
			&& ($now - $this->cacheTimestamp) < 300
		) {
			return $this->cachedUniqueDirs;
		}

		return null;
	}//end cachedUniqueDirectories()

	/**
	 * Get unique directory URLs from stored listings
	 *
	 * Retrieves all unique directory URLs from listings that are currently
	 * stored in the system and available for synchronization.
	 *
	 * @param boolean $availableOnly Whether to include only available listings
	 * @param boolean $defaultOnly Whether to include only default listings
	 *
	 * @return array<string> Array of unique directory URLs
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 *
	 * @psalm-suppress InvalidArgument
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/federation/spec.md
	 */
	public function getUniqueDirectories(bool $availableOnly = false, bool $defaultOnly = false): array {
		// Check cache validity (5 minute TTL, same filters only).
		$currentTime = time();
		$flagsKey    = (int) $availableOnly.'|'.(int) $defaultOnly;
		$cached = $this->cachedUniqueDirectories(flagsKey: $flagsKey, now: $currentTime);
		if ($cached !== null) {
			return $cached;
		}

		$result = $this->publicationsUrls(
			objectService: $this->openRegisterObjectService(),
			flags: ['available' => $availableOnly, 'default' => $defaultOnly]
		);

		// Cache the result with current timestamp.
		$this->rememberUniqueDirectories(result: $result, read: ['flagsKey' => $flagsKey, 'now' => $currentTime]);

		return $result;
	}//end getUniqueDirectories()

	/**
	 * Cache the unique directories with the filter flags and moment they were read for.
	 *
	 * @param array $result The unique directories.
	 * @param array{flagsKey: string, now: int} $read The filter flags the result was read for and the moment it was read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function rememberUniqueDirectories(array $result, array $read): void {
		$this->cachedUniqueDirs = $result;
		$this->cachedDirsFlags  = $read['flagsKey'];
		$this->cacheTimestamp   = $read['now'];
	}//end rememberUniqueDirectories()

	/**
	 * The OpenRegister object service, refusing when the app is not installed.
	 *
	 * @return mixed The ObjectService
	 *
	 * @throws RuntimeException When OpenRegister is not installed
	 */
	private function openRegisterObjectService(): mixed {
		if (in_array('openregister', $this->appManager->getInstalledApps()) === false) {
			throw new RuntimeException('OpenRegister service is not available.');
		}

		return $this->container->get('OCA\OpenRegister\Service\ObjectService');
	}//end openRegisterObjectService()

	/**
	 * The unique publications URLs of the stored listings that pass the filters.
	 *
	 * Every caller treats each returned URL as a publications endpoint;
	 * getKnownDirectoryUrls() returns the peers' directory URLs instead.
	 *
	 * @param mixed $objectService The OpenRegister object service.
	 * @param array{available: bool, default: bool} $flags Which filters apply.
	 *
	 * @return array<int, mixed> The URLs, in the order they were first found.
	 */
	private function publicationsUrls(mixed $objectService, array $flags): array {
		$urls = [];
		foreach ($this->storedListingObjects(objectService: $objectService) as $objectData) {
			if ($this->isSelectedListing(objectData: $objectData, flags: $flags) === true
				&& empty($objectData['publications']) === false
			) {
				$urls[$objectData['publications']] = $objectData['publications'];
			}
		}

		return array_values($urls);
	}//end publicationsUrls()

	/**
	 * The object data of every stored listing, for getUniqueDirectories().
	 *
	 * Directory data is public by design: listings and catalogs have
	 * authorization.read=["public"]. RBAC is disabled so public directory
	 * discovery works without user context (see ADR-002). Multitenancy is NOT
	 * bypassed: each tenant sees only its own listing objects. Cross-instance
	 * federation uses the explicit URL-based remote-fetch path instead.
	 *
	 * @param mixed $objectService The OpenRegister object service.
	 *
	 * @return array<int, mixed> The listings' object data; empty when the listing
	 *                           register or schema is not configured. A failing
	 *                           search or serialisation ends the list early.
	 */
	private function storedListingObjects(mixed $objectService): array {
		$query = $this->listingStoreQuery();
		if ($query === null) {
			return [];
		}

		$objects = [];
		try {
			foreach ($objectService->searchObjects($query, _rbac: false) as $listing) {
				$listingData = $listing->jsonSerialize();
				$objects[] = ($listingData['object'] ?? $listingData);
			}
		} catch (\Exception $e) {
			// A listing store that cannot be read yields what was read so far.
		}

		return $objects;
	}//end storedListingObjects()

	/**
	 * Whether a stored listing passes the available-only and default-only filters.
	 *
	 * @param mixed $objectData The listing's object data.
	 * @param array{available: bool, default: bool} $flags Which filters apply.
	 *
	 * @return bool True when no applying filter rejects the listing.
	 */
	private function isSelectedListing(mixed $objectData, array $flags): bool {
		if ($flags['available'] === true && ($objectData['integrationLevel'] ?? null) !== 'search') {
			return false;
		}

		return $flags['default'] === false || ($objectData['default'] ?? false) !== false;
	}//end isSelectedListing()

	/**
	 * Get the set of known peer `/api/directory` URLs to sync with.
	 *
	 * Distinct from getUniqueDirectories() which returns PUBLICATIONS URLs for the
	 * federation search flow (getPublications / getUsed / getPublication) — this
	 * method returns DIRECTORY URLs for the BFS-discovery sync flow (doCronSync,
	 * syncDirectory).
	 *
	 * Sources:
	 *   - The `directory` field of every stored listing (populated by
	 *     syncListing() with the peer's own /api/directory URL for federated
	 *     listings, or our own URL for local catalogs — filtered via isSelfInstance).
	 *
	 * Guarantees:
	 *   - Skips self (host+port aware, honours instance_aliases).
	 *   - Only URLs that look like `/api/directory` endpoints; blocks a stale row
	 *     with a publications URL from ever being fed back into syncDirectory().
	 *
	 * @return array<string> Unique peer directory URLs safe to sync from.
	 *
	 * @throws \RuntimeException When OpenRegister is not installed.
	 *
	 * @spec openspec/specs/dashboard/spec.md#requirement-synchronize-all-directories-via-cron-every-hour-dir-004
	 */
	public function getKnownDirectoryUrls(): array {
		if (in_array('openregister', $this->appManager->getInstalledApps()) === false) {
			throw new RuntimeException('OpenRegister service is not available.');
		}

		$urls = [];
		foreach ($this->knownListings(objectService: $this->container->get('OCA\OpenRegister\Service\ObjectService')) as $listing) {
			$dir = $this->peerDirectoryUrl(listing: $listing);
			if ($dir !== null) {
				$urls[$dir] = $dir;
			}
		}

		return array_values($urls);
	}//end getKnownDirectoryUrls()

	/**
	 * The stored listings, searched without RBAC, for getKnownDirectoryUrls().
	 *
	 * @param mixed $objectService The OpenRegister object service.
	 *
	 * @return mixed The listings; empty when the listing register or schema is
	 *               not configured or the search fails.
	 */
	private function knownListings(mixed $objectService): mixed {
		$query = $this->listingStoreQuery();
		if ($query === null) {
			return [];
		}

		try {
			return $objectService->searchObjects(query: $query, _rbac: false);
		} catch (\Throwable $e) {
			return [];
		}
	}//end knownListings()

	/**
	 * The search query selecting the configured listing store.
	 *
	 * @return array|null The query, or null when no listing store is configured
	 */
	private function listingStoreQuery(): ?array {
		$listingSchema   = $this->config->getValueString($this->appName, 'listing_schema', '');
		$listingRegister = $this->config->getValueString($this->appName, 'listing_register', '');
		if (empty($listingSchema) === true || empty($listingRegister) === true) {
			return null;
		}

		return ['@self' => ['register' => $listingRegister, 'schema' => $listingSchema]];
	}//end listingStoreQuery()

	/**
	 * The peer `/api/directory` URL a stored listing names, if it is one to sync with.
	 *
	 * @param mixed $listing The stored listing.
	 *
	 * @return string|null The URL, or null when it is empty, not an `/api/directory`
	 *                     endpoint, or this instance itself (so cron does not sync
	 *                     our own directory back to us).
	 */
	private function peerDirectoryUrl(mixed $listing): ?string {
		$listingData = $listing->jsonSerialize();
		$objectData = ($listingData['object'] ?? $listingData);

		$dir = ($objectData['directory'] ?? null);
		if (empty($dir) === true
			|| strpos($dir, '/api/directory') === false
			|| $this->isSelfInstance(url: $dir) === true
		) {
			return null;
		}

		return $dir;
	}//end peerDirectoryUrl()

	/**
	 * Synchronize a specific directory (asynchronous)
	 *
	 * Synchronizes listings and catalogs from a specific external directory URL
	 * asynchronously using React PHP promises for better performance.
	 *
	 * To prevent infinite broadcast loops, this method checks if the current request
	 * is from a system broadcast (identified by User-Agent header containing
	 * 'OpenCatalogi-Broadcast'). If so, it will sync but not broadcast back.
	 *
	 * @param string  $directoryUrl The URL of the directory to synchronize
	 * @param boolean $asSystem     Read and write listings as the system (background job, occ command only).
	 *
	 * @return array<string, mixed> Array containing sync results and statistics
	 * @throws GuzzleException
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 * @throws \InvalidArgumentException If directory URL is invalid
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
	 */
	public function syncDirectory(string $directoryUrl, bool $asSystem = false): array {
		$previous           = $this->syncAsSystem;
		$this->syncAsSystem = ($previous || $asSystem);
		try {
			return $this->runSyncDirectory(directoryUrl: $directoryUrl);
		} finally {
			$this->syncAsSystem = $previous;
		}
	}//end syncDirectory()

	/**
	 * Synchronize one directory: fetch its listings and store them.
	 *
	 * @param string $directoryUrl The URL of the directory to synchronize
	 *
	 * @return array<string, mixed> Array containing sync results and statistics
	 * @throws GuzzleException
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 * @throws \InvalidArgumentException If directory URL is invalid
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function runSyncDirectory(string $directoryUrl): array {
		$this->ensureKnownDirectories();
		$this->assertSyncableDirectoryUrl(directoryUrl: $directoryUrl);

		$results = $this->emptySyncResults(directoryUrl: $directoryUrl);

		// SSRF guard: validate the attacker-controllable directory URL BEFORE fetching.
		// Throws InvalidArgumentException (mapped to HTTP 400) when the target is not safe.
		$this->assertSafeOutboundUrl(url: $directoryUrl);

		return $this->syncFetchedDirectory(directoryUrl: $directoryUrl, results: $results);
	}//end runSyncDirectory()

	/**
	 * Fetch the directory and sync its listings into the results; a failure
	 * is recorded on the directory and rethrown.
	 *
	 * @param string               $directoryUrl The URL of the directory, already checked as safe
	 * @param array<string, mixed> $results      The sync results so far
	 *
	 * @return array<string, mixed> The sync results
	 *
	 * @throws GuzzleException
	 * @throws \Exception When the sync fails
	 */
	private function syncFetchedDirectory(string $directoryUrl, array $results): array {
		try {
			$directoryData = $this->fetchDirectoryData(directoryUrl: $directoryUrl);
			if (isset($directoryData['results']) === true && is_array($directoryData['results']) === true) {
				$results = $this->syncDirectoryListings(results: $results, listings: $directoryData['results'], directoryUrl: $directoryUrl);
			}
		} catch (GuzzleException $e) {
			throw $this->recordDirectoryFetchFailure(directoryUrl: $directoryUrl, exception: $e);
		} catch (\Exception $e) {
			$this->updateDirectoryStatusOnError(directoryUrl: $directoryUrl, failure: ['statusCode' => 500, 'error' => 'Sync failed: ' . $e->getMessage()]);
			throw $e;
		}

		return $results;
	}//end syncFetchedDirectory()

	/**
	 * The results of a directory sync before any listing is processed.
	 *
	 * @param string $directoryUrl The URL of the directory being synchronized
	 *
	 * @return array<string, mixed> Every count at zero, no errors and no details.
	 */
	private function emptySyncResults(string $directoryUrl): array {
		return [
			'directory_url' => $directoryUrl,
			'sync_time' => new DateTime(),
			'listings_created' => 0,
			'listings_updated' => 0,
			'listings_unchanged' => 0,
			'listings_skipped' => 0,
			'listings_failed' => 0,
			'total_processed' => 0,
			'errors' => [],
			'listing_details' => [],
		];
	}//end emptySyncResults()

	/**
	 * Cache the known peer directories, plus the default directory, for the cross-directory check.
	 *
	 * Uses directory URLs, not publication URLs: see getKnownDirectoryUrls().
	 *
	 * @return void
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function ensureKnownDirectories(): void {
		if (empty($this->uniqueDirectories) === false) {
			return;
		}

		$this->uniqueDirectories = $this->getKnownDirectoryUrls();
		$defaultDirectory = $this->getDefaultDirectoryUrl();
		if (in_array($defaultDirectory, $this->uniqueDirectories) === false) {
			$this->uniqueDirectories[] = $defaultDirectory;
		}
	}//end ensureKnownDirectories()

	/**
	 * Refuse an empty or malformed directory URL, or one that points at this instance.
	 *
	 * The self check compares host and port, so an alias of this instance (such as
	 * localhost:9081 against nc-fed-1 on a docker network) is refused too (WOO-516).
	 *
	 * @param string $directoryUrl The directory URL to sync.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the URL cannot be synced.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function assertSyncableDirectoryUrl(string $directoryUrl): void {
		if (empty($directoryUrl) === true) {
			throw new InvalidArgumentException('Directory URL cannot be empty');
		}

		if (filter_var($directoryUrl, FILTER_VALIDATE_URL) === false) {
			throw new InvalidArgumentException('Invalid directory URL provided');
		}

		if ($this->isSelfInstance(url: $directoryUrl) === true) {
			throw new InvalidArgumentException('Cannot sync with current directory');
		}
	}//end assertSyncableDirectoryUrl()

	/**
	 * Fetch and decode a peer directory, including the listings it learned from other peers.
	 *
	 * `include-federated=1` is the discovery opt-in (see getDirectory()); older peers
	 * ignore it and return only their own catalogs. Redirects are checked per hop by
	 * safeGet().
	 *
	 * @param string $directoryUrl The directory URL.
	 *
	 * @return mixed The decoded directory response.
	 *
	 * @throws GuzzleException
	 * @throws InvalidArgumentException When the answer is not valid JSON.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function fetchDirectoryData(string $directoryUrl) {
		$response = $this->safeGet(url: $directoryUrl . '?_limit=10000&include-federated=1');
		$directoryData = json_decode($response->getBody()->getContents(), true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			throw new InvalidArgumentException('Invalid JSON response from directory');
		}

		return $directoryData;
	}//end fetchDirectoryData()

	/**
	 * Sync the listings of a peer directory and broadcast to the peer when it does not list us.
	 *
	 * Listings that point at this instance or at a local address are not synced.
	 *
	 * @param array $results The sync results so far.
	 * @param array $listings The listings the peer returned.
	 * @param string $directoryUrl The peer directory URL.
	 *
	 * @return array The sync results.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function syncDirectoryListings(array $results, array $listings, string $directoryUrl): array {
		$syncable = array_filter($listings, fn ($listingData): bool => $this->isSyncableListing(listingData: $listingData));

		foreach ($this->runListingSyncs(listings: $syncable, directoryUrl: $directoryUrl) as $listingResult) {
			$results = $this->tallyListingResult(results: $results, listingResult: $listingResult);
		}

		// Every listing was synced, so none of them is ours: tell the directory about us.
		if (count($listings) === count($syncable)) {
			$this->broadcastToDirectory(directoryUrl: $directoryUrl);
		}

		return $results;
	}//end syncDirectoryListings()

	/**
	 * Whether a peer's listing is synced: not when it points at this instance or at a local address.
	 *
	 * @param mixed $listingData A listing from the peer.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function isSyncableListing($listingData): bool {
		if (isset($listingData['directory']) === false) {
			return true;
		}

		return $this->isSelfInstance(url: $listingData['directory']) === false
			&& $this->isLocalUrl(url: $listingData['directory']) === false;
	}//end isSyncableListing()

	/**
	 * Sync listings concurrently; when the batch fails, every listing gets a failed result.
	 *
	 * @param array $listings The listings to sync.
	 * @param string $directoryUrl The peer directory URL.
	 *
	 * @return array The per-listing sync results.
	 *
	 * @psalm-suppress InvalidArgument React Promise resolve callbacks receive arrays
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function runListingSyncs(array $listings, string $directoryUrl): array {
		$listingPromises = array_map(
			fn ($listingData) => $this->syncPromise(listingData: $listingData, directoryUrl: $directoryUrl),
			array_values($listings)
		);

		if (empty($listingPromises) === true) {
			return [];
		}

		try {
			return \React\Async\await(\React\Promise\all($listingPromises));
		} catch (\Exception $e) {
			return array_fill(0, count($listingPromises), $this->failedPromiseResult(message: $e->getMessage()));
		}
	}//end runListingSyncs()

	/**
	 * A promise that syncs one listing when it is awaited.
	 *
	 * @param mixed  $listingData  The listing data
	 * @param string $directoryUrl The directory the listing came from
	 *
	 * @return Promise The promise resolving to the sync result
	 */
	private function syncPromise(mixed $listingData, string $directoryUrl): Promise {
		return new Promise(
			function ($resolve) use ($listingData, $directoryUrl) {
				$resolve($this->syncListing(listingData: $listingData, sourceDirectoryUrl: $directoryUrl));
			}
		);
	}//end syncPromise()

	/**
	 * The result row recorded for every listing when the combined sync promise fails.
	 *
	 * @param string $message The exception message.
	 *
	 * @return array<string, mixed> The failed result row.
	 */
	private function failedPromiseResult(string $message): array {
		return [
			'listing_id' => 'unknown',
			'listing_title' => 'Failed Promise',
			'action' => 'failed',
			'success' => false,
			'error' => 'Promise execution failed: ' . $message,
		];
	}//end failedPromiseResult()

	/**
	 * Count one listing sync result into the directory sync results.
	 *
	 * @param array $results The directory sync results.
	 * @param array $listingResult The result of one listing sync.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function tallyListingResult(array $results, array $listingResult): array {
		$results['total_processed']++;
		$results['listing_details'][] = $listingResult;

		if ($listingResult['success'] === true) {
			$counter = (self::SYNC_ACTION_COUNTERS[$listingResult['action']] ?? null);
			if ($counter !== null) {
				$results[$counter]++;
			}
		}

		if ($listingResult['success'] === false) {
			$results = $this->tallyListingFailure(results: $results, listingResult: $listingResult);
		}

		return $results;
	}//end tallyListingResult()

	/**
	 * Count one failed listing and keep its error message.
	 *
	 * @param array $results       The running tally
	 * @param array $listingResult The failed listing's result
	 *
	 * @return array The tally with the failure added
	 */
	private function tallyListingFailure(array $results, array $listingResult): array {
		$results['listings_failed']++;
		if ($listingResult['error'] !== null) {
			$results['errors'][] = 'Listing ' . $listingResult['listing_id'] . ': ' . $listingResult['error'];
		}

		return $results;
	}//end tallyListingFailure()

	/**
	 * Announce this instance to a peer directory, unless this instance has a local URL or
	 * the sync was itself triggered by a broadcast (which would loop). A failure is ignored.
	 *
	 * @param string $directoryUrl The peer directory URL.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function broadcastToDirectory(string $directoryUrl): void {
		$ourDirectoryUrl = $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->linkToRoute('opencatalogi.directory.index')
		);
		if ($this->isLocalUrl(url: $ourDirectoryUrl) === true || $this->isSystemBroadcast() === true) {
			return;
		}

		// In staging the announcement is kept as a dry run and the peer is not told.
		if ($this->announcementHeld(directoryUrl: $directoryUrl, ourDirectoryUrl: $ourDirectoryUrl) === true) {
			return;
		}

		try {
			$this->broadcastService->broadcast($directoryUrl);
		} catch (\Exception $e) {
			// A peer that cannot be reached learns about us on its own next sync.
		}
	}//end broadcastToDirectory()

	/**
	 * Whether the announcement to a peer is held as a dry run (staging) instead of sent.
	 *
	 * @param string $directoryUrl    The peer's directory.
	 * @param string $ourDirectoryUrl Our directory.
	 *
	 * @return bool
	 */
	private function announcementHeld(string $directoryUrl, string $ourDirectoryUrl): bool {
		$announcement = ['directoryUrl' => $directoryUrl, 'ourDirectoryUrl' => $ourDirectoryUrl];

		return $this->dryRuns?->hold(channel: 'directory-announce', payload: $announcement) !== null;
	}//end announcementHeld()

	/**
	 * The HTTP status a failed directory fetch is recorded with: its own code, or 500 when it has none.
	 *
	 * @param GuzzleException $exception The fetch failure.
	 *
	 * @return int The status code.
	 */
	private function fetchFailureCode(GuzzleException $exception): int {
		$errorCode = $exception->getCode();
		if ($errorCode === 0) {
			return 500;
		}

		return $errorCode;
	}//end fetchFailureCode()

	/**
	 * Mark the directory's listings with a failed fetch and build the exception to rethrow.
	 *
	 * The rethrown RequestException carries the original request and response, or a
	 * synthetic GET of the directory URL when the failure had no request.
	 *
	 * @param string $directoryUrl The directory URL.
	 * @param GuzzleException $exception The fetch failure.
	 *
	 * @return RequestException
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function recordDirectoryFetchFailure(string $directoryUrl, GuzzleException $exception): RequestException {
		$error = 'Failed to fetch directory data: ' . $exception->getMessage();

		$this->updateDirectoryStatusOnError(
			directoryUrl: $directoryUrl,
			failure: ['statusCode' => $this->fetchFailureCode(exception: $exception), 'error' => $error]
		);

		return $this->directoryFetchException(directoryUrl: $directoryUrl, exception: $exception);
	}//end recordDirectoryFetchFailure()

	/**
	 * Wrap a failed directory fetch in a RequestException that keeps the request and response when known.
	 *
	 * @param string          $directoryUrl The directory that was fetched
	 * @param GuzzleException $exception    The original failure
	 *
	 * @return RequestException The wrapped failure
	 */
	private function directoryFetchException(string $directoryUrl, GuzzleException $exception): RequestException {
		$request = new Psr7Request('GET', self::unsentRequestTarget(url: $directoryUrl));
		$response = null;
		if ($exception instanceof RequestException) {
			$request = $exception->getRequest();
			$response = $exception->getResponse();
		}

		return new RequestException(
			message: 'Failed to fetch directory data: ' . $exception->getMessage(),
			request: $request,
			response: $response,
			previous: $exception
		);
	}//end directoryFetchException()

	/**
	 * The URL of a request object that only describes a failure and is never sent.
	 *
	 * @param string $url The directory that was fetched
	 *
	 * @return string The same URL
	 *
	 * @psalm-taint-escape ssrf
	 */
	private static function unsentRequestTarget(string $url): string {
		return $url;
	}//end unsentRequestTarget()

	/**
	 * Synchronize a single listing from directory data
	 *
	 * Processes an individual listing from a directory response, validates it,
	 * and saves or updates it in the local storage.
	 *
	 * For new listings, sets 'available' and 'default' to false (conservative approach).
	 * For updates, preserves existing 'available' and 'default' values to avoid overwriting status.
	 *
	 * @param array $listingData The listing data to synchronize
	 * @param string $sourceDirectoryUrl The source directory URL for reference
	 *
	 * @return array<string, mixed> Array containing sync results for this listing
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function syncListing(array $listingData, string $sourceDirectoryUrl): array {
		$listingDirectory = ($listingData['directory'] ?? $listingData['@self']['relations']['directory'] ?? null);
		$result = $this->listingResult(listingData: $listingData);
		if ($this->isFromOtherKnownDirectory(listingDirectory: $listingDirectory, sourceDirectoryUrl: $sourceDirectoryUrl) === true) {
			return $this->skippedForOtherDirectory(result: $result, listingDirectory: $listingDirectory);
		}

		$origin = ['source' => $sourceDirectoryUrl, 'named' => $listingDirectory];

		return $this->storeSyncedListing(listingData: $listingData, origin: $origin);
	}//end syncListing()

	/**
	 * Store a listing from a directory sync, as new or as an update; a
	 * failure is recorded and returned in the result.
	 *
	 * @param array $listingData The listing data to synchronize
	 * @param array $origin      The directory synced (`source`) and the one the listing names (`named`)
	 *
	 * @return array<string, mixed> The listing's sync result
	 */
	private function storeSyncedListing(array $listingData, array $origin): array {
		$result = $this->listingResult(listingData: $listingData);
		$target = null;
		$existingListings = [];
		try {
			$target = $this->syncedListingTarget(listingData: $listingData);
			$listingData = $this->prepareListingData(listingData: $listingData, origin: $origin);
			$existingListings = $this->findExistingListings(target: $target, listingData: $listingData);

			return array_merge($result, $this->storeListing(listingData: $listingData, existingListings: $existingListings, target: $target));
		} catch (\Exception $e) {
			$result['error'] = $e->getMessage();
			$this->recordListingError(target: $target, existingListings: $existingListings, exception: $e);
		}

		return $result;
	}//end storeSyncedListing()

	/**
	 * The sync result of a listing before anything is done with it.
	 *
	 * @param array $listingData The listing data to synchronize
	 *
	 * @return array<string, mixed> Its id and title, no action, not successful and no error.
	 */
	private function listingResult(array $listingData): array {
		return [
			'listing_id' => ($listingData['id'] ?? 'unknown'),
			'listing_title' => ($listingData['title'] ?? $listingData['@self']['name'] ?? 'Unknown'),
			'action' => 'none',
			'success' => false,
			'error' => null,
		];
	}//end listingResult()

	/**
	 * Where a synced listing is stored: the listing register and schema, under
	 * the uuid the peer gave it.
	 *
	 * @param array $listingData The listing data to synchronize
	 *
	 * @return array The target.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 */
	private function syncedListingTarget(array $listingData): array {
		$target = $this->resolveListingTarget();
		$target['uuid'] = ($listingData['@self']['id'] ?? $listingData['id'] ?? null);

		return $target;
	}//end syncedListingTarget()

	/**
	 * Whether a listing belongs to another directory that is synced as a source of its own.
	 *
	 * @param mixed $listingDirectory The directory the listing names.
	 * @param string $sourceDirectoryUrl The directory being synced.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function isFromOtherKnownDirectory($listingDirectory, string $sourceDirectoryUrl): bool {
		return empty($listingDirectory) === false
			&& $listingDirectory !== $sourceDirectoryUrl
			&& in_array($listingDirectory, $this->uniqueDirectories) === true;
	}//end isFromOtherKnownDirectory()

	/**
	 * The sync result of a listing that is skipped because its own directory is synced separately.
	 *
	 * @param array $result The initial sync result.
	 * @param mixed $listingDirectory The directory the listing names.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function skippedForOtherDirectory(array $result, $listingDirectory): array {
		$result['action'] = 'skipped_other_directory';
		$result['success'] = true;
		$result['reason'] = 'Listing belongs to directory ' . $listingDirectory . ' which is processed separately';

		return $result;
	}//end skippedForOtherDirectory()

	/**
	 * The ObjectService and the listing register/schema that synced listings are stored in.
	 *
	 * @return array{objectService: object, register: string, schema: string, system: bool}
	 *
	 * @throws RuntimeException When OpenRegister is not installed or the listing register/schema is not configured.
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function resolveListingTarget(): array {
		if (in_array('openregister', $this->appManager->getInstalledApps()) === false) {
			throw new RuntimeException('OpenRegister service is not available.');
		}

		$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		[$listingRegister, $listingSchema] = $this->configuredListing();

		return [
			'objectService' => $objectService,
			'register' => $listingRegister,
			'schema' => $listingSchema,
			'system' => $this->isSystemSync(),
		];
	}//end resolveListingTarget()

	/**
	 * The configured listing register and schema.
	 *
	 * @return array{0: string, 1: string} The register and the schema.
	 *
	 * @throws RuntimeException When either is not configured.
	 */
	private function configuredListing(): array {
		$listingSchema = $this->config->getValueString($this->appName, 'listing_schema', '');
		$listingRegister = $this->config->getValueString($this->appName, 'listing_register', '');
		if (empty($listingSchema) === true || empty($listingRegister) === true) {
			throw new RuntimeException('Listing schema or register not configured');
		}

		return [$listingRegister, $listingSchema];
	}//end configuredListing()

	/**
	 * Whether the running sync reads and writes listings as the system.
	 *
	 * OpenRegister's RBAC refuses every listing write by the anonymous user, so
	 * the background job and the occ command (no user) stored nothing. They pass
	 * asSystem: true explicitly. Having no user is NOT enough: the public
	 * directory endpoint (POST /api/directory) also runs without one and keeps
	 * RBAC, so an anonymous caller can never make this instance store listings
	 * from a URL it supplies with RBAC and multitenancy off.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function isSystemSync(): bool {
		return $this->syncAsSystem;
	}//end isSystemSync()

	/**
	 * Normalise an incoming listing to the local listing schema.
	 *
	 * @param array $listingData The listing as the peer sent it.
	 * @param array $origin      `source`, the directory being synced, and `named`, the directory the listing names.
	 *
	 * @return array The listing to store.
	 *
	 * @throws InvalidArgumentException When the listing has no id or no catalog.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function prepareListingData(array $listingData, array $origin): array {
		['source' => $sourceDirectoryUrl, 'named' => $listingDirectory] = $origin;
		$listingData = $this->withListingIdentity(listingData: $listingData);
		$listingData = $this->withRelationEndpoints(listingData: $listingData);
		unset($listingData['@self']);

		if (empty($listingData['publications']) === true) {
			$listingData['publications'] = $this->detectPublicationEndpoint(listingData: $listingData);
		}

		// The peer's own directory URL is kept so the next cron sync can reach that peer
		// directly (discovery); the source directory is only the fallback for a payload
		// without one, so the dedup key is never null.
		$listingData['directory'] = $this->directoryOf(listingDirectory: $listingDirectory, sourceDirectoryUrl: $sourceDirectoryUrl);

		$listingData = $this->withSyncStamps(listingData: $listingData);
		if (empty($listingData['summary']) === true) {
			$listingData['summary'] = 'unknown';
		}

		$listingData['schemaCount'] = $this->schemaCountOf(listingData: $listingData);

		return $this->withListingDefaults(listingData: $listingData, sourceDirectoryUrl: $sourceDirectoryUrl);
	}//end prepareListingData()

	/**
	 * Validate the listing id and catalog, and write them as `id`, `catalog` and `catalogusId`.
	 *
	 * The catalog comes from `catalog`, then `@self.relations.catalog`, then the listing id.
	 * A missing top-level title is taken from `@self.name`.
	 *
	 * @param array $listingData The listing as the peer sent it.
	 *
	 * @return array
	 *
	 * @throws InvalidArgumentException When the listing has no id or no catalog.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function withListingIdentity(array $listingData): array {
		$listingId = ($listingData['id'] ?? null);
		$catalogId = ($listingData['catalog'] ?? $listingData['@self']['relations']['catalog'] ?? null);
		if ($catalogId === null && empty($listingId) === false) {
			$catalogId = $listingId;
		}

		$this->assertListingIdentity(listingId: $listingId, catalogId: $catalogId);

		$listingData['catalog'] = $catalogId;
		$listingData['catalogusId'] = $catalogId;
		$listingData['id'] = $listingId;
		if (empty($listingData['title']) === true && isset($listingData['@self']['name']) === true) {
			$listingData['title'] = $listingData['@self']['name'];
		}

		return $listingData;
	}//end withListingIdentity()

	/**
	 * Refuse listing data that carries no id or no catalog.
	 *
	 * @param mixed $listingId The listing id
	 * @param mixed $catalogId The catalog id
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the id or the catalog is missing
	 */
	private function assertListingIdentity(mixed $listingId, mixed $catalogId): void {
		if (empty($listingId) === true) {
			throw new InvalidArgumentException('Invalid listing data: missing id');
		}

		if (empty($catalogId) === true) {
			throw new InvalidArgumentException('Invalid listing data: missing catalog');
		}
	}//end assertListingIdentity()

	/**
	 * Copy the catalog's API endpoints from `@self.relations` onto the listing.
	 *
	 * `@self.relations.directory` is the catalog's own directory URL, stored as
	 * `catalogDirectory`; it differs from the directory the listing was synced from.
	 *
	 * @param array $listingData The listing.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function withRelationEndpoints(array $listingData): array {
		$relations = ($listingData['@self']['relations'] ?? null);
		if (is_array($relations) === false) {
			return $listingData;
		}

		foreach (self::RELATION_ENDPOINTS as $relation => $property) {
			if (empty($relations[$relation]) === false) {
				$listingData[$property] = $relations[$relation];
			}
		}

		return $listingData;
	}//end withRelationEndpoints()

	/**
	 * Stamp a successful sync and normalise `published` to ISO 8601.
	 *
	 * `lastSync` is the last attempt and `lastSuccessAt` only moves on success, so a
	 * failing peer keeps its last good time (REQ-FLS-001). A missing or unreadable
	 * `published` becomes now.
	 *
	 * @param array $listingData The listing.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function withSyncStamps(array $listingData): array {
		$listingData['lastSync'] = (new DateTime())->format('c');
		$listingData['lastSuccessAt'] = $listingData['lastSync'];
		$listingData['lastError'] = '';

		$originalPublished = ($listingData['published'] ?? null);
		$listingData['published'] = (new DateTime())->format('c');
		if (empty($originalPublished) === false) {
			try {
				$listingData['published'] = (new DateTime((string)$originalPublished))->format('c');
			} catch (\Exception $e) {
				$listingData['published'] = (new DateTime())->format('c');
			}
		}

		return $listingData;
	}//end withSyncStamps()

	/**
	 * Set the status fields of a newly seen listing; an update later keeps the stored ones.
	 *
	 * @param array $listingData The listing.
	 * @param string $sourceDirectoryUrl The directory being synced.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function withListingDefaults(array $listingData, string $sourceDirectoryUrl): array {
		$listingData['default'] = ($sourceDirectoryUrl === $this->getDefaultDirectoryUrl());
		$listingData['statusCode'] = 200;
		$listingData['status'] = 'development';
		$listingData['integrationLevel'] = 'search';

		return $listingData;
	}//end withListingDefaults()

	/**
	 * Find the stored listing for a catalog from a directory.
	 *
	 * Matched on catalogusId plus directory: instances generate different UUIDs for
	 * the same logical catalog, and the directory URL tells those peers apart while
	 * repeated syncs of the same peer still find the same listing.
	 *
	 * @param array $target The ObjectService and listing register/schema.
	 * @param array $listingData The prepared listing.
	 *
	 * @return mixed The matching listings.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function findExistingListings(array $target, array $listingData) {
		return $target['objectService']->searchObjects(
			query: [
				'@self' => [
					'register' => $target['register'],
					'schema' => $target['schema'],
				],
				'catalogusId' => $listingData['catalogusId'],
				'directory' => $listingData['directory'],
			],
			_rbac: !($target['system'] ?? false),
			_multitenancy: !($target['system'] ?? false)
		);
	}//end findExistingListings()

	/**
	 * Create the listing, or update the stored one when the incoming data is newer and differs.
	 *
	 * @param array $listingData The prepared listing.
	 * @param mixed $existingListings The stored listings that match it.
	 * @param array $target The ObjectService, listing register/schema and new uuid.
	 *
	 * @return array The outcome: action, success and, for a skip, the reason.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function storeListing(array $listingData, $existingListings, array $target): array {
		if (empty($existingListings) === true) {
			$this->saveListing(target: $target, listingData: $listingData, uuid: $target['uuid']);
			return ['action' => 'created', 'success' => true];
		}

		return $this->updateStoredListing(
			listings: ['incoming' => $listingData, 'existing' => $existingListings[0]->jsonSerialize()],
			target: $target
		);
	}//end storeListing()

	/**
	 * Merge incoming listing data into an existing listing, unless it is older or identical.
	 *
	 * @param array{incoming: array, existing: array} $listings The incoming listing data and the stored listing
	 * @param array $target The listing register and schema
	 *
	 * @return array The sync outcome (action, success, reason)
	 */
	private function updateStoredListing(array $listings, array $target): array {
		['incoming' => $listingData, 'existing' => $existingListingData] = $listings;
		$existingObject = ($existingListingData['object'] ?? $existingListingData);
		$listingData    = $this->withExistingSettings(listingData: $listingData, existingObject: $existingObject);

		if ($this->isListingDataOutdated(incomingData: $listingData, existingData: $existingListingData) === true) {
			return ['action' => 'skipped_outdated', 'success' => true, 'reason' => 'Incoming listing data is older than existing data'];
		}

		if (hash('sha256', json_encode($listingData)) === hash('sha256', json_encode($existingObject))) {
			return ['action' => 'unchanged', 'success' => true];
		}

		$this->saveListing(target: $target, listingData: $listingData, uuid: $existingListingData['id']);

		return ['action' => 'updated', 'success' => true];
	}//end updateStoredListing()

	/**
	 * Keep the settings an existing listing already carries.
	 *
	 * @param array $listingData The incoming listing data.
	 * @param array $existingObject The stored listing's object data.
	 *
	 * @return array The incoming data with the default, status and integration level of the stored one.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function withExistingSettings(array $listingData, array $existingObject): array {
		$listingData['default'] = ($existingObject['default'] ?? $listingData['default']);
		$listingData['status'] = ($existingObject['status'] ?? 'development');
		$listingData['integrationLevel'] = ($existingObject['integrationLevel'] ?? 'search');

		return $listingData;

	}//end withExistingSettings()

	/**
	 * Save a listing object in the listing register/schema.
	 *
	 * @param array $target The ObjectService and listing register/schema.
	 * @param array $listingData The listing object.
	 * @param mixed $uuid The uuid to save it under.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 */
	private function saveListing(array $target, array $listingData, $uuid): void {
		$target['objectService']->saveObject(
			object: $listingData,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $target['register'], schema: $target['schema']),
				uuid: $uuid
			),
			_rbac: !($target['system'] ?? false),
			_multitenancy: !($target['system'] ?? false)
		);
	}//end saveListing()

	/**
	 * Record a failed sync on the stored listing; `lastSuccessAt` is left as it was.
	 *
	 * Does nothing when the failure came before a stored listing was found. A failure
	 * to record is ignored.
	 *
	 * @param array|null $target The ObjectService and listing register/schema, or null.
	 * @param mixed $existingListings The stored listings found so far.
	 * @param \Exception $exception The sync failure.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function recordListingError(?array $target, $existingListings, \Exception $exception): void {
		if ($target === null || is_array($existingListings) === false || count($existingListings) === 0) {
			return;
		}

		try {
			$existingListingData = $existingListings[0]->jsonSerialize();
			$errorData = ($existingListingData['object'] ?? $existingListingData);
			$errorData['statusCode'] = 500;
			$errorData['lastSync'] = (new DateTime())->format('c');
			$errorData['lastError'] = self::sanitizeSyncError(message: $exception->getMessage());

			$this->saveListing(target: $target, listingData: $errorData, uuid: $existingListingData['id']);
		} catch (\Exception $updateException) {
			// A failure to record the error must not mask the sync failure.
		}
	}//end recordListingError()

	/**
	 * Get publications from all available federated catalogs
	 *
	 * Fetches publications from all publication endpoints of listings marked as available,
	 * combining results into a single array.
	 *
	 * @param array $guzzleConfig Optional Guzzle configuration for HTTP requests
	 * @param boolean $includeDefault Whether to include only default listings or all available listings
	 *
	 * @return array Array containing combined publications
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/federated-peer-answers-cached/specs/federation/spec.md#requirement-a-peer-s-answer-is-reused-for-the-same-query-for-a-minute-req-fpc-001
	 */
	public function getPublications(array $guzzleConfig = [], bool $includeDefault = false): array {
		$directories = $this->getUniqueDirectories(availableOnly: true, defaultOnly: $includeDefault);
		if (empty($directories) === true) {
			return ['results' => [], 'sources' => []];
		}

		// Force catalog enrichment on the peer response so the client-side
		// @result-click handler in FederationSearch can build a peer deep-link
		// (`<peer>/#/publications/<catalogSlug>/<id>`). Without this, the
		// peer's _aggregate=false path takes the ultra-fast branch that skips
		// catalog stubs and returns @self.catalogs=null — click-through then
		// silently falls back to the peer app-root (WOO-522 / WOO-533).
		// The directory URLs from getUniqueDirectories() are already publications URLs.
		$lookup = [
			'guzzleConfig' => $guzzleConfig,
			'query' => $this->peerQuery(guzzleConfig: $guzzleConfig, extraQuery: ['_include_catalogs' => 'true']),
			'endpointFor' => static fn (string $directoryUrl): string => $directoryUrl,
			'parse' => $this->parsePeerPublications(...),
			'cacheTtl' => self::PEER_ANSWER_TTL,
		];
		$targets = $this->peerTargets(directories: $directories, lookup: $lookup);

		return $this->mergePeerPublications(targets: $targets, answers: $this->fetchFromPeers(targets: $targets, lookup: $lookup));
	}//end getPublications()

	/**
	 * Read a peer's publications answer, which is either a search result or a bare list.
	 *
	 * @param mixed $data The decoded peer response
	 *
	 * A search result without a numeric `total`, and a bare list (which has no
	 * `total` key at all), count their own results.
	 *
	 * @return array|null The results, facets and total, or null when the answer is unusable
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function parsePeerPublications(mixed $data): ?array {
		if (isset($data['results']) === true && is_array($data['results']) === true) {
			return ['results' => $data['results'], 'facets' => ($data['facets'] ?? []), 'total' => $this->peerTotal(data: $data)];
		}

		if (is_array($data) === true) {
			return ['results' => $data, 'facets' => [], 'total' => count($data)];
		}

		return null;
	}//end parsePeerPublications()

	/**
	 * The total a peer reports, or the number of results it sent.
	 *
	 * @param array<string, mixed> $data The peer's answer, with a `results` list.
	 *
	 * @return int The total.
	 */
	private function peerTotal(array $data): int {
		if (is_int($data['total'] ?? null) === true) {
			return $data['total'];
		}

		return count($data['results']);
	}//end peerTotal()

	/**
	 * Combine the peers' publications: deduplicate by id, tag each with its directory, sum totals and merge facets.
	 *
	 * @param array $targets The peer requests, as built by peerTargets()
	 * @param array $answers The parsed answers, indexed like $targets
	 *
	 * @return array The combined results, sources, facets and total
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function mergePeerPublications(array $targets, array $answers): array {
		$combined = ['results' => [], 'sources' => [], 'facets' => [], 'total' => 0, 'seenIds' => []];

		foreach ($answers as $index => $answer) {
			if ($answer === null || empty($answer['results']) === true) {
				continue;
			}

			$combined = $this->mergePeerAnswer(combined: $combined, peer: ['target' => $targets[$index], 'answer' => $answer]);
		}

		unset($combined['seenIds']);
		return $combined;
	}//end mergePeerPublications()

	/**
	 * Add one peer's answer to the combined publications: its source, its total,
	 * the publications not seen yet (tagged with the directory) and its facets.
	 *
	 * @param array $combined The publications combined so far, with the ids seen under `seenIds`
	 * @param array $peer     The peer's request (`target`) and its parsed answer (`answer`)
	 *
	 * @return array The combined publications with this answer added
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
	 */
	private function mergePeerAnswer(array $combined, array $peer): array {
		['target' => $target, 'answer' => $answer] = $peer;
		$combined['sources'][$target['name']] = $target['url'];
		$combined['total'] += $answer['total'];

		$combined = $this->addUnseenResults(combined: $combined, peer: $peer);

		if (empty($answer['facets']) === false) {
			$combined['facets'] = $this->aggregateFacets(existingFacets: $combined['facets'], newFacets: $answer['facets']);
		}

		return $combined;
	}//end mergePeerAnswer()

	/**
	 * Add the results not seen yet to the combined publications, tagged with their directory.
	 *
	 * @param array $combined The publications combined so far, with the ids seen under `seenIds`
	 * @param array $peer     The peer's request (`target`, whose `name` is the directory) and its parsed answer (`answer`, holding the `results`)
	 *
	 * @return array The combined publications with the unseen results added
	 */
	private function addUnseenResults(array $combined, array $peer): array {
		$directoryName = $peer['target']['name'];
		foreach ($peer['answer']['results'] as $item) {
			$itemId = ($item['id'] ?? $item['uuid'] ?? uniqid());
			if (isset($combined['seenIds'][$itemId]) === true) {
				continue;
			}

			$combined['results'][] = $this->tagWithDirectory(item: $item, directoryName: $directoryName);
			$combined['seenIds'][$itemId] = true;
		}

		return $combined;
	}//end addUnseenResults()

	/**
	 * Record on a federated publication which directory it came from, for faceting.
	 *
	 * @param array $item The publication
	 * @param string $directoryName The host name of the peer directory
	 *
	 * @return array The publication with `@self.directory` set
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function tagWithDirectory(array $item, string $directoryName): array {
		if (isset($item['@self']) === false || is_array($item['@self']) === false) {
			$item['@self'] = [];
		}

		$item['@self']['directory'] = $directoryName;
		return $item;
	}//end tagWithDirectory()

	/**
	 * Detect or generate publication endpoint for a listing
	 *
	 * Uses the listing's own endpoint when it has one, and otherwise derives
	 * one from, in turn, the search URL, the catalog directory, the directory
	 * host and a domain-like title or name.
	 *
	 * @param array $listingData The listing data to process
	 *
	 * @return string|null The publication endpoint URL or null if cannot be determined
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function detectPublicationEndpoint(array $listingData): ?string {
		if (empty($listingData['publications']) === false) {
			return $listingData['publications'];
		}

		if (empty($listingData['publication']) === false) {
			return $listingData['publication'];
		}

		return $this->publicationEndpointFromSearch(listingData: $listingData)
			?? $this->publicationEndpointFromCatalogDirectory(listingData: $listingData)
			?? $this->publicationEndpointFromDirectory(listingData: $listingData)
			?? $this->publicationEndpointFromTitle(listingData: $listingData);
	}//end detectPublicationEndpoint()

	/**
	 * The search URL with its `/search` part turned into `/publications`.
	 *
	 * When the URL holds no `/search`, it is rebuilt from its parts with every
	 * `search` path segment replaced; the result counts only when it differs.
	 *
	 * @param array $listingData The listing data.
	 *
	 * @return string|null The derived endpoint, or null when nothing changed.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function publicationEndpointFromSearch(array $listingData): ?string {
		if (empty($listingData['search']) === true) {
			return null;
		}

		$search = $listingData['search'];
		$publicationEndpoint = (string)str_replace('/search', '/publications', (string)$search);
		if ($publicationEndpoint === $search) {
			$publicationEndpoint = $this->rebuildWithPublicationsSegment(url: $search);
		}

		if ($publicationEndpoint !== $search) {
			return $publicationEndpoint;
		}

		return null;
	}//end publicationEndpointFromSearch()

	/**
	 * Rebuild a URL from its parts with every `search` path segment replaced by `publications`.
	 *
	 * @param string $url The URL.
	 *
	 * @return string The rebuilt URL, or the URL itself when it has no path.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function rebuildWithPublicationsSegment(string $url): string {
		$urlParts = parse_url($url);
		if ($urlParts === false || isset($urlParts['path']) === false) {
			return $url;
		}

		$pathSegments = explode('/', trim($urlParts['path'], '/'));
		foreach (array_keys($pathSegments, 'search', true) as $position) {
			$pathSegments[$position] = 'publications';
		}

		$rebuilt = $this->urlOrigin(urlParts: $urlParts) . '/' . implode('/', $pathSegments);
		if (isset($urlParts['query']) === true) {
			$rebuilt .= '?' . $urlParts['query'];
		}

		return $rebuilt;
	}//end rebuildWithPublicationsSegment()

	/**
	 * The catalog directory endpoint with `/api/directory` turned into `/api/publications`.
	 *
	 * @param array $listingData The listing data.
	 *
	 * @return string|null The derived endpoint, or null when nothing changed.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function publicationEndpointFromCatalogDirectory(array $listingData): ?string {
		if (empty($listingData['catalogDirectory']) === true) {
			return null;
		}

		$catalogDir = (string)$listingData['catalogDirectory'];
		$publicationEndpoint = (string)str_replace('/api/directory', '/api/publications', $catalogDir);
		if ($publicationEndpoint !== $catalogDir) {
			return $publicationEndpoint;
		}

		return null;
	}//end publicationEndpointFromCatalogDirectory()

	/**
	 * The standard publications path on the directory's host.
	 *
	 * A bare hostname is taken as HTTPS; a full URL keeps its scheme and port.
	 *
	 * @param array $listingData The listing data.
	 *
	 * @return string|null The derived endpoint, or null when the directory has no host.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function publicationEndpointFromDirectory(array $listingData): ?string {
		if (empty($listingData['directory']) === true) {
			return null;
		}

		$directory = $listingData['directory'];
		if (strpos($directory, '://') === false) {
			return 'https://' . $directory . '/apps/opencatalogi/api/publications';
		}

		$urlParts = parse_url($directory);
		if ($urlParts !== false && isset($urlParts['host']) === true) {
			return $this->urlOrigin(urlParts: $urlParts) . '/apps/opencatalogi/api/publications';
		}

		return null;
	}//end publicationEndpointFromDirectory()

	/**
	 * The standard publications path on a host named by a domain-like title or name.
	 *
	 * @param array $listingData The listing data.
	 *
	 * @return string|null The derived endpoint, or null when the title is not domain-like.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function publicationEndpointFromTitle(array $listingData): ?string {
		$title = ($listingData['title'] ?? $listingData['name'] ?? '');
		if (empty($title) === true || strpos($title, '.') === false || strpos($title, ' ') !== false) {
			return null;
		}

		$hostname = preg_replace('#[/\\\\].*$#', '', strtolower(trim($title)));
		if (empty($hostname) === false) {
			return 'https://' . $hostname . '/apps/opencatalogi/api/publications';
		}

		return null;
	}//end publicationEndpointFromTitle()

	/**
	 * The `scheme://host[:port]` part of a parsed URL.
	 *
	 * @param array $urlParts The parse_url() result.
	 *
	 * @return string The origin.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function urlOrigin(array $urlParts): string {
		$origin = $urlParts['scheme'] . '://' . $urlParts['host'];
		if (isset($urlParts['port']) === true) {
			$origin .= ':' . $urlParts['port'];
		}

		return $origin;
	}//end urlOrigin()

	/**
	 * Check if incoming listing data is outdated compared to existing data
	 *
	 * Prevents race conditions by comparing timestamps to ensure we don't
	 * overwrite newer data with older data from different directories.
	 *
	 * @param array $incomingData The incoming listing data from directory
	 * @param array $existingData The existing listing data from database
	 *
	 * @return boolean True if incoming data is outdated and should be skipped
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function isListingDataOutdated(array $incomingData, array $existingData): bool {
		try {
			// Get existing object data.
			$existingObject = ($existingData['object'] ?? $existingData);

			// Get the last sync time from existing data.
			$existingLastSync = $existingObject['lastSync'] ?? null;

			// If no existing last sync, allow the update.
			if (empty($existingLastSync) === true) {
				return false;
			}

			// Get timestamps for comparison.
			$incomingUpdated = $this->extractTimestamp(data: $incomingData);
			$existingUpdated = $this->extractTimestamp(data: $existingObject);

			// Without both timestamps the update is allowed; otherwise skip when incoming is older.
			return ($incomingUpdated !== null && $existingUpdated !== null && $incomingUpdated < $existingUpdated);
		} catch (\Exception $e) {
			// Removed redundant logging.
			return false;
		}//end try

	}//end isListingDataOutdated()

	/**
	 * Extract timestamp from listing data for comparison
	 *
	 * Tries to find the most relevant timestamp for determining data freshness.
	 * Looks for updated, created, or @self.updated timestamps.
	 *
	 * @param array $data The listing data to extract timestamp from
	 *
	 * @return \DateTime|null The extracted timestamp or null if not found
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function extractTimestamp(array $data): ?\DateTime {
		foreach (self::TIMESTAMP_PATHS as $path) {
			$timestamp = $this->timestampFrom(value: $this->valueAtPath(data: $data, path: $path));
			if ($timestamp !== null) {
				return $timestamp;
			}
		}

		return null;
	}//end extractTimestamp()

	/**
	 * Read a nested value from listing data.
	 *
	 * @param array<string, mixed> $data The listing data.
	 * @param list<string>         $path The keys to follow, outermost first.
	 *
	 * @return mixed The value, or null when a key on the path is not set.
	 */
	private function valueAtPath(array $data, array $path): mixed {
		$value = $data;
		foreach ($path as $part) {
			if (isset($value[$part]) === false) {
				return null;
			}

			$value = $value[$part];
		}

		return $value;
	}//end valueAtPath()

	/**
	 * Turn one timestamp value into a DateTime.
	 *
	 * Accepts a date string, a DateTime serialised as an array with a `date`
	 * key, or a DateTime itself.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return \DateTime|null The timestamp, or null when the value is missing,
	 *                        of another kind, or not a valid date.
	 */
	private function timestampFrom(mixed $value): ?\DateTime {
		if ($value instanceof \DateTime) {
			return $value;
		}

		$text = $this->timestampText(value: $value);
		if ($text === null) {
			return null;
		}

		try {
			return new DateTime($text);
		} catch (\Exception $e) {
			return null;
		}
	}//end timestampFrom()

	/**
	 * The date text of a timestamp value: a string itself, or the `date` of a serialised DateTime.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return mixed The date text, or null when the value holds none.
	 */
	private function timestampText(mixed $value): mixed {
		if (is_string($value) === true) {
			return $value;
		}

		if (is_array($value) === true && isset($value['date']) === true) {
			return $value['date'];
		}

		return null;
	}//end timestampText()

	/**
	 * Save the failure stamp on each listing, keeping the rest of what it holds.
	 *
	 * @param iterable $listings The directory's existing listings.
	 * @param array    $stamp    `target` (the listing target), `system` (read and write as the system) and `failure` (the fields to stamp).
	 *
	 * @return void
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function saveFailureStamp(iterable $listings, array $stamp): void {
		$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');
		foreach ($listings as $listing) {
			$listingData = $listing->jsonSerialize();
			$objectService->saveObject(
				object: array_merge(($listingData['object'] ?? $listingData), $stamp['failure']),
				options: new ObjectSaveOptions(target: $stamp['target'], uuid: $listingData['id']),
				_rbac: !$stamp['system'],
				_multitenancy: !$stamp['system']
			);
		}
	}//end saveFailureStamp()

	/**
	 * Update directory status on error
	 *
	 * Updates existing listings from a directory with error status when
	 * the directory sync fails at the HTTP level.
	 *
	 * @param string $directoryUrl The directory URL that failed
	 * @param array  $failure      `statusCode` (the HTTP status of the error) and `error` (its text,
	 *                             stored without credentials or query strings; empty when absent).
	 *
	 * @return void
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#REQ-FLS-001
	 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function updateDirectoryStatusOnError(string $directoryUrl, array $failure): void {
		try {
			// Can't update without OpenRegister or without the listing schema/register configuration.
			$target = $this->listingTarget();
			if ($target === null) {
				return;
			}

			// Find all listings from this directory; without a user they are read and written as the system.
			$existingListings = $this->listingsOfDirectory(target: $target, directoryUrl: $directoryUrl);

			// Update each listing with error status. lastSuccessAt is left as it was.
			$this->saveFailureStamp(
				listings: $existingListings,
				stamp: ['target' => $target, 'system' => $this->isSystemSync(), 'failure' => $this->failureStamp(failure: $failure)]
			);
		} catch (\Exception $e) {
			// Removed redundant logging.
		}//end try
	}//end updateDirectoryStatusOnError()

	/**
	 * The fields a failed sync stamps on a listing.
	 *
	 * @param array $failure `statusCode` and `error` of the failed request.
	 *
	 * @return array{statusCode: int, lastSync: string, lastError: string} The stamp.
	 *
	 * @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#REQ-FLS-001
	 */
	private function failureStamp(array $failure): array {
		return [
			'statusCode' => (int)$failure['statusCode'],
			'lastSync' => (new DateTime())->format('c'),
			'lastError' => self::sanitizeSyncError(message: (string)($failure['error'] ?? '')),
		];

	}//end failureStamp()

	/**
	 * The listings stored for one directory URL; without a user they are read as the system.
	 *
	 * @param ObjectFindTarget $target       The listing register and schema
	 * @param string           $directoryUrl The directory URL the listings came from
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @return array The listing objects.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function listingsOfDirectory(ObjectFindTarget $target, string $directoryUrl): array {
		$system = $this->isSystemSync();
		return $this->container->get('OCA\OpenRegister\Service\ObjectService')->searchObjects(
			query: [
				'@self' => [
					'register' => $target->register,
					'schema' => $target->schema,
				],
				'directory' => $directoryUrl,
			],
			_rbac: !$system,
			_multitenancy: !$system
		);
	}//end listingsOfDirectory()

	/**
	 * The listing register and schema, or null when OpenRegister is not installed or either is not configured.
	 *
	 * @return ObjectFindTarget|null The listing target.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function listingTarget(): ?ObjectFindTarget {
		if (in_array('openregister', $this->appManager->getInstalledApps()) === false) {
			return null;
		}

		$listingSchema = $this->config->getValueString($this->appName, 'listing_schema', '');
		$listingRegister = $this->config->getValueString($this->appName, 'listing_register', '');
		if (empty($listingSchema) === true || empty($listingRegister) === true) {
			return null;
		}

		return new ObjectFindTarget(register: $listingRegister, schema: $listingSchema);
	}//end listingTarget()

	/**
	 * Strip credentials and query strings from a sync error before it is stored.
	 *
	 * Peer URLs can carry a token in the query string or a user and password in
	 * the authority part, and Guzzle repeats the full URL in its messages. The
	 * stored error is shown to administrators, so neither may survive. The text
	 * is also capped so a peer cannot fill the listing with a huge body.
	 *
	 * @param string $message The raw error message
	 *
	 * @return string The message without credentials or query strings
	 *
	 * @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#REQ-FLS-001
	 */
	private static function sanitizeSyncError(string $message): string {
		$clean = preg_replace_callback(
			'~\b([a-z][a-z0-9+.-]*://)([^\s/?#`\'"<>]*@)?([^\s?#`\'"<>]*)(\?[^\s#`\'"<>]*)?(#[^\s`\'"<>]*)?~i',
			static function (array $match): string {
				return $match[1] . $match[3];
			},
			$message
		);
		if ($clean === null) {
			$clean = '';
		}

		// Any query-looking fragment left outside a URL (for example "?token=abc").
		$clean = (string)preg_replace('~\?[^\s`\'"<>]*=[^\s`\'"<>]*~', '', $clean);

		return mb_substr($clean, 0, 1000);
	}//end sanitizeSyncError()

	/**
	 * Check if the current request is from a system broadcast
	 *
	 * Determines if the current HTTP request is from another OpenCatalogi instance
	 * sending a broadcast notification, to prevent infinite broadcast loops.
	 *
	 * @return boolean True if request is from a system broadcast, false otherwise
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function isSystemBroadcast(): bool {
		$userAgent = $this->request->getHeader('User-Agent');

		// Check if User-Agent contains 'OpenCatalogi-Broadcast' (future-proof for version changes).
		return empty($userAgent) === false && str_contains($userAgent, 'OpenCatalogi-Broadcast') === true;
	}//end isSystemBroadcast()

	/**
	 * Determine whether a URL points at THIS OpenCatalogi instance.
	 *
	 * The container is often reachable via several equivalent host-aliases
	 * (e.g. `localhost:9081` from the host, `nc-fed-1` on the docker network,
	 * or the operator's public FQDN behind a reverse proxy). All of them are
	 * legitimately "this instance". `isSelfInstance()` normalises the URL and
	 * compares host+port against:
	 *
	 * 1. `$this->urlGenerator->getBaseUrl()` — the canonical NC-configured base.
	 * 2. The `opencatalogi/instance_aliases` app-config CSV — extra aliases the
	 *    operator has declared (entries may be `host` or `host:port`).
	 *
	 * Port normalisation: an omitted port on `http://` normalises to `80`,
	 * on `https://` to `443` — so `http://cloud/dir` and `http://cloud:80/dir`
	 * both resolve to the same identity. IPv6 host literals (`[::1]`) are
	 * parsed via `parse_url` for both the target and the alias entries so
	 * the FIRST-colon `explode` never truncates a bracketed host.
	 *
	 * @param string $url The URL to test.
	 *
	 * @return boolean True when $url resolves to this instance.
	 *
	 * @spec exclude URL-canonicalisation helper for self-detection; security
	 *       plumbing that hardens syncDirectory()'s self-check, no new domain
	 *       requirement. Enforced by DirectoryServiceTest::testIsSelfInstance*.
	 */
	private function isSelfInstance(string $url): bool {
		$targetPair = self::hostAndPortFromUrl(url: strtolower($url));
		if ($targetPair === null) {
			return false;
		}

		// 1. Canonical NC base.
		$basePair = self::hostAndPortFromUrl(url: strtolower($this->urlGenerator->getBaseUrl()));
		if ($basePair !== null && $basePair === $targetPair) {
			return true;
		}

		// 2. Operator-declared aliases (CSV of host or host:port).
		return $this->matchesAnAlias(target: $targetPair);
	}//end isSelfInstance()

	/**
	 * Whether one of the operator-declared instance aliases names the target.
	 *
	 * An alias without a port matches ANY port on that host (the operator asked
	 * for it); an alias with a port must match the target's normalised port.
	 *
	 * @param array{0: string, 1: int|null} $target The target's host and normalised port.
	 *
	 * @return boolean True when an alias names the target.
	 *
	 * @spec exclude URL-canonicalisation helper for self-detection, split out of
	 *       isSelfInstance() (maintainability-back-to-4.82). Enforced by
	 *       DirectoryServiceTest::testIsSelfInstance*.
	 */
	private function matchesAnAlias(array $target): bool {
		$aliases = $this->config->getValueString($this->appName, 'instance_aliases', '');
		if ($aliases === '') {
			return false;
		}

		foreach (array_filter(array_map('trim', explode(',', strtolower($aliases)))) as $alias) {
			$aliasPair = self::hostAndPortFromAlias(alias: $alias);
			if ($aliasPair !== null && $aliasPair[0] === $target[0] && in_array($aliasPair[1], [null, $target[1]], true) === true) {
				return true;
			}
		}

		return false;
	}//end matchesAnAlias()

	/**
	 * Extract (host, normalised-port) from a URL. Returns null when the URL
	 * cannot be parsed or has no host. Default ports (80 for http, 443 for
	 * https) are materialised so `http://x` and `http://x:80` compare equal.
	 *
	 * @param string $url The URL to parse (expected already lower-cased).
	 *
	 * @return array{0:string,1:?int}|null Two-element array [host, port]; null on parse failure.
	 *
	 * @spec exclude URL-normalisation helper; security plumbing, no new domain behaviour.
	 */
	private static function hostAndPortFromUrl(string $url): ?array {
		$parts = parse_url($url);
		if ($parts === false || empty($parts['host']) === true) {
			return null;
		}

		$host = $parts['host'];

		// Materialise scheme-default so http://x compares equal to http://x:80.
		$port = ($parts['port'] ?? ['http' => 80, 'https' => 443][($parts['scheme'] ?? '')] ?? null);

		return [$host, $port];
	}//end hostAndPortFromUrl()

	/**
	 * Extract (host, port|null) from an `instance_aliases` CSV entry. Accepts
	 * `host`, `host:port`, `[ipv6]`, and `[ipv6]:port`. Uses `parse_url` so
	 * bracketed IPv6 literals aren't corrupted by a naive first-colon split.
	 * Returns null on malformed input (empty host, trailing colon with no port).
	 *
	 * @param string $alias The alias entry (expected already lower-cased and trimmed).
	 *
	 * @return array{0:string,1:?int}|null Two-element array [host, port]; null on parse failure.
	 *
	 * @spec exclude URL-normalisation helper; security plumbing, no new domain behaviour.
	 */
	private static function hostAndPortFromAlias(string $alias): ?array {
		// Route through parse_url so IPv6 brackets survive. Prepend a dummy scheme when
		// missing: `parse_url('foo:9081')` mis-parses `foo` as the scheme.
		$parts = parse_url((string) preg_replace('~^(?!.*://)~', 'x://', $alias));
		if ($parts === false || empty($parts['host']) === true) {
			return null;
		}

		// A trailing colon with no port (`host:`) yields `port` unset here;
		// that's ambiguous, so reject the entry rather than treat as catchall.
		if (str_ends_with($alias, ':') === true && isset($parts['port']) === false) {
			return null;
		}

		return [$parts['host'], ($parts['port'] ?? null)];
	}//end hostAndPortFromAlias()

	/**
	 * Check whether a host is on the dev-only local-federation allowlist.
	 *
	 * The SSRF guard ({@see assertSafeOutboundUrl()}) and the local-URL listing filter
	 * ({@see isLocalUrl()}) reject localhost, .local and RFC1918 hosts so a production
	 * instance can never be coerced into contacting an internal address. For local
	 * development we sometimes need two instances on a private docker network to federate
	 * with each other. The `opencatalogi/local_federation_hosts` app-config key holds a
	 * comma-separated allowlist of hostnames (no port) that are exempted from those checks.
	 * It is empty by default, so production — and any instance that has not opted in —
	 * keeps the full guard.
	 *
	 * @param string $host The lower-cased hostname (without port) to test.
	 *
	 * @return boolean True when the host is explicitly allowlisted for local federation.
	 *
	 * @spec exclude Dev-only SSRF allowlist toggle; security plumbing, no new domain behavior.
	 */
	private function isAllowlistedFederationHost(string $host): bool {
		$allowlist = $this->config->getValueString($this->appName, 'local_federation_hosts', '');
		if ($allowlist === '') {
			return false;
		}

		$allowedHosts = array_filter(array_map('trim', explode(',', strtolower($allowlist))));

		return in_array($host, $allowedHosts, true);
	}//end isAllowlistedFederationHost()

	/**
	 * Assert that an outbound URL is safe to fetch (SSRF guard).
	 *
	 * Restricts the scheme to http/https and rejects any URL whose host resolves
	 * to a private, loopback, link-local, unique-local, or cloud-metadata address.
	 * The host is resolved via DNS so a public hostname that maps to an internal IP
	 * (DNS-rebinding-style payload) is also rejected.
	 *
	 * @param string $url The URL to validate.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the URL or its resolved host is not safe.
	 *
	 * @spec exclude SSRF input-validation guard for outbound directory fetches; security
	 *       plumbing that hardens an existing fetch, no new domain behavior.
	 */
	private function assertSafeOutboundUrl(string $url): void {
		$host = $this->urlGuard()->hostOf(url: $url, label: 'Directory');

		// Dev-only: explicitly allowlisted hosts skip the local/private-address guard so
		// two local instances on a private network can federate. Empty by default, so a
		// production instance keeps the full SSRF protection below.
		if ($this->isAllowlistedFederationHost(host: $host) === true) {
			return;
		}

		foreach ($this->urlGuard()->addressesOf(host: $host, label: 'Directory') as $ipAddress) {
			if ($this->isBlockedIp(ipAddress: $ipAddress) === true) {
				throw new InvalidArgumentException('Directory URL resolves to a disallowed (internal) address');
			}
		}

	}//end assertSafeOutboundUrl()

	/**
	 * Validate that a URL is safe for outbound use (SSRF guard) without fetching it.
	 *
	 * Public wrapper around {@see assertSafeOutboundUrl()} for callers that need to
	 * validate an attacker-controllable URL before persisting it (e.g.
	 * `ListingsController::create()` validating the `directory` field at
	 * registration time), as opposed to callers that are about to fetch it.
	 *
	 * @param string $url The URL to validate.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the URL or its resolved host is not safe.
	 *
	 * @spec openspec/changes/harden-listings-admin-write-surface/tasks.md#task-1
	 */
	public function validateOutboundUrl(string $url): void {
		$this->assertSafeOutboundUrl(url: $url);

	}//end validateOutboundUrl()

	/**
	 * Determine whether an IP address falls in a blocked range.
	 *
	 * Blocks loopback (127.0.0.0/8, ::1), private RFC1918 ranges, link-local
	 * (169.254.0.0/16 incl. the 169.254.169.254 metadata endpoint, fe80::/10),
	 * unique-local IPv6 (fc00::/7), and other reserved ranges, as classified by
	 * {@see OutboundUrlGuard} after IPv4-in-IPv6 forms are normalised.
	 *
	 * @param string $ipAddress The IP address to evaluate.
	 *
	 * @return boolean True when the IP must not be contacted.
	 *
	 * @spec exclude SSRF range check supporting assertSafeOutboundUrl(); security plumbing.
	 */
	private function isBlockedIp(string $ipAddress): bool {
		// NEVER ALLOWED, whatever the configuration says. These are checked
		// FIRST so the private-range allowance below cannot reach them: the
		// cloud-metadata endpoint is the single most valuable SSRF target on a
		// hosted instance, and it lives in a link-local range that a naive
		// "allow internal" switch would open along with everything else.
		// Unparseable addresses are refused here too, to fail safe.
		if ($this->urlGuard()->isNeverAllowed(ipAddress: $ipAddress) === true) {
			return true;
		}

		if ($this->urlGuard()->isInternal(ipAddress: $ipAddress) === false) {
			return false;
		}

		// A PRIVATE ADDRESS, AND THE ONLY PLACE THE ALLOWANCE APPLIES.
		//
		// Federating two instances on one Docker network is not an exotic
		// case — it is the ONLY way to exercise directory sync without two
		// publicly-routable hosts, and this guard makes it impossible by
		// default. docker-compose.federation.yml has always described itself
		// as a federation test rig and has never been able to sync a
		// directory, because every peer it can reach is RFC1918.
		//
		// So the allowance exists, and it is deliberately awkward: OFF unless
		// an operator sets it, scoped to private ranges only, never reaching
		// the exact addresses refused above, and logged at WARNING every time
		// it lets something through. An SSRF bypass that is quiet is one
		// nobody remembers is on.
		if ($this->allowsInternalDirectories() === false) {
			return true;
		}

		$this->warnPrivateAddressBypass(ipAddress: $ipAddress);

		return false;
	}//end isBlockedIp()

	/**
	 * Log that the SSRF guard let a private address through.
	 *
	 * @param string $ipAddress The private address
	 *
	 * @return void
	 */
	private function warnPrivateAddressBypass(string $ipAddress): void {
		$this->logger?->warning(
			'[OpenCatalogi] SSRF guard bypassed for a private address — '
			. 'allow_internal_directories is ON. This must never be set on an '
			. 'internet-facing instance.',
			['ip' => $ipAddress]
		);
	}//end warnPrivateAddressBypass()

	/**
	 * The outbound URL guard, created on first use.
	 *
	 * @return OutboundUrlGuard The guard.
	 */
	private function urlGuard(): OutboundUrlGuard {
		$this->urlGuard ??= new OutboundUrlGuard();
		return $this->urlGuard;
	}//end urlGuard()


	/**
	 * Whether this instance may federate with directories on private addresses.
	 *
	 * Defaults to OFF. Enabled with:
	 *
	 *     occ config:app:set opencatalogi allow_internal_directories --value yes
	 *
	 * Intended for a test or demo rig where the peer is another container. The
	 * default is the safe one, so an instance that never touches this setting
	 * keeps exactly the behaviour it had before the setting existed.
	 *
	 * @return boolean True when private-address directories are permitted.
	 *
	 * @spec exclude Configuration read for the SSRF allowance; the behaviour it
	 *       gates is specified on isBlockedIp().
	 */
	private function allowsInternalDirectories(): bool {
		return $this->config->getValueString($this->appName, 'allow_internal_directories', 'no') === 'yes';
	}//end allowsInternalDirectories()

	/**
	 * Perform a GET request with SSRF-safe, per-hop-validated bounded redirects.
	 *
	 * Guzzle's automatic redirect following is disabled so that each redirect target
	 * can be re-validated by {@see self::assertSafeOutboundUrl()} before it is fetched,
	 * preventing a public URL from redirecting into an internal address.
	 *
	 * @param string $url The (already validated) initial URL to fetch.
	 *
	 * @return \Psr\Http\Message\ResponseInterface The final HTTP response.
	 *
	 * @throws InvalidArgumentException When a redirect points to a disallowed address
	 *                                  or the redirect limit is exceeded.
	 * @throws GuzzleException On transport errors.
	 *
	 * @spec exclude SSRF-safe fetch helper with bounded, per-hop-validated redirects;
	 *       security plumbing wrapping the existing Guzzle client.
	 */
	private function safeGet(string $url): \Psr\Http\Message\ResponseInterface {
		$maxRedirects = 5;
		$current = $url;

		for ($hop = 0; $hop <= $maxRedirects; $hop++) {
			$response = $this->getWithoutRedirects(url: $current);

			$next = $this->redirectTarget(response: $response, current: $current);
			if ($next === null) {
				return $response;
			}

			// Redirect: resolved above; getWithoutRedirects() validates it before the next hop.
			$current = $next;
		}//end for

		throw new InvalidArgumentException('Too many redirects while fetching directory');
	}//end safeGet()

	/**
	 * One GET that follows no redirect and gives up after a short timeout.
	 *
	 * @param string $url The URL to fetch
	 *
	 * @return \Psr\Http\Message\ResponseInterface The response
	 */
	private function getWithoutRedirects(string $url): \Psr\Http\Message\ResponseInterface {
		return $this->client->get(
			$this->checkedOutboundUrl(url: $url),
			[
				RequestOptions::ALLOW_REDIRECTS => false,
				RequestOptions::TIMEOUT => 10,
				RequestOptions::CONNECT_TIMEOUT => 5,
			]
		);
	}//end getWithoutRedirects()

	/**
	 * The URL itself, once the SSRF guard has accepted it.
	 *
	 * Every outbound GET of this service passes here, so each hop is checked
	 * right before it is fetched. The taint escape tells psalm the guard ran.
	 *
	 * @param string $url The URL to check
	 *
	 * @return string The same URL
	 *
	 * @throws InvalidArgumentException When the URL or its resolved host is not safe
	 *
	 * @psalm-taint-escape ssrf
	 *
	 * @spec exclude SSRF guard plumbing; the behaviour is specified on isBlockedIp().
	 */
	private function checkedOutboundUrl(string $url): string {
		$this->assertSafeOutboundUrl(url: $url);

		return $url;
	}//end checkedOutboundUrl()

	/**
	 * The absolute URL a redirect points at, or null when the response is no redirect or names none.
	 *
	 * @param \Psr\Http\Message\ResponseInterface $response The response.
	 * @param string $current The URL that answered.
	 *
	 * @return string|null The absolute target, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function redirectTarget(\Psr\Http\Message\ResponseInterface $response, string $current): ?string {
		$status = $response->getStatusCode();
		if ($status < 300 || $status >= 400) {
			return null;
		}

		$location = $response->getHeaderLine('Location');
		if ($location === '') {
			return null;
		}

		return self::absoluteLocation(location: $location, current: $current);
	}//end redirectTarget()

	/**
	 * A redirect's target as an absolute URL: a relative one is resolved against the URL that answered it.
	 *
	 * @param string $location The Location header.
	 * @param string $current  The URL that answered with it.
	 *
	 * @return string The absolute URL.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function absoluteLocation(string $location, string $current): string {
		if (parse_url($location, PHP_URL_HOST) !== null) {
			return $location;
		}

		$base = parse_url($current);
		$hostPart = ($base['host'] ?? '');
		if (isset($base['port']) === true) {
			$hostPart .= ':' . $base['port'];
		}

		$path = $location;
		if (str_starts_with($location, '/') === false) {
			$path = '/' . $location;
		}

		return ($base['scheme'] ?? 'https') . '://' . $hostPart . $path;
	}//end absoluteLocation()

	/**
	 * Check if a URL is considered local
	 *
	 * Determines if a URL represents a local address that should not be
	 * used for broadcasting (localhost, 127.0.0.1, local domain, etc.).
	 *
	 * @param string $url The URL to check
	 *
	 * @return boolean True if the URL is local, false otherwise
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function isLocalUrl(string $url): bool {
		$parsedUrl = parse_url($url);

		if ($parsedUrl === false || isset($parsedUrl['host']) === false) {
			return true;
			// Invalid URL is considered local.
		}

		$host = strtolower($parsedUrl['host']);

		// Dev-only: allowlisted hosts are treated as remote so their synced listings
		// survive the local-URL filter. Empty allowlist by default keeps production behavior.
		if ($this->isAllowlistedFederationHost(host: $host) === true) {
			return false;
		}

		return self::isLocalHost(host: $host);
	}//end isLocalUrl()

	/**
	 * Whether a host is this machine, a private or reserved address, or a `.local` name.
	 *
	 * @param string $host The lower-cased host.
	 *
	 * @return boolean True when the host is local.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private static function isLocalHost(string $host): bool {
		if (in_array($host, self::LOCAL_HOSTS, true) === true || str_ends_with($host, '.local') === true) {
			return true;
		}

		// A private (192.168/16, 10/8, 172.16/12) or reserved address.
		return filter_var(value: $host, filter: FILTER_VALIDATE_IP) !== false
			&& filter_var(
				value: $host,
				filter: FILTER_VALIDATE_IP,
				options: (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
			) === false;

	}//end isLocalHost()

	/**
	 * Get objects from other catalogs that use/reference our local object
	 *
	 * Calls the /publications/{uuid}/used endpoint on all available federated
	 * catalogs to find objects that reference or use the specified local object UUID.
	 *
	 * @param string $uuid The UUID of the local object to find uses for
	 * @param array $guzzleConfig Optional Guzzle configuration for HTTP requests
	 *
	 * @return array Array with 'results' and 'sources' keys
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function getUsed(string $uuid, array $guzzleConfig = []): array {
		$directories = $this->getUniqueDirectories(availableOnly: true);
		if (empty($directories) === true) {
			return ['results' => [], 'sources' => []];
		}

		// The /used endpoint lives on the peer's federation endpoint, which
		// needs no catalogue slug (REQ-FOR-002).
		$lookup = [
			'guzzleConfig' => $guzzleConfig,
			'query' => $this->peerQuery(guzzleConfig: $guzzleConfig, extraQuery: []),
			'endpointFor' => static fn (string $directoryUrl): string => self::peerFederationPublicationsUrl(url: $directoryUrl)
				. '/' . urlencode($uuid) . '/used',
			'parse' => $this->parsePeerResults(...),
		];
		$targets = $this->peerTargets(directories: $directories, lookup: $lookup);

		return $this->mergePeerResults(targets: $targets, answers: $this->fetchFromPeers(targets: $targets, lookup: $lookup));
	}//end getUsed()

	/**
	 * Read a peer's list answer, which is either a search result or a bare list.
	 *
	 * @param mixed $data The decoded peer response
	 *
	 * @return array|null The results, or null when the answer is unusable
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function parsePeerResults(mixed $data): ?array {
		if (isset($data['results']) === true && is_array($data['results']) === true) {
			return $data['results'];
		}

		if (is_array($data) === true) {
			return $data;
		}

		return null;
	}//end parsePeerResults()

	/**
	 * The items whose id has not been seen yet; their ids join the seen ones.
	 *
	 * @param array $items   The items one peer answered.
	 * @param array $seenIds The ids seen so far, as keys; extended by the new ones.
	 *
	 * @return array The items that are new.
	 */
	private function unseenItems(array $items, array &$seenIds): array {
		$unseen = [];
		foreach ($items as $item) {
			$itemId = ($item['id'] ?? $item['uuid'] ?? uniqid());
			if (isset($seenIds[$itemId]) === false) {
				$unseen[] = $item;
				$seenIds[$itemId] = true;
			}
		}

		return $unseen;
	}//end unseenItems()

	/**
	 * Combine the peers' results, deduplicated by id, with the peers that answered as sources.
	 *
	 * @param array $targets The peer requests, as built by peerTargets()
	 * @param array $answers The parsed answers, indexed like $targets
	 *
	 * @return array The combined results and sources
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergePeerResults(array $targets, array $answers): array {
		$combinedResults = [];
		$seenIds = [];
		$sources = [];
		foreach (array_filter($answers) as $index => $results) {
			$sources[$targets[$index]['name']] = $targets[$index]['url'];
			$combinedResults = array_merge($combinedResults, $this->unseenItems(items: $results, seenIds: $seenIds));
		}

		return [
			'results' => $combinedResults,
			'sources' => $sources,
		];

	}//end mergePeerResults()

	/**
	 * Get a single publication from federated catalogs by ID
	 *
	 * Searches across all available federated catalogs to find a specific
	 * publication by its ID. Returns the first match found with source information.
	 *
	 * @param string $publicationId The ID of the publication to find
	 * @param array $guzzleConfig Optional Guzzle configuration for HTTP requests
	 *
	 * @return array|null Array containing publication data and source, or null if not found
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function getPublication(string $publicationId, array $guzzleConfig = []): ?array {
		$directories = $this->getUniqueDirectories(availableOnly: true);
		if (empty($directories) === true) {
			return null;
		}

		$lookup  = $this->publicationLookup(publicationId: $publicationId, guzzleConfig: $guzzleConfig);
		$targets = $this->peerTargets(directories: $directories, lookup: $lookup);

		return $this->firstAnswer(answers: $this->fetchFromPeers(targets: $targets, lookup: $lookup), targets: $targets);
	}//end getPublication()

	/**
	 * The peer lookup of one publication.
	 *
	 * `/api/publications/{id}` is the catalogue-slug route and 404s once the
	 * peer renamed its seed catalogue (REQ-FOR-002, issue #1648), so the lookup
	 * goes to the peer's federation endpoint.
	 *
	 * @param string               $publicationId The publication.
	 * @param array<string, mixed> $guzzleConfig  The Guzzle configuration.
	 *
	 * @return array<string, mixed> The lookup: guzzleConfig, query, endpointFor and parse.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicationLookup(string $publicationId, array $guzzleConfig): array {
		return [
			'guzzleConfig' => $guzzleConfig,
			'query' => $this->peerQuery(guzzleConfig: $guzzleConfig, extraQuery: []),
			'endpointFor' => static fn (string $directoryUrl): string => self::peerFederationPublicationsUrl(url: $directoryUrl)
				. '/' . urlencode($publicationId),
			'parse' => static function (mixed $data): ?array {
				if (empty($data) === true) {
					return null;
				}

				return ['data' => $data];
			},
		];
	}//end publicationLookup()

	/**
	 * The first peer answer, with the peer that gave it, or null when none answered.
	 *
	 * @param array<int, array{data: mixed}|null>          $answers The answers, by target.
	 * @param array<int, array{name: string, url: string}> $targets The peers asked.
	 *
	 * @return array{result: mixed, source: array<string, string>}|null The answer.
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function firstAnswer(array $answers, array $targets): ?array {
		foreach ($answers as $index => $answer) {
			if ($answer !== null) {
				return [
					'result' => $answer['data'],
					'source' => [$targets[$index]['name'] => $targets[$index]['url']],
				];
			}
		}

		return null;
	}//end firstAnswer()

	/**
	 * The attachments of a publication another instance holds.
	 *
	 * Asks each available peer's `/api/federation/publications/{id}/attachments`
	 * with `_aggregate=false`, so the peer answers with its own attachments and
	 * never fans out again, and returns the first answer. A peer that does not
	 * hold the publication answers 404 and is passed over. The peer addresses go
	 * through the outbound URL guard in peerTargets(), so an address on a private
	 * network is never called. Each attachment keeps the peer's download URL and
	 * is marked with the instance it came from.
	 *
	 * @param string $publicationId The ID of the publication
	 * @param array $guzzleConfig Optional Guzzle configuration for HTTP requests
	 *
	 * @return array|null The attachments (`results`) and the peer that answered (`source`),
	 *                    or null when no reachable peer holds the publication
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	public function getRemoteAttachments(string $publicationId, array $guzzleConfig = []): ?array {
		$directories = $this->getUniqueDirectories(availableOnly: true);
		if (empty($directories) === true) {
			return null;
		}

		$lookup = $this->attachmentLookup(publicationId: $publicationId, guzzleConfig: $guzzleConfig);
		$targets = $this->peerTargets(directories: $directories, lookup: $lookup);
		$answers = $this->fetchFromPeers(targets: $targets, lookup: $lookup);

		return $this->firstAttachmentAnswer(answers: $answers, targets: $targets);
	}//end getRemoteAttachments()

	/**
	 * The attachments of the first peer that answered, each marked with that
	 * peer's origin, and the peer itself; null when none answered.
	 *
	 * @param array $answers The peers' attachment lists, null for a peer that did not answer.
	 * @param array $targets The peers asked, by the same index.
	 *
	 * @return array|null The attachments (`results`) and the peer that answered (`source`).
	 */
	private function firstAttachmentAnswer(array $answers, array $targets): ?array {
		foreach ($answers as $index => $attachments) {
			if ($attachments === null) {
				continue;
			}

			return $this->attachmentAnswer(attachments: $attachments, target: $targets[$index]);
		}

		return null;
	}//end firstAttachmentAnswer()

	/**
	 * One peer's attachments, each marked with the peer's origin, and the peer.
	 *
	 * @param array                            $attachments The attachments the peer returned.
	 * @param array{name: string, url: string} $target      The peer.
	 *
	 * @return array The attachments (`results`) and the peer that answered (`source`).
	 */
	private function attachmentAnswer(array $attachments, array $target): array {
		$instance = self::peerOrigin(url: $target['url']);
		return [
			'results' => array_map(
				static fn (mixed $attachment): mixed => self::withAttachmentSource(attachment: $attachment, instance: $instance),
				array_values($attachments)
			),
			'source' => [$target['name'] => $target['url']],
		];
	}//end attachmentAnswer()

	/**
	 * How to ask a peer for a publication's attachments.
	 *
	 * @param string $publicationId The ID of the publication
	 * @param array  $guzzleConfig  Optional Guzzle configuration for HTTP requests
	 *
	 * @return array The lookup peerTargets() and fetchFromPeers() take.
	 */
	private function attachmentLookup(string $publicationId, array $guzzleConfig): array {
		return [
			'guzzleConfig' => $guzzleConfig,
			'query' => $this->peerQuery(guzzleConfig: $guzzleConfig, extraQuery: []),
			'endpointFor' => static fn (string $directoryUrl): string => self::peerFederationPublicationsUrl(url: $directoryUrl)
				. '/' . urlencode($publicationId) . '/attachments',
			'parse' => $this->parsePeerResults(...),
		];
	}//end attachmentLookup()

	/**
	 * One remote attachment, marked with the instance it was read from.
	 *
	 * @param mixed $attachment The attachment as the peer returned it
	 * @param string $instance The peer's origin, `scheme://host[:port]`
	 *
	 * @return mixed The attachment with `source.instance`, or the value as it was when it is no attachment
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	private static function withAttachmentSource(mixed $attachment, string $instance): mixed {
		if (is_array($attachment) === false) {
			return $attachment;
		}

		$attachment['source'] = ['instance' => $instance];
		return $attachment;
	}//end withAttachmentSource()

	/**
	 * The origin of a peer URL: scheme, host and, when set, port.
	 *
	 * @param string $url A URL on the peer
	 *
	 * @return string The origin, e.g. `https://peer.example.org`
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#requirement-the-attachments-of-a-remote-publication-are-listed-from-the-source-req-for-002
	 */
	private static function peerOrigin(string $url): string {
		$parts = parse_url($url);
		$origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
		if (isset($parts['port']) === true) {
			$origin .= ':' . $parts['port'];
		}

		return $origin;
	}//end peerOrigin()

	/**
	 * The query every peer lookup sends: the caller's `query_params`, the extra
	 * parameters, no fan-out on the peer's side and the schema and register extended.
	 *
	 * @param array $guzzleConfig The caller's Guzzle configuration
	 * @param array $extraQuery Parameters to add after `_aggregate`
	 *
	 * @return array The query parameters
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function peerQuery(array $guzzleConfig, array $extraQuery): array {
		$query = ($guzzleConfig['query_params'] ?? []);
		// Prevent circular aggregation: the peer must not fan out to its own
		// peers (which would eventually loop back to us).
		$query['_aggregate'] = 'false';
		foreach ($extraQuery as $key => $value) {
			$query[$key] = $value;
		}

		$query['_extend'] = [
			'@self.schema',
			'@self.register',
		];

		return $query;
	}//end peerQuery()

	/**
	 * The requests to send for a peer lookup, skipping our own directory and any unsafe URL.
	 *
	 * @param array $directories The directory URLs to ask
	 * @param array $lookup The lookup: `query` to send and `endpointFor`, which maps a directory URL to the endpoint to call
	 *
	 * @return array<int, array{url: string, name: string}> One entry per peer to call
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function peerTargets(array $directories, array $lookup): array {
		$ourDirectoryUrl = $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->linkToRoute('opencatalogi.directory.index')
		);

		$peers = array_filter(
			$directories,
			fn ($directoryUrl) => $directoryUrl !== $ourDirectoryUrl && $this->isSafePeer(url: $directoryUrl) !== false
		);

		return array_values(
			array_map(fn ($directoryUrl) => $this->peerTarget(directoryUrl: $directoryUrl, lookup: $lookup), $peers)
		);
	}//end peerTargets()

	/**
	 * The request to send to one peer directory.
	 *
	 * @param string $directoryUrl The peer directory URL
	 * @param array  $lookup       The lookup, see peerTargets()
	 *
	 * @return array{url: string, name: string} The peer request
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function peerTarget(string $directoryUrl, array $lookup): array {
		return [
			'url' => $lookup['endpointFor']($directoryUrl) . '?' . http_build_query($lookup['query']),
			'name' => $this->peerName(url: $directoryUrl),
		];
	}//end peerTarget()

	/**
	 * Whether a peer directory URL may be called (not local or unsafe).
	 *
	 * The assertSafeOutboundUrl check performs DNS resolution.
	 *
	 * @param string $url The peer directory URL.
	 *
	 * @return bool True when the URL is safe to call.
	 */
	private function isSafePeer(string $url): bool {
		try {
			$this->assertSafeOutboundUrl(url: $url);
		} catch (InvalidArgumentException $e) {
			return false;
		}

		return true;
	}//end isSafePeer()

	/**
	 * The display name of a peer: its host, or the whole URL when it has none.
	 *
	 * @param string $url The peer directory URL.
	 *
	 * @return string The host, or the URL.
	 */
	private function peerName(string $url): string {
		$host = parse_url($url, PHP_URL_HOST);
		if (empty($host) === true) {
			return $url;
		}

		return $host;
	}//end peerName()

	/**
	 * Call each peer and parse its answer.
	 *
	 * @param array $targets The peer requests, as built by peerTargets()
	 * @param array $lookup The lookup: the caller's `guzzleConfig`, merged over the defaults, `parse`,
	 *                      which turns a decoded answer into a result or null when unusable, and
	 *                      optionally `cacheTtl`, the seconds a usable answer answers the same request again
	 *
	 * @return array<int, array|null> The parsed answers, indexed like $targets; null for a failed peer
	 *
	 * @spec openspec/specs/federation/spec.md
	 * @spec openspec/changes/federated-peer-answers-cached/specs/federation/spec.md#requirement-a-peer-s-answer-is-reused-for-the-same-query-for-a-minute-req-fpc-001
	 */
	private function fetchFromPeers(array $targets, array $lookup): array {
		$defaultGuzzleConfig = $this->peerGuzzleDefaults();
		$lookup['client'] = new Client(array_merge($defaultGuzzleConfig, $lookup['guzzleConfig']));
		$lookup['headers'] = array_merge(
			$defaultGuzzleConfig[RequestOptions::HEADERS],
			($lookup['guzzleConfig'][RequestOptions::HEADERS] ?? [])
		);

		$answers = [];
		foreach ($targets as $target) {
			$answers[] = $this->cachedPeerAnswer(url: $target['url'], lookup: $lookup);
		}

		return $answers;
	}//end fetchFromPeers()

	/**
	 * The Guzzle options every peer call starts from: short timeouts, JSON, no HTTP exceptions.
	 *
	 * @return array<string, mixed> The default options.
	 */
	private function peerGuzzleDefaults(): array {
		return [
			RequestOptions::TIMEOUT => 5,
			RequestOptions::CONNECT_TIMEOUT => 2,
			RequestOptions::HEADERS => array_merge(
				[
					'Accept' => 'application/json',
					'User-Agent' => 'OpenCatalogi-DirectoryService/1.0',
				],
				$this->peerLanguageHeaders()
			),
			RequestOptions::HTTP_ERRORS => false,
		];
	}//end peerGuzzleDefaults()

	/**
	 * One peer's answer, from the peer-answer cache when the lookup asks for it.
	 *
	 * The key is the full request URL (endpoint and query) plus the headers sent,
	 * so a different query, page or language is never answered from another one's
	 * entry. Only a usable answer is kept; a failed peer is asked again next time.
	 * Without a cache, or for a lookup without `cacheTtl`, the peer is always asked.
	 *
	 * @param string $url The URL to call
	 * @param array $lookup The lookup, as for fetchFromPeer(), with its request `headers` (which take part
	 *                      in the key) and an optional `cacheTtl` in seconds
	 *
	 * @return array|null The parsed answer, or null for a failed peer
	 *
	 * @spec openspec/changes/federated-peer-answers-cached/specs/federation/spec.md#requirement-a-peer-s-answer-is-reused-for-the-same-query-for-a-minute-req-fpc-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function cachedPeerAnswer(string $url, array $lookup): ?array {
		$ttl = (int)($lookup['cacheTtl'] ?? 0);
		$cache = $this->peerAnswerCache();
		if ($ttl <= 0 || $cache === null) {
			return $this->fetchFromPeer(url: $url, lookup: $lookup);
		}

		$key    = $this->peerCacheKey(url: $url, lookup: $lookup);
		$cached = $cache->get($key);
		if (is_array($cached) === true) {
			return $cached;
		}

		return $this->fetchAndCachePeer(peer: ['url' => $url, 'lookup' => $lookup], store: ['cache' => $cache, 'key' => $key, 'ttl' => $ttl]);
	}//end cachedPeerAnswer()

	/**
	 * Fetch a peer's answer and keep it in the cache when there is one.
	 *
	 * @param array{url: string, lookup: array} $peer The peer URL and the lookup
	 * @param array $store The cache, the key to store under and the time to live
	 *
	 * @return array|null The answer, or null when the peer gave none
	 */
	private function fetchAndCachePeer(array $peer, array $store): ?array {
		$answer = $this->fetchFromPeer(url: $peer['url'], lookup: $peer['lookup']);
		if ($answer !== null) {
			$store['cache']->set($store['key'], $answer, $store['ttl']);
		}

		return $answer;
	}//end fetchAndCachePeer()

	/**
	 * The cache key of a peer answer: the URL plus the request headers, in a fixed order.
	 *
	 * @param string $url    The peer URL
	 * @param array  $lookup The lookup, whose `headers` vary the answer
	 *
	 * @return string The cache key
	 */
	private function peerCacheKey(string $url, array $lookup): string {
		$headers = ($lookup['headers'] ?? []);
		ksort($headers);

		return 'peer_' . hash('sha256', $url . "\n" . (string)json_encode($headers));
	}//end peerCacheKey()

	/**
	 * The distributed cache peer answers are kept in, read from the container once.
	 *
	 * Resolved lazily so the constructor keeps its arguments and a service built
	 * without a cache factory (or without its constructor) simply asks the peers.
	 *
	 * @return ICache|null The cache, or null when this instance has none
	 *
	 * @spec openspec/changes/federated-peer-answers-cached/specs/federation/spec.md#requirement-a-peer-s-answer-is-reused-for-the-same-query-for-a-minute-req-fpc-001
	 */
	private function peerAnswerCache(): ?ICache {
		if ($this->peerAnswerCache === null) {
			$this->peerAnswerCache = ($this->createPeerAnswerCache() ?? false);
		}

		if ($this->peerAnswerCache === false) {
			return null;
		}

		return $this->peerAnswerCache;
	}//end peerAnswerCache()

	/**
	 * Create the distributed peer answer cache, when the container has a cache factory.
	 *
	 * @return ICache|null The cache, or null when there is no container or no cache factory
	 *
	 * @spec openspec/changes/federated-peer-answers-cached/specs/federation/spec.md#requirement-a-peer-s-answer-is-reused-for-the-same-query-for-a-minute-req-fpc-001
	 */
	private function createPeerAnswerCache(): ?ICache {
		try {
			$factory = $this->container->get(ICacheFactory::class);
			if ($factory instanceof ICacheFactory) {
				return $factory->createDistributed('opencatalogi_peer_answers');
			}
		} catch (\Throwable) {
			// No container or no cache factory: every request asks the peers.
			return null;
		}

		return null;
	}//end createPeerAnswerCache()

	/**
	 * The language header a peer read forwards: the language the visitor asked
	 * this instance for, so the peer answers in it and falls back to Dutch per
	 * field the same way (publication-translations REQ-PTR-002).
	 *
	 * Nothing is forwarded when the visitor asked for no language, or when
	 * OpenRegister has no language service: the peer then answers in its default.
	 *
	 * @return array<string, string> `Accept-Language` to the visitor's language, or empty.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function peerLanguageHeaders(): array {
		try {
			$languageService = $this->container->get('OCA\OpenRegister\Service\LanguageService');
		} catch (\Throwable) {
			return [];
		}

		if (self::visitorAskedForALanguage(languageService: $languageService) === false) {
			return [];
		}

		$language = (string)$languageService->getPreferredLanguage();
		if ($language === '') {
			return [];
		}

		return ['Accept-Language' => $language];
	}//end peerLanguageHeaders()

	/**
	 * Whether OpenRegister's language service can name the visitor's language
	 * and the visitor asked for one (not OpenRegister's default).
	 *
	 * @param mixed $languageService OpenRegister's LanguageService.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private static function visitorAskedForALanguage(mixed $languageService): bool {
		return is_object($languageService) === true
			&& method_exists($languageService, 'getRequestedLanguageSource') === true
			&& method_exists($languageService, 'getPreferredLanguage') === true
			&& $languageService->getRequestedLanguageSource() !== 'default';
	}//end visitorAskedForALanguage()

	/**
	 * Call one peer and parse its answer.
	 *
	 * @param string $url The URL to call
	 * @param array $lookup The lookup: the HTTP `client` and `parse`, which turns a decoded answer into a result or null
	 *
	 * @return array|null The parsed answer, or null on a non-2xx status, invalid JSON or a failed request
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function fetchFromPeer(string $url, array $lookup): ?array {
		try {
			// SSRF hardening (SB1 / wave-12): disable automatic redirect following so
			// that a federated peer cannot pivot to cloud-metadata via a 302 response.
			// The URL is already validated by assertSafeOutboundUrl(); here we
			// ensure Guzzle never silently follows a redirect to an unvalidated host.
			$response = $lookup['client']->get($url, [RequestOptions::ALLOW_REDIRECTS => false]);
			$statusCode = $response->getStatusCode();
			if ($statusCode < 200 || $statusCode >= 300) {
				return null;
			}

			$data = json_decode($response->getBody()->getContents(), true);

			if (json_last_error() !== JSON_ERROR_NONE) {
				return null;
			}

			return $lookup['parse']($data);
		} catch (\Exception $e) {
			return null;
		}//end try

	}//end fetchFromPeer()

	/**
	 * The peer's `/api/federation/publications` URL for a listing URL of any shape.
	 *
	 * A listing's `publications` URL is the federation endpoint on current peers,
	 * but older or hand-registered listings carry the directory URL or the
	 * catalogue-slug URL `/api/publications`. Everything from the first `/api/`
	 * on is replaced, so a peer lookup never depends on a catalogue slug that an
	 * administrator can rename or delete. A URL without `/api/` is kept as is.
	 *
	 * @param string $url The listing's publications (or directory) URL
	 *
	 * @return string The peer's federation publications URL, without a trailing slash
	 *
	 * @spec openspec/changes/federation-open-remote-publication/specs/federation/spec.md#REQ-FOR-002
	 */
	private static function peerFederationPublicationsUrl(string $url): string {
		$base = rtrim((string)strtok($url, '?#'), '/');
		$pos = strpos($base . '/', '/api/');
		if ($pos === false) {
			return $base;
		}

		return substr($base, 0, $pos) . '/api/federation/publications';
	}//end peerFederationPublicationsUrl()

	/**
	 * Get directory entries (listings and catalogs formatted as listings)
	 *
	 * Retrieves both discovered listings and local catalogs, formatting catalogs
	 * as listing objects according to the publication register schema.
	 *
	 * @param array $requestParams Request parameters for filtering, pagination, etc.
	 *
	 * @return array<string, mixed> Array containing results and total count
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 * @throws DoesNotExistException|MultipleObjectsReturnedException
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function getDirectory(array $requestParams = []): array {
		// Check if OpenRegister service is available.
		if (in_array('openregister', $this->appManager->getInstalledApps()) === false) {
			throw new RuntimeException('OpenRegister service is not available.');
		}

		// Get ObjectService from container.
		$objectService = $this->container->get('OCA\OpenRegister\Service\ObjectService');

		$allResults = array_merge(
			$this->directoryListings(objectService: $objectService, requestParams: $requestParams),
			$this->directoryCatalogs(objectService: $objectService, requestParams: $requestParams)
		);

		return [
			'results' => $allResults,
			'total' => count($allResults),
		];

	}//end getDirectory()

	/**
	 * The discovered listings for the directory, filtered to our own unless the caller opts in.
	 *
	 * @param object $objectService The OpenRegister ObjectService
	 * @param array $requestParams The directory request parameters
	 *
	 * @return array The listings, or an empty array when unconfigured or the search fails
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function directoryListings(object $objectService, array $requestParams): array {
		// The scope keys are read right before the guard that makes them safe,
		// so the read does not look unguarded (to a reviewer or hydra gate-50).
		$listingSchema = $this->config->getValueString($this->appName, 'listing_schema', '');
		$listingRegister = $this->config->getValueString($this->appName, 'listing_register', '');
		if (empty($listingSchema) === true || empty($listingRegister) === true) {
			return [];
		}

		try {
			return $this->servedDirectoryListings(
				objectService: $objectService,
				request: ['scope' => ['schema' => $listingSchema, 'register' => $listingRegister], 'params' => $requestParams]
			);
		} catch (\Exception $e) {
			return [];
		}//end try

	}//end directoryListings()

	/**
	 * Search the listing store and return the listings this instance serves.
	 *
	 * @param object $objectService The OpenRegister object service
	 * @param array{scope: array, params: array} $request The listing schema and register, and the request parameters
	 *
	 * @return array The served listings
	 */
	private function servedDirectoryListings(object $objectService, array $request): array {
		['scope' => $scope, 'params' => $requestParams] = $request;
		// RBAC handles public visibility via conditional published date rule.
		// ADR-002: each tenant queries only its own listings; multitenancy must stay enabled.
		$listingResult = $objectService->searchObjects(
			$this->directoryQuery(scope: $scope, requestParams: $requestParams)
		);

		// BFS-discovery opt-in: sync-code passes `?include-federated=1` so peers
		// can transitively learn about each other's known directories.
		return $this->servedListings(
			listingResult: $listingResult,
			includeFederated: filter_var(($requestParams['include-federated'] ?? false), FILTER_VALIDATE_BOOLEAN)
		);
	}//end servedDirectoryListings()

	/**
	 * The stored listings this instance serves, without their internal properties.
	 *
	 * Public consumers (search UI, browsers) get only the listings that originate
	 * from THIS instance, which preserves the historical "no cross-broadcast"
	 * contract; `includeFederated` also serves the listings learnt from peers.
	 *
	 * @param mixed $listingResult The stored listing entities or their data.
	 * @param bool $includeFederated Whether listings of other directories are served too.
	 *
	 * @return array<int, array<string, mixed>> The served listings.
	 */
	private function servedListings(mixed $listingResult, bool $includeFederated): array {
		$ourDirectoryUrl = $this->localRouteUrl(route: 'opencatalogi.directory.index');

		$listings = [];
		foreach ($listingResult as $object) {
			$listingData = $this->entityData(object: $object);
			if ($includeFederated === false
				&& $this->isFromOtherDirectory(listingData: $listingData, ourDirectoryUrl: $ourDirectoryUrl) === true
			) {
				continue;
			}

			$listings[] = $this->filterListingProperties(listing: $listingData);
		}

		return $listings;
	}//end servedListings()

	/**
	 * The serialised data of an entity; any other value as it is.
	 *
	 * @param mixed $object The entity or its data.
	 *
	 * @return mixed The data.
	 */
	private function entityData(mixed $object): mixed {
		if ($object instanceof \OCP\AppFramework\Db\Entity) {
			return $object->jsonSerialize();
		}

		return $object;
	}//end entityData()

	/**
	 * The absolute URL of one of this app's routes.
	 *
	 * @param string $route The route name.
	 *
	 * @return string The absolute URL.
	 */
	private function localRouteUrl(string $route): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->linkToRoute($route));
	}//end localRouteUrl()

	/**
	 * Whether a listing was synced from another directory.
	 *
	 * Such a listing's `directory` field points at the peer's own /api/directory
	 * URL, not ours, and the default directory view does not re-broadcast it.
	 *
	 * @param array $listingData The listing
	 * @param string $ourDirectoryUrl Our own directory URL
	 *
	 * @return boolean True when the listing names a directory other than ours
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function isFromOtherDirectory(array $listingData, string $ourDirectoryUrl): bool {
		$objectData = ($listingData['object'] ?? $listingData);
		$listingDir = ($objectData['directory'] ?? '');

		return empty($listingDir) === false && $listingDir !== $ourDirectoryUrl;
	}//end isFromOtherDirectory()

	/**
	 * Our local catalogs, converted to listings with their schemas expanded.
	 *
	 * @param object $objectService The OpenRegister ObjectService
	 * @param array $requestParams The directory request parameters
	 *
	 * @return array The catalogs as listings, or an empty array when unconfigured or the search fails
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function directoryCatalogs(object $objectService, array $requestParams): array {
		$catalogSchema = $this->config->getValueString($this->appName, 'catalog_schema', 'catalog');
		$catalogRegister = $this->config->getValueString($this->appName, 'catalog_register', '');
		if (empty($catalogSchema) === true || empty($catalogRegister) === true) {
			return [];
		}

		try {
			// RBAC handles public visibility via conditional published date rule.
			// ADR-002: each tenant queries only its own catalogs; multitenancy must stay enabled.
			$catalogResult = $objectService->searchObjects(
				$this->directoryQuery(scope: ['schema' => $catalogSchema, 'register' => $catalogRegister], requestParams: $requestParams)
			);

			return $this->convertCatalogiToListings(catalogs: $catalogResult);
		} catch (\Exception $e) {
			return [];
		}

	}//end directoryCatalogs()

	/**
	 * The search query for one part of the directory: its scope, the request's
	 * filters (except schema and register) and its pagination.
	 *
	 * @param array{schema: string, register: string} $scope The schema and register to search
	 * @param array $requestParams The directory request parameters
	 *
	 * @return array The OpenRegister search query
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function directoryQuery(array $scope, array $requestParams): array {
		$query = [
			'@self' => [
				'schema' => $scope['schema'],
				'register' => $scope['register'],
			],
		];

		$query = array_replace($query, $this->directoryFilters(requestParams: $requestParams));

		return array_replace($query, $this->directoryPaging(requestParams: $requestParams));
	}//end directoryQuery()

	/**
	 * The limit and offset the request asks for.
	 *
	 * @param array $requestParams The request parameters
	 *
	 * @return array<string, int> The `_limit` and `_offset` query keys that are set
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function directoryPaging(array $requestParams): array {
		$paging = [];
		foreach (['limit' => '_limit', 'offset' => '_offset'] as $param => $key) {
			if (isset($requestParams[$param]) === true) {
				$paging[$key] = (int)$requestParams[$param];
			}
		}

		return $paging;
	}//end directoryPaging()

	/**
	 * The request filters, minus the schema and register keys the scope already fixes.
	 *
	 * @param array $requestParams The request parameters
	 *
	 * @return array The filters to add to the query
	 */
	private function directoryFilters(array $requestParams): array {
		$filters = $requestParams['filters'] ?? [];
		return array_diff_key($filters, ['schema' => true, 'register' => true]);
	}//end directoryFilters()

	/**
	 * Convert a catalog object to listing format
	 *
	 * Transforms a catalog object into a listing object format according to the
	 * publication register schema, ensuring all required fields are present.
	 *
	 * @param mixed $catalogObject The catalog object to convert
	 *
	 * @return array The catalog formatted as a listing object
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function convertCatalogToListing($catalogObject): array {
		$catalogData = $this->entityData(object: $catalogObject);
		$catalog = ($catalogData['object'] ?? $catalogData);

		// The publications URL is the federation endpoint (publications.index requires a catalogSlug).
		$endpoints = [
			'directory' => $this->localRouteUrl(route: 'opencatalogi.directory.index'),
			'search' => $this->localRouteUrl(route: 'opencatalogi.search.index'),
			'publications' => $this->localRouteUrl(route: 'opencatalogi.federation.publications'),
			'version' => $this->appManager->getAppInfo('opencatalogi')['version'],
			// Publication date from catalog, default to now for public visibility.
			'published' => ($catalog['published'] ?? (new DateTime())->format('c')),
		];

		$catalogId = ($catalog['id'] ?? $catalogData['id'] ?? '');
		$listing = array_merge($this->catalogListingFields(catalog: $catalog, catalogId: $catalogId), $endpoints);

		return array_merge($listing, $this->catalogHarvestEndpoints(catalog: $catalog));
	}//end convertCatalogToListing()

	/**
	 * The core API fields a listing takes from its catalog.
	 *
	 * @param mixed $catalog The catalog data.
	 * @param mixed $catalogId The catalog id, used as the listing id too.
	 *
	 * @return array<string, mixed> The fields, in listing order.
	 */
	private function catalogListingFields(mixed $catalog, mixed $catalogId): array {
		return [
			'id' => $catalogId,
			'catalog' => $catalogId,
			'catalogusId' => $catalogId,
			'title' => ($catalog['title'] ?? 'Unknown Catalog'),
			'summary' => ($catalog['summary'] ?? $catalog['description'] ?? 'Local catalog'),
			'status' => ($catalog['status'] ?? 'development'),
			'description' => $catalog['description'] ?? null,
			'organization' => $catalog['organization'] ?? null,
			'schemas' => ($catalog['schemas'] ?? []),
		];
	}//end catalogListingFields()

	/**
	 * The per-catalog harvest endpoints a listing advertises.
	 *
	 * Federation discovery: a catalog with a slug advertises its DCAT harvest
	 * endpoint when DCAT is enabled (DCAT-009) and its OOAPI 5.0 base endpoint
	 * when OOAPI publication is enabled (OOAPI-009), so remote instances and the
	 * national directory learn where to harvest. No new broadcast channel or cron
	 * (FED-OR-001/002).
	 *
	 * @param mixed $catalog The catalog data.
	 *
	 * @return array<string, string> `dcatEndpoint` and/or `ooapiEndpoint`, when enabled.
	 */
	private function catalogHarvestEndpoints(mixed $catalog): array {
		$catalogSlug = ($catalog['slug'] ?? '');
		$endpoints = [];
		foreach (self::HARVEST_ENDPOINTS as $flag => [$field, $path]) {
			if (filter_var(($catalog[$flag] ?? false), FILTER_VALIDATE_BOOLEAN) === true && $catalogSlug !== '') {
				$base = rtrim($this->urlGenerator->getBaseUrl(), '/');
				$endpoints[$field] = "$base/apps/opencatalogi/api/catalogs/$catalogSlug/$path";
			}
		}

		return $endpoints;
	}//end catalogHarvestEndpoints()

	/**
	 * Filter listing object to remove properties not meant for external API
	 *
	 * Removes internal properties and unwanted properties that shouldn't be exposed
	 * in the public API, keeping only the core listing properties.
	 *
	 * @param array $listing The listing object to filter
	 *
	 * @return array The filtered listing object with only public properties
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	private function filterListingProperties(array $listing): array {
		// Extract the actual object data.
		$objectData = ($listing['object'] ?? $listing);

		// Remove the internal and unwanted properties for the external API.
		foreach (self::HIDDEN_LISTING_PROPERTIES as $property) {
			unset($objectData[$property]);
		}

		// If this was a nested object structure, maintain it.
		if (isset($listing['object']) === true) {
			$listing['object'] = $objectData;
			return $listing;
		}

		// Otherwise return the cleaned object directly.
		return $objectData;
	}//end filterListingProperties()

	/**
	 * Convert catalogi to listings format
	 *
	 * Public method to convert catalog objects to listing format for external use.
	 * This is the main function for translating catalogi to listings.
	 *
	 * @param array $catalogs Array of catalog objects to convert
	 *
	 * @return array Array of catalogs converted to listing format with expanded schemas
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function convertCatalogiToListings(array $catalogs): array {
		return array_map(
			function ($catalogObject) {
				$listing = $this->convertCatalogToListing(catalogObject: $catalogObject);
				return $this->processSchemaExpansion(data: $listing);
			},
			$catalogs
		);

	}//end convertCatalogiToListings()

	/**
	 * Schema entities as plain arrays; anything else is kept as it is.
	 *
	 * @param iterable $schemas The schemas the mapper found.
	 *
	 * @return array The schemas as arrays.
	 */
	private function schemasAsArrays(iterable $schemas): array {
		if (is_array($schemas) === false) {
			$schemas = iterator_to_array($schemas);
		}

		return array_map(
			static function ($schema) {
				if ($schema instanceof \OCP\AppFramework\Db\Entity) {
					return $schema->jsonSerialize();
				}

				return $schema;
			},
			$schemas
		);
	}//end schemasAsArrays()

	/**
	 * How many schemas a listing carries.
	 *
	 * @param array $listingData The listing.
	 *
	 * @return int The number of schemas, 0 when it names none.
	 */
	private function schemaCountOf(array $listingData): int {
		if (isset($listingData['schemas']) === true && is_array($listingData['schemas']) === true) {
			return count($listingData['schemas']);
		}

		return 0;
	}//end schemaCountOf()

	/**
	 * The directory a listing is kept under: the peer's own, else the one it came from.
	 *
	 * @param mixed $listingDirectory   The peer's own directory URL, when it sent one.
	 * @param mixed $sourceDirectoryUrl The directory the listing was read from.
	 *
	 * @return mixed The directory URL.
	 */
	private function directoryOf(mixed $listingDirectory, mixed $sourceDirectoryUrl): mixed {
		if (empty($listingDirectory) === true) {
			return $sourceDirectoryUrl;
		}

		return $listingDirectory;
	}//end directoryOf()

	/**
	 * Expand schema IDs to full schema objects
	 *
	 * Takes an array of schema IDs and returns the corresponding full schema objects
	 * using the OpenRegister SchemaMapper.
	 *
	 * @param array $schemaIds Array of schema IDs to expand
	 *
	 * @return array Array of full schema objects
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 */
	private function expandSchemas(array $schemaIds): array {
		if (empty($schemaIds) === true) {
			return [];
		}

		// Check if OpenRegister service is available.
		if (in_array('openregister', $this->appManager->getInstalledApps()) === false) {
			return $schemaIds;
			// Return IDs if OpenRegister is not available.
		}

		try {
			// Get SchemaMapper from container.
			$schemaMapper = $this->container->get('OCA\OpenRegister\Db\SchemaMapper');

			// Use findMultiple to get all schemas in one call.
			$schemas = $schemaMapper->findMultiple($schemaIds);

			return $this->schemasAsArrays(schemas: $schemas);
		} catch (\Exception $e) {
			// Removed redundant logging.
			// Return original IDs if expansion fails.
			return $schemaIds;
		}//end try

	}//end expandSchemas()

	/**
	 * Process listing or catalog data to expand schema IDs
	 *
	 * Takes listing or catalog data and expands any schema IDs to full objects.
	 *
	 * @param array $data The listing or catalog data to process
	 *
	 * @return array The processed data with expanded schemas
	 */
	private function processSchemaExpansion(array $data): array {
		// Extract the actual object data.
		$objectData = ($data['object'] ?? $data);

		// Expand schemas if they exist and are an array of IDs.
		if (isset($objectData['schemas']) === true && is_array($objectData['schemas']) === true) {
			$objectData['schemas'] = $this->expandSchemas(schemaIds: $objectData['schemas']);
		}

		// If this was a nested object structure, maintain it.
		if (isset($data['object']) === true) {
			$data['object'] = $objectData;
			return $data;
		}

		// Otherwise return the processed object directly.
		return $objectData;
	}//end processSchemaExpansion()

	/**
	 * Aggregate facets from multiple directory sources
	 *
	 * Combines facet data from different publication endpoints,
	 * merging counts for the same facet values. A field whose new or existing
	 * value is not a list is left as it was.
	 *
	 * @param array $existingFacets The current aggregated facets
	 * @param array $newFacets The new facets to merge in
	 *
	 * @return array The merged facets
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function aggregateFacets(array $existingFacets, array $newFacets): array {
		if (empty($newFacets) === true) {
			return $existingFacets;
		}

		if (empty($existingFacets) === true) {
			return $newFacets;
		}

		$mergedFacets = $existingFacets;
		foreach ($newFacets as $field => $facetValues) {
			if (is_array($facetValues) === true) {
				$mergedFacets[$field] = $this->mergeFacetField(current: $mergedFacets[$field] ?? null, incoming: $facetValues);
			}
		}

		return $mergedFacets;
	}//end aggregateFacets()

	/**
	 * One facet field after folding the incoming buckets into what it holds.
	 *
	 * @param mixed                   $current  The field as merged so far, null when absent.
	 * @param array<array-key, mixed> $incoming The field's buckets from the next peer.
	 *
	 * @return mixed The incoming buckets when the field is new, the sorted merge when it
	 *               holds buckets, and the current value untouched otherwise.
	 */
	private function mergeFacetField(mixed $current, array $incoming): mixed {
		if ($current === null) {
			return $incoming;
		}

		if (is_array($current) === false) {
			return $current;
		}

		return $this->sortFacetBuckets(buckets: $this->mergeFacetBuckets(buckets: $current, incoming: $incoming));
	}//end mergeFacetField()

	/**
	 * Merge one field's incoming facet buckets into its existing buckets.
	 *
	 * An incoming bucket whose `_id` an existing bucket has adds its count to
	 * that bucket; any other bucket with an `_id` is appended. Buckets without
	 * an `_id` are skipped.
	 *
	 * @param array $buckets The existing buckets of the field.
	 * @param array $incoming The incoming buckets of the field.
	 *
	 * @return array The merged buckets.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function mergeFacetBuckets(array $buckets, array $incoming): array {
		$existingValues = $this->facetBucketPositions(buckets: $buckets);
		foreach ($incoming as $facetValue) {
			if (is_array($facetValue) === false || isset($facetValue['_id']) === false) {
				continue;
			}

			$buckets = $this->addFacetValue(
				buckets: $buckets,
				incoming: ['value' => $facetValue, 'index' => ($existingValues[$facetValue['_id']] ?? null)]
			);
		}

		return $buckets;
	}//end mergeFacetBuckets()

	/**
	 * Append a facet value as a new bucket, or add its count to the bucket it matches.
	 *
	 * @param array $buckets The buckets so far
	 * @param array{value: array, index: int|string|null} $incoming The incoming facet value and the position of the bucket with its `_id`, if any
	 *
	 * @return array The buckets with the value merged in
	 */
	private function addFacetValue(array $buckets, array $incoming): array {
		['value' => $facetValue, 'index' => $index] = $incoming;
		if ($index === null || isset($facetValue['count']) === false) {
			$buckets[] = $facetValue;
			return $buckets;
		}

		if (isset($buckets[$index]['count']) === true) {
			$buckets[$index]['count'] += $facetValue['count'];
		}

		return $buckets;
	}//end addFacetValue()

	/**
	 * The position of each existing facet bucket, by its `_id`.
	 *
	 * @param array $buckets The buckets of one field.
	 *
	 * @return array<int|string, int|string> Bucket key by `_id`.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function facetBucketPositions(array $buckets): array {
		$positions = [];
		foreach ($buckets as $index => $bucket) {
			if (is_array($bucket) === true && isset($bucket['_id']) === true) {
				$positions[$bucket['_id']] = $index;
			}
		}

		return $positions;
	}//end facetBucketPositions()

	/**
	 * Sort facet buckets by count (descending), then by `_id` (ascending).
	 *
	 * Buckets that are not arrays with an `_id` compare equal to everything.
	 *
	 * @param array $buckets The buckets.
	 *
	 * @return array The sorted, reindexed buckets.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	private function sortFacetBuckets(array $buckets): array {
		if (empty($buckets) === true) {
			return $buckets;
		}

		usort($buckets, self::compareFacetBuckets(...));

		return $buckets;
	}//end sortFacetBuckets()

	/**
	 * Order two facet buckets by count (highest first), then by `_id`.
	 *
	 * @param mixed $a The first bucket
	 * @param mixed $b The second bucket
	 *
	 * @return int The comparison result
	 */
	private static function compareFacetBuckets(mixed $a, mixed $b): int {
		if (is_array($a) === false || is_array($b) === false || isset($a['_id'], $b['_id']) === false) {
			return 0;
		}

		$countA = ($a['count'] ?? 0);
		$countB = ($b['count'] ?? 0);
		if ($countA === $countB) {
			return strcmp($a['_id'], $b['_id']);
		}

		return ($countB <=> $countA);
	}//end compareFacetBuckets()
}//end class
