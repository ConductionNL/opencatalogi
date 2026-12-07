<?php

/**
 * Publication state moves and withdrawals, for the publication state controller.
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
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\DepublicationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Service\Publication\CompletenessSweepService;
use OCA\OpenCatalogi\Service\RetentionHotspotHold;
use Psr\Container\ContainerInterface;

/**
 * The visibility state of a publication and the record each move stores, the
 * withdrawals sent to the channels, a file's withdrawal, and the register pairs
 * and ObjectService the moves are stored through.
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */
class PublicationTransitions {
	use ForwardsRegisterAccess;

	/**
	 * Constructor.
	 *
	 * @param PublicationStateServiceInterface $states The visibility state and the record per move.
	 * @param DepublicationServiceInterface $depublisher Sends the withdrawals.
	 * @param ContainerInterface $container Server container, for OpenRegister's file service.
	 * @param RegisterAccess $registers The configured register pairs and the ObjectService.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly PublicationStateServiceInterface $states,
		private readonly DepublicationServiceInterface $depublisher,
		private readonly ContainerInterface $container,
		private readonly RegisterAccess $registers,
	) {

	}//end __construct()

	/**
	 * Send the withdrawals of a publication.
	 *
	 * @param array{publication: array, reason: string, depublishedBy: string, channels: array} $withdrawal The withdrawal.
	 *
	 * @return array The depublication.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function depublish(array $withdrawal): array {
		return $this->depublisher->depublish(
			publication: $withdrawal['publication'],
			reason: $withdrawal['reason'],
			depublishedBy: $withdrawal['depublishedBy'],
			channels: $withdrawal['channels']
		);

	}//end depublish()

	/**
	 * Record one document of a publication coming down; the publication is not frozen.
	 *
	 * @param array{publication: array, reason: string, depublishedBy: string} $withdrawal The withdrawal.
	 *
	 * @return array The depublication.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.2
	 */
	public function depublishDocument(array $withdrawal): array {
		return $this->depublisher->depublishDocument(
			publication: $withdrawal['publication'],
			reason: $withdrawal['reason'],
			depublishedBy: $withdrawal['depublishedBy']
		);
	}//end depublishDocument()

	/**
	 * The title of the archive-hotspot subject that keeps this publication permanently,
	 * or null when none does or its subjects cannot be read (REQ-THA-003).
	 *
	 * @param array<string, mixed> $publication The publication's properties.
	 *
	 * @return string|null The subject's title.
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.2
	 */
	public function archiveHotspotOf(array $publication): ?string {
		try {
			$hold = $this->container->get(RetentionHotspotHold::class);
			if ($hold instanceof RetentionHotspotHold === false) {
				return null;
			}

			$found = $hold->holdOf(objectService: $this->getObjectService(), publication: $publication);
		} catch (\Throwable $e) {
			return null;
		}

		if (($found['outcome'] ?? null) !== RetentionHotspotHold::BY_HOTSPOT) {
			return null;
		}

		return ($found['subject'] ?? null);

	}//end archiveHotspotOf()

	/**
	 * Re-evaluate a publication's completeness after one of its files was withdrawn.
	 *
	 * Withdrawing a file writes no publication, so no save evaluates it. A
	 * failure is logged by the sweep service and leaves the stored value.
	 *
	 * @param string $id The publication id.
	 *
	 * @return string `changed`, `unchanged`, `failed` or `skipped`.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-tells-its-source/specs/publications/spec.md#requirement-a-publication-records-whether-it-is-complete-and-public-req-pts-002
	 */
	public function reevaluateCompleteness(string $id): string {
		if ($this->container->has(CompletenessSweepService::class) === false) {
			return 'skipped';
		}

		return $this->container->get(CompletenessSweepService::class)->reevaluate(id: $id);
	}//end reevaluateCompleteness()

	/**
	 * The label a file's withdrawal reason is kept under, followed by the reason.
	 */
	public const WITHDRAWN_REASON_LABEL = 'withdrawn-reason:';

	/**
	 * The label the withdrawing editor is kept under, followed by their user id.
	 */
	public const WITHDRAWN_BY_LABEL = 'withdrawn-by:';

	/**
	 * The publication's files, published and withdrawn through OpenRegister.
	 *
	 * @return PublicationFiles The files.
	 *
	 * @spec openspec/changes/archive/2026-12-07-attachments-are-files/specs/publication-attachments/spec.md#requirement-a-withdrawn-attachment-carries-its-withdrawal-on-the-file-req-att-103
	 */
	public function files(): PublicationFiles {
		return new PublicationFiles(container: $this->container);
	}//end files()

	/**
	 * The visibility state of a publication and the record each move stores.
	 *
	 * @return PublicationStateServiceInterface The state service.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function states(): PublicationStateServiceInterface {
		return $this->states;
	}//end states()

	/**
	 * The withdrawals sent to the channels, and what is still outstanding.
	 *
	 * @return DepublicationServiceInterface The depublisher.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function depublisher(): DepublicationServiceInterface {
		return $this->depublisher;
	}//end depublisher()
}//end class
