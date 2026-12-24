<?php

/**
 * OpenCatalogi depublication answer parts.
 *
 * The pure parts of a depublication's answer: what a take-down answers with,
 * the publication's state after it, and how the store looks a publication up.
 * None of them reads or writes anything.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;

/**
 * The pure parts of a depublication's answer.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */
final class DepublicationAnswerParts {
	/**
	 * What a take-down answers with: the withdrawn record, the state it came from and its depublication date.
	 *
	 * @param array<string, mixed> $record The withdrawn record.
	 * @param mixed                $state  The publication's state before the take-down.
	 * @param string               $id     The publication's id.
	 *
	 * @return array{record: array<string, mixed>, state: mixed, depublicationDate: mixed} The outcome.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public static function takenDown(array $record, mixed $state, string $id): array {
		$record['id'] = $id;

		return ['record' => $record, 'state' => $state, 'depublicationDate' => ($record['depublicationDate'] ?? null)];
	}//end takenDown()

	/**
	 * The publication's state after the action, for the answer.
	 *
	 * @param array<string, mixed> $takenDown What the take-down answered, empty when nothing was taken down.
	 *
	 * @return array<string, mixed> The state and depublication date, or nothing.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public static function publicationState(array $takenDown): array {
		if ($takenDown === []) {
			return [];
		}

		return [
			'publicationState' => PublicationStateServiceInterface::STATE_WITHDRAWN,
			'publicationDepublicationDate' => $takenDown['depublicationDate'],
		];
	}//end publicationState()

	/**
	 * How the store looks a publication up: its register configuration and the two refusals.
	 *
	 * @param array $config The register and schema the publications live in.
	 *
	 * @return array<string, mixed> The lookup.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public static function publicationLookup(array $config): array {
		return [
			'config' => static fn (): array => $config,
			'unreadable' => 'publication-unreadable',
			'notFound' => 'publication-not-found',
		];
	}//end publicationLookup()
}//end class
