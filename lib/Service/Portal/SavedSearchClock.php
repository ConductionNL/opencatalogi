<?php
/**
 * OpenCatalogi Saved Search Clock.
 *
 * The moments the saved-search matcher reads and writes: stored dates parsed,
 * moments written as ISO 8601 in UTC, and a `lastNotifiedAt` that never
 * repeats.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Portal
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
 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Portal;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses and writes the saved-search moments.
 *
 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
 */
final class SavedSearchClock {

	/**
	 * The last `lastNotifiedAt` written, so two notices never share one.
	 *
	 * @var string
	 */
	private string $lastStamp = '';

	/**
	 * A fresh `lastNotifiedAt`, with microseconds, never equal to the one before.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
	 */
	public function stamp(): string {
		$moment = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$stamp = $moment->format('Y-m-d\TH:i:s.uP');
		while ($stamp <= $this->lastStamp) {
			$moment = $moment->modify('+1 microsecond');
			$stamp = $moment->format('Y-m-d\TH:i:s.uP');
		}

		$this->lastStamp = $stamp;
		return $stamp;
	}//end stamp()

	/**
	 * A moment as ISO 8601 in UTC.
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
	 */
	public function utc(DateTimeImmutable $moment): string {
		return $moment->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
	}//end utc()

	/**
	 * A stored date or date-time as a moment, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/saved-searches-and-alerts/specs/saved-searches/spec.md#requirement-the-frequency-decides-when-and-how-the-resident-hears-req-ssa-003
	 */
	public function moment(mixed $value): ?DateTimeImmutable {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		// False, not an exception, for a value that is no date.
		$moment = date_create_immutable($value);
		if ($moment === false) {
			return null;
		}

		return $moment;

	}//end moment()
}//end class
