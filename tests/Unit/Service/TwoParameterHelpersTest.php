<?php

/**
 * Tests the helpers slice twenty-two of the maintainability change moved unit bodies into.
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\Disclosure\BatchRecords;
use OCA\OpenCatalogi\Service\PublicationService;
use OCA\OpenCatalogi\Service\Subject\SubjectPublications;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The listing page links, the `@self` stamp, the subject page envelope, the Woo publication record and the
 * Woo request's arrival and requester.
 */
class TwoParameterHelpersTest extends TestCase {

	/**
	 * Call a private static helper.
	 *
	 * @param string               $class  The class.
	 * @param string               $method The helper.
	 * @param array<string, mixed> $args   Its named arguments.
	 *
	 * @return mixed What it answers.
	 */
	private static function call(string $class, string $method, array $args): mixed {
		$helper = new ReflectionMethod($class, $method);
		return $helper->invokeArgs(null, $args);
	}

	/**
	 * A middle page links both ways, keeping the request parameters.
	 *
	 * @return void
	 */
	public function testMiddlePageLinksBothWays(): void {
		$links = self::call(
			class: PublicationService::class,
			method: 'pageLinks',
			args: [
				'totalPages' => 3,
				'context' => ['page' => 2, 'requestParams' => ['q' => 'x', '_page' => 2], 'baseUrl' => '/api/p'],
			]
		);

		$this->assertSame(expected: ['next' => '/api/p?q=x&_page=3', 'prev' => '/api/p?q=x&_page=1'], actual: $links);
	}

	/**
	 * The links of page $page of $totalPages, without request parameters.
	 *
	 * @param int $page       The page.
	 * @param int $totalPages The number of pages.
	 *
	 * @return array<string, string> The links.
	 */
	private static function linksOf(int $page, int $totalPages): array {
		return self::call(
			class: PublicationService::class,
			method: 'pageLinks',
			args: ['totalPages' => $totalPages, 'context' => ['page' => $page, 'requestParams' => [], 'baseUrl' => '/api/p']]
		);
	}

	/**
	 * The first page has no previous link, the last no next one; a single page has neither.
	 *
	 * @return void
	 */
	public function testEdgePagesLinkOneWayOrNone(): void {
		$this->assertSame(expected: ['next' => '/api/p?_page=2'], actual: self::linksOf(page: 1, totalPages: 2));
		$this->assertSame(expected: ['prev' => '/api/p?_page=1'], actual: self::linksOf(page: 2, totalPages: 2));
		$this->assertSame(expected: [], actual: self::linksOf(page: 1, totalPages: 1));
	}

	/**
	 * The stamp sets its keys on every `@self`, creating one where it is missing or not an array, and keeps the rest.
	 *
	 * @return void
	 */
	public function testStampSetsItsKeysOnEverySelf(): void {
		$stamped = self::call(
			class: PublicationService::class,
			method: 'withSelfStamp',
			args: [
				'results' => [
					['id' => 'a', '@self' => ['schema' => 's', 'directory' => 'peer']],
					['id' => 'b'],
					['id' => 'c', '@self' => 'broken'],
				],
				'stamp' => ['directory' => 'local', 'catalogs' => ['k']],
			]
		);

		$this->assertSame(expected: ['schema' => 's', 'directory' => 'local', 'catalogs' => ['k']], actual: $stamped[0]['@self']);
		$this->assertSame(expected: ['directory' => 'local', 'catalogs' => ['k']], actual: $stamped[1]['@self']);
		$this->assertSame(expected: ['directory' => 'local', 'catalogs' => ['k']], actual: $stamped[2]['@self']);
	}

	/**
	 * An empty stamp leaves each `@self` as it was.
	 *
	 * @return void
	 */
	public function testEmptyStampChangesNothing(): void {
		$results = [['id' => 'a', '@self' => ['schema' => 's']]];
		$stamped = self::call(class: PublicationService::class, method: 'withSelfStamp', args: ['results' => $results, 'stamp' => []]);

		$this->assertSame(expected: $results, actual: $stamped);
	}

	/**
	 * The subject page envelope reports the page, its offset and the page count.
	 *
	 * @return void
	 */
	public function testSubjectEnvelopeCountsPages(): void {
		$page = self::call(
			class: SubjectPublications::class,
			method: 'envelope',
			args: [
				'result' => ['results' => ['x' => ['id' => 'p1']], 'total' => 5],
				'paging' => ['_limit' => 2, '_page' => 3],
			]
		);

		$this->assertSame(
			expected: ['results' => [['id' => 'p1']], 'total' => 5, 'limit' => 2, 'offset' => 4, 'page' => 3, 'pages' => 3],
			actual: $page
		);
	}

