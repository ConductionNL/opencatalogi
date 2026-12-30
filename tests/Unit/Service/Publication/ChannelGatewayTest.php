<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Harvest\IntegriqSourceReader;
use OCA\OpenCatalogi\Service\Publication\ChannelGateway;
use OCA\OpenCatalogi\Service\Publication\ChannelHandOver;
use OCA\OpenCatalogi\Service\Publication\IndexUnreachableException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the gateway a national channel delivery goes through.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\ChannelGateway
 */
class ChannelGatewayTest extends TestCase {

	/**
	 * Build the gateway over a container and a logger.
	 *
	 * @param ContainerInterface|null $container The container, or one that has nothing.
	 * @param LoggerInterface|null    $logger    The logger.
	 *
	 * @return ChannelGateway
	 */
	private function gateway(?ContainerInterface $container=null, ?LoggerInterface $logger=null): ChannelGateway {
		return new ChannelGateway(
			$container ?? $this->createMock(ContainerInterface::class),
			$logger ?? $this->createMock(LoggerInterface::class)
		);
	}

	/**
	 * A hand-over to a channel.
	 *
	 * @param object|null $source The integriq source.
	 *
	 * @return ChannelHandOver
	 */
	private function handOver(?object $source=null): ChannelHandOver {
		$handOver = new ChannelHandOver();
		$handOver->channel = 'national';
		$handOver->endpoint = '/notices';
		$handOver->payload = ['id' => 'p1'];
		$handOver->source = ($source ?? new \stdClass());

		return $handOver;
	}

	/**
	 * An event that answers a refusal and a delivery.
	 *
	 * @param mixed $refusal  The refusal.
	 * @param mixed $delivery The delivery.
	 *
	 * @return object
	 */
	private function event(mixed $refusal, mixed $delivery): object {
		return new class($refusal, $delivery) {

			/**
			 * @param mixed $refusal  The refusal.
			 * @param mixed $delivery The delivery.
			 */
			public function __construct(private mixed $refusal, private mixed $delivery) {
			}

			/**
			 * @return mixed
			 */
			public function getRefusal(): mixed {
				return $this->refusal;
			}

			/**
			 * @return mixed
			 */
			public function getDelivery(): mixed {
				return $this->delivery;
			}
		};
	}

	/**
	 * A delivery the channel took is handed back.
	 *
	 * @return void
	 */
	public function testAcknowledgedDeliveryReturnsTheDelivery(): void {
		$delivery = ['delivered' => true, 'identifier' => 'x'];

		$this->assertSame($delivery, $this->gateway()->acknowledgedDelivery($this->event(null, $delivery)));
	}

	/**
	 * A refusal, a missing delivery and a delivery not taken are each unreachable.
	 *
	 * @return void
	 */
	public function testAcknowledgedDeliveryRefusesWhatWasNotTaken(): void {
		$gateway = $this->gateway();
		$cases = [
			'refused the notice (E1): too big' => $this->event(['code' => 'E1', 'reason' => 'too big'], null),
			'No integriq gateway took the notice' => $this->event(null, null),
			'did not take the notice: busy' => $this->event(null, ['delivered' => false, 'reason' => 'busy']),
		];

		foreach ($cases as $expected => $event) {
			try {
				$gateway->acknowledgedDelivery($event);
				$this->fail('Expected a refusal for ' . $expected);
			} catch (IndexUnreachableException $e) {
				$this->assertStringContainsString($expected, $e->getMessage());
			}
		}
	}

	/**
	 * The identifier is the first of the known keys that holds a value.
	 *
	 * @return void
	 */
	public function testIdentifierOfReadsTheKnownKeys(): void {
		$gateway = $this->gateway();

		$this->assertSame('A', $gateway->identifierOf('{"identificatie":"A","id":"C"}'));
		$this->assertSame('B', $gateway->identifierOf('{"identifier":"B"}'));
		$this->assertSame('7', $gateway->identifierOf('{"id":7}'));
		$this->assertNull($gateway->identifierOf('{"id":""}'));
		$this->assertNull($gateway->identifierOf('{"other":"x"}'));
		$this->assertNull($gateway->identifierOf('not json'));
	}

	/**
	 * A plain answer body is acknowledged as it is.
	 *
	 * @return void
	 */
	public function testAcknowledgedAnswerReturnsABody(): void {
		$this->assertSame('{"id":"1"}', $this->gateway()->acknowledgedAnswer($this->handOver(), '{"id":"1"}'));
	}

