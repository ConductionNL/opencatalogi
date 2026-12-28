<?php

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\DcatPublisherMapper;
use PHPUnit\Framework\TestCase;

/**
 * The DCAT contact point carries the exact address the publisher entered.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
 */
final class DcatPublisherMapperTest extends TestCase {

	/**
	 * The address as entered, with the mailto: scheme added, for addresses that start with letters of "mailto:".
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function addresses(): array {
		return [
			'plain address' => ['alice@example.nl', 'mailto:alice@example.nl'],
			'address that starts with a letter of mailto' => ['tom@x.nl', 'mailto:tom@x.nl'],
			'address that starts with m' => ['mia@x.nl', 'mailto:mia@x.nl'],
			'prefix is not doubled' => ['mailto:tom@example.nl', 'mailto:tom@example.nl'],
			'prefix in capitals' => ['MAILTO:tom@example.nl', 'mailto:tom@example.nl'],
		];
	}//end addresses()

	/**
	 * @dataProvider addresses
	 */
	public function testTheContactPointKeepsTheAddress(string $entered, string $expected): void {
		$point = (new DcatPublisherMapper())->contactPoint(publication: ['contactEmail' => $entered], defaults: []);

		$this->assertSame(['@type' => 'vcard:Organization', 'vcard:hasEmail' => ['@id' => $expected]], $point);
	}//end testTheContactPointKeepsTheAddress()

	public function testTheCatalogueDefaultIsUsedWhenThePublicationHasNone(): void {
		$point = (new DcatPublisherMapper())->contactPoint(publication: [], defaults: ['contactPoint' => 'info@x.nl']);

		$this->assertSame('mailto:info@x.nl', $point['vcard:hasEmail']['@id']);
	}//end testTheCatalogueDefaultIsUsedWhenThePublicationHasNone()

	public function testWithoutAnAddressThereIsNoContactPoint(): void {
		$this->assertNull((new DcatPublisherMapper())->contactPoint(publication: ['contactEmail' => ''], defaults: []));
	}//end testWithoutAnAddressThereIsNoContactPoint()
}
