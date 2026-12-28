<?php

/**
 * OpenCatalogi table import messages.
 *
 * What an editor reads when a table import fails: the first failure the
 * import preview names, and an error text cut to what the record holds.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Table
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
 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.4
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Table;

/**
 * Words the failure of a table import.
 *
 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.4
 */
final class TableImportMessages {

	/**
	 * Why a preview or a commit cannot stand: its first refused row, or its error.
	 *
	 * @param mixed $preview The import preview.
	 *
	 * @return string|null The reason, or null when nothing was refused.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
	 */
	public function firstFailure(mixed $preview): ?string {
		$report = (array)($preview->getReport() ?? []);
		return (self::rowRefusal(report: $report) ?? self::stateFailure(preview: $preview, report: $report));
	}//end firstFailure()

	/**
	 * The reason the first refused row gives, or null when no row was refused.
	 *
	 * @param array<string, mixed> $report The import report.
	 *
	 * @return string|null
	 */
	private static function rowRefusal(array $report): ?string {
		$refusal = ($report['refusals'][0] ?? null);
		if (is_array($refusal) === true) {
			return 'Row '.(int)($refusal['row'] ?? 0).': '.(string)($refusal['reason'] ?? 'refused');
		}

		return null;
	}//end rowRefusal()

	/**
	 * The failure the preview's counts and state report, or null when it did not fail.
	 *
	 * @param mixed                $preview The import preview.
	 * @param array<string, mixed> $report  The import report.
	 *
	 * @return string|null
	 */
	private static function stateFailure(mixed $preview, array $report): ?string {
		if ((int)$preview->getToRefuse() > 0) {
			return 'The import refused '.(int)$preview->getToRefuse().' rows.';
		}

		if ($preview->getState() === 'failed' || (int)$preview->getFailed() > 0) {
			return (string)($report['error'] ?? 'The import failed.');
		}

		return null;
	}//end stateFailure()

	/**
	 * An exception's message as a table's last error.
	 *
	 * @param string $message The message.
	 *
	 * @return string The error, never empty, at most the property's 2000 characters.
	 *
	 * @spec openspec/changes/data-file-import-failure-alert/tasks.md#1.4
	 */
	public function errorText(string $message): string {
		$message = trim($message);
		if ($message === '') {
			$message = 'The import failed.';
		}

		return mb_substr($message, 0, 2000);
	}//end errorText()
}//end class
