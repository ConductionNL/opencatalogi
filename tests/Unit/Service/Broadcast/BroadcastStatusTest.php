<?php

/**
 * Tests for the per-peer broadcast status lines.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Broadcast
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Broadcast;

use DateTime;
use OCA\OpenCatalogi\Service\Broadcast\BroadcastStatus;
use PHPUnit\Framework\TestCase;

/**
 * BroadcastStatus reads the newest log row per peer and puts dead letters first.
 */
class BroadcastStatusTest extends TestCase {

	/**
	 * A delivery log row as OpenRegister's WebhookLog answers it.
	 *
	 * @param string      $url        The peer URL.
	 * @param bool        $success    Whether the attempt succeeded.
	 * @param int         $attempt    The attempt number.
	 * @param string|null $nextRetry  When the next retry is due, or null.
	 * @param string|null $error      The error message.
	 * @param string      $created    When the attempt was made.
	 * @param int|null    $statusCode The receiver's status code.
	 *
	 * @return object
	 */
	private function log(
		string $url,
		bool $success,
		int $attempt,
		?string $nextRetry,
		?string $error,
		string $created,
		?int $statusCode = null
	): object {
		return new class($url, $success, $attempt, $nextRetry, $error, $created, $statusCode) {
			/**
			 * The row.
			 *
			 * @param string      $url        The peer URL.
			 * @param bool        $success    Whether it succeeded.
			 * @param int         $attempt    The attempt.
			 * @param string|null $nextRetry  The next retry.
			 * @param string|null $error      The error.
			 * @param string      $created    When.
			 * @param int|null    $statusCode The status code.
			 *
			 * @return void
			 */
			public function __construct(
				private string $url,
				private bool $success,
				private int $attempt,
				private ?string $nextRetry,
				private ?string $error,
				private string $created,
				private ?int $statusCode,
			) {
			}

			/**
			 * The URL.
			 *
			 * @return string
			 */
			public function getUrl(): string {
				return $this->url;
			}

			/**
			 * Whether it succeeded.
			 *
			 * @return bool
			 */
			public function getSuccess(): bool {
				return $this->success;
			}

			/**
			 * The attempt.
			 *
			 * @return int
			 */
			public function getAttempt(): int {
				return $this->attempt;
			}

			/**
			 * The next retry.
			 *
			 * @return DateTime|null
			 */
			public function getNextRetryAt(): ?DateTime {
				if ($this->nextRetry === null) {
					return null;
				}

				return new DateTime(datetime: $this->nextRetry);
			}

			/**
			 * The error.
			 *
			 * @return string|null
			 */
			public function getErrorMessage(): ?string {
				return $this->error;
			}

			/**
			 * The status code.
			 *
			 * @return int|null
			 */
			public function getStatusCode(): ?int {
				return $this->statusCode;
			}

			/**
			 * When.
			 *
			 * @return DateTime
			 */
			public function getCreated(): DateTime {
				return new DateTime(datetime: $this->created);
			}
		};
	}//end log()

	/**
	 * Each peer gets one line from its newest row, and a dead letter comes first.
	 *
	 * @return void
	 */
	public function testTheNewestRowPerPeerIsShownWithDeadLettersFirst(): void {
		$logs = [
			$this->log(
				url: 'https://a.example/dir',
				success: true,
				attempt: 2,
				nextRetry: null,
				error: null,
				created: '2026-11-29T01:30:00+00:00',
				statusCode: 200
			),
			$this->log(
				url: 'https://b.example/dir',
				success: false,
				attempt: 1,
				nextRetry: '2026-11-29T01:35:00+00:00',
				error: 'timeout',
				created: '2026-11-29T01:29:00+00:00'
			),
			$this->log(
				url: 'https://a.example/dir',
				success: false,
				attempt: 1,
				nextRetry: '2026-11-29T01:25:00+00:00',
				error: 'refused',
				created: '2026-11-29T01:20:00+00:00'
			),
			$this->log(
				url: 'https://c.example/dir',
				success: false,
				attempt: 3,
				nextRetry: null,
				error: 'HTTP 503',
				created: '2026-11-29T01:10:00+00:00',
				statusCode: 503
			),
		];

		$lines = (new BroadcastStatus())->latestPerPeer(logs: $logs);

		$this->assertSame(
			expected: [
				['https://c.example/dir', BroadcastStatus::DEAD_LETTER, 3, 'HTTP 503', 503],
				['https://a.example/dir', BroadcastStatus::DELIVERED, 2, null, 200],
				['https://b.example/dir', BroadcastStatus::RETRYING, 1, 'timeout', null],
			],
			actual: array_map(
				static fn (array $line): array => [$line['url'], $line['status'], $line['attempts'], $line['lastError'], $line['statusCode']],
				$lines
			)
		);
		$this->assertSame(expected: '2026-11-29T01:35:00+00:00', actual: $lines[2]['nextRetryAt']);
		$this->assertNull(actual: $lines[1]['nextRetryAt']);
		$this->assertSame(expected: '2026-11-29T01:10:00+00:00', actual: $lines[0]['at']);
	}//end testTheNewestRowPerPeerIsShownWithDeadLettersFirst()

	/**
	 * Rows that are not objects or carry no URL are left out; no rows is no lines.
	 *
	 * @return void
	 */
	public function testUnreadableRowsAreLeftOut(): void {
		$status = new BroadcastStatus();

		$this->assertSame(expected: [], actual: $status->latestPerPeer(logs: []));
		$this->assertSame(
			expected: [],
			actual: $status->latestPerPeer(
				logs: ['row', $this->log(url: '', success: true, attempt: 1, nextRetry: null, error: null, created: '2026-11-29T01:00:00+00:00')]
			)
		);
	}//end testUnreadableRowsAreLeftOut()
}//end class
