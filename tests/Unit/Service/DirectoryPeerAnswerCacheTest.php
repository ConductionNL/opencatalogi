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
use OCA\OpenCatalogi\Service\DirectoryService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * A peer's publications answer is reused for the same query for a minute (REQ-FPC-001).
 */
class DirectoryPeerAnswerCacheTest extends TestCase {
	private const OWN = 'https://me.example.org/apps/opencatalogi/api/directory';
	private const PEER = 'https://peer.example.org/apps/opencatalogi/api/federation/publications';

	/**
	 * Every request the mock handler saw.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $history = [];

	/**
	 * What the fake distributed cache holds.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * The TTL of every write to the fake cache.
	 *
	 * @var array<int, int>
	 */
	private array $ttls = [];

	/**
	 * A service without its constructor, with the peer list cached and the given peer-answer cache.
	 *
	 * @param ICache|false|null $cache The peer-answer cache, false for none, null to resolve it from the container.
	 * @param ContainerInterface|null $container The container the cache factory is read from.
	 *
	 * @return DirectoryService
	 */
	private function service(ICache|false|null $cache, ?ContainerInterface $container=null): DirectoryService {
		$urlGenerator = $this->createMock(originalClassName: IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/opencatalogi/api/directory');
		$urlGenerator->method('getAbsoluteURL')->willReturn(self::OWN);

		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default=''): string => match ($key) {
				'local_federation_hosts' => 'peer.example.org',
				default => $default,
			}
		);

		$ref     = new ReflectionClass(DirectoryService::class);
		$service = $ref->newInstanceWithoutConstructor();
		$props   = [
			'appName'          => 'opencatalogi',
			'urlGenerator'     => $urlGenerator,
			'config'           => $config,
			'appManager'       => $this->createMock(originalClassName: IAppManager::class),
			'cachedUniqueDirs' => [self::OWN, self::PEER],
			'cachedDirsFlags'  => '1|0',
			'cacheTimestamp'   => time(),
			'peerAnswerCache'  => $cache,
		];
		if ($container !== null) {
			$props['container'] = $container;
		}

		foreach ($props as $name => $value) {
			$ref->getProperty($name)->setValue($service, $value);
		}

