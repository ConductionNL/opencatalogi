<?php

/**
 * The common ground of the fetchers that read a source page by page.
 *
 * OpenRegister owns the harvest: the source, its flow, change detection,
 * tombstones and the outbound guard. A paged fetcher reads the pages a feed
 * points at through the `HarvestHttpClient` OpenRegister hands it and returns
 * the items keyed by a stable external id.
 *
 * Two rules keep OpenRegister from tombstoning what it should keep. A batch
 * is `complete` only when every page was read, and only on a full read: a run
 * from a checkpoint (`since`) reads what changed, not the whole source, so it
 * is never complete.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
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
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-one-fetcher-per-protocol-req-hpp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestBatch;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use OCA\OpenRegister\Service\Sync\IBatchSourceFetcher;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Type, name, config schema, the run and page reading shared by the paged fetchers.
 *
 * A subclass declares TYPE and DISPLAY_NAME, describes its `sourceUrl`, and
 * reads its source into the collected items in readSource().
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-one-fetcher-per-protocol-req-hpp-001
 */
abstract class PagedBatchFetcher implements IBatchSourceFetcher {

	/**
	 * The source type the subclass serves.
	 */
	public const TYPE = '';

	/**
	 * The name forms list the subclass's type under.
	 */
	public const DISPLAY_NAME = '';

	/**
	 * The most pages one run reads, so a source that never stops paging ends.
	 */
	public const MAX_PAGES = 1000;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		protected readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * What `sourceUrl` points at, for the feed form.
	 *
	 * @return string The description.
	 */
	abstract protected function sourceUrlDescription(): string;

	/**
	 * Read the source into the collected items.
	 *
	 * @param Source             $source    The feed.
	 * @param string|null        $since     The checkpoint, or null for a full read.
	 * @param HarvestHttpClient  $http      The guarded client.
	 * @param HarvestItems       $collected The items so far.
	 *
	 * @return bool Whether what was read is the whole source.
	 *
	 * @throws RuntimeException When a page fails; what was collected is kept, never complete.
	 */
	abstract protected function readSource(Source $source, ?string $since, HarvestHttpClient $http, HarvestItems $collected): bool;

	/**
	 * The config fields of this protocol beside `sourceUrl` and `targetCatalog`.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 */
	protected function extraConfigProperties(): array {
		return [];
	}//end extraConfigProperties()

