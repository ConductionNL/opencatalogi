<?php

/**
 * Rolls a term's end date off a non-working day, through OpenRegister.
 *
 * The Algemene termijnenwet says a term that ends on a Saturday, a Sunday or a
 * public holiday runs to the next working day. Which day that is depends on the
 * working calendar, and OpenRegister already resolves one, computes Easter by the
 * anonymous Gregorian algorithm, and recomputes a stored deadline when the
 * calendar changes. This class hands the question over and refuses when it
 * cannot: a second implementation of the Algemene termijnenwet behind a statutory
 * period is worse than an honest refusal.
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
 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-the-period-ends-on-a-working-day-req-pcp-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\OpenCatalogi\Contract\TermRollInterface;
use OCA\OpenRegister\Service\Flow\Timer\RollRule;
use OCA\OpenRegister\Service\Flow\Timer\SlaAddition;
use OCA\OpenRegister\Service\Flow\Timer\SlaCalculatorInterface;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;

/**
 * Computes a rolled end date through the consumed OpenRegister term engine.
 *
 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-the-period-ends-on-a-working-day-req-pcp-002
 */
class TermRoll implements TermRollInterface {

	/**
	 * Cached OpenRegister SlaCalculator.
	 *
	 * @var object|null
	 */
	private ?object $calculator = null;

