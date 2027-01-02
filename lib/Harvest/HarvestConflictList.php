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

/**
 * One page of conflict rows over every OpenCatalogi source.
 *
 * HarvestConflictEntries reads the conflicts and builds the rows; this class
 * pages them, so only the rows of the asked page read their publication.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class HarvestConflictList {

	/**
	 * Constructor.
	 *
	 * @param HarvestConflictEntries $entries Reads the entries and builds the rows.
	 */
	public function __construct(
		private readonly HarvestConflictEntries $entries,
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
		$found  = $this->entries->collect();
		$limit  = max(1, $limit);
		$offset = max(0, $offset);
		$rows   = $this->entries->rowsOf(entries: array_slice($found['entries'], $offset, $limit));

		return ['results' => $rows, 'total' => count($found['entries']), 'limit' => $limit, 'offset' => $offset, 'failed' => $found['failed']];
	}//end list()
}//end class
