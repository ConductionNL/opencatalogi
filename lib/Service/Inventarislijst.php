<?php

/**
 * OpenCatalogi inventarislijst.
 *
 * The inventory list of a batch: one row per document with its assessment and
 * refusal grounds, exported as CSV, as an archival HTML document, or as PDF/A.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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

namespace OCA\OpenCatalogi\Service;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use OCA\OpenCatalogi\Contract\InventarislijstInterface;
use RuntimeException;

/**
 * Builds and renders the inventarislijst of a batch.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
 */
class Inventarislijst implements InventarislijstInterface {

	/**
	 * Constructor.
	 *
	 * @param Closure $batch Loads a batch by its uuid.
	 * @param Closure $assessments Loads the assessments of a loaded batch.
	 */
	public function __construct(
		private readonly Closure $batch,
		private readonly Closure $assessments,
	) {
	}//end __construct()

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
	public function buildInventarislijst(string $batchId): array {
		$batch = ($this->batch)($batchId);
		$assessments = ($this->assessments)($batch);
		$rows = [];
		$sequenceNumber = 1;
		foreach ($assessments as $assessment) {
			$assessmentValue = (string)($assessment['assessment'] ?? 'te_beoordelen');
			$grounds = ($assessment['weigeringsgronden'] ?? []);
			if (is_array($grounds) === false) {
				$grounds = [];
			}

			$rows[] = [
				'volgnummer' => (string)$sequenceNumber,
				'document' => (string)($assessment['fileName'] ?? ($assessment['documentReference'] ?? '')),
				'datum' => substr((string)($assessment['assessedAt'] ?? ''), 0, 10),
				'beoordeling' => (WooService::ASSESSMENTS[$assessmentValue] ?? $assessmentValue),
				'weigeringsgronden' => implode('; ', array_map('strval', $grounds)),
			];
			$sequenceNumber++;
		}

		return $rows;
	}//end buildInventarislijst()

	/**
	 * Render the inventarislijst as CSV (UTF-8 with BOM; municipal column names).
	 *
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The CSV payload.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function renderInventarislijstCsv(array $rows): string {
		$columns = [
			'volgnummer' => 'Volgnummer',
			'document' => 'Document',
			'datum' => 'Datum',
			'beoordeling' => 'Beoordeling',
			'weigeringsgronden' => 'Weigeringsgronden',
		];
		return (new BomCsv(columns: $columns))->render(rows: $rows);
	}//end renderInventarislijstCsv()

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
	public function renderInventarislijstHtml(string $batchId, array $rows): string {
		$generatedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
		$count = count($rows);

		$body = '';
		foreach ($rows as $row) {
			$body .= '<tr>'
				. '<td>' . htmlspecialchars((string)($row['volgnummer'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['document'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['datum'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['beoordeling'] ?? '')) . '</td>'
				. '<td>' . htmlspecialchars((string)($row['weigeringsgronden'] ?? '')) . '</td>'
				. '</tr>';
		}

		return '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8">'
			. '<title>Inventarislijst ' . htmlspecialchars($batchId) . '</title></head><body>'
			. '<h1>Inventarislijst WOO-verzoek</h1>'
			. '<p>Batch: ' . htmlspecialchars($batchId) . '</p>'
			. '<table border="1"><thead><tr>'
			. '<th>Nr.</th><th>Document</th><th>Datum</th><th>Beoordeling</th><th>Weigeringsgrond(en)</th>'
			. '</tr></thead><tbody>' . $body . '</tbody></table>'
			. '<footer><p>Gegenereerd op ' . $generatedAt . ' — ' . $count . ' documenten</p></footer>'
			. '</body></html>';

	}//end renderInventarislijstHtml()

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
	public function renderInventarislijstPdf(string $batchId, array $rows): string {
		$mpdf = new Mpdf(config: ['tempDir' => sys_get_temp_dir() . '/mpdf']);
		$mpdf->PDFA = true;
		$mpdf->PDFAauto = true;
		$mpdf->WriteHTML(html: $this->renderInventarislijstHtml(batchId: $batchId, rows: $rows));

		return $mpdf->Output(name: '', dest: Destination::STRING_RETURN);

	}//end renderInventarislijstPdf()
}//end class