	/**
	 * A log object with a good status gives its body, and an error status refuses.
	 *
	 * @return void
	 */
	public function testAcknowledgedAnswerReadsTheStatusOfACallLog(): void {
		$log = static fn (int $status, string $body): object => new class($status, $body) {

			/**
			 * @param int    $status The status.
			 * @param string $body   The body.
			 */
			public function __construct(private int $status, private string $body) {
			}

			/**
			 * @return array
			 */
			public function getObject(): array {
				return ['response' => ['statusCode' => $this->status, 'body' => $this->body]];
			}
		};
		$gateway = $this->gateway();

		$this->assertSame('done', $gateway->acknowledgedAnswer($this->handOver(), $log(201, 'done')));

		$this->expectException(IndexUnreachableException::class);
		$this->expectExceptionMessage('answered HTTP 503');
		$gateway->acknowledgedAnswer($this->handOver(), $log(503, 'down'));
	}

	/**
	 * An empty answer is not an acknowledgement.
	 *
	 * @return void
	 */
	public function testAcknowledgedAnswerRefusesAnEmptyAnswer(): void {
		$this->expectException(IndexUnreachableException::class);
		$this->expectExceptionMessage('answered nothing');

		$this->gateway()->acknowledgedAnswer($this->handOver(), '   ');
	}

	/**
	 * The first installed service is the gateway, and none installed is unreachable.
	 *
	 * @return void
	 */
	public function testGatewayIsTheFirstInstalledService(): void {
		$found = new \stdClass();
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($found): object {
				if ($id === 'second') {
					return $found;
				}

				throw new \RuntimeException('not installed');
			}
		);

		$this->assertSame($found, $this->gateway($container)->gateway(['first', 'second', 'third']));

		$this->expectException(IndexUnreachableException::class);
		$this->expectExceptionMessage('No gateway is installed');
		$this->gateway()->gateway([]);
	}

	/**
	 * The channel source is found by slug, and an unknown slug is unreachable.
	 *
	 * @return void
	 */
	public function testChannelSourceIsFoundBySlug(): void {
		$source = new \stdClass();
		$store = new class($source) {

			/**
			 * @param object $source The source that exists.
			 */
			public function __construct(private object $source) {
			}

			/**
			 * @param string $slug The slug.
			 *
			 * @return object|null
			 */
			public function findSourceBySlug(string $slug): ?object {
				return ($slug === 'known') ? $this->source : null;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(IntegriqSourceReader::SOURCE_STORES[0])->willReturn($store);
		$gateway = $this->gateway($container);

		$this->assertSame($source, $gateway->channelSource('national', 'known'));

		$this->expectException(IndexUnreachableException::class);
		$this->expectExceptionMessage('"missing" set for the channel "national" does not exist');
		$gateway->channelSource('national', 'missing');
	}

	/**
	 * The hand-over is posted as JSON, and a failing call is logged and made unreachable.
	 *
	 * @return void
	 */
	public function testCallGatewayPostsTheJsonAndWrapsAFailure(): void {
		$source = new \stdClass();
		$calls = new class {

			/**
			 * @var array
			 */
			public array $seen = [];

			/**
			 * @var bool
			 */
			public bool $fail = false;

			/**
			 * @param object $source   The source.
			 * @param string $endpoint The endpoint.
			 * @param string $method   The method.
			 * @param array  $config   The call config.
			 *
			 * @return string
			 */
			public function call(object $source, string $endpoint, string $method, array $config): string {
				$this->seen = [$endpoint, $method, $config];
				if ($this->fail === true) {
					throw new \RuntimeException('connection refused');
				}

				return 'sent';
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(IntegriqSourceReader::CALL_SERVICES[0])->willReturn($calls);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('connection refused'));
		$gateway = $this->gateway($container, $logger);

		$this->assertSame('sent', $gateway->callGateway($this->handOver($source)));
		$this->assertSame(
			['/notices', 'POST', ['body' => '{"id":"p1"}', 'headers' => ['Content-Type' => 'application/json']]],
			$calls->seen
		);

		$calls->fail = true;
		$this->expectException(IndexUnreachableException::class);
		$this->expectExceptionMessage('could not be reached: connection refused');
		$gateway->callGateway($this->handOver($source));
	}
}