	/**
	 * The source type.
	 *
	 * @return string The type.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function getType(): string {
		return static::TYPE;
	}//end getType()

	/**
	 * The name forms show for the type.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function getDisplayName(): string {
		return static::DISPLAY_NAME;
	}//end getDisplayName()

	/**
	 * Whether this fetcher serves the type.
	 *
	 * @param string $type The source type.
	 *
	 * @return bool True for this fetcher's type.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function supports(string $type): bool {
		return $type === static::TYPE;
	}//end supports()

	/**
	 * The config a feed carries: the source's address and the catalogue its items land in.
	 *
	 * @return array<string, mixed> The JSON schema.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function getConfigSchema(): array {
		return [
			'type' => 'object',
			'properties' => array_merge(
				[
					'sourceUrl' => [
						'type' => 'string',
						'format' => 'uri',
						'title' => 'Source URL',
						'description' => $this->sourceUrlDescription(),
					],
					'targetCatalog' => [
						'type' => 'string',
						'format' => 'uuid',
						'title' => 'Catalogue',
						'description' => 'The catalogue the harvested items land in.',
					],
				],
				$this->extraConfigProperties()
			),
			'required' => ['sourceUrl', 'targetCatalog'],
		];
	}//end getConfigSchema()

	/**
	 * Read the feed's source and hand its items to OpenRegister.
	 *
	 * A page that fails stops the run: the items read so far are kept, the
	 * batch is incomplete and hands back no checkpoint, so OpenRegister
	 * tombstones nothing and the next run reads from the same point.
	 *
	 * @param Source            $source The feed.
	 * @param string|null       $since  The checkpoint OpenRegister stored, if any.
	 * @param HarvestHttpClient $http   The guarded client.
	 *
	 * @return HarvestBatch The items.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	final public function gatherItems(Source $source, ?string $since, HarvestHttpClient $http): HarvestBatch {
		$collected = new HarvestItems();
		if ($since !== null && trim($since) === '') {
			$since = null;
		}

		try {
			$complete = $this->readSource(source: $source, since: $since, http: $http, collected: $collected);
		} catch (RuntimeException $e) {
			$this->logger->warning('[' . static::class . '] ' . $e->getMessage());
			$collected->checkpoint = null;
			$collected->skip(externalId: null, message: $e->getMessage());

			return $collected->batch(complete: false);
		}

		return $collected->batch(complete: $complete);
	}//end gatherItems()

	/**
	 * Never asked: a batch fetcher hands its items over whole.
	 *
	 * @param Source      $source The source.
	 * @param string|null $since  The checkpoint.
	 *
	 * @return array<int, string> Nothing; it throws.
	 *
	 * @throws RuntimeException Always.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The interface's signature; a batch fetcher never reads them.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function gather(Source $source, ?string $since = null): array {
		throw new RuntimeException($this->getDisplayName() . ' reads its items whole; ask gatherItems().');
	}//end gather()

	/**
	 * Never asked: a batch fetcher hands its items over whole.
	 *
	 * @param Source $source     The source.
	 * @param string $externalId The item.
	 *
	 * @return array<string, mixed> Nothing; it throws.
	 *
	 * @throws RuntimeException Always.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The interface's signature; a batch fetcher never reads the source.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function fetch(Source $source, string $externalId): array {
		throw new RuntimeException($this->getDisplayName() . ' reads its items whole, not ' . $externalId . ' alone.');
	}//end fetch()

	/**
	 * The feed's `sourceUrl`, without a trailing slash.
	 *
	 * @param Source $source The feed.
	 *
	 * @return string The address.
	 *
	 * @throws RuntimeException When the feed names none.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	protected function sourceUrl(Source $source): string {
		$url = (($source->getConfig() ?? [])['sourceUrl'] ?? null);
		if (is_string($url) === false || trim($url) === '') {
			throw new RuntimeException('The feed names no source URL.');
		}

		return rtrim(trim($url), '/');
	}//end sourceUrl()

	/**
	 * One config value of the feed, or the default when it is not a non-empty string.
	 *
	 * @param Source $source  The feed.
	 * @param string $key     The config key.
	 * @param string $default The default.
	 *
	 * @return string The value.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	protected function configString(Source $source, string $key, string $default = ''): string {
		$value = (($source->getConfig() ?? [])[$key] ?? null);
		if (is_string($value) === false || trim($value) === '') {
			return $default;
		}

		return trim($value);
	}//end configString()

	/**
	 * Read one page through the guarded client.
	 *
	 * @param HarvestHttpClient $http   The guarded client.
	 * @param string            $url    The page.
	 * @param string            $accept The media types asked for.
	 *
	 * @return ResponseInterface The answer.
	 *
	 * @throws RuntimeException When the source answers with an error status.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	protected function readPage(HarvestHttpClient $http, string $url, string $accept): ResponseInterface {
		$response = $http->get(url: $url, headers: ['Accept' => $accept]);
		$status   = $response->getStatusCode();
		if ($status >= 400) {
			throw new RuntimeException('The source answered ' . $url . ' with status ' . $status . '.');
		}

		return $response;
	}//end readPage()

	/**
	 * Read one page and decode its JSON.
	 *
	 * @param HarvestHttpClient $http The guarded client.
	 * @param string            $url  The page.
	 *
	 * @return array{0: array<mixed>, 1: ResponseInterface} The decoded body and the answer.
	 *
	 * @throws RuntimeException When the page fails or is not JSON.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	protected function readJsonPage(HarvestHttpClient $http, string $url): array {
		$response = $this->readPage(http: $http, url: $url, accept: 'application/json');
		$decoded  = json_decode((string) $response->getBody(), true);
		if (is_array($decoded) === false) {
			throw new RuntimeException('The source did not answer ' . $url . ' with readable JSON.');
		}

		return [$decoded, $response];
	}//end readJsonPage()
}//end class
