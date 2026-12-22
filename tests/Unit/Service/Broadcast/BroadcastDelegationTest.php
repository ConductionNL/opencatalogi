<?php

/**
 * Tests for handing a broadcast to OpenRegister's webhook delivery.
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

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use OCA\OpenCatalogi\Service\Broadcast\BroadcastResult;
use OCA\OpenCatalogi\Service\Broadcast\BroadcastWebhook;
use OCA\OpenCatalogi\Service\BroadcastService;
use OCA\OpenCatalogi\Service\Federation\FederationHostPolicy;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * EnqueueBroadcast() queues on OpenRegister when it can, and delivers directly when it cannot.
 */
class BroadcastDelegationTest extends TestCase {

	private const PEER = 'https://203.0.113.10/directory';

	private const SELF = 'https://self.example.com/api/directory';

	/**
	 * The mocked HTTP client of the direct delivery.
	 *
	 * @var Client&MockObject
	 */
	private Client&MockObject $client;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh doubles per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->client = $this->createMock(originalClassName: Client::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);
	}//end setUp()

	/**
	 * A service whose container answers the given adapter, with the mocked client.
	 *
	 * @param BroadcastWebhook|null $webhook The adapter double, or null for none.
	 * @param array<string, string> $values  App-config values by key; any other key answers its default.
	 * @param \Throwable|null $lookupFailure What the container throws instead of answering, or null.
	 *
	 * @return BroadcastService
	 */
	private function service(?BroadcastWebhook $webhook, array $values = [], ?\Throwable $lookupFailure = null): BroadcastService {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $values[$key] ?? $default
		);
		$config->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => $default
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		if ($lookupFailure !== null) {
			$container->method('get')->willThrowException($lookupFailure);
		} else {
			$container->method('get')->willReturn($webhook);
		}
		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('getAppInfo')->willReturn(['version' => '2.1.93']);

		$service = new BroadcastService(
			urlGenerator: $this->createMock(originalClassName: IURLGenerator::class),
			container: $container,
			appManager: $appManager,
			logger: $this->logger,
			config: $config,
			hostPolicy: new FederationHostPolicy(config: $config)
		);
		$property = (new \ReflectionClass(objectOrClass: $service))->getProperty(name: 'client');
		$property->setAccessible(accessible: true);
		$property->setValue($service, $this->client);

		return $service;
	}//end service()

	/**
	 * An adapter double.
	 *
	 * @param bool $available What available() answers.
	 *
	 * @return BroadcastWebhook&MockObject
	 */
	private function webhook(bool $available): BroadcastWebhook&MockObject {
		$webhook = $this->createMock(originalClassName: BroadcastWebhook::class);
		$webhook->method('available')->willReturn($available);
		return $webhook;
	}//end webhook()

	/**
	 * FED-OR-001: with per-target delivery the broadcast is queued on OpenRegister, once, and nothing is posted here.
	 *
	 * @return void
	 */
	public function testABroadcastIsQueuedOnOpenRegisterWhenItDeliversPerTarget(): void {
		$calls   = [];
		$webhook = $this->webhook(available: true);
		$webhook->expects($this->once())
			->method('enqueue')
			->willReturnCallback(
				static function (string $url, array $payload, string $userAgent) use (&$calls): bool {
					$calls[] = [$url, $payload['directory'], $payload['source'], isset($payload['timestamp']), $userAgent];
					return true;
				}
			);
		$this->client->expects($this->never())->method('post');

		$result = $this->service(webhook: $webhook)->enqueueBroadcast(url: self::PEER, directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_ENQUEUED, actual: $result->status);
		$this->assertTrue(condition: $result->isSuccessful());
		$this->assertSame(
			expected: [[self::PEER, self::SELF, 'opencatalogi', true, 'OpenCatalogi-Broadcast/2.1.93']],
			actual: $calls
		);
	}//end testABroadcastIsQueuedOnOpenRegisterWhenItDeliversPerTarget()

	/**
	 * An allowlisted rig peer is delivered directly by default: OpenRegister would refuse its private address.
	 *
	 * @return void
	 */
	public function testAnAllowlistedPeerIsDeliveredDirectlyByDefault(): void {
		$webhook = $this->webhook(available: true);
		$webhook->expects($this->never())->method('enqueue');
		$this->client->expects($this->once())->method('post')->willReturn(new Response(status: 200));

		$result = $this->service(webhook: $webhook, values: ['local_federation_hosts' => 'nc-fed-2'])
			->enqueueBroadcast(url: 'http://nc-fed-2/index.php/apps/opencatalogi/api/directory', directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_DELIVERED, actual: $result->status);
	}//end testAnAllowlistedPeerIsDeliveredDirectlyByDefault()

	/**
	 * FED-OR-002 on a rig: with local_federation_delegate an allowlisted peer is queued on OpenRegister too,
	 * on a row that allows private targets, so its delivery, retries and dead letter are logged.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 *
	 * @return void
	 */
	public function testARigThatDelegatesQueuesItsAllowlistedPeerWithPrivateTargetsAllowed(): void {
		$calls   = [];
		$webhook = $this->webhook(available: true);
		$webhook->expects($this->once())
			->method('enqueue')
			->willReturnCallback(
				static function (string $url, array $payload, string $userAgent, bool $allowPrivateTargets) use (&$calls): bool {
					$calls[] = [$url, $allowPrivateTargets];
					return true;
				}
			);
		$this->client->expects($this->never())->method('post');
		$peer = 'http://nc-fed-2/index.php/apps/opencatalogi/api/directory';

		$result = $this->service(
			webhook: $webhook,
			values: ['local_federation_hosts' => 'nc-fed-1,nc-fed-2', 'local_federation_delegate' => 'true']
		)->enqueueBroadcast(url: $peer, directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_ENQUEUED, actual: $result->status);
		$this->assertSame(expected: [[$peer, true]], actual: $calls);
	}//end testARigThatDelegatesQueuesItsAllowlistedPeerWithPrivateTargetsAllowed()

	/**
	 * A public peer on a production instance is queued without private targets.
	 *
	 * @return void
	 */
	public function testAPublicPeerIsQueuedWithoutPrivateTargets(): void {
		$calls   = [];
		$webhook = $this->webhook(available: true);
		$webhook->method('enqueue')->willReturnCallback(
			static function (string $url, array $payload, string $userAgent, bool $allowPrivateTargets) use (&$calls): bool {
				$calls[] = $allowPrivateTargets;
				return true;
			}
		);

		$this->service(webhook: $webhook, values: ['local_federation_delegate' => 'true'])
			->enqueueBroadcast(url: self::PEER, directoryUrl: self::SELF);

		$this->assertSame(expected: [false], actual: $calls);
	}//end testAPublicPeerIsQueuedWithoutPrivateTargets()

	/**
	 * A queue OpenRegister refuses does not lose the broadcast: it is delivered directly.
	 *
	 * @return void
	 */
	public function testARefusedQueueFallsBackToDirectDelivery(): void {
		$webhook = $this->webhook(available: true);
		$webhook->method('enqueue')->willReturn(false);
		$this->client->expects($this->once())->method('post')->willReturn(new Response(status: 200));

		$result = $this->service(webhook: $webhook)->enqueueBroadcast(url: self::PEER, directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_DELIVERED, actual: $result->status);
	}//end testARefusedQueueFallsBackToDirectDelivery()

	/**
	 * FED-OR-001 transition: without per-target delivery the direct path is used and logged as deprecated.
	 *
	 * @return void
	 */
	public function testWithoutPerTargetDeliveryTheDirectPathIsUsedAndSaidToBeDeprecated(): void {
		$webhook = $this->webhook(available: false);
		$webhook->expects($this->never())->method('enqueue');
		$this->client->expects($this->once())->method('post')->willReturn(new Response(status: 200));
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);

		$result = $this->service(webhook: $webhook)->enqueueBroadcast(url: self::PEER, directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_DELIVERED, actual: $result->status);
		$this->assertCount(expectedCount: 1, haystack: $warnings);
		$this->assertStringContainsString(needle: 'deprecated', haystack: $warnings[0]);
	}//end testWithoutPerTargetDeliveryTheDirectPathIsUsedAndSaidToBeDeprecated()

	/**
	 * Without the adapter in the container the broadcast is delivered directly.
	 *
	 * @return void
	 */
	public function testWithoutTheAdapterTheBroadcastIsDeliveredDirectly(): void {
		$this->client->expects($this->once())->method('post')->willReturn(new Response(status: 200));

		$result = $this->service(webhook: null)->enqueueBroadcast(url: self::PEER, directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_DELIVERED, actual: $result->status);
	}//end testWithoutTheAdapterTheBroadcastIsDeliveredDirectly()

	/**
	 * A container that cannot find the adapter means the broadcast is delivered directly, with the deprecation warning.
	 *
	 * @return void
	 */
	public function testAnAdapterTheContainerCannotFindIsDeliveredDirectly(): void {
		$this->client->expects($this->once())->method('post')->willReturn(new Response(status: 200));
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('OpenRegister does not offer per-target webhook delivery'));
		$missing = new class ('no adapter') extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
		};

		$result = $this->service(webhook: null, lookupFailure: $missing)->enqueueBroadcast(url: self::PEER, directoryUrl: self::SELF);

		$this->assertSame(expected: BroadcastResult::STATUS_DELIVERED, actual: $result->status);
	}//end testAnAdapterTheContainerCannotFindIsDeliveredDirectly()
}//end class
