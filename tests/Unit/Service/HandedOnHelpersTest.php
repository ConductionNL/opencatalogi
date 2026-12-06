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
 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\HandoverStateInterface;
use OCA\OpenCatalogi\Harvest\WebsiteSitemapFetcher;
use OCA\OpenCatalogi\Middleware\HandoverMiddleware;
use OCA\OpenCatalogi\Service\Community\AtomFeedService;
use OCA\OpenCatalogi\Service\Publication\DepublicationService;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * The handover markers' answers, a catalogue's notices, a late acknowledgement, the mapped reads and a page's HTML.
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
	 * The handover middleware with an l10n that echoes its text.
	 *
	 * @return HandoverMiddleware
	 */
	private function middleware(): HandoverMiddleware {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new HandoverMiddleware(state: $this->createMock(HandoverStateInterface::class), l10n: $l10n);
	}

	/**
	 * Without dossiq the marker answers 404, and a read-only request answers 410.
	 *
	 * @return void
	 */
	public function testTheTwoMarkersAnswer404And410(): void {
		$absent = $this->middleware()->afterException(null, 'index', new RuntimeException('opencatalogi-woo-requests-without-dossiq'));
		$this->assertInstanceOf(JSONResponse::class, $absent);
		$this->assertSame(404, $absent->getStatus());
		$this->assertSame('dossiq-not-installed', $absent->getData()['error']);

		$moved = $this->middleware()->afterException(null, 'update', new RuntimeException('opencatalogi-woo-requests-read-only'));
		$this->assertSame(410, $moved->getStatus());
		$this->assertSame('handled-by-dossiq', $moved->getData()['error']);
	}

	/**
	 * Any other runtime exception is thrown on unchanged.
	 *
	 * @return void
	 */
	public function testAnotherRuntimeExceptionIsThrownOn(): void {
		$other = new RuntimeException('something else');
		try {
			$this->middleware()->afterException(null, 'index', $other);
			$this->fail('The exception was swallowed.');
		} catch (RuntimeException $thrown) {
			$this->assertSame($other, $thrown);
		}
	}

	/**
	 * An exception that is not a runtime exception is thrown on before any marker is read.
	 *
	 * @return void
	 */
	public function testANonRuntimeExceptionIsThrownOn(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->middleware()->afterException(null, 'index', new InvalidArgumentException('opencatalogi-woo-requests-read-only'));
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
		$this->assertSame(['b1' => true], $boardIds);

		$kept = self::call(
			class: AtomFeedService::class,
			method: 'noticesOn',
			args: ['boardIds' => $boardIds, 'notices' => [['id' => 'n1', 'board' => 'b1'], ['id' => 'n2', 'board' => 'b2'], 'y', ['id' => 'n3']]]
		);
		$this->assertSame([['id' => 'n1', 'board' => 'b1']], $kept);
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
		$this->assertSame('2026-12-06T10:00:00+00:00', $at->format(DateTimeInterface::ATOM));

		$depublication = self::call(
			class: DepublicationService::class,
			method: 'acknowledged',
			args: [
				'depublication' => ['withdrawals' => [['channel' => 'plooi'], ['channel' => 'koop'], ['channel' => 'koop']]],
				'acknowledgement' => ['channel' => 'koop', 'answer' => 'removed', 'at' => $at],
			]
		);
		$this->assertSame(['channel' => 'plooi'], $depublication['withdrawals'][0]);
		$this->assertSame(
			['channel' => 'koop', 'acknowledgedAt' => '2026-12-06T10:00:00+00:00', 'answer' => 'removed'],
			$depublication['withdrawals'][1]
		);
		$this->assertSame(['channel' => 'koop'], $depublication['withdrawals'][2]);
	}

	/**
	 * Without a given moment the acknowledgement is stamped now, in UTC.
	 *
	 * @return void
	 */
	public function testWithoutAMomentTheAcknowledgementIsNowInUtc(): void {
		$at = self::call(class: DepublicationService::class, method: 'momentInUtc', args: ['now' => null]);
		$this->assertSame('UTC', $at->getTimezone()->getName());
		$this->assertLessThanOrEqual(5, abs(time() - $at->getTimestamp()));
	}

	/**
	 * The mapped title and handling type replace the publication's own; without them it reads as it is.
	 *
	 * @return void
	 */
	public function testTheMappedReadsReplaceThePublicationsOwn(): void {
		$publication = ['title' => 'Own title', 'soortHandeling' => 'vaststelling', 'id' => 'p1'];
		$this->assertSame(
			$publication,
			self::call(class: SitemapDocumentMapper::class, method: 'withMappedReads', args: ['publication' => $publication, 'mapped' => []])
		);
		$this->assertSame(
			['title' => 'Officiële titel', 'soortHandeling' => 'ontvangst', 'id' => 'p1'],
			self::call(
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
		$this->assertInstanceOf(DOMDocument::class, $document);
		$this->assertSame('Page', $document->getElementsByTagName('title')->item(0)?->textContent);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The page https://example.org/b is not readable HTML.');
		self::call(class: WebsiteSitemapFetcher::class, method: 'documentOf', args: ['html' => '', 'pageUrl' => 'https://example.org/b']);
	}
}
