<?php

/**
 * The harvest conflicts of every source, with the publication each collides with.
 *
 * @category Service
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
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One row per conflict over every OpenCatalogi source.
 *
 * The conflicts are OpenRegister's own list (its sync-records route, which lists
 * only conflicts on objects the caller may update); this class only joins them
 * with the local publication. A source whose records cannot be read is named in
 * `failed` and does not empty the rest. Nothing is stored.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class HarvestConflictList {

	/**
	 * The application the sources read are owned by.
	 */
	public const APPLICATION = 'opencatalogi';

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterReader $openRegister What OpenRegister holds.
	 * @param HarvestConflictRow $row          Builds a row.
	 * @param LoggerInterface    $logger       Where a failing source is logged.
	 */
	public function __construct(
		private readonly OpenRegisterReader $openRegister,
		private readonly HarvestConflictRow $row,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The conflict rows of a page, the total and the sources that failed.
	 *
	 * @param int $limit  The page size.
	 * @param int $offset The first row of the page.
	 *
	 * @return array<string, mixed> `{results, total, limit, offset, failed}`; `failed` names the sources (the reason goes to the log).
	 *
	 * @throws \RuntimeException When OpenRegister is missing or the sources cannot be read.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function list(int $limit=50, int $offset=0): array {
		$found  = $this->collect();
		$limit  = max(1, $limit);
		$offset = max(0, $offset);
		$rows   = $this->rowsOf(entries: array_slice($found['entries'], $offset, $limit));

		return ['results' => $rows, 'total' => count($found['entries']), 'limit' => $limit, 'offset' => $offset, 'failed' => $found['failed']];
	}//end list()

	/**
	 * Every source's conflict entries, and the sources that could not be read.
	 *
	 * @return array{entries: array<int, array{source: object, record: array<string, mixed>}>, failed: array<int, array<string, string>>} The result.
	 */
	private function collect(): array {
		$entries = [];
		$failed  = [];
		foreach ($this->openRegister->sourcesOf(application: self::APPLICATION) as $source) {
			try {
				$entries = array_merge($entries, $this->entriesOf(source: $source));
			} catch (Throwable $e) {
				$this->logger->warning('Harvest conflicts: source '.(string) $source->getId().' could not be read', ['exception' => $e]);
				$failed[] = ['sourceId' => (string) $source->getId(), 'feed' => (string) $source->getTitle()];
			}
		}

		return ['entries' => $entries, 'failed' => $failed];
	}//end collect()

	/**
	 * A source's conflict records, each with its source; no publication is read here.
	 *
	 * @param object $source The source.
	 *
	 * @return array<int, array{source: object, record: array<string, mixed>}> The entries.
	 */
	private function entriesOf(object $source): array {
		$entries = [];
		foreach ($this->openRegister->recordsOf(sourceId: (int) $source->getId()) as $record) {
			if (is_array($record) === true && ($record['status'] ?? null) === 'conflict') {
				$entries[] = ['source' => $source, 'record' => $record];
			}
		}

		return $entries;
	}//end entriesOf()

	/**
	 * The rows of a page of entries; a source's catalogue slug is read once.
	 *
	 * @param array<int, array{source: object, record: array<string, mixed>}> $entries The page.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	private function rowsOf(array $entries): array {
		$slugs = [];
		$rows  = [];
		foreach ($entries as $entry) {
			$source = $entry['source'];
			$id     = (string) $source->getId();
			if (array_key_exists($id, $slugs) === false) {
				$slugs[$id] = $this->slugOf(source: $source);
			}

			$local  = $this->localOf(record: $entry['record']);
			$shared = ['sourceId' => $id, 'feed' => $this->feedName(source: $source), 'slug' => $slugs[$id], 'local' => $local];
			$rows[] = $this->row->build(record: $entry['record'], shared: $shared);
		}

		return $rows;
	}//end rowsOf()

	/**
	 * The local publication a record collides with, or null.
	 *
	 * @param array<string, mixed> $record The sync record.
	 *
	 * @return array<string, mixed>|null The publication.
	 */
	private function localOf(array $record): ?array {
		$uuid = (string) ($record['objectUuid'] ?? '');
		if ($uuid === '') {
			return null;
		}

		return $this->openRegister->objectOf(id: $uuid);
	}//end localOf()

	/**
	 * The slug of the catalogue a source imports into, or null.
	 *
	 * @param object $source The source.
	 *
	 * @return string|null The slug.
	 */
	private function slugOf(object $source): ?string {
		$catalog = ($source->getConfig()['targetCatalog'] ?? null);
		if (is_scalar($catalog) === false || (string) $catalog === '') {
			return null;
		}

		$slug = ($this->openRegister->objectOf(id: (string) $catalog)['slug'] ?? null);

		if (is_string($slug) === false) {
			return null;
		}

		return $slug;
	}//end slugOf()

	/**
	 * The feed's name: its title, else its id.
	 *
	 * @param object $source The source.
	 *
	 * @return string The name.
	 */
	private function feedName(object $source): string {
		$title = (string) $source->getTitle();
		if ($title !== '') {
			return $title;
		}

		return (string) $source->getId();
	}//end feedName()
}//end class
