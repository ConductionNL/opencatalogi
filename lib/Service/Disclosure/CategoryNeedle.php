<?php

/**
 * Matches the value a document stores for its category to a locally added information category.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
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
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

/**
 * Pure matching of a stored category value against the category records.
 */
final class CategoryNeedle {
	/**
	 * The value trimmed and lower case, or null when it is absent or blank.
	 *
	 * @param string|null $value The value as stored on the document.
	 *
	 * @return string|null The needle, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
	 */
	public function normalised(?string $value): ?string {
		if ($value === null || trim($value) === '') {
			return null;
		}

		return strtolower(trim($value));
	}//end normalised()

	/**
	 * The waardelijst member of the local category whose code or label is the needle.
	 *
	 * @param iterable<array<string, mixed>> $records The category records, each with its origin, code, label and waardelijst member.
	 * @param string                         $needle  The value, trimmed and lower case.
	 *
	 * @return array{uri: string, label: string}|null The waardelijst member, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-locally-added-category-publishes-under-a-waardelijst-member-req-wic-002
	 */
	public function localMember(iterable $records, string $needle): ?array {
		foreach ($records as $record) {
			if ($record['origin'] !== WooCategoryRegistry::ORIGIN_LOCAL) {
				continue;
			}

			if (in_array($needle, [strtolower($record['code']), strtolower($record['label'])], true) === true) {
				return ['uri' => $record['tooiUri'], 'label' => $record['tooiLabel']];
			}
		}

		return null;
	}//end localMember()
}//end class
