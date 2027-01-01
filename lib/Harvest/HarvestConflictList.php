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
	 */
	public function __construct(
		private readonly OpenRegisterReader $openRegister,
		private readonly HarvestConflictRow $row,
	) {
	}//end __construct()

	/**
	 * The conflict rows of a page, the total and the sources that failed.
	 *
	 * @param int $limit  The page size.
	 * @param int $offset The first row of the page.
	 *
	 * @return array<string, mixed> `{results, total, limit, offset, failed}`.
	 *
	 * @throws \RuntimeException When OpenRegister is missing or the sources cannot be read.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	public function list(int $limit=50, int $offset=0): array {
		$rows   = [];
		$failed = [];
		foreach ($this->openRegister->sourcesOf(application: self::APPLICATION) as $source) {
			try {
				$rows = array_merge($rows, $this->rowsOf(source: $source));
			} catch (Throwable $e) {
				$failed[] = ['sourceId' => (string) $source->getId(), 'feed' => (string) $source->getTitle(), 'error' => $e->getMessage()];
			}
		}

		$limit  = max(1, $limit);
		$offset = max(0, $offset);

		return ['results' => array_slice($rows, $offset, $limit), 'total' => count($rows), 'limit' => $limit, 'offset' => $offset, 'failed' => $failed];
	}//end list()

	/**
	 * The rows of one source's conflicts.
	 *
	 * @param object $source The source.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	private function rowsOf(object $source): array {
		$shared = ['sourceId' => (string) $source->getId(), 'feed' => $this->feedName(source: $source), 'slug' => $this->slugOf(source: $source)];
		$rows   = [];
		foreach ($this->openRegister->recordsOf(sourceId: (int) $source->getId()) as $record) {
			if (is_array($record) === true && ($record['status'] ?? null) === 'conflict') {
				$rows[] = $this->row->build(record: $record, shared: array_merge($shared, ['local' => $this->localOf(record: $record)]));
			}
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