	/**
	 * The publication record of a published batch: its reading room is the batch's catalogue, else its id.
	 *
	 * @return void
	 */
	public function testWooPublicationRecord(): void {
		$published = [
			'publication' => ['id' => 'pub-1', 'url' => 'https://example.org/p/pub-1', 'wooCategory' => 'c', 'attached' => 2],
			'listings' => [['id' => 'd1'], ['id' => 'd2']],
			'at' => '2026-12-06T01:02:03+00:00',
		];
		$batch = ['id' => 'batch-1', 'caseReference' => 'Z-1', 'documentSummary' => ['total' => 4]];

		$meta = (new BatchRecords())->publicationMeta(batch: $batch, published: $published);
		$this->assertSame(expected: '2026-12-06', actual: $meta['wooDecisionDate']);
		$this->assertSame(expected: 'Z-1', actual: $meta['wooRequestReference']);
		$this->assertSame(expected: 2, actual: $meta['publishedCount']);
		$this->assertSame(expected: 4, actual: $meta['documentCount']);
		$this->assertSame(expected: [], actual: $meta['embeddedTitles']);
		$this->assertSame(expected: '/index.php/apps/opencatalogi/batch-1', actual: $meta['readingRoomUrl']);

		$meta = (new BatchRecords())->publicationMeta(batch: $batch + ['readingRoomCatalog' => 'leeszaal'], published: $published);
		$this->assertSame(expected: '/index.php/apps/opencatalogi/leeszaal', actual: $meta['readingRoomUrl']);
	}

	/**
	 * The publication carries the day the request was received, and leaves the field out when that is unknown.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#scenario-publication-includes-woo-specific-metadata
	 */
	public function testWooPublicationRecordsTheRequestDate(): void {
		$published = [
			'publication' => ['id' => 'pub-1', 'url' => 'https://example.org/p/pub-1', 'wooCategory' => 'c', 'attached' => 2],
			'listings' => [['id' => 'd1']],
			'at' => '2026-12-06T01:02:03+00:00',
		];
		$batch = ['id' => 'batch-1', 'caseReference' => 'Z-1'];

		$known = (new BatchRecords())->publicationMeta(batch: $batch + ['caseReceivedDate' => '2026-10-01'], published: $published);
		$this->assertSame(expected: '2026-10-01', actual: $known['wooRequestDate']);
		$this->assertSame(expected: '2026-12-06', actual: $known['wooDecisionDate']);

		$dated = (new BatchRecords())->publicationMeta(batch: $batch + ['caseReceivedDate' => '2026-10-01T09:30:00+00:00'], published: $published);
		$this->assertSame(expected: '2026-10-01', actual: $dated['wooRequestDate']);

		$unknown = (new BatchRecords())->publicationMeta(batch: $batch, published: $published);
		$this->assertArrayNotHasKey(key: 'wooRequestDate', array: $unknown);
	}//end testWooPublicationRecordsTheRequestDate()

	/**
	 * A published batch is recorded as a reading-room catalog, apart from the regular publication catalogs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#scenario-woo-catalog-has-distinct-type
	 */
	public function testAPublishedBatchIsRecordedAsAReadingRoomCatalog(): void {
		$published = [
			'publication' => ['id' => 'pub-1', 'url' => 'https://example.org/p/pub-1', 'wooCategory' => 'c', 'attached' => 1],
			'listings' => [['id' => 'd1']],
			'at' => '2026-12-06T01:02:03+00:00',
		];

		$meta = (new BatchRecords())->publicationMeta(batch: ['id' => 'batch-1', 'caseReference' => 'Z-1'], published: $published);

		$this->assertSame(expected: 'woo_reading_room', actual: $meta['catalogType']);
		$this->assertNotSame(expected: 'publication', actual: $meta['catalogType']);
	}//end testAPublishedBatchIsRecordedAsAReadingRoomCatalog()

	/**
	 * A new batch stores the received date of its request only when it is known.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#scenario-publication-includes-woo-specific-metadata
	 */
	public function testANewBatchStoresTheReceivedDateWhenKnown(): void {
		$context = ['caseReference' => 'Z-1', 'boardId' => null, 'deckAvailable' => true, 'now' => '2026-12-27T10:00:00+00:00', 'createdBy' => 'alice'];

		$with = (new BatchRecords())->newBatch(assessmentRefs: [], batchContext: $context + ['caseReceivedDate' => '2026-10-01']);
		$this->assertSame(expected: '2026-10-01', actual: $with['caseReceivedDate']);

		$empty = (new BatchRecords())->newBatch(assessmentRefs: [], batchContext: $context + ['caseReceivedDate' => '']);
		$this->assertArrayNotHasKey(key: 'caseReceivedDate', array: $empty);

		$absent = (new BatchRecords())->newBatch(assessmentRefs: [], batchContext: $context);
		$this->assertArrayNotHasKey(key: 'caseReceivedDate', array: $absent);
	}//end testANewBatchStoresTheReceivedDateWhenKnown()
}
