<?php

/**
 * The CSV rendering of the retention report.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec exclude internal helper split out of RetentionService::renderReportCsv().
 */

namespace OCA\OpenCatalogi\Service;

/**
 * Renders retention report rows as CSV (UTF-8 with BOM), in the report's column order.
 */
final class RetentionReportCsv {

	/**
	 * The columns of the retention report CSV, in order.
	 *
	 * @var array<int, string>
	 */
	private const REPORT_COLUMNS = [
		'id',
		'title',
		'publicationDate',
		'retentionCategory',
		'retentionTermMonths',
		'retentionExpiresAt',
		'status',
		'actionTaken',
		'decisionBy',
		'decisionAt',
		'decisionNote',
	];

	/**
	 * Render report rows as CSV (UTF-8 with BOM).
	 *
	 * @param array<int, array<string, mixed>> $rows The report rows.
	 *
	 * @return string The CSV document.
	 *
	 * @spec exclude internal helper split out of RetentionService::renderReportCsv().
	 */
	public function render(array $rows): string {
		return (new BomCsv(columns: array_combine(self::REPORT_COLUMNS, self::REPORT_COLUMNS)))->render(rows: $rows);
	}//end render()

}//end class
