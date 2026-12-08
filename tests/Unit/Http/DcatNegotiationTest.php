<?php

/**
 * Unit tests for DcatNegotiation::preferred(): the Accept header picks HTML,
 * Turtle, RDF/XML or nothing, by quality.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Http;

use OCA\OpenCatalogi\Http\DcatNegotiation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for DcatNegotiation.
 */
#[CoversClass(DcatNegotiation::class)]
final class DcatNegotiationTest extends TestCase {

	/**
	 * Accept headers and the representation they ask for.
	 *
	 * @return array<string, array{0: ?string, 1: ?string}>
	 */
	public static function acceptHeaders(): array {
		return [
			'a browser' => ['text/html,application/xhtml+xml;q=0.9,*/*;q=0.8', 'html'],
			'xhtml only' => ['application/xhtml+xml', 'html'],
			'turtle' => ['text/turtle', 'turtle'],
			'rdf/xml outranks html by quality' => ['text/html;q=0.5, application/rdf+xml;Q=0.9', 'rdfxml'],
			'html outranks turtle by quality' => ['text/turtle;q=0.2;charset=utf-8, text/html', 'html'],
			'a zero quality is never picked' => ['text/turtle;q=0', null],
			'an unknown type' => ['application/json', null],
			'no header' => [null, null],
		];
	}

	#[DataProvider('acceptHeaders')]
	public function testTheAcceptHeaderPicksTheRepresentation(?string $accept, ?string $kind): void {
		$this->assertSame($kind, DcatNegotiation::preferred(accept: $accept));
	}
}//end class
