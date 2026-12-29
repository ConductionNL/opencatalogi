<?php

/**
 * Unit tests for the Atom feed header AtomFeedService writes.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
 */

declare(strict_types=1);

namespace Unit\Service\Community;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenCatalogi\Service\Community\AtomFeedService;
use OCA\OpenCatalogi\Service\Community\NoticeBoardService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The feed names its catalogue, its own address and the moment it was written.
 */
#[CoversClass(AtomFeedService::class)]
final class AtomFeedHeaderTest extends TestCase {

	/**
	 * The header carries the escaped title, the id and the self link, then the stamped moment, then the closing tag.
	 *
	 * @return void
	 */
	public function testTheHeaderNamesTheCatalogueTheSelfLinkAndTheMoment(): void {
		$feed = new AtomFeedService(new NoticeBoardService());
		$xml  = $feed->toAtom(
			feed: ['catalogTitle' => 'Zuid & <Co>', 'selfUrl' => 'https://example.org/feed?a=1&b=2', 'entries' => []],
			now: new DateTimeImmutable('2026-11-13T12:00:00', new DateTimeZone('UTC'))
		);

		$this->assertSame(
			expected: [
				'<?xml version="1.0" encoding="UTF-8"?>',
				'<feed xmlns="http://www.w3.org/2005/Atom">',
				'  <title>Zuid &amp; &lt;Co&gt;</title>',
				'  <id>https://example.org/feed?a=1&amp;b=2</id>',
				'  <link rel="self" href="https://example.org/feed?a=1&amp;b=2"/>',
				'  <updated>2026-11-13T12:00:00+00:00</updated>',
				'</feed>',
				'',
			],
			actual: explode(separator: "\n", string: $xml)
		);
	}//end testTheHeaderNamesTheCatalogueTheSelfLinkAndTheMoment()
}//end class
