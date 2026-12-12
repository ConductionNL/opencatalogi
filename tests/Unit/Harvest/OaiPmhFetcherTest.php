<?php

/**
 * Tests for the OAI-PMH repository fetcher.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Harvest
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
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.3
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\OaiPmhFetcher;
use OCA\OpenRegister\Db\Source;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__.'/RecordedSourceHttp.php';

/**
 * The fetcher follows resumption tokens, passes from, and reports deleted records.
 */
class OaiPmhFetcherTest extends TestCase {

	/**
	 * The repository.
	 */
	private const BASE = 'https://repo.example.nl/oai';

	/**
	 * Skip where OpenRegister's harvest classes are not next to the app.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(HarvestHttpClient::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s harvest classes are not next to the app.');
		}

	}//end setUp()

	/**
	 * A request to the repository.
	 *
	 * @param array<string, string> $query The query.
	 *
	 * @return string
	 */
	private static function url(array $query): string {
		return self::BASE.'?'.http_build_query($query);

	}//end url()

	/**
	 * The recorded repository: three pages from the first request.
	 *
	 * @param array<string, string> $first The first request's query.
	 *
	 * @return RecordedSourceHttp
	 */
	private static function repository(array $first=['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']): RecordedSourceHttp {
		return new RecordedSourceHttp(
			pages: [
				self::url(query: $first) => [200, [], 'oai-pmh-page-1.xml'],
				self::url(query: ['verb' => 'ListRecords', 'resumptionToken' => 'page-2']) => [200, [], 'oai-pmh-page-2.xml'],
				self::url(query: ['verb' => 'ListRecords', 'resumptionToken' => 'page-3']) => [200, [], 'oai-pmh-page-3.xml'],
			]
		);

	}//end repository()

	/**
	 * A feed on the repository.
	 *
	 * @param array<string, mixed> $config Extra config.
	 *
	 * @return Source
	 */
	private static function source(array $config=[]): Source {
		$source = new Source();
		$source->setConfig(array_merge(['sourceUrl' => self::BASE, 'targetCatalog' => 'c0ffee00-0000-4000-8000-000000000001'], $config));
		return $source;

	}//end source()

	/**
	 * The fetcher under test.
	 *
	 * @return OaiPmhFetcher
	 */
	private function fetcher(): OaiPmhFetcher {
		return new OaiPmhFetcher(logger: $this->createMock(originalClassName: LoggerInterface::class));

	}//end fetcher()

	/**
	 * The type, name and config forms list.
	 *
	 * @return void
	 */
	public function testTheTypeNameAndConfigAreListed(): void {
		$schema = $this->fetcher()->getConfigSchema();

		$this->assertSame(expected: 'opencatalogi.oai-pmh', actual: $this->fetcher()->getType());
		$this->assertSame(expected: 'OAI-PMH repository', actual: $this->fetcher()->getDisplayName());
		$this->assertSame(expected: ['sourceUrl', 'targetCatalog'], actual: $schema['required']);
		$this->assertSame(
			expected: ['sourceUrl', 'targetCatalog', 'metadataPrefix', 'set', 'publishWithinDays'],
			actual: array_keys($schema['properties'])
		);

	}//end testTheTypeNameAndConfigAreListed()

	/**
	 * All three pages are read, records keyed by OAI identifier, and the full read is complete.
	 *
	 * @return void
	 */
	public function testResumptionTokensAreFollowedToTheEnd(): void {
		$repository = self::repository();

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $repository->client(test: $this));

