<?php

/**
 * Tests the helpers slice twenty-six of the maintainability change handed unit bodies to.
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

use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use OCA\OpenCatalogi\Harvest\WebsiteSitemapFetcher;
use OCA\OpenCatalogi\Service\Community\AtomFeedService;
use OCA\OpenCatalogi\Service\Publication\DepublicationService;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * A catalogue's notices, a late acknowledgement, the mapped reads and a page's HTML.
 */
class HandedOnHelpersTest extends TestCase {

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
	 * Only the catalogue's boards count, a board without an id is dropped, and only notices on those boards are kept.
	 *
	 * @return void
	 */
	public function testACataloguesNoticesAreThoseOnItsBoards(): void {
		$boardIds = self::call(
			class: AtomFeedService::class,
			method: 'boardIdsOf',
			args: ['catalogId' => 'c1', 'boards' => [['id' => 'b1', 'catalog' => 'c1'], ['id' => 'b2', 'catalog' => 'c2'], ['catalog' => 'c1'], 'x']]
		);
		$this->assertSame(expected: ['b1' => true], actual: $boardIds);

		$kept = self::call(
			class: AtomFeedService::class,
			method: 'noticesOn',
			args: ['boardIds' => $boardIds, 'notices' => [['id' => 'n1', 'board' => 'b1'], ['id' => 'n2', 'board' => 'b2'], 'y', ['id' => 'n3']]]
		);
		$this->assertSame(expected: [['id' => 'n1', 'board' => 'b1']], actual: $kept);
	}

	/**
	 * A late acknowledgement stamps the first withdrawal on its channel only, with the moment in ISO 8601.
	 *
	 * @return void
	 */
	public function testALateAcknowledgementStampsTheFirstWithdrawalOnItsChannel(): void {
		$at = self::call(
			class: DepublicationService::class,
			method: 'momentInUtc',
			args: ['now' => new DateTimeImmutable('2026-12-06T10:00:00+00:00')]
		);
		$this->assertSame(expected: '2026-12-06T10:00:00+00:00', actual: $at->format(DateTimeInterface::ATOM));

		$depublication = self::call(
			class: DepublicationService::class,
			method: 'acknowledged',
			args: [
				'depublication' => ['withdrawals' => [['channel' => 'plooi'], ['channel' => 'koop'], ['channel' => 'koop']]],
				'acknowledgement' => ['channel' => 'koop', 'answer' => 'removed', 'at' => $at],
			]
		);
		$this->assertSame(expected: ['channel' => 'plooi'], actual: $depublication['withdrawals'][0]);
		$this->assertSame(
			expected: ['channel' => 'koop', 'acknowledgedAt' => '2026-12-06T10:00:00+00:00', 'answer' => 'removed'],
			actual: $depublication['withdrawals'][1]
		);
		$this->assertSame(expected: ['channel' => 'koop'], actual: $depublication['withdrawals'][2]);
	}

	/**
	 * Without a given moment the acknowledgement is stamped now, in UTC.
	 *
	 * @return void
	 */
	public function testWithoutAMomentTheAcknowledgementIsNowInUtc(): void {
		$at = self::call(class: DepublicationService::class, method: 'momentInUtc', args: ['now' => null]);
		$this->assertSame(expected: 'UTC', actual: $at->getTimezone()->getName());
		$this->assertLessThanOrEqual(expected: 5, actual: abs(num: time() - $at->getTimestamp()));
	}

	/**
	 * The mapped title and handling type replace the publication's own; without them it reads as it is.
	 *
	 * @return void
	 */
	public function testTheMappedReadsReplaceThePublicationsOwn(): void {
		$publication = ['title' => 'Own title', 'soortHandeling' => 'vaststelling', 'id' => 'p1'];
		$this->assertSame(
			expected: $publication,
			actual: self::call(class: SitemapDocumentMapper::class, method: 'withMappedReads', args: ['publication' => $publication, 'mapped' => []])
		);
		$this->assertSame(
			expected: ['title' => 'Officiële titel', 'soortHandeling' => 'ontvangst', 'id' => 'p1'],
			actual: self::call(
				class: SitemapDocumentMapper::class,
				method: 'withMappedReads',
				args: ['publication' => $publication, 'mapped' => ['officieleTitel' => 'Officiële titel', 'soortHandeling' => 'ontvangst']]
			)
		);
	}

	/**
	 * A page's HTML reads as a document; an empty body is refused with the page named.
	 *
	 * @return void
	 */
	public function testAPagesHtmlReadsAsADocumentAndAnEmptyBodyIsRefused(): void {
		$document = self::call(
			class: WebsiteSitemapFetcher::class,
			method: 'documentOf',
			args: ['html' => '<html><head><title>Page</title></head><body><p>Text</p></body></html>', 'pageUrl' => 'https://example.org/a']
		);
		$this->assertInstanceOf(expected: DOMDocument::class, actual: $document);
		$this->assertSame(expected: 'Page', actual: $document->getElementsByTagName(qualifiedName: 'title')->item(index: 0)?->textContent);

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'The page https://example.org/b is not readable HTML.');
		self::call(class: WebsiteSitemapFetcher::class, method: 'documentOf', args: ['html' => '', 'pageUrl' => 'https://example.org/b']);
	}
}
