<?php

/**
 * Unit tests for AtomFeedService.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Community
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Community;

use DateTimeImmutable;
use OCA\OpenCatalogi\Service\Community\AtomFeedService;
use OCA\OpenCatalogi\Service\Community\NoticeBoardService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests how publications and notices become feed entries and an Atom document.
 */
class AtomFeedServiceTest extends TestCase {

	private NoticeBoardService&MockObject $notices;

	private AtomFeedService $service;

	/**
	 * Build the service over a notice board double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->notices = $this->createMock(NoticeBoardService::class);
		$this->service = new AtomFeedService($this->notices);
	}//end setUp()

	/**
	 * A record entry reads its metadata from `@self` when the record lacks the field itself.
	 *
	 * @return void
	 */
	public function testRecordEntryFallsBackToTheSelfBlock(): void {
		$entries = $this->service->entries(
			[['@self' => ['id' => 'abc', 'name' => 'Policy', 'updated' => '2026-01-02T03:04:05+00:00'], 'description' => 'Text']],
			[]
		);

		$this->assertSame(
			[['kind' => 'record', 'id' => 'abc', 'title' => 'Policy', 'updated' => '2026-01-02T03:04:05+00:00', 'summary' => 'Text']],
			$entries
		);
	}//end testRecordEntryFallsBackToTheSelfBlock()

	/**
	 * The record's own fields win over `@self`, and the summary wins over the description.
	 *
	 * @return void
	 */
	public function testRecordFieldsWinOverSelf(): void {
		$entries = $this->service->entries(
			[[
				'id'              => 'own',
				'title'           => 'Own title',
				'summary'         => 'Short',
				'description'     => 'Long',
				'publicationDate' => '2026-02-01',
				'@self'           => ['id' => 'self', 'name' => 'Self name'],
			]],
			[]
		);

		$this->assertSame('own', $entries[0]['id']);
		$this->assertSame('Own title', $entries[0]['title']);
		$this->assertSame('Short', $entries[0]['summary']);
		$this->assertSame('2026-02-01', $entries[0]['updated']);
	}//end testRecordFieldsWinOverSelf()

	/**
	 * Entries that are not arrays are dropped, and only current notices become entries.
	 *
	 * @return void
	 */
	public function testNonArrayEntriesAndExpiredNoticesAreDropped(): void {
		$current = ['id' => 'n1', 'title' => 'Maintenance', 'startDate' => '2026-03-01', 'body' => 'Down at night'];
		$expired = ['id' => 'n2', 'title' => 'Old'];
		$now     = new DateTimeImmutable('2026-03-02');
		$this->notices->method('isCurrent')->willReturnCallback(
			static fn (array $notice, $now = null): bool => ($notice['id'] === 'n1')
		);

		$entries = $this->service->entries(['not a record'], ['also not', $current, $expired], $now);

		$this->assertSame(
			[['kind' => 'notice', 'id' => 'n1', 'title' => 'Maintenance', 'updated' => '2026-03-01', 'summary' => 'Down at night']],
			$entries
		);
	}//end testNonArrayEntriesAndExpiredNoticesAreDropped()

	/**
	 * Without a catalogue id no notice is on the catalogue.
	 *
	 * @return void
	 */
	public function testNoticesOfCatalogueIsEmptyWithoutACatalogueId(): void {
		$this->assertSame([], $this->service->noticesOfCatalogue('', [['id' => 'b', 'catalog' => '']], [['board' => 'b']]));
	}//end testNoticesOfCatalogueIsEmptyWithoutACatalogueId()

	/**
	 * Only notices on a board of the catalogue are kept; a board without an id never matches.
	 *
	 * @return void
	 */
	public function testNoticesOfCatalogueKeepsNoticesOnItsBoards(): void {
		$boards  = [['id' => 'b1', 'catalog' => 'c1'], ['id' => 'b2', 'catalog' => 'c2'], ['catalog' => 'c1'], 'junk'];
		$notices = [['id' => 'n1', 'board' => 'b1'], ['id' => 'n2', 'board' => 'b2'], ['id' => 'n3'], 'junk'];

		$this->assertSame([['id' => 'n1', 'board' => 'b1']], $this->service->noticesOfCatalogue('c1', $boards, $notices));
	}//end testNoticesOfCatalogueKeepsNoticesOnItsBoards()

	/**
	 * The Atom document escapes markup, keeps valid dates and falls back to the feed moment otherwise.
	 *
	 * @return void
	 */
	public function testToAtomEscapesAndFallsBackOnDates(): void {
		$now = new DateTimeImmutable('2026-04-05T06:07:08+00:00');
		$xml = $this->service->toAtom(
			[
				'catalogTitle' => 'Fish & <Chips>',
				'selfUrl'      => 'https://example.org/feed?a=1&b="2"',
				'entries'      => [
					['kind' => 'record', 'id' => 'r1', 'title' => '<b>Bold</b>', 'updated' => '2026-01-02T03:04:05+00:00', 'summary' => 'A & B'],
					['kind' => 'notice', 'id' => 'n1', 'title' => 'Bad date', 'updated' => 'not a date', 'summary' => ''],
					['id' => 'n2', 'updated' => ''],
				],
			],
			$now
		);

		$this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<feed xmlns="http://www.w3.org/2005/Atom">', $xml);
		$this->assertStringContainsString('<title>Fish &amp; &lt;Chips&gt;</title>', $xml);
		$this->assertStringContainsString('<link rel="self" href="https://example.org/feed?a=1&amp;b=&quot;2&quot;"/>', $xml);
		$this->assertStringContainsString('<updated>2026-04-05T06:07:08+00:00</updated>', $xml);
		$this->assertStringContainsString('<title>&lt;b&gt;Bold&lt;/b&gt;</title>', $xml);
		$this->assertStringContainsString('<summary>A &amp; B</summary>', $xml);
		$this->assertStringContainsString('<updated>2026-01-02T03:04:05+00:00</updated>', $xml);
		$this->assertStringContainsString('<category term="notice"/>', $xml);
		// Both the unparsable date and the empty one take the feed moment.
		$this->assertSame(3, substr_count($xml, '<updated>2026-04-05T06:07:08+00:00</updated>'));
		$this->assertStringContainsString('<category term="record"/>', $xml);
		$this->assertStringEndsWith("</feed>\n", $xml);
		$this->assertNotFalse(simplexml_load_string($xml));
	}//end testToAtomEscapesAndFallsBackOnDates()
}//end class
