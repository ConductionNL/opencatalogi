<?php

/**
 * OpenRegister's ProvidedTextRequest, for the unit suite when OpenRegister is not loaded.
 *
 * Mirrors openregister lib/Files/Service/ProvidedTextRequest.php: the same
 * namespace, name and constructor.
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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Files\Service;

/**
 * A request to index text a caller already extracted, with OCR word positions.
 */
final class ProvidedTextRequest {

	/**
	 * Constructor.
	 *
	 * @param int $fileId The file the text belongs to.
	 * @param string $text The provided text.
	 * @param array<int, string>|null $entityTypes Entity types to detect; null for all.
	 * @param string $method The extraction method.
	 * @param array<mixed>|null $words OCR words with positions.
	 */
	public function __construct(
		public readonly int $fileId,
		public readonly string $text,
		public readonly ?array $entityTypes = null,
		public readonly string $method = 'ocr',
		public readonly ?array $words = null,
	) {
	}//end __construct()
}//end class