		return $service;
	}//end service()

	/**
	 * A fake distributed cache backed by $this->stored.
	 *
	 * @return ICache
	 */
	private function cache(): ICache {
		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->stored[$key] ?? null));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value, int $ttl=0): bool {
				$this->stored[$key] = $value;
				$this->ttls[]       = $ttl;
				return true;
			}
		);
		return $cache;
	}//end cache()

	/**
	 * Guzzle config whose handler answers with the given queue and records each request.
	 *
	 * @param array<int, mixed>    $queue Responses, in request order.
	 * @param array<string, mixed> $query The caller's query parameters.
	 *
	 * @return array<string, mixed>
	 */
	private function guzzle(array $queue, array $query=['q' => 'x']): array {
		$stack = HandlerStack::create(new MockHandler($queue));
		$stack->push(Middleware::history($this->history));
		return ['handler' => $stack, 'query_params' => $query];
	}//end guzzle()

	/**
	 * A peer answer holding one publication.
	 *
	 * @param string $id The publication's id.
	 *
	 * @return Response
	 */
	private static function peerAnswer(string $id): Response {
		return new Response(200, [], (string)json_encode(['results' => [['id' => $id]], 'facets' => [], 'total' => 1]));
	}//end peerAnswer()

	/**
	 * The same query within a minute is answered without asking the peer again.
	 *
	 * @return void
	 */
	public function testTheSameQueryWithinAMinuteIsAnsweredWithoutAskingThePeerAgain(): void {
		$service = $this->service(cache: $this->cache());

		$first  = $service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')]));
		$second = $service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'changed')]));

		$this->assertCount(expectedCount: 1, haystack: $this->history, message: 'the peer is asked once');
		$this->assertSame(expected: $first, actual: $second);
		$this->assertSame(expected: 'a', actual: $second['results'][0]['id']);
		$this->assertSame(expected: [60], actual: $this->ttls);
	}//end testTheSameQueryWithinAMinuteIsAnsweredWithoutAskingThePeerAgain()

	/**
	 * Another query or page is not answered from the first query's entry.
	 *
	 * @return void
	 */
	public function testAnotherQueryIsNotAnsweredFromTheFirstQuerysEntry(): void {
		$service = $this->service(cache: $this->cache());

		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')], query: ['q' => 'x']));
		$other    = $service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'b')], query: ['q' => 'y']));
		$nextPage = $service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'c')], query: ['q' => 'x', '_page' => 2]));

		$this->assertCount(expectedCount: 3, haystack: $this->history);
		$this->assertSame(expected: 'b', actual: $other['results'][0]['id']);
		$this->assertSame(expected: 'c', actual: $nextPage['results'][0]['id']);
	}//end testAnotherQueryIsNotAnsweredFromTheFirstQuerysEntry()

	/**
	 * Other request headers (another language) are not answered from the first entry.
	 *
	 * @return void
	 */
	public function testOtherRequestHeadersAreNotAnsweredFromTheFirstEntry(): void {
		$service = $this->service(cache: $this->cache());

		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')]));
		$config            = $this->guzzle(queue: [self::peerAnswer(id: 'en')]);
		$config['headers'] = ['Accept-Language' => 'en'];
		$english           = $service->getPublications(guzzleConfig: $config);

		$this->assertCount(expectedCount: 2, haystack: $this->history);
		$this->assertSame(expected: 'en', actual: $english['results'][0]['id']);
	}//end testOtherRequestHeadersAreNotAnsweredFromTheFirstEntry()

	/**
	 * A failed peer is not cached and is asked again.
	 *
	 * @return void
	 */
	public function testAFailedPeerIsNotCachedAndIsAskedAgain(): void {
		$service = $this->service(cache: $this->cache());

		$failed  = $service->getPublications(guzzleConfig: $this->guzzle(queue: [new Response(503, [], '{}')]));
		$retried = $service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')]));

		$this->assertSame(expected: [], actual: $failed['results']);
		$this->assertCount(expectedCount: 2, haystack: $this->history);
		$this->assertSame(expected: 'a', actual: $retried['results'][0]['id']);
		$this->assertSame(expected: [60], actual: $this->ttls, message: 'only the usable answer is written');
	}//end testAFailedPeerIsNotCachedAndIsAskedAgain()

	/**
	 * Without a cache the peer is asked every time.
	 *
	 * @return void
	 */
	public function testWithoutACacheThePeerIsAskedEveryTime(): void {
		$service = $this->service(cache: false);

		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')]));
		$second = $service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'b')]));

		$this->assertCount(expectedCount: 2, haystack: $this->history);
		$this->assertSame(expected: 'b', actual: $second['results'][0]['id']);
	}//end testWithoutACacheThePeerIsAskedEveryTime()

	/**
	 * The cache is the distributed `opencatalogi_peer_answers` cache, read from the container once.
	 *
	 * @return void
	 */
	public function testTheCacheIsTheDistributedPeerAnswerCacheReadOnce(): void {
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->expects($this->once())
			->method('createDistributed')
			->with('opencatalogi_peer_answers')
			->willReturn($this->cache());
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($factory): mixed {
				if ($id !== ICacheFactory::class) {
					throw new \RuntimeException($id);
				}

				return $factory;
			}
		);
		$service = $this->service(cache: null, container: $container);

		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')]));
		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'b')]));

		$this->assertCount(expectedCount: 1, haystack: $this->history);
	}//end testTheCacheIsTheDistributedPeerAnswerCacheReadOnce()

	/**
	 * A container without a cache factory means the peer is asked every time.
	 *
	 * @return void
	 */
	public function testAContainerWithoutACacheFactoryAsksThePeerEveryTime(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('none'));
		$service = $this->service(cache: null, container: $container);

		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'a')]));
		$service->getPublications(guzzleConfig: $this->guzzle(queue: [self::peerAnswer(id: 'b')]));

		$this->assertCount(expectedCount: 2, haystack: $this->history);
	}//end testAContainerWithoutACacheFactoryAsksThePeerEveryTime()
}//end class
