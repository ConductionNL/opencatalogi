<?php

/**
 * Consumer test for OpenRegister's published-file digest: a DCAT distribution
 * carries the SHA-256 OpenRegister recorded when the file was published.
 *
 * The file entries here are the formatFiles shape OpenRegister answers since
 * published-file-digest 2.3: `publishedDigest` beside `published`, holding
 * `sha256` (lowercase hex), `size`, `publishedAt` and `sealedBy.uuid|hash`.
 * OpenRegister pins that shape in `tests/Unit/Contract/PublishedDigestContractTest.php`;
 * this test is the reading side, so a rename on either side turns one of them red.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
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
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\DcatDistributionMapper;
use OCA\OpenCatalogi\Service\DcatMappingService;
use OCA\OpenCatalogi\Service\DcatSerializer;
use OCA\OpenCatalogi\Service\DcatVocabularyService;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\DcatDistributionMapper
 * @uses \OCA\OpenCatalogi\Service\DcatMappingService
 * @uses \OCA\OpenCatalogi\Service\DcatSerializer
 * @uses \OCA\OpenCatalogi\Service\DcatVocabularyService
 */
final class DcatDistributionChecksumTest extends TestCase {

	private const SHA256 = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

	/**
	 * A published file as OpenRegister lists it.
	 *
	 * @param mixed $publishedDigest The `publishedDigest` value.
	 *
	 * @return array<string, mixed>
	 */
	private function file(mixed $publishedDigest): array {
		return [
			'id' => 42,
			'title' => 'besluit.pdf',
			'downloadUrl' => 'https://example.test/index.php/s/abc/download',
			'mimetype' => 'application/pdf',
			'extension' => 'pdf',
			'size' => 4,
			'published' => '2026-12-05T10:00:00+00:00',
			'publishedDigest' => $publishedDigest,
		];
	}//end file()

	/**
	 * OpenRegister's `publishedDigest` block for a sealed file.
	 *
	 * @param string $sha256 The digest value.
	 *
	 * @return array<string, mixed>
	 */
	private function digest(string $sha256 = self::SHA256): array {
		return [
			'sha256' => $sha256,
			'size' => 4,
			'publishedAt' => '2026-12-05T10:00:00+00:00',
			'sealedBy' => ['uuid' => 'b1c0a7e2-3d6f-4a59-9e1b-0c2d4f6a8b10', 'hash' => str_repeat('a', 64)],
		];
	}//end digest()

	/**
	 * The recorded SHA-256 becomes the distribution's `spdx:checksum`.
	 *
	 * @return void
	 */
	public function testThePublishedDigestBecomesTheChecksum(): void {
		$node = (new DcatDistributionMapper())->map(file: $this->file(publishedDigest: $this->digest()), defaultLicense: null);

		$this->assertSame(
			expected: [
				'@type' => 'spdx:Checksum',
				'spdx:algorithm' => ['@id' => 'http://spdx.org/rdf/terms#checksumAlgorithm_sha256'],
				'spdx:checksumValue' => self::SHA256,
			],
			actual: $node['spdx:checksum']
		);
	}//end testThePublishedDigestBecomesTheChecksum()

	/**
	 * An unpublished file (OpenRegister answers `publishedDigest: null`) has no checksum.
	 *
	 * @return void
	 */
	public function testAFileWithoutADigestHasNoChecksum(): void {
		$mapper = new DcatDistributionMapper();

		$this->assertArrayNotHasKey(key: 'spdx:checksum', array: $mapper->map(file: $this->file(publishedDigest: null), defaultLicense: null));
		$file = $this->file(publishedDigest: null);
		unset($file['publishedDigest']);
		$this->assertArrayNotHasKey(key: 'spdx:checksum', array: $mapper->map(file: $file, defaultLicense: null));
	}//end testAFileWithoutADigestHasNoChecksum()

	/**
	 * Anything but 64 lowercase hex characters is left out rather than published as a checksum.
	 *
	 * @return void
	 */
	public function testAMalformedDigestIsLeftOut(): void {
		$mapper = new DcatDistributionMapper();

		foreach ([strtoupper(self::SHA256), substr(self::SHA256, offset: 0, length: 63), 'sha-256=:abc:', ''] as $value) {
			$this->assertArrayNotHasKey(
				key: 'spdx:checksum',
				array: $mapper->map(file: $this->file(publishedDigest: $this->digest(sha256: $value)), defaultLicense: null),
				message: $value
			);
		}

		$this->assertArrayNotHasKey(key: 'spdx:checksum', array: $mapper->map(file: $this->file(publishedDigest: ['sha256' => 12]), defaultLicense: null));
		$this->assertArrayNotHasKey(key: 'spdx:checksum', array: $mapper->map(file: $this->file(publishedDigest: self::SHA256), defaultLicense: null));
	}//end testAMalformedDigestIsLeftOut()

	/**
	 * The context declares the `spdx` prefix, so Turtle and RDF/XML carry the checksum as a resolvable term.
	 *
	 * @return void
	 */
	public function testTheChecksumIsSerialisedWithItsPrefix(): void {
		$context = (new DcatMappingService(vocabulary: new DcatVocabularyService()))->context();
		$this->assertSame(expected: 'http://spdx.org/rdf/terms#', actual: $context['spdx']);

		$document = [
			'@context' => $context,
			'@graph' => [(new DcatDistributionMapper())->map(file: $this->file(publishedDigest: $this->digest()), defaultLicense: null)],
		];
		$turtle = (new DcatSerializer())->toTurtle(document: $document);

		$this->assertStringContainsString(needle: '@prefix spdx: <http://spdx.org/rdf/terms#> .', haystack: $turtle);
		$this->assertStringContainsString(needle: 'spdx:checksum', haystack: $turtle);
		$this->assertStringContainsString(needle: '<http://spdx.org/rdf/terms#checksumAlgorithm_sha256>', haystack: $turtle);
		$this->assertStringContainsString(needle: '"' . self::SHA256 . '"', haystack: $turtle);
	}//end testTheChecksumIsSerialisedWithItsPrefix()
}//end class
