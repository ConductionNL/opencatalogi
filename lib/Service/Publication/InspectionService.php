<?php

/**
 * OpenCatalogi Inspection Service.
 *
 * Terinzagelegging: documents on public inspection for exactly the statutory
 * period. The window owns the link, and the link stops working because the
 * window closed, checked at the read rather than by a scheduled job. A job
 * that has not run yet is a link that still works, which is the whole failure.
 *
 * The inspection set is chosen when the publication is made, not by a rule per
 * type, because which documents form part of a decision for inspection is a
 * judgement made per case.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-documents-go-on-public-inspection-for-exactly-the-statutory-period-req-pin-103
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use OCA\OpenCatalogi\Contract\InspectionServiceInterface;

/**
 * Opens inspection windows and refuses the link once one closes.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-documents-go-on-public-inspection-for-exactly-the-statutory-period-req-pin-103
 */
class InspectionService implements InspectionServiceInterface {

	/**
	 * Constructor.
	 *
	 * @param TermRoll $roll Rolls the end date off a non-working day, through OpenRegister.
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-inspection-period-ends-on-a-working-day-req-ipr-001
	 */
	public function __construct(
		private readonly TermRoll $roll,
	) {

	}//end __construct()

	/**
	 * Open an inspection on a record, for the term its type declares.
	 *
	 * Any record type that declares an inspection term can use this: the term
	 * comes off the type, never out of this class, so a second type behaves
	 * like the first with its own term.
	 *
	 * @param array<string, mixed> $record The record going on inspection.
	 * @param array<string, mixed> $recordType The type, declaring `inspectionTermDays`.
	 * @param array<int, string> $documents The documents chosen for the inspection.
	 * @param string $openedBy Who opened it.
	 * @param DateTimeInterface|null $start When the window opens; defaults to now.
	 *
	 * @return array<string, mixed> The inspection to save.
	 *
	 * @throws DomainException When the type declares no term, or no document was chosen.
	 * @throws TermRollUnavailableException When the end date cannot be rolled off a non-working day.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-documents-go-on-public-inspection-for-exactly-the-statutory-period-req-pin-103
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-inspection-period-ends-on-a-working-day-req-ipr-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function open(
		array $record,
		array $recordType,
		array $documents,
		string $openedBy,
		?DateTimeInterface $start = null,
	): array {
		return $this->opened(
			opening: ['record' => $record, 'recordType' => $recordType, 'documents' => $documents, 'openedBy' => $openedBy],
			start: $start
		);

	}//end open()

	/**
	 * The inspection opened for the term its record type declares, its end rolled off a non-working day.
	 *
	 * @param array<string, mixed>   $opening The record, its type (`recordType`), the `documents` chosen and who opened it (`openedBy`).
	 * @param DateTimeInterface|null $start   When the window opens; null for now.
	 *
	 * @return array<string, mixed> The inspection to save.
	 *
	 * @throws DomainException When the type declares no term, or no document was chosen.
	 * @throws TermRollUnavailableException When the end date cannot be rolled off a non-working day.
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-inspection-period-ends-on-a-working-day-req-ipr-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function opened(array $opening, ?DateTimeInterface $start): array {
		$termDays = $this->termDays(recordType: $opening['recordType']);
		$opening['documents'] = $this->chosenDocuments(documents: $opening['documents']);
		$startsAt = $this->windowStart(start: $start);
		$end = $this->roll->endDate(start: $startsAt, days: $termDays);

		$inspection = self::newInspection(
			opening: $opening,
			window: ['startsAt' => $startsAt, 'end' => $end['at'], 'termDays' => $termDays]
		);

		return $this->withRoll(inspection: $inspection, end: $end);

	}//end opened()

	/**
	 * The inspection to save: its record, type, documents and window, with a fresh token.
	 *
	 * @param array<string, mixed> $opening The record, its type, the chosen documents and who opened it.
	 * @param array<string, mixed> $window  The window's start and (rolled) end moments and its term in days.
	 *
	 * @return array<string, mixed> The inspection, before the roll is noted.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function newInspection(array $opening, array $window): array {
		$recordType = $opening['recordType'];

		return [
			'record' => (string)($opening['record']['id'] ?? ''),
			'recordType' => (string)($recordType['slug'] ?? ($recordType['recordType'] ?? '')),
			'documents' => $opening['documents'],
			'startDate' => $window['startsAt']->format(DateTimeInterface::ATOM),
			'endDate' => $window['end']->format(DateTimeInterface::ATOM),
			'termDays' => $window['termDays'],
			'token' => bin2hex(random_bytes(16)),
			'openedBy' => $opening['openedBy'],
		];
	}//end newInspection()

	/**
	 * Add where the end date landed before the roll, and why it moved, when the roll moved it.
	 *
	 * @param array<string, mixed> $inspection The inspection.
	 * @param array{at: DateTimeImmutable, unrolledAt: ?DateTimeImmutable, rolledBy: ?string} $end The rolled end.
	 *
	 * @return array<string, mixed> The inspection.
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-inspection-period-ends-on-a-working-day-req-ipr-001
	 */
	private function withRoll(array $inspection, array $end): array {
		if ($end['unrolledAt'] !== null) {
			$inspection['unrolledEndDate'] = $end['unrolledAt']->format(DateTimeInterface::ATOM);
		}

		if ($end['rolledBy'] !== null) {
			$inspection['rolledBy'] = $end['rolledBy'];
		}

		return $inspection;
	}//end withRoll()

