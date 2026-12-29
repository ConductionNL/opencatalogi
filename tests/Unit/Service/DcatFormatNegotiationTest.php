<?php

/**
 * Tests for DcatFormatNegotiation.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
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
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-content-negotiation-across-rdf-serializations-dcat-007
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DcatFormatNegotiation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins that `?format=` wins over Accept, that an unknown explicit format is refused and that Accept falls back to JSON-LD.
 */
#[CoversClass(DcatFormatNegotiation::class)]
class DcatFormatNegotiationTest extends TestCase
{
    /**
     * `?format=` values and the format each names.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function aliasProvider(): array
    {
        return [
            'jsonld'     => ['jsonld', 'jsonld'],
            'json-ld'    => ['json-ld', 'jsonld'],
            'json'       => ['json', 'jsonld'],
            'turtle'     => ['turtle', 'turtle'],
            'ttl'        => ['ttl', 'turtle'],
            'rdfxml'     => ['rdfxml', 'rdfxml'],
            'rdf+xml'    => ['rdf+xml', 'rdfxml'],
            'rdf'        => ['rdf', 'rdfxml'],
            'xml'        => ['xml', 'rdfxml'],
            'upper case' => ['TURTLE', 'turtle'],
            'padded'     => ['  Rdf+Xml ', 'rdfxml'],
        ];
    }

    /**
     * Every alias names its canonical format, whatever its case or padding.
     *
     * @param string $param    The `?format=` value
     * @param string $expected The canonical format
     *
     * @return void
     */
    #[DataProvider('aliasProvider')]
    public function testFormatParameterNamesItsCanonicalFormat(string $param, string $expected): void
    {
        $this->assertSame(expected: $expected, actual: (new DcatFormatNegotiation())->negotiate(formatParam: $param, acceptHeader: null));
    }

    /**
     * An explicit format that is not understood is refused, even when Accept would have matched.
     *
     * @return void
     */
    public function testUnknownExplicitFormatIsRefusedDespiteAccept(): void
    {
        $this->assertNull(actual: (new DcatFormatNegotiation())->negotiate(formatParam: 'yaml', acceptHeader: 'text/turtle'));
    }

    /**
     * The parameter wins over the Accept header.
     *
     * @return void
     */
    public function testFormatParameterWinsOverAccept(): void
    {
        $this->assertSame(
            expected: 'rdfxml',
            actual: (new DcatFormatNegotiation())->negotiate(formatParam: 'xml', acceptHeader: 'text/turtle')
        );
    }

    /**
     * Accept headers and the format each one asks for.
     *
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public static function acceptProvider(): array
    {
        return [
            'no header'            => [null, 'jsonld'],
            'empty header'         => ['', 'jsonld'],
            'wildcard'             => ['*/*', 'jsonld'],
            'wildcard in a list'   => ['text/html, */*;q=0.8', 'jsonld'],
            'turtle'               => ['text/turtle', 'turtle'],
            'rdf xml'              => ['application/rdf+xml', 'rdfxml'],
            'ld json'              => ['application/ld+json', 'jsonld'],
            'json'                 => ['application/json', 'jsonld'],
            'upper case'           => ['Text/Turtle', 'turtle'],
            'first tried wins'     => ['application/json, text/turtle', 'turtle'],
            'nothing supported'    => ['text/html', null],
        ];
    }

    /**
     * Without a parameter, the Accept header decides, JSON-LD when it leaves the format open.
     *
     * @param string|null $accept   The Accept header
     * @param string|null $expected The canonical format, or null for a refusal
     *
     * @return void
     */
    #[DataProvider('acceptProvider')]
    public function testAcceptHeaderDecidesWithoutAParameter(?string $accept, ?string $expected): void
    {
        $subject = new DcatFormatNegotiation();

        $this->assertSame(expected: $expected, actual: $subject->negotiate(formatParam: null, acceptHeader: $accept));
        $this->assertSame(expected: $expected, actual: $subject->negotiate(formatParam: '', acceptHeader: $accept));
    }
}