		$this->assertCount(expectedCount: 3, haystack: $repository->asked);
		$this->assertSame(
			expected: ['oai:repo.example.nl:1', 'oai:repo.example.nl:2', 'oai:repo.example.nl:4', 'oai:repo.example.nl:5'],
			actual: array_keys($batch->items)
		);
		$this->assertTrue(condition: $batch->complete);
		$this->assertSame(expected: '2026-11-28', actual: $batch->checkpoint);
		$this->assertSame(
			expected: [
				'identifier' => 'oai:repo.example.nl:1',
				'datestamp' => '2026-11-01',
				'setSpec' => ['raadsbesluiten'],
				'metadataPrefix' => 'oai_dc',
				'metadata' => ['title' => ['Besluit over de begroting'], 'subject' => ['financien', 'begroting']],
			],
			actual: $batch->items['oai:repo.example.nl:1']
		);

	}//end testResumptionTokensAreFollowedToTheEnd()

	/**
	 * A record with status deleted is an error naming it, not an item.
	 *
	 * @return void
	 */
	public function testADeletedRecordIsAnError(): void {
		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: self::repository()->client(test: $this));

		$this->assertArrayNotHasKey(key: 'oai:repo.example.nl:3', array: $batch->items);
		$this->assertSame(expected: [['externalId' => 'oai:repo.example.nl:3', 'message' => 'deleted at the source']], actual: $batch->errors);

	}//end testADeletedRecordIsAnError()

	/**
	 * The checkpoint is passed as from, with the feed's format and set, and such a run is not complete.
	 *
	 * @return void
	 */
	public function testFromComesFromSinceWithTheFeedsFormatAndSet(): void {
		$first      = ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_ead', 'from' => '2026-11-20', 'set' => 'raadsbesluiten'];
		$repository = self::repository(first: $first);

		$batch = $this->fetcher()->gatherItems(
			source: self::source(config: ['metadataPrefix' => 'oai_ead', 'set' => 'raadsbesluiten']),
			since: '2026-11-20',
			http: $repository->client(test: $this)
		);

		$this->assertSame(expected: self::url(query: $first), actual: $repository->asked[0]);
		$this->assertCount(expectedCount: 4, haystack: $batch->items);
		$this->assertFalse(condition: $batch->complete);

	}//end testFromComesFromSinceWithTheFeedsFormatAndSet()

	/**
	 * No records matching is an empty, complete read; another OAI error stops the run incomplete.
	 *
	 * @return void
	 */
	public function testNoRecordsIsEmptyAndAnOaiErrorIsAFailedPage(): void {
		$first = self::url(query: ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']);
		$empty = new RecordedSourceHttp(pages: [$first => [200, [], 'oai-pmh-no-records.xml']]);

		$none = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $empty->client(test: $this));
		$this->assertTrue(condition: $none->complete);
		$this->assertSame(expected: [], actual: $none->items);

		$expired = new RecordedSourceHttp(
			pages: [
				$first => [200, [], 'oai-pmh-page-1.xml'],
				self::url(query: ['verb' => 'ListRecords', 'resumptionToken' => 'page-2']) => [200, [], 'oai-pmh-bad-token.xml'],
			]
		);
		$stopped = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $expired->client(test: $this));
		$this->assertFalse(condition: $stopped->complete);
		$this->assertCount(expectedCount: 2, haystack: $stopped->items);
		$this->assertStringContainsString(needle: 'The resumption token has expired.', haystack: $stopped->errors[0]['message']);

	}//end testNoRecordsIsEmptyAndAnOaiErrorIsAFailedPage()

	/**
	 * A body that is not XML, or that declares a document type, is a failed page.
	 *
	 * @return void
	 */
	public function testAnUnreadableOrDoctypeDocumentIsAFailedPage(): void {
		$first   = self::url(query: ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']);
		$doctype = '<?xml version="1.0"?><!DOCTYPE OAI-PMH [<!ENTITY x "y">]><OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/"/>';
		foreach (['not xml', $doctype] as $body) {
			$recorded = new RecordedSourceHttp(pages: [$first => [200, [], $body]]);

			$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

			$this->assertFalse(condition: $batch->complete);
			$this->assertStringContainsString(needle: 'readable OAI-PMH document', haystack: $batch->errors[0]['message']);
		}

	}//end testAnUnreadableOrDoctypeDocumentIsAFailedPage()

	/**
	 * A record without an identifier is skipped, one without metadata keeps an
	 * empty map, and a page without a readable response date leaves no checkpoint.
	 *
	 * @return void
	 */
	public function testARecordWithoutIdentifierIsSkippedAndOneWithoutMetadataIsKept(): void {
		$first = self::url(query: ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']);
		$page  = '<?xml version="1.0"?><OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/"><responseDate>gisteren</responseDate><ListRecords>'
			.'<record><header><identifier> </identifier></header></record>'
			.'<record><header><identifier>oai:repo.example.nl:9</identifier><datestamp>2026-11-09</datestamp></header></record>'
			.'</ListRecords></OAI-PMH>';
		$recorded = new RecordedSourceHttp(pages: [$first => [200, [], $page]]);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

		$this->assertSame(expected: ['oai:repo.example.nl:9'], actual: array_keys($batch->items));
		$this->assertSame(expected: [], actual: $batch->items['oai:repo.example.nl:9']['metadata']);
		$this->assertSame(expected: [['externalId' => null, 'message' => 'A record without an identifier was skipped.']], actual: $batch->errors);
		$this->assertNull(actual: $batch->checkpoint);

	}//end testARecordWithoutIdentifierIsSkippedAndOneWithoutMetadataIsKept()

	/**
	 * A repository whose resumption tokens never end stops the run after the page limit.
	 *
	 * @return void
	 */
	public function testARepositoryThatNeverStopsPagingIsAFailedRun(): void {
		$page = '<?xml version="1.0"?><OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/"><responseDate>2026-11-28T03:15:00Z</responseDate>'
			.'<ListRecords><record><header><identifier>oai:repo.example.nl:1</identifier></header></record><resumptionToken>again</resumptionToken></ListRecords></OAI-PMH>';
		$recorded = new RecordedSourceHttp(
			pages: [
				self::url(query: ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']) => [200, [], $page],
				self::url(query: ['verb' => 'ListRecords', 'resumptionToken' => 'again']) => [200, [], $page],
			]
		);

		$batch = $this->fetcher()->gatherItems(source: self::source(), since: null, http: $recorded->client(test: $this));

		$this->assertFalse(condition: $batch->complete);
		$this->assertCount(expectedCount: OaiPmhFetcher::MAX_PAGES, haystack: $recorded->asked);
		$this->assertStringContainsString(needle: 'still had resumption tokens after 1000 pages', haystack: $batch->errors[0]['message']);

	}//end testARepositoryThatNeverStopsPagingIsAFailedRun()
}//end class
