<?php
/**
 * Reads the publication status filter of a catalogue request.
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
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenCatalogi\Exception\MalformedSearchParameterException;

/**
 * The `_status` and `_statusDate[gte|lte]` parameters of a catalogue request, as
 * the statuses and the date range {@see PublicationStatusFilter} applies.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
final class PublicationStatusRequest {

	/**
	 * The request parameter that names the statuses to keep.
	 *
	 * @var string
	 */
	public const PARAM = '_status';

	/**
	 * The request parameter that holds the date range, as `[gte]` and `[lte]`.
	 *
	 * @var string
	 */
	public const DATE_PARAM = '_statusDate';

	/**
	 * The statuses a request may ask for.
	 *
	 * @var string[]
	 */
	public const STATUSES = ['concept', 'scheduled', 'published', 'depublished', 'invalid'];

	/**
	 * A date, or a date and time in ISO 8601 with an optional zone.
	 *
	 * @var string
	 */
	private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

	/**
	 * The statuses a request asks for: one value, a list, or a comma-separated
	 * string, in any case. Unknown values are left out.
	 *
	 * @param mixed $raw The `_status` request value.
	 *
	 * @return string[] The statuses, each once.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
	 */
	public static function statuses(mixed $raw): array {
		$values = $raw;
		if (is_string($raw) === true) {
			$values = explode(',', $raw);
		}

		if (is_array($values) === false) {
			return [];
		}

		$statuses = [];
		foreach ($values as $value) {
			// A nested list (`_status[0][]=x`) is no status.
			if (is_scalar($value) === false) {
				continue;
			}

			$status = strtolower(trim((string) $value));
			if (in_array($status, self::STATUSES, true) === true && in_array($status, $statuses, true) === false) {
				$statuses[] = $status;
			}
		}

		return $statuses;

	}//end statuses()

	/**
	 * The date range a request asks for, from its `_statusDate[gte]` and
	 * `[lte]`, as moments in UTC. A bare date starts at the beginning of the day
	 * for `gte` and ends at its end for `lte`; an empty bound is left out.
	 *
	 * @param mixed $raw The `_statusDate` request value.
	 *
	 * @return array{gte?: string, lte?: string} The bounds.
	 *
	 * @throws MalformedSearchParameterException When a bound is neither a date nor an ISO 8601 date and time.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	public static function range(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$range = [];
		foreach (['gte' => 'T00:00:00', 'lte' => 'T23:59:59'] as $bound => $dayTime) {
			$value = self::boundValue(value: ($raw[$bound] ?? null));
			if ($value === '') {
				continue;
			}

			$moment = self::moment(value: $value, dayTime: $dayTime);
			if ($moment === null) {
				throw new MalformedSearchParameterException(parameter: self::DATE_PARAM.'['.$bound.']');
			}

			$range[$bound] = $moment;
		}

		return $range;

	}//end range()

	/**
	 * A bound as the request sent it, trimmed: the first of a list, '' for none.
	 *
	 * @param mixed $value The bound.
	 *
	 * @return string The bound.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private static function boundValue(mixed $value): string {
		if (is_array($value) === true) {
			$value = reset($value);
		}

		if (is_string($value) === false) {
			return '';
		}

		return trim($value);

	}//end boundValue()

	/**
	 * A date or an ISO 8601 date and time as a moment in UTC; a bare date at `dayTime`.
	 *
	 * @param string $value   The value.
	 * @param string $dayTime The time of day for a bare date, `T00:00:00` or `T23:59:59`.
	 *
	 * @return string|null The moment, or null when the value is no such date.
	 *
	 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
	 */
	private static function moment(string $value, string $dayTime): ?string {
		if (preg_match(self::DATE_PATTERN, $value) !== 1) {
			return null;
		}

		if (strlen($value) === 10) {
			$value .= $dayTime.'Z';
		}

		try {
			$moment = new DateTimeImmutable($value, new DateTimeZone('UTC'));
		} catch (\Throwable $e) {
			return null;
		}

		// A date PHP rolls over, such as 2025-02-30, is no date. The moment keeps the
		// zone the value names, so its own date reads as the value's.
		if (substr($value, 0, 10) !== $moment->format('Y-m-d')) {
			return null;
		}

		return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

	}//end moment()
}//end class
