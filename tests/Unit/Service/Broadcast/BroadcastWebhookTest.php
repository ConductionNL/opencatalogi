<?php

/**
 * Tests for the broadcast's OpenRegister webhook adapter.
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
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Broadcast;

use OCA\OpenCatalogi\Service\Broadcast\BroadcastWebhook;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * BroadcastWebhook keeps one shared per-target row and queues one delivery per peer.
 */
class BroadcastWebhookTest extends TestCase {

	private const PEER = 'https://peer.example.org/apps/opencatalogi/api/directory';

	private const AGENT = 'OpenCatalogi-Broadcast/2.1.93';

	/**
	 * A stored webhook row as OpenRegister's mapper returns it.
	 *
	 * @param int                  $id        The row id.
	 * @param bool                 $perTarget Whether the row is per target.
	 * @param array<string>        $events    The events it is subscribed to.
	 * @param array<string,string> $headers   Its headers.
	 * @param array<string,mixed>  $configuration Its configuration.
	 *
	 * @return object
	 */
	private function row(
		int $id,
		bool $perTarget,
		array $events,
		array $headers = ['User-Agent' => self::AGENT],
		array $configuration = ['perTargetDelivery' => true, 'payloadAsIs' => true],
	): object {
		return new class($id, $perTarget, $events, $headers, $configuration) {
			/**
			 * @param int                  $id        The row id.
			 * @param bool                 $perTarget Whether the row is per target.
			 * @param array<string>        $events    The events.
			 * @param array<string,string> $headers   The headers.
			 * @param array<string,mixed>  $configuration The configuration.
			 *
			 * @return void
			 */
			public function __construct(
				private int $id,
				private bool $perTarget,
				private array $events,
				private array $headers,
				private array $configuration,
			) {
			}

			/**
			 * The configuration.
			 *
			 * @return array
			 */
			public function getConfigurationArray(): array {
				return $this->configuration;
			}

			/**
			 * The row id.
			 *
			 * @return int
			 */
			public function getId(): int {
				return $this->id;
			}

			/**
			 * Whether the row is per target.
			 *
			 * @return bool
			 */
			public function deliversPerTarget(): bool {
				return $this->perTarget;
			}

			/**
			 * The events.
			 *
			 * @return array
			 */
			public function getEventsArray(): array {
				return $this->events;
			}

			/**
			 * The headers.
			 *
			 * @return array
			 */
			public function getHeadersArray(): array {
				return $this->headers;
			}
		};
	}//end row()

	/**
	 * A webhook mapper double that records creates and updates.
	 *
	 * @param array<int, array<object>> $finds   What each successive findForEvent() answers.
	 * @param bool                      $refuses Whether createFromArray() throws.
	 *
	 * @return object
	 */
	private function mapper(array $finds, bool $refuses = false): object {
		return new class($finds, $refuses) {
			/** @var list<array<string,mixed>> */
			public array $created = [];

			/** @var list<array{0:int,1:array<string,mixed>}> */
			public array $updated = [];

			/**
			 * @param array<int, array<object>> $finds   The answers.
			 * @param bool                      $refuses Whether a create throws.
			 *
			 * @return void
			 */
			public function __construct(private array $finds, private bool $refuses) {
			}

			/**
			 * The next answer.
			 *
			 * @param string $event The event.
			 *
			 * @return array
			 */
			public function findForEvent(string $event): array {
				return array_shift($this->finds) ?? [];
			}

			/**
			 * Record a create, or refuse it.
			 *
			 * @param array $data The fields.
			 *
			 * @return object
			 */
			public function createFromArray(array $data): object {
				if ($this->refuses === true) {
					throw new RuntimeException(message: 'duplicate');
				}

				$this->created[] = $data;
				return (object)['created' => true];
			}

			/**
			 * Record an update.
			 *
			 * @param int $id The row id.
			 * @param array $data The fields.
			 *
			 * @return object
			 */
			public function updateFromArray(int $id, array $data): object {
				$this->updated[] = [$id, $data];
				return (object)['updated' => $id];
			}
		};
	}//end mapper()

