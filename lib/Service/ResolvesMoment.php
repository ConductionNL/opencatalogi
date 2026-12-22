<?php

/**
 * OpenCatalogi moment helper.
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

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * The moment a service works at: the one a caller gives, or now in UTC.
 *
 * @spec exclude pure clock adaptation: a given moment as an immutable, else now.
 */
trait ResolvesMoment {
	/**
	 * The given moment, else now in UTC.
	 *
	 * @param DateTimeInterface|null $now The moment, or null for now.
	 *
	 * @return DateTimeImmutable
	 */
	private static function momentOf(?DateTimeInterface $now): DateTimeImmutable {
		if ($now === null) {
			return new DateTimeImmutable('now', new DateTimeZone('UTC'));
		}

		return new DateTimeImmutable($now->format('Y-m-d\\TH:i:s.uP'));
	}//end momentOf()
}//end trait
