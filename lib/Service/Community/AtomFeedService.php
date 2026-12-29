<?php

/**
 * OpenCatalogi Atom Feed Service.
 *
 * A catalogue's activity as an Atom feed: its published and updated records
 * plus its notices, readable without an account by a ketenpartner who wants to
 * watch without a webhook.
 *
 * The feed carries exactly what an anonymous reader may read and no more: the
 * publication schema's own read rules decide, inside the catalogue, the same
 * check as `/api/{catalogSlug}`. A feed with its own idea of what is public is
 * a second access decision, and two access decisions disagree eventually.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Community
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
 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Community;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Contract\AtomFeedServiceInterface;

/**
 * Builds a catalogue's Atom feed from what an anonymous reader may read.
 *
 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
 */
class AtomFeedService implements AtomFeedServiceInterface {

	/**
	 * Constructor.
	 *
	 * @param NoticeBoardService $noticeService The notice board rules.
	 */
	public function __construct(
		private readonly NoticeBoardService $noticeService,
	) {

	}//end __construct()

	/**
	 * The entries a catalogue's feed carries.
	 *
	 * The records are what an anonymous reader may read inside the catalogue:
	 * OpenRegister applied the publication schema's own read rules before they
	 * reached this method (CatalogueFeedReader::read()),
	 * so a draft is absent because no public rule admits it. This method only
	 * shapes entries and drops notices outside their period.
	 *
	 * @param array<int, mixed> $records The records an anonymous reader may read.
	 * @param array<int, mixed> $notices The catalogue's notices.
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return array<int, array<string, mixed>> The entries.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 */
	public function entries(array $records, array $notices, ?DateTimeInterface $now = null): array {
		$entries = [];
		foreach ($records as $record) {
			$entries[] = self::recordEntry(record: $record);
		}

		foreach ($notices as $notice) {
			$entries[] = $this->noticeEntry(notice: $notice, now: $now);
		}

		return array_values(array_filter($entries, static fn (?array $entry): bool => $entry !== null));
	}//end entries()

	/**
	 * One record as a feed entry, or null when it is not a record.
	 *
	 * @param mixed $record The record.
	 *
	 * @return array<string, string>|null The entry.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function recordEntry(mixed $record): ?array {
		if (is_array($record) === false) {
			return null;
		}

		$self = self::selfOf(record: $record);

		return [
			'kind' => 'record',
			'id' => (string)($record['id'] ?? ($self['id'] ?? '')),
			'title' => (string)($record['title'] ?? ($self['name'] ?? '')),
			'updated' => (string)($self['updated'] ?? ($record['publicationDate'] ?? '')),
			'summary' => (string)($record['summary'] ?? ($record['description'] ?? '')),
		];
	}//end recordEntry()

	/**
	 * The `@self` block of a record, or an empty one.
	 *
	 * @param array<string, mixed> $record The record.
	 *
	 * @return array<string, mixed>
	 */
	private static function selfOf(array $record): array {
		if (is_array($record['@self'] ?? null) === true) {
			return $record['@self'];
		}

		return [];
	}//end selfOf()

	/**
	 * One notice as a feed entry, or null when it is not a notice or outside its period.
	 *
	 * @param mixed                  $notice The notice.
	 * @param DateTimeInterface|null $now    The moment; defaults to now.
	 *
	 * @return array<string, string>|null The entry.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function noticeEntry(mixed $notice, ?DateTimeInterface $now): ?array {
		if (is_array($notice) === false || $this->noticeService->isCurrent(notice: $notice, now: $now) === false) {
			return null;
		}

		return [
			'kind' => 'notice',
			'id' => (string)($notice['id'] ?? ''),
			'title' => (string)($notice['title'] ?? ''),
			'updated' => (string)($notice['startDate'] ?? ''),
			'summary' => (string)($notice['body'] ?? ''),
		];
	}//end noticeEntry()

	/**
	 * The notices posted on the boards of one catalogue.
	 *
	 * A notice names its board, and a board names its catalogue. A notice on
	 * another catalogue's board, or on a board that no longer exists, is not
	 * this catalogue's.
	 *
	 * @param string $catalogId The catalogue's id.
	 * @param array<int, mixed> $boards Every notice board.
	 * @param array<int, mixed> $notices Every notice.
	 *
	 * @return array<int, array<string, mixed>> The catalogue's notices.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function noticesOfCatalogue(string $catalogId, array $boards, array $notices): array {
		if ($catalogId === '') {
			return [];
		}

		return self::noticesOn(boardIds: self::boardIdsOf(catalogId: $catalogId, boards: $boards), notices: $notices);

	}//end noticesOfCatalogue()

	/**
	 * The ids of the notice boards of one catalogue, as keys.
	 *
	 * @param string            $catalogId The catalogue's id, not empty.
	 * @param array<int, mixed> $boards    Every notice board.
	 *
	 * @return array<string, true> The catalogue's board ids.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function boardIdsOf(string $catalogId, array $boards): array {
		$boardIds = [];
		foreach ($boards as $board) {
			if (is_array($board) === true && (string)($board['catalog'] ?? '') === $catalogId) {
				$boardIds[(string)($board['id'] ?? '')] = true;
			}
		}

		unset($boardIds['']);

		return $boardIds;

	}//end boardIdsOf()

	/**
	 * The notices posted on one of the given boards.
	 *
	 * @param array<string, true> $boardIds The board ids, as keys.
	 * @param array<int, mixed>   $notices  Every notice.
	 *
	 * @return array<int, array<string, mixed>> The notices on those boards.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function noticesOn(array $boardIds, array $notices): array {
		$kept = [];
		foreach ($notices as $notice) {
			if (is_array($notice) === true && isset($boardIds[(string)($notice['board'] ?? '')]) === true) {
				$kept[] = $notice;
			}
		}

		return $kept;

	}//end noticesOn()

	/**
	 * The feed as Atom.
	 *
	 * Everything that came from an entry is escaped. The feed is assembled from
	 * records an anonymous reader may already read, so the escaping is about
	 * markup and not about access.
	 *
	 * @param array{catalogTitle: string, selfUrl: string, entries: array<int, array<string, mixed>>} $feed The catalogue's
	 *        title, the feed's own URL and the entries.
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return string The Atom document.
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-catalogues-activity-is-published-as-a-feed-req-pcs-105
	 */
	public function toAtom(array $feed, ?DateTimeInterface $now = null): string {
		$selfUrl = $feed['selfUrl'];
		$moment  = self::feedMoment(now: $now);
		$lines   = self::feedHeader(catalogTitle: $feed['catalogTitle'], selfUrl: $selfUrl, moment: $moment);

		foreach ($feed['entries'] as $entry) {
			$entry['updated'] = self::atomMoment(value: trim((string)($entry['updated'] ?? '')), fallback: $moment);
			array_push($lines, ...self::entryLines(entry: $entry, selfUrl: $selfUrl));
		}

		$lines[] = '</feed>';

		return implode("\n", $lines) . "\n";
	}//end toAtom()