	/**
	 * The adapter over a container that answers the given mapper and service.
	 *
	 * @param object      $mapper  The webhook mapper double.
	 * @param object|null $service The webhook service double.
	 * @param object|null $logs    The webhook log mapper double.
	 *
	 * @return BroadcastWebhook
	 */
	private function adapter(object $mapper, ?object $service = null, ?object $logs = null): BroadcastWebhook {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => match ($id) {
				'OCA\OpenRegister\Db\WebhookMapper' => $mapper,
				'OCA\OpenRegister\Service\WebhookService' => $service ?? new \stdClass(),
				'OCA\OpenRegister\Db\WebhookLogMapper' => $logs ?? new \stdClass(),
			}
		);

		return new BroadcastWebhook(container: $container, logger: $this->createMock(originalClassName: LoggerInterface::class));
	}//end adapter()

	/**
	 * The first broadcast creates the shared row: per target, payload as is, the broadcast event, the User-Agent.
	 *
	 * @return void
	 */
	public function testTheFirstBroadcastCreatesTheSharedRow(): void {
		$mapper = $this->mapper(finds: [[]]);

		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT, allowPrivateTargets: false);

		$this->assertCount(expectedCount: 1, haystack: $mapper->created);
		$row = $mapper->created[0];
		$this->assertSame(expected: [BroadcastWebhook::EVENT], actual: $row['events']);
		$this->assertSame(
			expected: ['perTargetDelivery' => true, 'payloadAsIs' => true, 'allowPrivateTargets' => false],
			actual: $row['configuration']
		);
		$this->assertSame(expected: self::AGENT, actual: $row['headers']['User-Agent']);
		$this->assertSame(expected: 'POST', actual: $row['method']);
		$this->assertSame(expected: BroadcastWebhook::MAX_RETRIES, actual: $row['maxRetries']);
		$this->assertTrue(condition: $row['enabled']);
	}//end testTheFirstBroadcastCreatesTheSharedRow()

	/**
	 * An existing row is reused, and a catch-all or fixed-URL webhook is not mistaken for it.
	 *
	 * @return void
	 */
	public function testAnExistingRowIsReusedAndNoDuplicateIsCreated(): void {
		$shared = $this->row(id: 9, perTarget: true, events: [BroadcastWebhook::EVENT]);
		$mapper = $this->mapper(
			finds: [[
				$this->row(id: 1, perTarget: false, events: [BroadcastWebhook::EVENT]),
				$this->row(id: 2, perTarget: true, events: []),
				$shared,
			]]
		);

		$this->assertSame(expected: $shared, actual: $this->adapter(mapper: $mapper)->template(userAgent: self::AGENT, allowPrivateTargets: false));
		$this->assertSame(expected: [], actual: $mapper->created);
		$this->assertSame(expected: [], actual: $mapper->updated);
	}//end testAnExistingRowIsReusedAndNoDuplicateIsCreated()

	/**
	 * Two first broadcasts at once: the one whose create fails reads the row the other wrote.
	 *
	 * @return void
	 */
	public function testAConcurrentFirstCreateReadsTheWinnersRow(): void {
		$winner = $this->row(id: 4, perTarget: true, events: [BroadcastWebhook::EVENT]);
		$mapper = $this->mapper(finds: [[], [$winner]], refuses: true);

		$this->assertSame(expected: $winner, actual: $this->adapter(mapper: $mapper)->template(userAgent: self::AGENT, allowPrivateTargets: false));
	}//end testAConcurrentFirstCreateReadsTheWinnersRow()

	/**
	 * A create that fails while no row exists at all is not swallowed by template().
	 *
	 * @return void
	 */
	public function testAFailedCreateWithNoRowThrows(): void {
		$mapper = $this->mapper(finds: [[], []], refuses: true);

		$this->expectException(exception: RuntimeException::class);
		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT, allowPrivateTargets: false);
	}//end testAFailedCreateWithNoRowThrows()

	/**
	 * After an upgrade the row carries the new version's User-Agent.
	 *
	 * @return void
	 */
	public function testAnOlderUserAgentIsUpdated(): void {
		$mapper = $this->mapper(
			finds: [[$this->row(id: 9, perTarget: true, events: [BroadcastWebhook::EVENT], headers: ['User-Agent' => 'OpenCatalogi-Broadcast/2.0.0'])]]
		);

		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT, allowPrivateTargets: false);

		$this->assertCount(expectedCount: 1, haystack: $mapper->updated);
		$this->assertSame(expected: 9, actual: $mapper->updated[0][0]);
		$this->assertSame(expected: self::AGENT, actual: $mapper->updated[0][1]['headers']['User-Agent']);
	}//end testAnOlderUserAgentIsUpdated()

	/**
	 * On a rig that delegates its allowlisted peers the shared row is created allowing private targets.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 *
	 * @return void
	 */
	public function testARigCreatesTheRowAllowingPrivateTargets(): void {
		$mapper = $this->mapper(finds: [[]]);

		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT, allowPrivateTargets: true);

		$this->assertTrue(condition: $mapper->created[0]['configuration']['allowPrivateTargets']);
	}//end testARigCreatesTheRowAllowingPrivateTargets()

	/**
	 * The existing row follows the setting both ways, keeping its other configuration.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 *
	 * @return void
	 */
	public function testTheRowFollowsThePrivateTargetSetting(): void {
		$closed = $this->row(
			id: 9,
			perTarget: true,
			events: [BroadcastWebhook::EVENT],
			configuration: ['perTargetDelivery' => true, 'payloadAsIs' => true, 'note' => 'kept']
		);
		$opened = $this->mapper(finds: [[$closed]]);
		$this->adapter(mapper: $opened)->template(userAgent: self::AGENT, allowPrivateTargets: true);

		$this->assertCount(expectedCount: 1, haystack: $opened->updated);
		$this->assertSame(
			expected: ['configuration' => ['perTargetDelivery' => true, 'payloadAsIs' => true, 'allowPrivateTargets' => true, 'note' => 'kept']],
			actual: $opened->updated[0][1]
		);

		$open   = $this->row(
			id: 9,
			perTarget: true,
			events: [BroadcastWebhook::EVENT],
			configuration: ['perTargetDelivery' => true, 'payloadAsIs' => true, 'allowPrivateTargets' => true]
		);
		$closes = $this->mapper(finds: [[$open]]);
		$this->adapter(mapper: $closes)->template(userAgent: self::AGENT, allowPrivateTargets: false);

		$this->assertFalse(condition: $closes->updated[0][1]['configuration']['allowPrivateTargets']);
		$this->assertArrayNotHasKey(key: 'headers', array: $closes->updated[0][1]);
	}//end testTheRowFollowsThePrivateTargetSetting()

	/**
	 * Enqueue hands OpenRegister the row, the broadcast event with today's body, and the peer URL, once.
	 *
	 * @return void
	 */
	public function testEnqueueDispatchesOnceToThePeer(): void {
		if (class_exists('OCA\OpenRegister\Service\WebhookEvent') === false) {
			$this->markTestSkipped(message: 'OpenRegister is not next to the app, so its WebhookEvent cannot be built.');
		}

		$shared  = $this->row(id: 9, perTarget: true, events: [BroadcastWebhook::EVENT]);
		$service = new class {
			/** @var list<array{webhook: object, event: object, url: string}> */
			public array $calls = [];

			/**
			 * Record the call.
			 *
			 * @param object $webhook The row.
			 * @param object $event The event.
			 * @param string $url The peer.
			 *
			 * @return bool
			 */
			public function dispatchTo(object $webhook, object $event, string $url): bool {
				$this->calls[] = ['webhook' => $webhook, 'event' => $event, 'url' => $url];
				return true;
			}
		};
		$body = [
			'directory' => 'https://me.example.org/apps/opencatalogi/api/directory',
			'timestamp' => '2026-11-29T01:00:00+00:00',
			'source'    => 'opencatalogi',
		];

		$queued = $this->adapter(mapper: $this->mapper(finds: [[$shared]]), service: $service)
			->enqueue(url: self::PEER, payload: $body, userAgent: self::AGENT, allowPrivateTargets: false);

		$this->assertTrue(condition: $queued);
		$this->assertCount(expectedCount: 1, haystack: $service->calls);
		$this->assertSame(expected: $shared, actual: $service->calls[0]['webhook']);
		$this->assertSame(expected: self::PEER, actual: $service->calls[0]['url']);
		$this->assertSame(expected: BroadcastWebhook::EVENT, actual: $service->calls[0]['event']->name);
		$this->assertSame(expected: $body, actual: $service->calls[0]['event']->payload);
	}//end testEnqueueDispatchesOnceToThePeer()

	/**
	 * A refusal anywhere on the OpenRegister side answers false, so the caller delivers directly.
	 *
	 * @return void
	 */
	public function testARefusalAnswersFalse(): void {
		$mapper = $this->mapper(finds: [[], []], refuses: true);

		$queued = $this->adapter(mapper: $mapper)->enqueue(url: self::PEER, payload: [], userAgent: self::AGENT, allowPrivateTargets: false);

		$this->assertFalse(condition: $queued);
	}//end testARefusalAnswersFalse()

	/**
	 * Without the shared row there is nothing to report, and no row is created to report on.
	 *
	 * @return void
	 */
	public function testTheStatusWithoutARowIsEmpty(): void {
		$mapper = $this->mapper(finds: [[]]);

		$this->assertSame(expected: [], actual: $this->adapter(mapper: $mapper)->status());
		$this->assertSame(expected: [], actual: $mapper->created);
	}//end testTheStatusWithoutARowIsEmpty()

	/**
	 * The status reads the shared row's newest log rows, bounded, into one line per peer.
	 *
	 * @return void
	 */
	public function testTheStatusReadsTheRowsLog(): void {
		if (class_exists('OCA\OpenRegister\Kernel\Contracts\ListQuery') === false) {
			$this->markTestSkipped(message: 'OpenRegister is not next to the app, so its ListQuery cannot be built.');
		}

		$logs = new class {
			/** @var list<array{0:int,1:int}> */
			public array $reads = [];

			/**
			 * Record the read and answer one failed attempt.
			 *
			 * @param int    $webhookId The row id.
			 * @param object $page      The page.
			 *
			 * @return array
			 */
			public function findByWebhook(int $webhookId, object $page): array {
				$this->reads[] = [$webhookId, $page->limit];
				return [
					new class {
						/**
						 * The URL.
						 *
						 * @return string
						 */
						public function getUrl(): string {
							return 'https://peer.example.org/apps/opencatalogi/api/directory';
						}

						/**
						 * Not delivered.
						 *
						 * @return bool
						 */
						public function getSuccess(): bool {
							return false;
						}

						/**
						 * The attempt.
						 *
						 * @return int
						 */
						public function getAttempt(): int {
							return 3;
						}

						/**
						 * No retry left.
						 *
						 * @return null
						 */
						public function getNextRetryAt(): mixed {
							return null;
						}

						/**
						 * The error.
						 *
						 * @return string
						 */
						public function getErrorMessage(): string {
							return 'HTTP 503';
						}

						/**
						 * The status code.
						 *
						 * @return int
						 */
						public function getStatusCode(): int {
							return 503;
						}

						/**
						 * When.
						 *
						 * @return null
						 */
						public function getCreated(): mixed {
							return null;
						}
					},
				];
			}
		};
		$mapper = $this->mapper(finds: [[$this->row(id: 9, perTarget: true, events: [BroadcastWebhook::EVENT])]]);

		$lines = $this->adapter(mapper: $mapper, logs: $logs)->status();

		$this->assertSame(expected: [[9, BroadcastWebhook::STATUS_ROWS]], actual: $logs->reads);
		$this->assertCount(expectedCount: 1, haystack: $lines);
		$this->assertSame(expected: 'dead-letter', actual: $lines[0]['status']);
		$this->assertSame(expected: 'HTTP 503', actual: $lines[0]['lastError']);
	}//end testTheStatusReadsTheRowsLog()

	/**
	 * A log that cannot be read is no lines, not an error.
	 *
	 * @return void
	 */
	public function testAnUnreadableLogIsEmpty(): void {
		$mapper = $this->mapper(finds: [[$this->row(id: 9, perTarget: true, events: [BroadcastWebhook::EVENT])]]);

		$this->assertSame(expected: [], actual: $this->adapter(mapper: $mapper)->status());
	}//end testAnUnreadableLogIsEmpty()
	/**
	 * Against an OpenRegister that ships per-target webhook delivery, the
	 * adapter says it can take the broadcast.
	 *
	 * @return void
	 */
	public function testItIsAvailableWhenOpenRegisterDeliversPerTarget(): void {
		$this->assertTrue(condition: $this->adapter(mapper: new \stdClass())->available());
	}//end testItIsAvailableWhenOpenRegisterDeliversPerTarget()
}//end class
