<?php

/**
 * OpenCatalogi publication visibility.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publications/spec.md#requirement-the-server-tells-the-page-whether-a-publication-is-public-req-ppw-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\Publication\SourceAbsence;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Whether a publication is a draft, scheduled, public, withdrawn or archived, and what the caller may do with it.
 *
 * @spec openspec/specs/publications/spec.md#requirement-the-server-tells-the-page-whether-a-publication-is-public-req-ppw-001
 */
final class PublicationVisibility {
	use ReadsOpenRegisterResults;

	/**
	 * Constructor.
	 *
	 * @param PublicationTransitions $registers The state per move and the archive hotspot.
	 * @param PublishTransition $publisher Says whether the caller may lift an embargo (REQ-PSG-002) and counts the documents (REQ-PSG-004).
	 * @param PublicationRightsInterface $rights The update right on one publication, and the publish right.
	 * @param PublicationGuard $guard The session.
	 */
	public function __construct(
		private readonly PublicationTransitions $registers,
		private readonly PublishTransition $publisher,
		private readonly PublicationRightsInterface $rights,
		private readonly PublicationGuard $guard,
	) {
	}//end __construct()

	/**
	 * The visibility answer of a publication the caller can read.
	 *
	 * @param string $id          The publication id.
	 * @param object $publication The publication as loaded.
	 *
	 * @return JSONResponse `{state, canPublish, canLiftEmbargo}`, plus `sourceAbsence` when its source no
	 *                      longer carries it, `archiveHotspot` (the subject's title) when an archive
	 *                      hotspot keeps it, and `documents` for a publisher before publishing.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-the-server-tells-the-page-whether-a-publication-is-public-req-ppw-001
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-screen-offers-publish-actions-only-to-publishers-req-opr-002
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.2
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.2
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.2
	 */
	public function answer(string $id, object $publication): JSONResponse {
		$properties = $this->asArray(object: $publication);
		$answer = $this->baseAnswer(publication: $publication, properties: $properties);

		// A harvested publication its source no longer carries is flagged for
		// the editor (capability-rows-close-gaps 2.8). Absent for every other one.
		$answer += self::sourceAbsenceOf(properties: $properties);

		// The documents a publish would carry, shown before the editor publishes (REQ-PSG-004);
		// an unreadable part counts as zero.
		if ($this->countsDocuments(answer: $answer) === true) {
			$answer['documents'] = $this->publisher->documentCount(id: $id, publication: $publication);
		}

		// Kept permanently under an archive-hotspot subject (theme-archive-hotspot 3.2).
		$answer += $this->archiveHotspotOf(properties: $properties);

		return new JSONResponse($answer);
	}//end answer()

	/**
	 * The always-present part of the visibility answer.
	 *
	 * @param object               $publication The publication as loaded.
	 * @param array<string, mixed> $properties  The publication's properties.
	 *
	 * @return array<string, mixed>
	 */
	private function baseAnswer(object $publication, array $properties): array {
		return array_merge(
			[
				'state' => $this->registers->states()->stateOf(publication: $properties),
				'canPublish' => $this->rights->mayPublish(),
				'unlisted' => ($properties['unlisted'] ?? false) === true,
				'canUpdate' => $this->rights->mayUpdate(publication: $publication),
				'canLiftEmbargo' => $this->mayLiftEmbargo(publication: $publication),
			],
			self::readers(properties: $properties)
		);
	}//end baseAnswer()

	/**
	 * The `sourceAbsence` entry, or nothing for a publication its source still carries.
	 *
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return array<string, mixed>
	 */
	private static function sourceAbsenceOf(array $properties): array {
		$absence = (new SourceAbsence())->summary(publication: $properties);
		if ($absence === null) {
			return [];
		}

		return ['sourceAbsence' => $absence];
	}//end sourceAbsenceOf()

	/**
	 * The `archiveHotspot` entry, or nothing for a publication no archive hotspot keeps.
	 *
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return array<string, mixed>
	 */
	private function archiveHotspotOf(array $properties): array {
		$hotspot = $this->registers->archiveHotspotOf(publication: $properties);
		if ($hotspot === null) {
			return [];
		}

		return ['archiveHotspot' => $hotspot];
	}//end archiveHotspotOf()

	/**
	 * Whether the answer names the documents a publish would carry: only for a publisher looking
	 * at a publication it can still publish (not public, not archived), so a reader's page
	 * costs no count (REQ-PSG-004).
	 *
	 * @param array<string, mixed> $answer The visibility answer so far.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.2
	 */
	private function countsDocuments(array $answer): bool {
		if ($answer['canPublish'] !== true) {
			return false;
		}

		$settled = [PublicationStateServiceInterface::STATE_PUBLIC, PublicationStateServiceInterface::STATE_ARCHIVED];

		return in_array($answer['state'], $settled, true) === false;
	}//end countsDocuments()

	/**
	 * Whether the caller may lift an embargo on this publication: in a lift group and
	 * holding the update right, the same two checks `POST lift-embargo` makes (REQ-PSG-002).
	 *
	 * @param object $publication The publication.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.2
	 */
	private function mayLiftEmbargo(object $publication): bool {
		if ($this->publisher->mayLiftEmbargo(caller: $this->guard->session()->getUser()) === false) {
			return false;
		}

		return $this->rights->mayUpdate(publication: $publication);
	}//end mayLiftEmbargo()

	/**
	 * Who can read the publication (publications-for-signed-in-readers, REQ-PSR-001);
	 * anything the schema does not know reads as its default.
	 *
	 * @param array<string, mixed> $properties The publication's properties.
	 *
	 * @return array{audience: string, minimumAssurance: string}
	 */
	private static function readers(array $properties): array {
		$audience = 'public';
		if (($properties['audience'] ?? null) === 'signedIn') {
			$audience = 'signedIn';
		}

		$minimumAssurance = 'substantial';
		if (($properties['minimumAssurance'] ?? null) === 'high') {
			$minimumAssurance = 'high';
		}

		return ['audience' => $audience, 'minimumAssurance' => $minimumAssurance];
	}//end readers()
}//end class
