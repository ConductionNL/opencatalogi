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
			if (is_object($log) === false) {
				continue;
			}

			$url = (string)$log->getUrl();
			if ($url === '' || isset($lines[$url]) === true) {
				continue;
			}

			$lines[$url] = $this->line(log: $log, url: $url);
		}

		$lines = array_values($lines);
		// Stable: dead letters first, the newest-first order of the log kept within each group.
		usort(
			$lines,
			static fn (array $left, array $right): int => (int)($right['status'] === self::DEAD_LETTER) <=> (int)($left['status'] === self::DEAD_LETTER)
		);

		return $lines;
	}//end latestPerPeer()

	/**
	 * One status line from one log row.
	 *
	 * @param object $log The WebhookLog row.
	 * @param string $url The peer URL it went to.
	 *
	 * @return array{url: string, status: string, attempts: int, nextRetryAt: ?string, lastError: ?string, statusCode: ?int, at: ?string}
	 */
	private function line(object $log, string $url): array {
		$nextRetryAt = $this->iso(value: $log->getNextRetryAt());
		$status      = self::DEAD_LETTER;
		if ((bool)$log->getSuccess() === true) {
			$status = self::DELIVERED;
		} else if ($nextRetryAt !== null) {
			$status = self::RETRYING;
		}

		$lastError = null;
		if ($status !== self::DELIVERED) {
			$lastError = $log->getErrorMessage();
		}

		if ($lastError !== null) {
			$lastError = (string)$lastError;
		}

		$statusCode = $log->getStatusCode();
		if ($statusCode !== null) {
			$statusCode = (int)$statusCode;
		}

		return [
			'url'         => $url,
			'status'      => $status,
			'attempts'    => (int)$log->getAttempt(),
			'nextRetryAt' => $nextRetryAt,
			'lastError'   => $lastError,
			'statusCode'  => $statusCode,
			'at'          => $this->iso(value: $log->getCreated()),
		];
	}//end line()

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