	/**
	 * The inspection term the record type declares.
	 *
	 * @param array<string, mixed> $recordType The type, declaring `inspectionTermDays`.
	 *
	 * @return int The term in days.
	 *
	 * @throws DomainException When the type declares no term.
	 */
	private function termDays(array $recordType): int {
		$termDays = (int)($recordType['inspectionTermDays'] ?? 0);
		if ($termDays <= 0) {
			throw new DomainException(
				message: 'This record type declares no inspection term, so no inspection can be opened on it.'
			);
		}

		return $termDays;
	}//end termDays()

	/**
	 * The chosen documents, each once, as strings.
	 *
	 * @param array<int, mixed> $documents The documents chosen for the inspection.
	 *
	 * @return array<int, string> The documents.
	 *
	 * @throws DomainException When no document was chosen.
	 */
	private function chosenDocuments(array $documents): array {
		$chosen = array_values(array_unique(array_map('strval', $documents)));
		if ($chosen === []) {
			throw new DomainException(
				message: 'An inspection needs the documents chosen for it. An inspection over nothing is not an inspection.'
			);
		}

		return $chosen;
	}//end chosenDocuments()

	/**
	 * When the window opens: the given moment, or now in UTC.
	 *
	 * @param DateTimeInterface|null $start When the window opens.
	 *
	 * @return DateTimeImmutable The start.
	 */
	private function windowStart(?DateTimeInterface $start): DateTimeImmutable {
		if ($start === null) {
			return new DateTimeImmutable('now', new DateTimeZone('UTC'));
		}

		return new DateTimeImmutable($start->format('Y-m-d\\TH:i:s.uP'));
	}//end windowStart()

	/**
	 * Whether the window is open at a moment.
	 *
	 * @param array<string, mixed> $inspection The inspection.
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return boolean True while the window is open.
	 *
	 * @throws DomainException When the window's dates cannot be read.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-documents-go-on-public-inspection-for-exactly-the-statutory-period-req-pin-103
	 */
	public function isOpen(array $inspection, ?DateTimeInterface $now = null): bool {
		$moment = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		if ($now !== null) {
			$moment = new DateTimeImmutable($now->format('Y-m-d\\TH:i:s.uP'));
		}

		try {
			$start = new DateTimeImmutable((string)($inspection['startDate'] ?? ''));
			$end = new DateTimeImmutable((string)($inspection['endDate'] ?? ''));
		} catch (\Throwable $e) {
			// An unreadable window refuses. Treating it as open publishes
			// documents past their term; treating it as closed silently
			// withholds documents that are owed. Neither is a default worth
			// having, so the caller is told the window cannot be read.
			throw new DomainException(
				message: 'This inspection has a window that cannot be read, so its link is refused.',
				code: 0,
				previous: $e
			);
		}

		return ($moment >= $start && $moment <= $end);
	}//end isOpen()

	/**
	 * What the link answers with.
	 *
	 * Inside the window, the chosen documents and only the chosen documents.
	 * Outside it, a refusal that states the end date, because a reader who
	 * followed a link from a letter deserves to know the period is over rather
	 * than that something is broken.
	 *
	 * @param array<string, mixed> $inspection The inspection.
	 * @param string $token The token from the link.
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return array{readable: boolean, documents: array<int, string>, reason: string|null, endDate: string|null}
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-documents-go-on-public-inspection-for-exactly-the-statutory-period-req-pin-103
	 */
	public function resolveLink(array $inspection, string $token, ?DateTimeInterface $now = null): array {
		if ($this->tokenMatches(inspection: $inspection, token: $token) === false) {
			return $this->unreadable(reason: 'unknown-inspection', endDate: null);
		}

		$endDate = (string)($inspection['endDate'] ?? '');

		if ($this->isOpen(inspection: $inspection, now: $now) === false) {
			return $this->unreadable(reason: 'window-closed', endDate: $endDate);
		}

		return [
			'readable' => true,
			'documents' => $this->inspectionDocuments(inspection: $inspection),
			'reason' => null,
			'endDate' => $endDate,
		];

	}//end resolveLink()

	/**
	 * Whether a presented token is the inspection's own. An inspection without
	 * a token opens for nobody.
	 *
	 * @param array<string, mixed> $inspection The inspection.
	 * @param string $token The token from the link.
	 *
	 * @return bool
	 */
	private function tokenMatches(array $inspection, string $token): bool {
		$expected = (string)($inspection['token'] ?? '');
		return $expected !== '' && hash_equals($expected, $token) === true;
	}//end tokenMatches()

	/**
	 * A link answer that reads nothing.
	 *
	 * @param string $reason Why: unknown-inspection or window-closed.
	 * @param string|null $endDate The window's end, when the link was genuine.
	 *
	 * @return array{readable: boolean, documents: array<int, string>, reason: string|null, endDate: string|null}
	 */
	private function unreadable(string $reason, ?string $endDate): array {
		return [
			'readable' => false,
			'documents' => [],
			'reason' => $reason,
			'endDate' => $endDate,
		];
	}//end unreadable()

	/**
	 * The inspection's chosen documents, as a list of strings.
	 *
	 * @param array<string, mixed> $inspection The inspection.
	 *
	 * @return array<int, string> The documents.
	 */
	private function inspectionDocuments(array $inspection): array {
		$documents = ($inspection['documents'] ?? []);
		if (is_array($documents) === false) {
			return [];
		}

		return array_values(array_map('strval', $documents));
	}//end inspectionDocuments()
}//end class
