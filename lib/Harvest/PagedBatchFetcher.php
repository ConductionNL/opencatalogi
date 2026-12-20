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
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Type, name, config schema, the run and page reading shared by the paged fetchers.
 *
 * A subclass declares TYPE and DISPLAY_NAME, describes its `sourceUrl`, and
 * reads its source into the run's collected items in readSource().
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
	 * The config property naming the catalogue the harvested items land in.
	 */
	private const TARGET_CATALOG = [
		'type' => 'string',
		'format' => 'uuid',
		'title' => 'Catalogue',
		'description' => 'The catalogue the harvested items land in.',
	];

	/**
	 * The term in days within which a harvested item is published, read by
	 * the obligation overview (woo-obligation-overview, REQ-WOO-002). Optional:
	 * without it the item's due date is unknown.
	 *
	 * @var array<string, mixed>
	 */
	public const PUBLISH_WITHIN_DAYS = [
		'type' => 'integer',
		'minimum' => 1,
		'title' => 'Publish within (days)',
		'description' => 'How many days after its first import a harvested item must be public. Leave empty when no term applies.',
	];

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
	 * Read the source into the run's collected items.
	 *
	 * @param HarvestRead $read The run.
	 *
	 * @return bool Whether what was read is the whole source.
	 *
	 * @throws Throwable When a page fails; what was collected is kept, never complete.
	 */
	abstract protected function readSource(HarvestRead $read): bool;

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
	 * The config a feed carries: the source's address, the catalogue its items
	 * land in and the term they are published within.
	 *
	 * @return array<string, mixed> The JSON schema.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
	 */
	public function getConfigSchema(): array {
		return [
			'type' => 'object',
			'properties' => array_merge(
				$this->sourceProperties(),
				$this->extraConfigProperties(),
				['publishWithinDays' => self::PUBLISH_WITHIN_DAYS]
			),
			'required' => ['sourceUrl', 'targetCatalog'],
		];
	}//end getConfigSchema()

	/**
	 * The config properties every paged feed has: where it reads and where it lands.
	 *
	 * @return array<string, mixed> The JSON schema properties.
	 */
	private function sourceProperties(): array {
		return [
			'sourceUrl' => [
				'type' => 'string',
				'format' => 'uri',
				'title' => 'Source URL',
				'description' => $this->sourceUrlDescription(),
			],
			'targetCatalog' => self::TARGET_CATALOG,
		];

	}//end sourceProperties()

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
	public function gatherItems(Source $source, ?string $since, HarvestHttpClient $http): HarvestBatch {
		$read = new HarvestRead(source: $source, since: $since, http: $http);

		try {
			$complete = $this->readSource(read: $read);
		} catch (Throwable $e) {
			$this->logger->warning('[' . static::class . '] ' . $e->getMessage());
			$read->collected->checkpoint = null;
			$read->collected->skip(externalId: null, message: $e->getMessage());

			return $read->collected->batch(complete: false);
		}

		return $read->collected->batch(complete: $complete);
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
}//end class
