<?php

/**
 * Shapes one listed object as a public publication read answers it.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/publications/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Service\CatalogiService;

/**
 * Reads an array or an entity (#736), trims its `@self` for the audience
 * (CAT-AUTH-001), drops the files without `published` and lets only public
 * source identifiers leave (REQ-PRS-003).
 *
 * Moved out of PublicationService, which keeps filterUnwantedProperties() as
 * the loop over a page (maintainability-back-to-4.82).
 *
 * @spec openspec/specs/publications/spec.md
 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
 */
final class PublicReadShape {
	/**
	 * One object as a public read answers it.
	 *
	 * The OR SOLR backend returns array shapes, the magic-mapper backend entities;
	 * both are read (#736).
	 *
	 * @param array|\JsonSerializable $object      The object as listed.
	 * @param bool                    $isAnonymous Whether the caller is signed out.
	 *
	 * @return mixed The object as an array.
	 *
	 * @spec openspec/specs/publications/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function shape($object, bool $isAnonymous): mixed {
		$objectArray = $object;
		if (is_array($object) === false) {
			$objectArray = $object->jsonSerialize();
		}

		if (isset($objectArray['@self']) === true && is_array($objectArray['@self']) === true) {
			$objectArray['@self'] = $this->publicSelf(self: $objectArray['@self'], isAnonymous: $isAnonymous);
		}

		if (is_array($objectArray) === true) {
			$objectArray = (new PublicationLinkRules())->withPublicSourceIdentifiers(publication: $objectArray);
		}

		return $objectArray;
	}//end shape()

	/**
	 * An object's `@self` as a public read answers it.
	 *
	 * Anonymous callers lose the envelope properties of
	 * CatalogiService::UNWANTED_SELF_PROPERTIES (CAT-AUTH-001); every caller loses
	 * the files that carry no `published`.
	 *
	 * @param array<string, mixed> $self        The object's `@self`.
	 * @param bool                 $isAnonymous Whether the caller is signed out.
	 *
	 * @return array<string, mixed> The trimmed `@self`.
	 *
	 * @spec openspec/changes/authenticated-read-parity/specs/catalogs/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publicSelf(array $self, bool $isAnonymous): array {
		if ($isAnonymous === true) {
			$self = array_diff_key($self, array_flip(CatalogiService::UNWANTED_SELF_PROPERTIES));
		}

		if (isset($self['files']) === true && is_array($self['files']) === true) {
			$self['files'] = array_filter(
				$self['files'],
				static function ($file): bool {
					return isset($file['published']) === true;
				}
			);
		}

		return $self;
	}//end publicSelf()
}//end class
