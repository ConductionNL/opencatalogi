<?php

/**
 * OpenCatalogi sitemap values.
 *
 * The value shapes a DiWoo sitemap document reads: a non-empty string, the
 * first of several, a UTC date-time, and an OpenRegister row as an array.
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
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Reads stored values into the shapes the sitemap document writes.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
final class SitemapValues {

	/**
	 * Return the value as a string, or null when it is not a non-empty string.
	 *
	 * @param mixed $value The candidate value.
	 *
	 * @return string|null The string, or null.
	 *
	 * @spec exclude Type-narrowing plumbing.
	 */
	public function stringOrNull(mixed $value): ?string {
		if (is_string($value) === true && trim($value) !== '') {
			return $value;
		}

		return null;
	}//end stringOrNull()

	/**
	 * The first non-empty string among the values, or null.
	 *
	 * @param array<mixed> $values The candidate values.
	 *
	 * @return string|null The string, or null.
	 *
	 * @spec exclude Type-narrowing plumbing.
	 */
	public function firstString(array $values): ?string {
		foreach ($values as $value) {
			$text = $this->stringOrNull(value: $value);
			if ($text !== null) {
				return $text;
			}
		}

		return null;
	}//end firstString()

	/**
	 * A date or time as an xs:dateTime in UTC; a value without a zone is read as UTC.
	 *
	 * A value that does not parse gives the epoch, as strtotime() did before.
	 *
	 * @param mixed $value The stored date or time.
	 *
	 * @return string The moment in DATE_ATOM form, such as 2024-02-02T08:00:00+00:00.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	public function utcDateTime(mixed $value): string {
		$utc = new DateTimeZone('UTC');
		if (is_string($value) === false) {
			$value = '@0';
		}

		try {
			$moment = new DateTimeImmutable($value, $utc);
		} catch (Exception $e) {
			$moment = new DateTimeImmutable('@0', $utc);
		}

		return $moment->setTimezone($utc)->format(DATE_ATOM);
	}//end utcDateTime()

	/**
	 * An OpenRegister result row as an array.
	 *
	 * @param mixed $row The row, an object or an array.
	 *
	 * @return array<string, mixed> The row's properties; empty when it is neither.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function rowArray(mixed $row): array {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			$row = $row->jsonSerialize();
		}

		if (is_array($row) === false) {
			return [];
		}

		return $row;
	}//end rowArray()

	/**
	 * When the document last changed: the latest of the file's modified time,
	 * the file's published time and the publication's last update, so a change
	 * to the publication's metadata alone moves every document's `lastmod`
	 * (REQ-WSD-001). With none of the three, now.
	 *
	 * @param array $publication The publication.
	 * @param array $file The file.
	 *
	 * @return string The moment in DATE_ATOM form, UTC.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md#requirement-a-documents-lastmod-follows-its-metadata-as-well-as-its-file-req-wsd-001
	 */
	public function lastModified(array $publication, array $file): string {
		$moments = [];
		foreach ([($file['modified'] ?? null), ($file['published'] ?? null), ($publication['@self']['updated'] ?? null)] as $value) {
			// A stored value that is not a date still counts, as the epoch (utcDateTime()).
			if ($value !== null && $value !== '') {
				$moments[] = $this->utcDateTime(value: $value);
			}
		}

		if ($moments === []) {
			return $this->utcDateTime(value: 'now');
		}

		// DATE_ATOM in UTC sorts as text in time order.
		return max($moments);
	}//end lastModified()
}//end class
