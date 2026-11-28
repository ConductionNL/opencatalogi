<?php

/**
 * Reads a CKAN portal's packages for OpenRegister's harvest.
 *
 * Pages `{sourceUrl}/api/3/action/package_search` with `rows` and `start`
 * until the portal's `count` is reached, and keys each package by its `id`.
 * A CKAN portal is always read whole: `since` is not used, so a run that read
 * every page is complete. A page that fails ends the run incomplete, keeping
 * the packages read so far, so OpenRegister tombstones nothing.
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
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestBatch;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use RuntimeException;

/**
 * The `opencatalogi.ckan-api` source fetcher.
 *
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */
class CkanApiFetcher extends PagedBatchFetcher {

	/**
	 * The source type this fetcher serves.
	 */
	public const TYPE = 'opencatalogi.ckan-api';

	/**
	 * The name forms list the type under.
	 */
	public const DISPLAY_NAME = 'CKAN portal (package_search)';

	/**
	 * The packages one page asks for.
	 */
	public const ROWS = 100;

	/**
	 * The source type.
	 *
	 * @return string The type.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.4
	 */
	public function getType(): string {
		return self::TYPE;
	}//end getType()

	/**
	 * The name forms show for the type.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.4
	 */
	public function getDisplayName(): string {
		return self::DISPLAY_NAME;
	}//end getDisplayName()

	/**
	 * What `sourceUrl` points at.
	 *
	 * @return string The description.
	 */
	protected function sourceUrlDescription(): string {
		return 'The base address of the CKAN portal, without /api/3.';
	}//end sourceUrlDescription()

	/**
	 * The optional Solr filter a feed narrows the packages with.
	 *
	 * @return array<string, array<string, mixed>> The JSON schema properties.
	 */
	protected function extraConfigProperties(): array {
		return [
			'filterQuery' => [
				'type' => 'string',
				'title' => 'Filter',
				'description' => 'A CKAN fq filter, such as organization:zuiddrecht.',
			],
		];
	}//end extraConfigProperties()

	/**
	 * Read every page of the portal's packages, keyed by package id.
	 *
	 * @param Source            $source The feed.
	 * @param string|null       $since  Unused: a CKAN portal is always read whole.
	 * @param HarvestHttpClient $http   The guarded client.
	 *
	 * @return HarvestBatch The packages; complete only when every page was read.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The interface hands a checkpoint a whole read has no use for.
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.4
	 */
	public function gatherItems(Source $source, ?string $since, HarvestHttpClient $http): HarvestBatch {
		$items  = [];
		$errors = [];
		try {
			$base   = $this->sourceUrl(source: $source) . '/api/3/action/package_search';
			$filter = $this->configString(source: $source, key: 'filterQuery');
			for ($page = 0, $start = 0; $page < self::MAX_PAGES; $page++, $start += self::ROWS) {
				$result   = $this->resultOf(http: $http, url: $this->pageUrl(base: $base, start: $start, filter: $filter));
				$packages = ($result['results'] ?? []);
				foreach ($packages as $package) {
					$this->collect(package: $package, items: $items, errors: $errors);
				}

				if ($packages === [] || ($start + self::ROWS) >= (int) ($result['count'] ?? 0)) {
					return new HarvestBatch(items: $items, complete: true, errors: $errors);
				}
			}

			throw new RuntimeException('The portal still had packages after ' . self::MAX_PAGES . ' pages; the run stopped there.');
		} catch (RuntimeException $e) {
			return $this->stoppedBatch(items: $items, errors: $errors, e: $e);
		}
	}//end gatherItems()

	/**
	 * The address of one page.
	 *
	 * @param string $base   The package_search action.
	 * @param int    $start  The first row.
	 * @param string $filter The fq filter, or empty.
	 *
	 * @return string The address.
	 */
	private function pageUrl(string $base, int $start, string $filter): string {
		$query = ['rows' => self::ROWS, 'start' => $start];
		if ($filter !== '') {
			$query['fq'] = $filter;
		}

		return $base . '?' . http_build_query($query);
	}//end pageUrl()

	/**
	 * The `result` of one page.
	 *
	 * @param HarvestHttpClient $http The guarded client.
	 * @param string            $url  The page.
	 *
	 * @return array<string, mixed> The result, with `count` and `results`.
	 *
	 * @throws RuntimeException When the page fails or the portal reports no success.
	 */
	private function resultOf(HarvestHttpClient $http, string $url): array {
		[$body] = $this->readJsonPage(http: $http, url: $url);
		if (($body['success'] ?? false) !== true || is_array($body['result'] ?? null) === false) {
			throw new RuntimeException('The portal did not answer ' . $url . ' with a package_search result.');
		}

		$result = $body['result'];
		if (is_array($result['results'] ?? null) === false) {
			$result['results'] = [];
		}

		return $result;
	}//end resultOf()

	/**
	 * Add one package to the items, or to the errors when it has no id.
	 *
	 * @param mixed                                                $package The package.
	 * @param array<string, array<string, mixed>>                  $items   The items so far.
	 * @param list<array{externalId: string|null, message: string}> $errors  The errors so far.
	 *
	 * @return void
	 */
	private function collect(mixed $package, array &$items, array &$errors): void {
		$packageId = null;
		if (is_array($package) === true) {
			$packageId = ($package['id'] ?? null);
		}

		if (is_string($packageId) === false || $packageId === '') {
			$errors[] = ['externalId' => null, 'message' => 'A package without an id was skipped.'];
			return;
		}

		$items[$packageId] = $package;
	}//end collect()
}//end class
