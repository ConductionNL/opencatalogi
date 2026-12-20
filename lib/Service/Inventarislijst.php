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
	 * @param Closure      $batch           Loads a batch by its uuid.
	 * @param Closure      $assessments     Loads the assessments of a loaded batch.
	 * @param Closure|null $bestuursorgaan  Names the bestuursorgaan the list is issued by (header).
	 * @param Closure|null $store           Stores a generated list on its batch: (batchId, payload) => stored payload.
	 */
	public function __construct(
		private readonly Closure $batch,
		private readonly Closure $assessments,
		private readonly ?Closure $bestuursorgaan = null,
		private readonly ?Closure $store = null,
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
			$rows[] = self::rowOf(assessment: $assessment, sequenceNumber: $sequenceNumber);
			$sequenceNumber++;
		}

		return $rows;
	}//end buildInventarislijst()

	/**
	 * One row of the list: the number, the document, the date, the assessment and its grounds.
	 *
	 * @param array<string, mixed> $assessment     The assessment.
	 * @param int                  $sequenceNumber Its number in the list.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	private static function rowOf(array $assessment, int $sequenceNumber): array {
		$assessmentValue = (string)($assessment['assessment'] ?? 'te_beoordelen');
		$grounds = ($assessment['weigeringsgronden'] ?? []);
		if (is_array($grounds) === false) {
			$grounds = [];
		}

		return [
			'volgnummer' => (string)$sequenceNumber,
			'document' => (string)($assessment['fileName'] ?? ($assessment['documentReference'] ?? '')),
			'datum' => substr((string)($assessment['assessedAt'] ?? ''), 0, 10),
			'beoordeling' => (WooService::ASSESSMENTS[$assessmentValue] ?? $assessmentValue),
			'weigeringsgronden' => implode('; ', array_map('strval', $grounds)),
		];
	}//end rowOf()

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
		$header = $this->header(batchId: $batchId);

		return '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8">'
			. '<title>Inventarislijst ' . htmlspecialchars(self::titleReference(header: $header, batchId: $batchId)) . '</title></head><body>'
			. '<h1>Inventarislijst WOO-verzoek</h1>'
			. self::headerParagraphs(header: $header)
			. '<p class="batch">Batch: ' . htmlspecialchars($batchId) . '</p>'
			. '<table border="1"><thead><tr>'
			. '<th>Nr.</th><th>Document</th><th>Datum</th><th>Beoordeling</th><th>Weigeringsgrond(en)</th>'
			. '</tr></thead><tbody>' . self::tableBody(rows: $rows) . '</tbody></table>'
			. self::footer(count: count($rows))
			. '</body></html>';

	}//end renderInventarislijstHtml()

	/**
	 * What names the list: the request's reference, else the batch id.
	 *
	 * @param array<string, string> $header  The list header.
	 * @param string                $batchId The batch id.
	 *
	 * @return string The reference.
	 */
	private static function titleReference(array $header, string $batchId): string {
		if ($header['request'] === '') {
			return $batchId;
		}

		return $header['request'];
	}//end titleReference()

	/**
	 * The table rows of the list, every cell escaped.
	 *
	 * @param array<int, array<string, string>> $rows The inventory rows.
	 *
	 * @return string The row markup.
	 */
	private static function tableBody(array $rows): string {
		$body = '';
		foreach ($rows as $row) {
			$body .= '<tr>';
			foreach (['volgnummer', 'document', 'datum', 'beoordeling', 'weigeringsgronden'] as $column) {
				$body .= '<td>' . htmlspecialchars((string)($row[$column] ?? '')) . '</td>';
			}

			$body .= '</tr>';
		}

		return $body;

	}//end tableBody()

	/**
	 * The bestuursorgaan and WOO-request paragraphs, each left out when empty.
	 *
	 * @param array{organ: string, request: string} $header The header facts.
	 *
	 * @return string The paragraph markup.
	 */
	private static function headerParagraphs(array $header): string {
		$out = '';
		if ($header['organ'] !== '') {
			$out .= '<p class="bestuursorgaan">Bestuursorgaan: ' . htmlspecialchars($header['organ']) . '</p>';
		}

		if ($header['request'] !== '') {
			$out .= '<p class="woo-request">WOO-verzoek: ' . htmlspecialchars($header['request']) . '</p>';
		}

		return $out;

	}//end headerParagraphs()

	/**
	 * The footer line with the generation date and the document count.
	 *
	 * @param int $count The number of rows.
	 *
	 * @return string The footer markup.
	 */
	private static function footer(int $count): string {
		$generatedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
		return '<footer><p>Gegenereerd op ' . $generatedAt . ', ' . $count . ' documenten</p></footer>';

	}//end footer()

	/**
	 * The header facts of a batch's list: the bestuursorgaan and the WOO request reference.
	 *
	 * A batch that cannot be loaded, or an organ that cannot be named, leaves that fact
	 * out rather than failing the export.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array{organ: string, request: string} The header facts.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	private function header(string $batchId): array {
		$request = '';
		try {
			$batch = ($this->batch)($batchId);
			$request = trim((string)($batch['caseReference'] ?? ''));
		} catch (\Throwable $e) {
			$request = '';
		}

		return ['organ' => $this->organ(), 'request' => $request];
	}//end header()

	/**
	 * The administrative body the list is issued by; '' when unknown or unreadable.
	 *
	 * @return string The body's name.
	 */
	private function organ(): string {
		if ($this->bestuursorgaan === null) {
			return '';
		}

		try {
			return trim((string)($this->bestuursorgaan)());
		} catch (\Throwable $e) {
			return '';
		}
	}//end organ()

	/**
	 * Generate and store the inventarislijst of a batch.
	 *
	 * The list is stored on its batch (`inventoryList`); a list whose rows differ from
	 * the stored one becomes a new version, so the earlier one stays in the batch's
	 * version history (OpenRegister audit trail). Regenerating unchanged rows keeps
	 * the current version.
	 *
	 * @param string $batchId The batch uuid.
	 *
	 * @return array<string, mixed> The stored list: version, generatedAt, documentCount, rows.
	 *
	 * @throws RuntimeException When the batch cannot be loaded or no store is wired.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 */
	public function storeInventarislijst(string $batchId): array {
		if ($this->store === null) {
			throw new RuntimeException('Inventarislijst store unavailable');
		}

		$rows = $this->buildInventarislijst(batchId: $batchId);

		return ($this->store)($batchId, [
			'generatedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
			'documentCount' => count($rows),
			'rows' => $rows,
		]);
	}//end storeInventarislijst()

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