	/**
	 * Cached OpenRegister WorkingCalendarService.
	 *
	 * @var object|null
	 */
	private ?object $calendars = null;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container, for the consumed term engine.
	 * @param IAppManager $appManager Answers whether OpenRegister is installed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppManager $appManager,
	) {

	}//end __construct()

	/**
	 * The end date of a term of so many days, rolled to the next working day.
	 *
	 * @param DateTimeInterface $start When the term opens.
	 * @param int $days How many days it runs.
	 * @param string|null $calendarSlug The working calendar, or null for the resolved default.
	 * @param string|null $organisation The organisation the calendar belongs to.
	 *
	 * @return array{at: DateTimeImmutable, unrolledAt: DateTimeImmutable|null, rolledBy: string|null} Where it lands, and why it moved.
	 *
	 * @throws TermRollUnavailableException When the term engine cannot be reached.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-the-period-ends-on-a-working-day-req-pcp-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function endDate(
		DateTimeInterface $start,
		int $days,
		?string $calendarSlug = null,
		?string $organisation = null,
	): array {
		return $this->landingOf(
			term: ['start' => $start, 'days' => $days, 'calendarSlug' => $calendarSlug, 'organisation' => $organisation],
			calculator: $this->calculator()
		);
	}//end endDate()

	/**
	 * Where a term of calendar days lands on the calendar, rolled to the next working day.
	 *
	 * @param array<string, mixed> $term       When it opens (`start`), how many days (`days`), whose calendar (`calendarSlug`, `organisation`).
	 * @param object               $calculator The resolved calculator.
	 *
	 * @return array{at: DateTimeImmutable, unrolledAt: DateTimeImmutable|null, rolledBy: string|null} Where it lands, and why it moved.
	 *
	 * @throws TermRollUnavailableException When the term engine cannot be reached.
	 *
	 * @spec openspec/specs/publication-comment-periods/spec.md#requirement-the-period-ends-on-a-working-day-req-pcp-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function landingOf(array $term, object $calculator): array {
		// The calculator is resolved first: its ADR-083 availability check guards calendars().
		$calendar = $this->calendars()->resolve($term['calendarSlug'], $term['organisation']);
		// Calendar days, because a public comment period is a span of calendar
		// time; only its LANDING is moved off a non-working day.
		$from = new DateTimeImmutable($term['start']->format('Y-m-d\TH:i:s.uP'));
		$landed = $calculator->add(new SlaAddition(start: $from, value: (float)$term['days'], unit: 'calendarDays', calendar: $calendar));
		$rolled = $calculator->roll(moment: $landed, rule: new RollRule(roll: SlaCalculatorInterface::ROLL_NEXT, calendar: $calendar));

		return $this->landing(landed: $landed, rolled: $rolled);

	}//end landingOf()

	/**
	 * A date that is already given, rolled to the next working day.
	 *
	 * An end date written through an API was not computed here, but it is the
	 * end of a statutory term all the same, so it lands where the Algemene
	 * termijnenwet puts it: never earlier, only on the next working day.
	 *
	 * @param DateTimeInterface $date The given date.
	 * @param string|null $calendarSlug The working calendar, or null for the resolved default.
	 * @param string|null $organisation The organisation the calendar belongs to.
	 *
	 * @return array{at: DateTimeImmutable, unrolledAt: DateTimeImmutable|null, rolledBy: string|null} Where it lands, and why it moved.
	 *
	 * @throws TermRollUnavailableException When the term engine cannot be reached.
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-end-date-written-through-the-api-is-rolled-req-ipr-002
	 */
	public function roll(
		DateTimeInterface $date,
		?string $calendarSlug = null,
		?string $organisation = null,
	): array {
		$calculator = $this->calculator();
		$calendar = $this->calendars()->resolve($calendarSlug, $organisation);

		$rolled = $calculator->roll(moment: $date, rule: new RollRule(roll: SlaCalculatorInterface::ROLL_NEXT, calendar: $calendar));

		return $this->landing(landed: $date, rolled: $rolled);

	}//end roll()

	/**
	 * Where the term lands: the rolled moment, else the added one; where it
	 * was rolled from; and why, when the engine said.
	 *
	 * @param mixed $landed The moment the days were added to.
	 * @param array<string, mixed> $rolled The engine's roll answer.
	 *
	 * @return array{at: DateTimeImmutable, unrolledAt: DateTimeImmutable|null, rolledBy: string|null}
	 *
	 * @throws TermRollUnavailableException When the engine answered no end date.
	 */
	private function landing(mixed $landed, array $rolled): array {
		$endsAt = ($rolled['at'] ?? $landed);
		if (($endsAt instanceof DateTimeInterface) === false) {
			throw new TermRollUnavailableException(
				message: 'The term engine answered with no end date, so the comment period has no close it can defend.'
			);
		}

		return [
			'at' => $this->immutable(moment: $endsAt),
			'unrolledAt' => $this->immutable(moment: ($rolled['unrolledAt'] ?? null)),
			'rolledBy' => $this->rollReason(rolledBy: ($rolled['rolledBy'] ?? null)),
		];
	}//end landing()

	/**
	 * Why the end moved, or null when the engine gave no readable reason.
	 *
	 * @param mixed $rolledBy The engine's reason.
	 *
	 * @return string|null The reason.
	 */
	private function rollReason(mixed $rolledBy): ?string {
		if (is_string($rolledBy) === false || trim($rolledBy) === '') {
			return null;
		}

		return $rolledBy;
	}//end rollReason()

	/**
	 * Normalise a moment the engine answered with, or null when it answered none.
	 *
	 * @param mixed $moment The engine's answer.
	 *
	 * @return DateTimeImmutable|null The moment.
	 *
	 * @spec exclude internal helper — normalises a moment from the term engine.
	 */
	private function immutable(mixed $moment): ?DateTimeImmutable {
		if (($moment instanceof DateTimeInterface) === false) {
			return null;
		}

		return new DateTimeImmutable($moment->format('Y-m-d\\TH:i:s.uP'));
	}//end immutable()

	/**
	 * Resolve the consumed calculator.
	 *
	 * @return object The calculator.
	 *
	 * @throws TermRollUnavailableException When it cannot be reached.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR calculator.
	 */
	private function calculator(): object {
		if ($this->calculator === null) {
			$this->calculator = $this->reachCalculator();
		}

		return $this->calculator;
	}//end calculator()

	/**
	 * Reach OpenRegister's working-day calculator.
	 *
	 * @return object The calculator.
	 *
	 * @throws TermRollUnavailableException When OpenRegister is not installed or the calculator cannot be reached.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR calculator.
	 */
	private function reachCalculator(): object {
		// ADR-083: establish availability before the reach, so the refusal
		// names the missing app rather than a container key.
		$this->refuseWithoutOpenRegister();
		try {
			return $this->container->get('OCA\OpenRegister\Service\Flow\Timer\SlaCalculator');
		} catch (\Throwable $e) {
			throw new TermRollUnavailableException(
				message: 'The term engine is unavailable, so the end date of this period cannot be rolled off a '
					. 'non-working day. It is not computed here instead.',
				code: 0,
				previous: $e
			);
		}
	}//end reachCalculator()

	/**
	 * Refuse when OpenRegister is not installed.
	 *
	 * @return void
	 *
	 * @throws TermRollUnavailableException When it is not.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR calculator.
	 */
	private function refuseWithoutOpenRegister(): void {
		if ($this->appManager->isInstalled('openregister') === false) {
			throw new TermRollUnavailableException(
				message: 'OpenRegister is not installed, so the end date of this period cannot be rolled off a '
					. 'non-working day. It is not computed here instead.'
			);
		}
	}//end refuseWithoutOpenRegister()

	/**
	 * Resolve the consumed calendar service.
	 *
	 * @return object The calendar service.
	 *
	 * @throws TermRollUnavailableException When it cannot be reached.
	 *
	 * @spec exclude pure framework plumbing — resolves the consumed OR calendar service.
	 */
	private function calendars(): object {
		if ($this->calendars === null) {
			// No second availability check: endDate() resolves the calculator
			// first, so this method is only reached once ADR-083's check in
			// calculator() has passed. A duplicate guard here would be a branch
			// no run can take.
			try {
				$this->calendars = $this->container->get('OCA\OpenRegister\Service\Flow\Timer\WorkingCalendarService');
			} catch (\Throwable $e) {
				throw new TermRollUnavailableException(
					message: 'No working calendar can be resolved, so there is no answer to which day is the next '
						. 'working one.',
					code: 0,
					previous: $e
				);
			}
		}

		return $this->calendars;
	}//end calendars()
}//end class
