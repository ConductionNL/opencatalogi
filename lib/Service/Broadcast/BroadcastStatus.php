<?php

/**
 * Where a peer's broadcast stands, read from OpenRegister's delivery log rows.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Broadcast
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Broadcast;

use DateTimeInterface;

/**
 * Turns delivery log rows (newest first) into one status line per peer.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */
final class BroadcastStatus {

	public const DELIVERED = 'delivered';

	public const RETRYING = 'retrying';

	public const DEAD_LETTER = 'dead-letter';

	/**
	 * The newest row per peer URL, as status lines, dead letters first.
	 *
	 * @param array<mixed> $logs OpenRegister WebhookLog rows, newest first.
	 *
	 * @return list<array{url: string, status: string, attempts: int, nextRetryAt: ?string, lastError: ?string, statusCode: ?int, at: ?string}>
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	public function latestPerPeer(array $logs): array {
		$lines = [];
		foreach ($logs as $log) {
			$url = $this->urlOf(log: $log);
			if ($url === '' || isset($lines[$url]) === true) {
				continue;
			}

			$lines[$url] = $this->line(log: $log, url: $url);
		}

		$lines = array_values($lines);
		// Stable: dead letters first, the newest-first order of the log kept within each group.
		$dead = fn (array $line): int => (int)($line['status'] === self::DEAD_LETTER);
		usort($lines, fn (array $left, array $right): int => $dead($right) <=> $dead($left));

		return $lines;
	}//end latestPerPeer()

	/**
	 * The peer URL of one log row, empty when the row is not an object.
	 *
	 * @param mixed $log The log row.
	 *
	 * @return string The URL.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	private function urlOf(mixed $log): string {
		if (is_object($log) === true) {
			return (string)$log->getUrl();
		}

		return '';
	}//end urlOf()

	/**
	 * One status line from one log row.
	 *
	 * @param object $log The WebhookLog row.
	 * @param string $url The peer URL it went to.
	 *
	 * @return array{url: string, status: string, attempts: int, nextRetryAt: ?string, lastError: ?string, statusCode: ?int, at: ?string}
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function line(object $log, string $url): array {
		$nextRetryAt = $this->iso(value: $log->getNextRetryAt());
		$status      = self::statusOf(log: $log, nextRetryAt: $nextRetryAt);
		$lastError   = self::lastErrorOf(log: $log, status: $status);

		return [
			'url'         => $url,
			'status'      => $status,
			'attempts'    => (int)$log->getAttempt(),
			'nextRetryAt' => $nextRetryAt,
			'lastError'   => $lastError,
			'statusCode'  => self::statusCodeOf(log: $log),
			'at'          => $this->iso(value: $log->getCreated()),
		];
	}//end line()

	/**
	 * The HTTP status the peer answered with.
	 *
	 * @param object $log The delivery log row.
	 *
	 * @return int|null The code, or null when none was recorded.
	 */
	private static function statusCodeOf(object $log): ?int {
		$statusCode = $log->getStatusCode();
		if ($statusCode === null) {
			return null;
		}

		return (int)$statusCode;
	}//end statusCodeOf()

	/**
	 * A delivery's status: delivered, retrying while a retry is planned, else dead-lettered.
	 *
	 * @param object      $log         The delivery log row.
	 * @param string|null $nextRetryAt The planned retry, or null.
	 *
	 * @return string The status.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function statusOf(object $log, ?string $nextRetryAt): string {
		if ((bool)$log->getSuccess() === true) {
			return self::DELIVERED;
		}

		if ($nextRetryAt !== null) {
			return self::RETRYING;
		}

		return self::DEAD_LETTER;
	}//end statusOf()

	/**
	 * The last error of a delivery that did not arrive, or null.
	 *
	 * @param object $log    The delivery log row.
	 * @param string $status The delivery's status.
	 *
	 * @return string|null The error.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function lastErrorOf(object $log, string $status): ?string {
		$lastError = null;
		if ($status !== self::DELIVERED) {
			$lastError = $log->getErrorMessage();
		}

		if ($lastError === null) {
			return null;
		}

		return (string)$lastError;
	}//end lastErrorOf()

	/**
	 * A date as ISO 8601, or null.
	 *
	 * @param mixed $value The date.
	 *
	 * @return string|null
	 */
	private function iso(mixed $value): ?string {
		if ($value instanceof DateTimeInterface === false) {
			return null;
		}

		return $value->format(DateTimeInterface::ATOM);
	}//end iso()
}//end class