	/**
	 * The feed's moment: the given one, or now in UTC.
	 *
	 * @param DateTimeInterface|null $now The moment, when given.
	 *
	 * @return DateTimeImmutable The moment.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function feedMoment(?DateTimeInterface $now): DateTimeImmutable {
		if ($now !== null) {
			return new DateTimeImmutable($now->format('Y-m-d\\TH:i:s.uP'));
		}

		return new DateTimeImmutable('now', new DateTimeZone('UTC'));
	}//end feedMoment()

	/**
	 * The feed's XML declaration, opening tag and title, id, self link and updated lines.
	 *
	 * @param string            $catalogTitle The catalogue's title.
	 * @param string            $selfUrl      The feed's own URL.
	 * @param DateTimeImmutable $moment       The feed's moment.
	 *
	 * @return list<string> The lines.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function feedHeader(string $catalogTitle, string $selfUrl, DateTimeImmutable $moment): array {
		return [
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<feed xmlns="http://www.w3.org/2005/Atom">',
			'  <title>' . self::escape(value: $catalogTitle) . '</title>',
			'  <id>' . self::escape(value: $selfUrl) . '</id>',
			'  <link rel="self" href="' . self::escape(value: $selfUrl) . '"/>',
			'  <updated>' . $moment->format(DateTimeInterface::ATOM) . '</updated>',
		];
	}//end feedHeader()

	/**
	 * A value escaped for XML text and attributes.
	 *
	 * @param string $value The value.
	 *
	 * @return string The escaped value.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function escape(string $value): string {
		return htmlspecialchars($value, (ENT_XML1 | ENT_QUOTES), 'UTF-8');
	}//end escape()

	/**
	 * An entry's moment in Atom form; the feed's own moment when it is empty or unreadable.
	 *
	 * @param string            $value    The entry's moment, trimmed.
	 * @param DateTimeImmutable $fallback The feed's moment.
	 *
	 * @return string The moment, as Atom.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function atomMoment(string $value, DateTimeImmutable $fallback): string {
		if ($value === '') {
			return $fallback->format(DateTimeInterface::ATOM);
		}

		try {
			return (new DateTimeImmutable($value))->format(DateTimeInterface::ATOM);
		} catch (\Throwable $e) {
			return $fallback->format(DateTimeInterface::ATOM);
		}
	}//end atomMoment()

	/**
	 * The Atom lines of one entry, everything that came from it escaped.
	 *
	 * @param array<string, mixed> $entry   The entry, its `updated` already in Atom form.
	 * @param string               $selfUrl The feed's own URL.
	 *
	 * @return list<string> The lines.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function entryLines(array $entry, string $selfUrl): array {
		return [
			'  <entry>',
			'    <title>' . self::escape(value: (string)($entry['title'] ?? '')) . '</title>',
			'    <id>' . self::escape(value: $selfUrl . '#' . (string)($entry['id'] ?? '')) . '</id>',
			'    <updated>' . $entry['updated'] . '</updated>',
			'    <category term="' . self::escape(value: (string)($entry['kind'] ?? 'record')) . '"/>',
			'    <summary>' . self::escape(value: (string)($entry['summary'] ?? '')) . '</summary>',
			'  </entry>',
		];
	}//end entryLines()
}//end class
