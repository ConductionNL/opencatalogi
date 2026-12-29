<?php

/**
 * OpenCatalogi Term Roll Listener.
 *
 * An end date written through an API (OpenRegister's object API included) is
 * the end of a statutory term all the same, so it lands where the Algemene
 * termijnenwet puts it: on the next working day when it falls on a Saturday,
 * a Sunday or a public holiday. The listener rolls the date before the save,
 * records where it landed before the roll, and refuses the save when the term
 * engine cannot be reached rather than store a date it cannot defend.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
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
 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-end-date-written-through-the-api-is-rolled-req-ipr-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Contract\TermRollInterface;
use OCA\OpenCatalogi\Service\Publication\TermRollUnavailableException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;

/**
 * Rolls an end date written to an inspection or a comment period off a non-working day.
 *
 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-end-date-written-through-the-api-is-rolled-req-ipr-002
 *
 * @template-implements IEventListener<Event>
 */
class TermRollListener implements IEventListener {

	/**
	 * The app config keys that hold the schemas whose end date is a statutory term's end.
	 */
	public const SCHEMA_KEYS = ['inspection_schema', 'comment_period_schema'];

	/**
	 * Constructor.
	 *
	 * @param TermRollInterface $roll Rolls a date off a non-working day, through OpenRegister.
	 * @param IAppConfig $config Names the inspection and comment period schemas.
	 */
	public function __construct(
		private readonly TermRollInterface $roll,
		private readonly IAppConfig $config,
	) {

	}//end __construct()

	/**
	 * Roll the end date a save writes, before it is written.
	 *
	 * @param Event $event The OpenRegister pre-save event.
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-end-date-written-through-the-api-is-rolled-req-ipr-002
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectCreatingEvent === true) {
			$this->rollEndDate(event: $event, versions: ['new' => $event->getObject(), 'old' => null]);
			return;
		}

		if ($event instanceof ObjectUpdatingEvent === true) {
			$this->rollEndDate(event: $event, versions: ['new' => $event->getNewObject(), 'old' => $event->getOldObject()]);
		}

	}//end handle()

	/**
	 * Roll the end date when this save sets or changes it, or refuse the save.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent              $event    The pre-save event.
	 * @param array{new: ObjectEntity, old: ObjectEntity|null} $versions The object as it would be written (`new`)
	 *                                                                  and as stored (`old`).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-end-date-written-through-the-api-is-rolled-req-ipr-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function rollEndDate(ObjectCreatingEvent|ObjectUpdatingEvent $event, array $versions): void {
		['new' => $new, 'old' => $old] = $versions;
		if ($this->isTermSchema(object: $new) === false) {
			return;
		}

		$endDate = $this->writtenEndDate(new: $new, old: $old);
		if ($endDate === null) {
			return;
		}

		$end = $this->rolledOrRefused(event: $event, endDate: $endDate);
		if ($end === null || $end['at']->format('U.u') === $endDate->format('U.u')) {
			return;
		}

		$event->setModifiedData(array_merge($event->getModifiedData(), $this->rolledFields(end: $end, endDate: $endDate)));

	}//end rollEndDate()

	/**
	 * Roll the end date, or refuse the save and answer null when the calendar cannot be read.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event   The pre-save event.
	 * @param DateTimeImmutable                       $endDate The end date as written.
	 *
	 * @return array{at: DateTimeImmutable, unrolledAt: DateTimeImmutable|null, rolledBy: string|null}|null
	 *
	 * @spec openspec/changes/archive/2026-11-21-inspection-period-rolls-on-the-calendar/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-an-end-date-written-through-the-api-is-rolled-req-ipr-002
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function rolledOrRefused(ObjectCreatingEvent|ObjectUpdatingEvent $event, DateTimeImmutable $endDate): ?array {
		try {
			return $this->roll->roll(date: $endDate);
		} catch (TermRollUnavailableException $e) {
			$event->setErrors(['message' => $e->getMessage()]);
			$event->stopPropagation();
			return null;
		}
	}//end rolledOrRefused()

	/**
	 * The fields a rolled end date writes: the rolled date, the date as written and what rolled it.
	 *
	 * @param array{at: DateTimeInterface, rolledBy: mixed} $end     The roll's answer.
	 * @param DateTimeInterface                             $endDate The end date as written.
	 *
	 * @return array{endDate: string, unrolledEndDate: string, rolledBy: mixed} The fields.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function rolledFields(array $end, DateTimeInterface $endDate): array {
		return [
			'endDate' => $end['at']->format(DateTimeInterface::ATOM),
			'unrolledEndDate' => $endDate->format(DateTimeInterface::ATOM),
			'rolledBy' => $end['rolledBy'],
		];
	}//end rolledFields()

	/**
	 * The end date this save sets or changes, or null when it leaves it as stored
	 * or writes nothing that reads as a date.
	 *
	 * @param ObjectEntity $new The object as it would be written.
	 * @param ObjectEntity|null $old The object as stored.
	 *
	 * @return DateTimeImmutable|null The written end date.
	 */
	private function writtenEndDate(ObjectEntity $new, ?ObjectEntity $old): ?DateTimeImmutable {
		$written = self::endDateOf(object: $new);
		if ($written === null || self::isStored(old: $old, written: $written) === true) {
			return null;
		}

		return self::asUtcDate(written: $written);
	}//end writtenEndDate()

	/**
	 * The end date the object carries as written, or null when it carries no non-blank string.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return string|null
	 */
	private static function endDateOf(ObjectEntity $object): ?string {
		$written = ($object->getObject()['endDate'] ?? null);
		if (is_string($written) === false || trim($written) === '') {
			return null;
		}

		return $written;
	}//end endDateOf()

	/**
	 * Whether the stored object already carries exactly this end date.
	 *
	 * @param ObjectEntity|null $old     The object as stored.
	 * @param string            $written The end date as written.
	 *
	 * @return bool
	 */
	private static function isStored(?ObjectEntity $old, string $written): bool {
		return $old !== null && ($old->getObject()['endDate'] ?? null) === $written;
	}//end isStored()

	/**
	 * The written end date as a UTC date, or null when it does not read as a date.
	 *
	 * @param string $written The end date as written.
	 *
	 * @return DateTimeImmutable|null
	 */
	private static function asUtcDate(string $written): ?DateTimeImmutable {
		try {
			return new DateTimeImmutable($written, new DateTimeZone('UTC'));
		} catch (\Exception) {
			// Not a date: the schema's date-time format refuses it, not this listener.
			return null;
		}
	}//end asUtcDate()

	/**
	 * Whether an object lives in the inspection or the comment period schema.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return bool True for an inspection or a comment period.
	 */
	private function isTermSchema(ObjectEntity $object): bool {
		$schema = (string)$object->getSchema();
		if ($schema === '') {
			return false;
		}

		foreach (self::SCHEMA_KEYS as $key) {
			if ($schema === $this->config->getValueString('opencatalogi', $key, '')) {
				return true;
			}
		}

		return false;

	}//end isTermSchema()
}//end class
