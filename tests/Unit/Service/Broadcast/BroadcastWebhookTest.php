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
 * @spec openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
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
	 *
	 * @return object
	 */
	private function row(int $id, bool $perTarget, array $events, array $headers = ['User-Agent' => self::AGENT]): object {
		return new class($id, $perTarget, $events, $headers) {
			/**
			 * @param int                  $id        The row id.
			 * @param bool                 $perTarget Whether the row is per target.
			 * @param array<string>        $events    The events.
			 * @param array<string,string> $headers   The headers.
			 */
			public function __construct(
				private int $id,
				private bool $perTarget,
				private array $events,
				private array $headers,
			) {
			}

			public function getId(): int {
				return $this->id;
			}

			public function deliversPerTarget(): bool {
				return $this->perTarget;
			}

			public function getEventsArray(): array {
				return $this->events;
			}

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
			 */
			public function __construct(private array $finds, private bool $refuses) {
			}

			public function findForEvent(string $event): array {
				return array_shift($this->finds) ?? [];
			}

			public function createFromArray(array $data): object {
				if ($this->refuses === true) {
					throw new RuntimeException('duplicate');
				}

				$this->created[] = $data;
				return (object)['created' => true];
			}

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
	 *
	 * @return BroadcastWebhook
	 */
	private function adapter(object $mapper, ?object $service = null): BroadcastWebhook {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => match ($id) {
				'OCA\OpenRegister\Db\WebhookMapper' => $mapper,
				'OCA\OpenRegister\Service\WebhookService' => $service ?? new \stdClass(),
			}
		);

		return new BroadcastWebhook($container, $this->createMock(LoggerInterface::class));
	}//end adapter()

	/**
	 * The first broadcast creates the shared row: per target, payload as is, the broadcast event, the User-Agent.
	 *
	 * @return void
	 */
	public function testTheFirstBroadcastCreatesTheSharedRow(): void {
		$mapper = $this->mapper(finds: [[]]);

		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT);

		$this->assertCount(1, $mapper->created);
		$row = $mapper->created[0];
		$this->assertSame([BroadcastWebhook::EVENT], $row['events']);
		$this->assertSame(['perTargetDelivery' => true, 'payloadAsIs' => true], $row['configuration']);
		$this->assertSame(self::AGENT, $row['headers']['User-Agent']);
		$this->assertSame('POST', $row['method']);
		$this->assertSame(BroadcastWebhook::MAX_RETRIES, $row['maxRetries']);
		$this->assertTrue($row['enabled']);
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

		$this->assertSame($shared, $this->adapter(mapper: $mapper)->template(userAgent: self::AGENT));
		$this->assertSame([], $mapper->created);
		$this->assertSame([], $mapper->updated);
	}//end testAnExistingRowIsReusedAndNoDuplicateIsCreated()

	/**
	 * Two first broadcasts at once: the one whose create fails reads the row the other wrote.
	 *
	 * @return void
	 */
	public function testAConcurrentFirstCreateReadsTheWinnersRow(): void {
		$winner = $this->row(id: 4, perTarget: true, events: [BroadcastWebhook::EVENT]);
		$mapper = $this->mapper(finds: [[], [$winner]], refuses: true);

		$this->assertSame($winner, $this->adapter(mapper: $mapper)->template(userAgent: self::AGENT));
	}//end testAConcurrentFirstCreateReadsTheWinnersRow()

	/**
	 * A create that fails while no row exists at all is not swallowed by template().
	 *
	 * @return void
	 */
	public function testAFailedCreateWithNoRowThrows(): void {
		$mapper = $this->mapper(finds: [[], []], refuses: true);

		$this->expectException(RuntimeException::class);
		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT);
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

		$this->adapter(mapper: $mapper)->template(userAgent: self::AGENT);

		$this->assertCount(1, $mapper->updated);
		$this->assertSame(9, $mapper->updated[0][0]);
		$this->assertSame(self::AGENT, $mapper->updated[0][1]['headers']['User-Agent']);
	}//end testAnOlderUserAgentIsUpdated()

	/**
	 * Enqueue hands OpenRegister the row, the broadcast event with today's body, and the peer URL, once.
	 *
	 * @return void
	 */
	public function testEnqueueDispatchesOnceToThePeer(): void {
		if (class_exists('OCA\OpenRegister\Service\WebhookEvent') === false) {
			$this->markTestSkipped('OpenRegister is not next to the app, so its WebhookEvent cannot be built.');
		}

		$shared  = $this->row(id: 9, perTarget: true, events: [BroadcastWebhook::EVENT]);
		$service = new class {
			/** @var list<array{webhook: object, event: object, url: string}> */
			public array $calls = [];

			public function dispatchTo(object $webhook, object $event, string $url): bool {
				$this->calls[] = ['webhook' => $webhook, 'event' => $event, 'url' => $url];
				return true;
			}
		};
		$body = ['directory' => 'https://me.example.org/apps/opencatalogi/api/directory', 'timestamp' => '2026-11-29T01:00:00+00:00', 'source' => 'opencatalogi'];

		$queued = $this->adapter(mapper: $this->mapper(finds: [[$shared]]), service: $service)
			->enqueue(url: self::PEER, payload: $body, userAgent: self::AGENT);

		$this->assertTrue($queued);
		$this->assertCount(1, $service->calls);
		$this->assertSame($shared, $service->calls[0]['webhook']);
		$this->assertSame(self::PEER, $service->calls[0]['url']);
		$this->assertSame(BroadcastWebhook::EVENT, $service->calls[0]['event']->name);
		$this->assertSame($body, $service->calls[0]['event']->payload);
	}//end testEnqueueDispatchesOnceToThePeer()

	/**
	 * A refusal anywhere on the OpenRegister side answers false, so the caller delivers directly.
	 *
	 * @return void
	 */
	public function testARefusalAnswersFalse(): void {
		$mapper = $this->mapper(finds: [[], []], refuses: true);

		$this->assertFalse($this->adapter(mapper: $mapper)->enqueue(url: self::PEER, payload: [], userAgent: self::AGENT));
	}//end testARefusalAnswersFalse()
}//end class
