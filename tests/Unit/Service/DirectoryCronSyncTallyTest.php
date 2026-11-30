<?php

/**
 * Tests that the scheduled directory sync counts a directory that stored nothing as failed.
 *
 * A directory whose every listing failed to store used to count as synced, so a
 * run that stored nothing read as "Synced 1 of 1, 0 failed".
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/retrofit-2026-05-26-directory-federation/spec.md#REQ-DIR-005
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DirectoryService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class DirectoryCronSyncTallyTest extends TestCase {
	private const PEER = 'https://peer.example.org/api/directory';

	/**
	 * Tally the given directory sync outcomes from empty cron results.
	 *
	 * @param array $syncResults The outcome of each directory sync.
	 *
	 * @return array The tallied cron results.
	 */
	private function tally(array $syncResults): array {
		$ref     = new ReflectionClass(DirectoryService::class);
		$service = $ref->newInstanceWithoutConstructor();
		$method  = $ref->getMethod('tallyDirectorySyncs');

		return $method->invoke(
			$service,
			['total_directories' => count($syncResults), 'synced_directories' => 0, 'failed_directories' => 0, 'errors' => []],
			$syncResults
		);
	}

	/**
	 * A successful directory sync with the given listing counts.
	 *
	 * @param int $processed The listings processed.
	 * @param int $failed The listings that failed.
	 * @param array $errors The listing errors.
	 *
	 * @return array
	 */
	private function synced(int $processed, int $failed, array $errors = []): array {
		return [
			'success' => true,
			'directory' => self::PEER,
			'result' => ['total_processed' => $processed, 'listings_failed' => $failed, 'errors' => $errors],
		];
	}

	/**
	 * A directory whose every listing failed counts as failed, with the listing errors.
	 *
	 * @return void
	 */
	public function testADirectoryWhoseEveryListingFailedCountsAsFailed(): void {
		$results = $this->tally(syncResults: [$this->synced(processed: 2, failed: 2, errors: ['Listing a: denied', 'Listing b: denied'])]);

		$this->assertSame(expected: 0, actual: $results['synced_directories']);
		$this->assertSame(expected: 1, actual: $results['failed_directories']);
		$this->assertSame(
			expected: [['directory' => self::PEER, 'error' => 'All 2 listings failed to store: Listing a: denied; Listing b: denied']],
			actual: $results['errors']
		);
	}

	/**
	 * A directory with at least one listing stored stays synced.
	 *
	 * @return void
	 */
	public function testADirectoryWithOneListingStoredStaysSynced(): void {
		$results = $this->tally(syncResults: [$this->synced(processed: 2, failed: 1, errors: ['Listing a: denied'])]);

		$this->assertSame(expected: 1, actual: $results['synced_directories']);
		$this->assertSame(expected: 0, actual: $results['failed_directories']);
		$this->assertSame(expected: [], actual: $results['errors']);
	}

	/**
	 * A directory without listings, or a result without counts, stays synced.
	 *
	 * @return void
	 */
	public function testADirectoryWithoutListingsStaysSynced(): void {
		$results = $this->tally(syncResults: [$this->synced(processed: 0, failed: 0), ['success' => true, 'directory' => self::PEER, 'result' => []]]);

		$this->assertSame(expected: 2, actual: $results['synced_directories']);
		$this->assertSame(expected: 0, actual: $results['failed_directories']);
	}

	/**
	 * A directory that failed with listings but no error text still names the count.
	 *
	 * @return void
	 */
	public function testAllFailedWithoutErrorTextNamesTheCount(): void {
		$results = $this->tally(syncResults: [$this->synced(processed: 3, failed: 3)]);

		$this->assertSame(expected: 'All 3 listings failed to store', actual: $results['errors'][0]['error']);
	}

	/**
	 * A thrown directory sync still counts as failed with its own error.
	 *
	 * @return void
	 */
	public function testAThrownSyncStillCountsAsFailed(): void {
		$results = $this->tally(syncResults: [['success' => false, 'directory' => self::PEER, 'error' => 'timeout']]);

		$this->assertSame(expected: 1, actual: $results['failed_directories']);
		$this->assertSame(expected: [['directory' => self::PEER, 'error' => 'timeout']], actual: $results['errors']);
	}
}//end class
