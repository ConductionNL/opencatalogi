<?php

/**
 * The rules a resident's dossier applies to its own items: whether it holds one, and the note written on one.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Portal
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
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Portal;

use OCA\OpenCatalogi\Exception\PortalNotFoundException;

/**
 * Pure rules over a dossier's item list, without storage.
 */
final class DossierItems {
	/**
	 * Whether a dossier already holds this publication and document.
	 *
	 * @param array<int, array<string, mixed>> $items The dossier's items.
	 * @param array{publication: string, attachment: string|null} $entry The publication and document.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
	 */
	public function holds(array $items, array $entry): bool {
		foreach ($items as $item) {
			if (($item['publication'] ?? '') === $entry['publication'] && ($item['attachment'] ?? null) === $entry['attachment']) {
				return true;
			}
		}

		return false;
	}//end holds()

	/**
	 * The dossier with a note written on it, or on one of its items.
	 *
	 * @param array<string, mixed>                $dossier The owned dossier.
	 * @param array{itemId: string, text: string} $note    The item ('' for the dossier itself) and the checked note.
	 *
	 * @return array<string, mixed> The dossier to save.
	 *
	 * @throws PortalNotFoundException When the item is not in the dossier.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	public function noted(array $dossier, array $note): array {
		if ($note['itemId'] === '') {
			$dossier['description'] = $note['text'];
			return $dossier;
		}

		return $this->itemNoted(dossier: $dossier, note: $note);
	}//end noted()

	/**
	 * The dossier with a note written on one of its items.
	 *
	 * @param array<string, mixed>                $dossier The owned dossier.
	 * @param array{itemId: string, text: string} $note    The item and the checked note.
	 *
	 * @return array<string, mixed> The dossier to save.
	 *
	 * @throws PortalNotFoundException When the item is not in the dossier.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function itemNoted(array $dossier, array $note): array {
		$found = false;
		$items = (array)($dossier['items'] ?? []);
		foreach ($items as $index => $item) {
			if (($item['id'] ?? '') === $note['itemId']) {
				$items[$index]['note'] = $note['text'];
				$found = true;
			}
		}

		if ($found === false) {
			throw new PortalNotFoundException(message: 'Not found');
		}

		$dossier['items'] = $items;
		return $dossier;
	}//end itemNoted()
}//end class
