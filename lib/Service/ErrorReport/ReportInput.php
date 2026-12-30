<?php

/**
 * What a visitor's error report must carry to be taken: its text, an optional e-mail address.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\ErrorReport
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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\ErrorReport;

/**
 * Checks the posted text and contact of an error report, and adds the contact to a report.
 */
final class ReportInput {
	/**
	 * The longest message taken, in characters.
	 */
	public const MAX_MESSAGE = 2000;

	/**
	 * The report with the contact written on it when the request carried one.
	 *
	 * @param array<string, mixed> $report  The report.
	 * @param mixed                $contact The contact the request carried.
	 *
	 * @return array<string, mixed> The report.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	public function withContact(array $report, mixed $contact): array {
		if (in_array($contact, [null, ''], true) === false) {
			$report['contact'] = trim((string) $contact);
		}

		return $report;
	}//end withContact()

	/**
	 * Why a posted report is refused, or null when it is taken.
	 *
	 * @param mixed $message The report text.
	 * @param mixed $contact The optional e-mail address.
	 *
	 * @return string|null The error code.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	public function refusal(mixed $message, mixed $contact): ?string {
		return $this->messageRefusal(message: $message) ?? $this->contactRefusal(contact: $contact);
	}//end refusal()

	/**
	 * Why the report text is refused, or null when it is taken.
	 *
	 * @param mixed $message The report text.
	 *
	 * @return string|null The error code.
	 */
	private function messageRefusal(mixed $message): ?string {
		if (is_string($message) === false || trim($message) === '') {
			return 'message-required';
		}

		if (mb_strlen(trim($message)) > self::MAX_MESSAGE) {
			return 'message-too-long';
		}

		return null;
	}//end messageRefusal()

	/**
	 * Why the optional e-mail address is refused, or null when it is absent or valid.
	 *
	 * @param mixed $contact The optional e-mail address.
	 *
	 * @return string|null The error code.
	 */
	private function contactRefusal(mixed $contact): ?string {
		if (in_array($contact, [null, ''], true) === true) {
			return null;
		}

		if (is_string($contact) === false || filter_var(trim($contact), FILTER_VALIDATE_EMAIL) === false) {
			return 'invalid-contact';
		}

		return null;
	}//end contactRefusal()
}//end class
