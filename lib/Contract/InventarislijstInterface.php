<?php

/**
 * OpenCatalogi inventarislijst interface.
 *
 * The inventory list of a batch: one row per document with its assessment and
 * refusal grounds, exported as CSV, as an archival HTML document, or as PDF/A.
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

use RuntimeException;

/**
 * The inventarislijst of a batch: its rows, and their CSV, HTML and PDF/A export.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */
interface InventarislijstInterface {

	/**
	 * Generate inventarislijst rows for a batch (all documents, every category).
	 *
	 * @param string $batchId The batch object uuid.
	 *
	 * @return array<int, array<string, string>> The inventory rows.
	 *
	 * @throws RuntimeException When the batch cannot be loaded.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function buildInventarislijst(string $batchId): array;

	/**
	 * Render the inventarislijst as CSV (UTF-8 with BOM; municipal column names).
	 *
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The CSV payload.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstCsv(array $rows): string;

	/**
	 * Render the inventarislijst as a minimal, archival-oriented HTML document,
	 * the source of the PDF/A export.
	 *
	 * @param string $batchId The batch uuid (for the header).
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The HTML payload.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstHtml(string $batchId, array $rows): string;

	/**
	 * Render the inventarislijst as a PDF/A document.
	 *
	 * @param string $batchId The batch uuid (for the header).
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The PDF bytes.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstPdf(string $batchId, array $rows): string;

	/**
	 * Generate and store the inventarislijst of a batch; changed rows become a new version.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The stored list: version, generatedAt, documentCount, rows.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 *
	 * @contract-shift internal-only — Inventarislijst, in this app, is the only implementer, reached through
	 *     TransparencyWorkflowServiceInterface::getInventarislijst(); a ConductionNL code search finds no double.
	 */
	public function storeInventarislijst(string $batchId): array;
}//end interface
