<?php

/**
 * OpenCatalogi publication-window check.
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

/**
 * Whether an object is published right now, by its own publication window.
 *
 * @spec openspec/specs/auto-publishing/spec.md#APB-006
 */
trait ChecksPublicationWindow {
	/**
	 * Check if an object data array represents a published object.
	 *
	 * Visibility is governed by the live OpenRegister RBAC model (APB-006):
	 * an object is public when its own publication date is set and is at or before "now",
	 * and it either carries no depublication date or one that is still in the future.
	 * Both dates are read under the English or the Dutch name (PSA-006).
	 *
	 * @param array $objectData The object data to check.
	 *
	 * @return boolean True if the object is published, false otherwise.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) PublicationDates is a pure read over the record (PSA-006).
	 *
	 * @spec openspec/specs/auto-publishing/spec.md#APB-006
	 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
	 */
	private function isObjectPublished(array $objectData): bool {
		$publicationDate = PublicationDates::publication(data: $objectData);
		$depublicationDate = PublicationDates::depublication(data: $objectData);

		if ($publicationDate === null || $publicationDate === '') {
			return false;
		}

		$now = time();
		$publishedTime = strtotime((string)$publicationDate);
		if ($publishedTime === false || $publishedTime > $now) {
			return false;
		}

		if ($depublicationDate === null || $depublicationDate === '') {
			return true;
		}

		$depublishedTime = strtotime((string)$depublicationDate);
		return ($depublishedTime === false || $depublishedTime > $now);
	}//end isObjectPublished()
}//end trait
