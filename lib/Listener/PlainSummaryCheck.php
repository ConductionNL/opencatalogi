<?php

/**
 * OpenCatalogi Plain Summary Check.
 *
 * A plain language summary is only worth something with the reading level it
 * was written at, so a save that stores one with an empty level is refused
 * before it is written. The summary's provenance is the server's to write: a
 * save that changes the summary gets a fresh provenance naming the person who
 * saved it, and a save that tries to write the provenance itself gets the
 * stored one back.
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
 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\PlainSummaryDrafterInterface;
use OCA\OpenCatalogi\Contract\PlainSummaryProvenanceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Refuses a plain summary without a level, and keeps its provenance the server's.
 *
 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
 *
 * @template-implements IEventListener<Event>
 */
class PlainSummaryCheck implements IEventListener {

	/**
	 * The reading levels a plain summary can be written at.
	 */
	public const LEVELS = PlainSummaryDrafterInterface::LEVELS;

	/**
	 * The level a summary saved without naming one is written at.
	 */
	public const DEFAULT_LEVEL = 'B1';

	/**
	 * Constructor.
	 *
	 * @param PlainSummaryProvenanceInterface $provenance Builds the provenance, and holds an accepted one.
	 * @param IL10N $l10n Localisation.
	 * @param IRequest|null $request The request of the save, to tell an empty level from one not named.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly PlainSummaryProvenanceInterface $provenance,
		private readonly IL10N $l10n,
		private readonly ?IRequest $request = null,
	) {

	}//end __construct()

	/**
	 * Check the plain summary a save writes, before it is written.
	 *
	 * @param Event $event The OpenRegister pre-save event.
	 *
	 * @return void
	 *
	 * @psalm-suppress InvalidArgument OpenRegister events extend OCP Event.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectCreatingEvent === true) {
			$this->check(event: $event, versions: ['new' => $event->getObject(), 'old' => null]);
			return;
		}

		if ($event instanceof ObjectUpdatingEvent === true) {
			$this->check(event: $event, versions: ['new' => $event->getNewObject(), 'old' => $event->getOldObject()]);
		}

	}//end handle()

	/**
	 * Refuse a summary without a level, or stamp the provenance of this save.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 * @param array{new: ObjectEntity, old: ObjectEntity|null} $versions The object as it would be written, and as stored.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function check(ObjectCreatingEvent|ObjectUpdatingEvent $event, array $versions): void {
		$data = ($versions['new']->getObject() ?? []);
		$stored = ($versions['old']?->getObject() ?? []);
		if ($this->carriesPlainSummary(data: $data) === false && $this->carriesPlainSummary(data: $stored) === false) {
			return;
		}

		$text = $this->text(data: $data);
		$modified = $this->fixedLevel(text: $text, data: $data);
		if ($modified === null) {
			$this->refuse(event: $event);
			return;
		}

		$modified['plainSummaryProvenance'] = $this->provenanceOf(text: $text, stored: $stored);
		$this->modify(event: $event, data: $data, modified: $modified);

	}//end check()

	/**
	 * The data with its level fixed, or null when the request names an empty level next to a summary.
	 *
	 * @param string               $text The plain summary text.
	 * @param array<string, mixed> $data The data as it would be written.
	 *
	 * @return array<string, mixed>|null The fixed data, or null when the write is refused.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 */
	private function fixedLevel(string $text, array $data): ?array {
		if ($text !== '' && $this->requestNamesAnEmptyLevel() === true) {
			return null;
		}

		return $this->levelFix(text: $text, data: $data);
	}//end fixedLevel()

	/**
	 * The level this save needs: the default for a summary without one, nothing
	 * when the level is valid or there is no summary, null for an unknown level.
	 *
	 * @param string $text The summary this save writes.
	 * @param array<string, mixed> $data The object as it would be written.
	 *
	 * @return array<string, string>|null The level to add, or null to refuse the save.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 */
	private function levelFix(string $text, array $data): ?array {
		if ($text === '') {
			return [];
		}

		if (array_key_exists('plainSummaryLevel', $data) === false) {
			return ['plainSummaryLevel' => self::DEFAULT_LEVEL];
		}

		if (in_array($data['plainSummaryLevel'], self::LEVELS, true) === false) {
			return null;
		}

		return [];

	}//end levelFix()

