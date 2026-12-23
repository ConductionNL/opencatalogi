<?php

/**
 * Reads and writes moments in UTC.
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
 */

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses stored dates and caller-sent ISO 8601 moments into UTC, and writes
 * a moment back as ISO 8601 in UTC.
 *
 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
 */
final class UtcMoments {

	/**
	 * An ISO 8601 date, or date and time, with an optional offset.
	 *
	 * @var string
	 */
	private const ISO_8601 = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

	/**
	 * A strict ISO 8601 moment in UTC, or null when the value is not one.
	 *
	 * @param mixed $value The value as the caller sent it.
	 *
	 * @return DateTimeImmutable|null The moment, in UTC, or null.
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
	 */
	public function strict(mixed $value): ?DateTimeImmutable {
		if (is_string($value) === false || preg_match(self::ISO_8601, trim($value)) !== 1) {
			return null;
		}

		$moment = $this->parse(value: trim($value));
		if ($moment === null || $this->parsedWithWarnings() === true) {
			return null;
		}

		return $moment;
	}//end strict()

	/**
	 * A stored date as a UTC moment, or null when it is not a date.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
	 */
	public function parse(mixed $value): ?DateTimeImmutable {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		try {
			return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
		} catch (\Exception $e) {
			return null;
		}
	}//end parse()

	/**
	 * A moment as ISO 8601 in UTC.
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/oai-pmh-endpoint/specs/oai-pmh-endpoint/spec.md#requirement-a-re-user-asks-what-changed-since-a-moment-oai-006
	 */
	public function iso(DateTimeImmutable $moment): string {
		return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}//end iso()

	/**
	 * Whether the last date parse reported a warning or an error, such as a day that does not exist.
	 *
	 * @return bool
	 */
	private function parsedWithWarnings(): bool {
		$errors = date_get_last_errors();

		return $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
	}//end parsedWithWarnings()
}//end class
