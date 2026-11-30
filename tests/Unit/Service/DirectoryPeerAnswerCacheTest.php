<?php

/**
 * Tests that a peer's publications answer is reused for the same query for a minute.
 *
 * The peer host is on the `local_federation_hosts` allowlist, so the SSRF guard
 * passes without DNS, and the Guzzle handler is a mock, so these tests run offline.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/federated-peer-answers-cached/specs/federation/spec.md#requirement-a-peer-s-answer-is-reused-for-the-same-query-for-a-minute-req-fpc-001
 */

declare(strict_types=1);

namespace Unit\Service;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OCA\OpenCatalogi\Service\BroadcastService;
use OCA\OpenCatalogi\Service\DirectoryService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;

class DirectoryPeerAnswerCacheTest extends TestCase {
	private const OWN = 'https://me.example.org/apps/opencatalogi/api/directory';
	private const PEER = 'https://peer.example.org/apps/opencatalogi/api/federation/publications';

	/** @var array<int, array<string, mixed>> */
	private array $history = [];

	/** @var array<string, mixed> What the fake distributed cache holds. */
	private array $stored = [];

	/** @var array<int, int|null> The TTL of every write to the fake cache. */
	private array $ttls = [];

	/**
	 * A service without its constructor, with the peer list cached and the given peer-answer cache.
	 *
	 * @param ICache|null $cache The peer-answer cache, or null for none.
	 *
	 * @return DirectoryService
	 */
	private function service(?ICache $cache): DirectoryService {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/opencatalogi/api/directory');
		$urlGenerator->method('getAbsoluteURL')->willReturn(self::OWN);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'local_federation_hosts' => 'peer.example.org',
				default => $default,
			}
		);

		$ref = new ReflectionClass(DirectoryService::class);
		$service = $ref->newInstanceWithoutConstructor();
		$props = [
			'appName' => 'opencatalogi',
			'urlGenerator' => $urlGenerator,
			'config' => $config,
			'appManager' => $this->createMock(IAppManager::class),
			'cachedUniqueDirs' => [self::OWN, self::PEER],
			'cachedDirsFlags' => '1|0',
			'cacheTimestamp' => time(),
			'peerAnswerCache' => $cache,
		];
		foreach ($props as $name => $value) {
			$ref->getProperty($name)->setValue($service, $value);
		}

		return $service;
	}

	/**
	 * A fake distributed cache backed by $this->stored.
	 *
	 * @return ICache
	 */
	private function cache(): ICache {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->stored[$key] ?? null));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value, int $ttl = 0): bool {
				$this->stored[$key] = $value;
				$this->ttls[] = $ttl;
				return true;
			}
		);
		return $cache;
	}

	/**
	 * Guzzle config whose handler answers with the given queue and records each request.
	 *
	 * @param array<int, mixed> $queue Responses, in request order.
	 * @param array<string, mixed> $query The caller's query parameters.
	 *
	 * @return array<string, mixed>
	 */
	private function guzzle(array $queue, array $query = ['q' => 'x']): array {
		$stack = HandlerStack::create(new MockHandler($queue));
		$stack->push(Middleware::history($this->history));
		return ['handler' => $stack, 'query_params' => $query];
	}

	private static function peerAnswer(string $id): Response {
		return new Response(200, [], (string)json_encode(['results' => [['id' => $id]], 'facets' => [], 'total' => 1]));
	}

	public function testTheSameQueryWithinAMinuteIsAnsweredWithoutAskingThePeerAgain(): void {
		$service = $this->service($this->cache());

		$first = $service->getPublications($this->guzzle([self::peerAnswer('a')]));
		$second = $service->getPublications($this->guzzle([self::peerAnswer('changed')]));

		$this->assertCount(1, $this->history, 'the peer is asked once');
		$this->assertSame($first, $second);
		$this->assertSame('a', $second['results'][0]['id']);
		$this->assertSame([DirectoryService::PEER_ANSWER_TTL], $this->ttls);
		$this->assertSame(60, DirectoryService::PEER_ANSWER_TTL);
	}

	public function testAnotherQueryIsNotAnsweredFromTheFirstQuerysEntry(): void {
		$service = $this->service($this->cache());

		$service->getPublications($this->guzzle([self::peerAnswer('a')], ['q' => 'x']));
		$other = $service->getPublications($this->guzzle([self::peerAnswer('b')], ['q' => 'y']));
		$nextPage = $service->getPublications($this->guzzle([self::peerAnswer('c')], ['q' => 'x', '_page' => 2]));

		$this->assertCount(3, $this->history);
		$this->assertSame('b', $other['results'][0]['id']);
		$this->assertSame('c', $nextPage['results'][0]['id']);
	}

	public function testOtherRequestHeadersAreNotAnsweredFromTheFirstEntry(): void {
		$service = $this->service($this->cache());

		$service->getPublications($this->guzzle([self::peerAnswer('a')]));
		$config = $this->guzzle([self::peerAnswer('en')]);
		$config['headers'] = ['Accept-Language' => 'en'];
		$english = $service->getPublications($config);

		$this->assertCount(2, $this->history);
		$this->assertSame('en', $english['results'][0]['id']);
	}

	public function testAFailedPeerIsNotCachedAndIsAskedAgain(): void {
		$service = $this->service($this->cache());

		$failed = $service->getPublications($this->guzzle([new Response(503, [], '{}')]));
		$retried = $service->getPublications($this->guzzle([self::peerAnswer('a')]));

		$this->assertSame([], $failed['results']);
		$this->assertCount(2, $this->history);
		$this->assertSame('a', $retried['results'][0]['id']);
		$this->assertSame([DirectoryService::PEER_ANSWER_TTL], $this->ttls, 'only the usable answer is written');
	}

	public function testWithoutACacheThePeerIsAskedEveryTime(): void {
		$service = $this->service(null);

		$service->getPublications($this->guzzle([self::peerAnswer('a')]));
		$second = $service->getPublications($this->guzzle([self::peerAnswer('b')]));

		$this->assertCount(2, $this->history);
		$this->assertSame('b', $second['results'][0]['id']);
	}

	public function testTheConstructorTakesTheDistributedPeerAnswerCache(): void {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->expects($this->once())
			->method('createDistributed')
			->with('opencatalogi_peer_answers')
			->willReturn($this->createMock(ICache::class));

		$service = new DirectoryService(
			$this->createMock(IURLGenerator::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(ContainerInterface::class),
			$this->createMock(IAppManager::class),
			$this->createMock(BroadcastService::class),
			$this->createMock(IRequest::class),
			cacheFactory: $factory,
		);

		$this->assertNotNull((new ReflectionClass($service))->getProperty('peerAnswerCache')->getValue($service));
	}
}
