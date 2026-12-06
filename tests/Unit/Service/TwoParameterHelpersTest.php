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
 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Disclosure\WooRequestService;
use OCA\OpenCatalogi\Service\PublicationService;
use OCA\OpenCatalogi\Service\Subject\SubjectPublications;
use OCA\OpenCatalogi\Service\WooService;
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
		$links = self::call(PublicationService::class, 'pageLinks', [
			'totalPages' => 3,
			'context' => ['page' => 2, 'requestParams' => ['q' => 'x', '_page' => 2], 'baseUrl' => '/api/p'],
		]);

		$this->assertSame(['next' => '/api/p?q=x&_page=3', 'prev' => '/api/p?q=x&_page=1'], $links);
	}

	/**
	 * The first page has no previous link, the last no next one; a single page has neither.
	 *
	 * @return void
	 */
	public function testEdgePagesLinkOneWayOrNone(): void {
		$context = ['requestParams' => [], 'baseUrl' => '/api/p'];
		$this->assertSame(['next' => '/api/p?_page=2'], self::call(PublicationService::class, 'pageLinks', ['totalPages' => 2, 'context' => $context + ['page' => 1]]));
		$this->assertSame(['prev' => '/api/p?_page=1'], self::call(PublicationService::class, 'pageLinks', ['totalPages' => 2, 'context' => $context + ['page' => 2]]));
		$this->assertSame([], self::call(PublicationService::class, 'pageLinks', ['totalPages' => 1, 'context' => $context + ['page' => 1]]));
	}

	/**
	 * The stamp sets its keys on every `@self`, creating one where it is missing or not an array, and keeps the rest.
	 *
	 * @return void
	 */
	public function testStampSetsItsKeysOnEverySelf(): void {
		$stamped = self::call(PublicationService::class, 'withSelfStamp', [
			'results' => [
				['id' => 'a', '@self' => ['schema' => 's', 'directory' => 'peer']],
				['id' => 'b'],
				['id' => 'c', '@self' => 'broken'],
			],
			'stamp' => ['directory' => 'local', 'catalogs' => ['k']],
		]);

		$this->assertSame(['schema' => 's', 'directory' => 'local', 'catalogs' => ['k']], $stamped[0]['@self']);
		$this->assertSame(['directory' => 'local', 'catalogs' => ['k']], $stamped[1]['@self']);
		$this->assertSame(['directory' => 'local', 'catalogs' => ['k']], $stamped[2]['@self']);
	}

	/**
	 * An empty stamp leaves each `@self` as it was.
	 *
	 * @return void
	 */
	public function testEmptyStampChangesNothing(): void {
		$results = [['id' => 'a', '@self' => ['schema' => 's']]];
		$this->assertSame($results, self::call(PublicationService::class, 'withSelfStamp', ['results' => $results, 'stamp' => []]));
	}

	/**
	 * The subject page envelope reports the page, its offset and the page count.
	 *
	 * @return void
	 */
	public function testSubjectEnvelopeCountsPages(): void {
		$page = self::call(SubjectPublications::class, 'envelope', [
			'result' => ['results' => ['x' => ['id' => 'p1']], 'total' => 5],
			'paging' => ['_limit' => 2, '_page' => 3],
		]);

		$this->assertSame(['results' => [['id' => 'p1']], 'total' => 5, 'limit' => 2, 'offset' => 4, 'page' => 3, 'pages' => 3], $page);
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

		$meta = self::call(WooService::class, 'wooPublicationMeta', ['batch' => $batch, 'published' => $published]);
		$this->assertSame('2026-12-06', $meta['wooDecisionDate']);
		$this->assertSame('Z-1', $meta['wooRequestReference']);
		$this->assertSame(2, $meta['publishedCount']);
		$this->assertSame(4, $meta['documentCount']);
		$this->assertSame([], $meta['embeddedTitles']);
		$this->assertSame('/index.php/apps/opencatalogi/batch-1', $meta['readingRoomUrl']);

		$meta = self::call(WooService::class, 'wooPublicationMeta', ['batch' => $batch + ['readingRoomCatalog' => 'leeszaal'], 'published' => $published]);
		$this->assertSame('/index.php/apps/opencatalogi/leeszaal', $meta['readingRoomUrl']);
	}

	/**
	 * A request arrives at the given moment, or now; the requester's fields are trimmed and default to empty.
	 *
	 * @return void
	 */
	public function testWooRequestArrivalAndRequester(): void {
		$given = new DateTimeImmutable('2026-03-04T05:06:07+01:00');
		$this->assertSame('2026-03-04T05:06:07+01:00', self::call(WooRequestService::class, 'receivedAt', ['now' => $given])->format(DATE_ATOM));

		$now = self::call(WooRequestService::class, 'receivedAt', ['now' => null]);
		$this->assertSame('UTC', $now->getTimezone()->getName());
		$this->assertLessThan(5, abs(time() - $now->getTimestamp()));

		$this->assertSame(
			['requesterName' => 'Sanne', 'requesterEmail' => '', 'requesterPhone' => '06', 'requesterAddress' => ''],
			self::call(WooRequestService::class, 'requester', ['input' => ['requesterName' => ' Sanne ', 'requesterPhone' => '06 ', 'other' => 'x']])
		);
	}
}
