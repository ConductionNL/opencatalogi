<?php

/**
 * OpenCatalogi Redaction Run.
 *
 * One document's redaction: the original file, the two OpenRegister
 * services the redaction reads the findings from and writes the redacted
 * file with, and what reading a scan before detection did.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCP\Files\File;

/**
 * One redaction of one document. Built by DocumentRedactor::redact() and
 * never handed outside it.
 *
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */
final class RedactionRun {

	/**
	 * The original document.
	 *
	 * @var File
	 */
	public File $original;

	/**
	 * OpenRegister's FileService, which writes the redacted file.
	 *
	 * @var object
	 */
	public object $files;

	/**
	 * OpenRegister's EntityRelationMapper, which holds the findings.
	 *
	 * @var object
	 */
	public object $relations;

	/**
	 * Why the document cannot be redacted before detection (a scan that
	 * cannot be read), or empty when it can.
	 *
	 * @var string
	 */
	public string $refusal = '';

	/**
	 * What OCR did before detection: ran, confidence and the word count.
	 *
	 * @var array{ran: bool, confidence: float, words: int, pages: list<int>}
	 */
	public array $ocr = ['ran' => false, 'confidence' => 0.0, 'words' => 0, 'pages' => []];

	/**
	 * The redacted file OpenRegister wrote, once it did.
	 *
	 * @var File|null
	 */
	public ?File $redacted = null;
}//end class