	/**
	 * Whether the save's own request names the level and leaves it empty.
	 *
	 * The schema's default (B1) fills an empty level before this listener runs, so
	 * an empty level is told from one the caller did not name by reading the
	 * request; a save without a request (a background job) is not judged here.
	 *
	 * @return bool True when the request carries `plainSummaryLevel` empty or null.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 */
	private function requestNamesAnEmptyLevel(): bool {
		if ($this->request === null) {
			return false;
		}

		$params = $this->request->getParams();
		if (array_key_exists('plainSummaryLevel', $params) === false) {
			return false;
		}

		$level = $params['plainSummaryLevel'];

		return $level === null || (is_string($level) === true && trim($level) === '');

	}//end requestNamesAnEmptyLevel()

	/**
	 * Write the modified fields onto the event, unless they change nothing.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 * @param array<string, mixed> $data The object as it would be written.
	 * @param array<string, mixed> $modified The level and provenance this save stores.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-plain-language-and-translation/specs/publications/spec.md#requirement-a-publication-carries-a-plain-language-summary-with-its-level-req-ppl-001
	 */
	private function modify(ObjectCreatingEvent|ObjectUpdatingEvent $event, array $data, array $modified): void {
		if (($data['plainSummaryProvenance'] ?? null) === $modified['plainSummaryProvenance'] && count($modified) === 1) {
			return;
		}

		$event->setModifiedData(array_merge($event->getModifiedData(), $modified));

	}//end modify()

	/**
	 * The provenance this save stores.
	 *
	 * Held by the accept route for this text, else a fresh person provenance
	 * when the text changed, else what is stored: a caller never writes it.
	 *
	 * @param string $text The summary this save writes.
	 * @param array<string, mixed> $stored The object as stored.
	 *
	 * @return array<string, mixed>|null The provenance, or null without a summary.
	 */
	private function provenanceOf(string $text, array $stored): ?array {
		if ($text === '') {
			return null;
		}

		return ($this->provenance->take(text: $text)
			?? $this->storedProvenance(text: $text, stored: $stored)
			?? $this->provenance->acceptedNow(generatedBy: 'person'));

	}//end provenanceOf()

	/**
	 * The stored provenance, while the text it belongs to is unchanged.
	 *
	 * @param string $text The summary this save writes.
	 * @param array<string, mixed> $stored The object as stored.
	 *
	 * @return array<string, mixed>|null The stored provenance, or null when the text changed.
	 */
	private function storedProvenance(string $text, array $stored): ?array {
		$storedProvenance = ($stored['plainSummaryProvenance'] ?? null);
		if ($text !== $this->text(data: $stored) || is_array($storedProvenance) === false) {
			return null;
		}

		return $storedProvenance;

	}//end storedProvenance()

	/**
	 * Whether an object carries any of the plain summary fields.
	 *
	 * @param array<string, mixed> $data The object.
	 *
	 * @return bool True when it does.
	 */
	private function carriesPlainSummary(array $data): bool {
		return array_key_exists('plainSummary', $data) === true
			|| array_key_exists('plainSummaryProvenance', $data) === true;

	}//end carriesPlainSummary()

	/**
	 * The plain summary of an object, trimmed.
	 *
	 * @param array<string, mixed> $data The object.
	 *
	 * @return string The summary, empty when there is none.
	 */
	private function text(array $data): string {
		$text = ($data['plainSummary'] ?? '');
		if (is_string($text) === false) {
			return '';
		}

		return trim($text);

	}//end text()

	/**
	 * Refuse the save, naming the level.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The pre-save event.
	 *
	 * @return void
	 */
	private function refuse(ObjectCreatingEvent|ObjectUpdatingEvent $event): void {
		$event->setErrors(
			[
				'message' => $this->l10n->t('A plain language summary needs its reading level (plainSummaryLevel): A2, B1 or B2.'),
				'property' => 'plainSummaryLevel',
			]
		);
		$event->stopPropagation();

	}//end refuse()
}//end class
