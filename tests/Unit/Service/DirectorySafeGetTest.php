<?php

/**
 * Characterization tests for DirectoryService's redirect-following fetch
 * (safeGet) and for the failed-batch fallback of its concurrent listing sync.
 *
 * The peer hosts are on the `local_federation_hosts` allowlist, so the SSRF guard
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
 */

declare(strict_types=1);

namespace Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\OpenCatalogi\Service\DirectoryService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

class DirectorySafeGetTest extends TestCase {
	private const PEER = 'https://peer.example.org/apps/opencatalogi/api/directory';

	/** @var array<int, array<string, mixed>> */
	private array $history = [];

	/**
	 * A service whose Guzzle client answers with the given queue.
	 *
	 * @param array<int, mixed> $queue Responses, in request order.
	 *
	 * @return DirectoryService
	 */
	private function service(array $queue): DirectoryService {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				'local_federation_hosts' => 'peer.example.org,mirror.example.org',
				default => $default,
			}
		);

		$stack = HandlerStack::create(new MockHandler($queue));
		$stack->push(Middleware::history($this->history));
		$client = new Client(['handler' => $stack]);

		$ref = new ReflectionClass(DirectoryService::class);
		$service = $ref->newInstanceWithoutConstructor();
		$ref->getProperty('appName')->setValue($service, 'opencatalogi');
		$ref->getProperty('config')->setValue($service, $config);
		$ref->getProperty('client')->setValue($service, $client);

		return $service;
	}

	/**
	 * Call the private safeGet().
	 *
	 * @param DirectoryService $service The service.
	 * @param string           $url     The URL.
	 *
	 * @return \Psr\Http\Message\ResponseInterface
	 */
	private static function safeGet(DirectoryService $service, string $url): \Psr\Http\Message\ResponseInterface {
		return (new ReflectionMethod(DirectoryService::class, 'safeGet'))->invoke($service, $url);
	}

	/**
	 * The requested URLs in order.
	 *
	 * @return array<int, string>
	 */
	private function requestedUrls(): array {
		return array_map(static fn (array $entry): string => (string)$entry['request']->getUri(), $this->history);
	}

	public function testARelativeRedirectIsResolvedValidatedAndFollowed(): void {
		$service = $this->service([
			new Response(302, ['Location' => '/moved/directory']),
			new Response(301, ['Location' => 'https://mirror.example.org/directory']),
			new Response(200, [], '{"results":[]}'),
		]);

		$response = self::safeGet($service, self::PEER);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame('{"results":[]}', (string)$response->getBody());
		$this->assertSame(
			[self::PEER, 'https://peer.example.org/moved/directory', 'https://mirror.example.org/directory'],
			$this->requestedUrls()
		);
		$this->assertFalse($this->history[1]['options']['allow_redirects']);
	}

	public function testARedirectWithoutALocationIsReturnedAsIs(): void {
		$service = $this->service([new Response(302, [])]);

		$response = self::safeGet($service, self::PEER);

		$this->assertSame(302, $response->getStatusCode());
		$this->assertCount(1, $this->history);
	}

	public function testARedirectToAnUnsafeHostIsRefusedBeforeItIsFetched(): void {
		$service = $this->service([new Response(302, ['Location' => 'http://127.0.0.1/admin'])]);

		try {
			self::safeGet($service, self::PEER);
			$this->fail('A redirect to a loopback address must be refused.');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Directory URL resolves to a disallowed (internal) address', $e->getMessage());
		}

		$this->assertCount(1, $this->history);
	}

	public function testMoreThanFiveRedirectsAreRefused(): void {
		$queue = [];
		for ($i = 0; $i < 6; $i++) {
			$queue[] = new Response(302, ['Location' => '/hop' . $i]);
		}

		$service = $this->service($queue);

		try {
			self::safeGet($service, self::PEER);
			$this->fail('A sixth redirect must be refused.');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Too many redirects while fetching directory', $e->getMessage());
		}

		$this->assertCount(6, $this->history);
	}

	public function testAFailedListingBatchMarksEveryListingFailed(): void {
		$service = $this->getMockBuilder(DirectoryService::class)
			->disableOriginalConstructor()
			->onlyMethods(['syncListing'])
			->getMock();
		$service->expects($this->atLeastOnce())
			->method('syncListing')
			->with($this->anything(), self::PEER)
			->willThrowException(new RuntimeException('store down'));

		$results = (new ReflectionMethod(DirectoryService::class, 'runListingSyncs'))
			->invoke($service, [['id' => 'a'], ['id' => 'b'], ['id' => 'c']], self::PEER);

		$failed = [
			'listing_id' => 'unknown',
			'listing_title' => 'Failed Promise',
			'action' => 'failed',
			'success' => false,
			'error' => 'Promise execution failed: store down',
		];
		$this->assertSame([$failed, $failed, $failed], $results);
	}

	public function testNoListingsSyncNothing(): void {
		$service = $this->getMockBuilder(DirectoryService::class)
			->disableOriginalConstructor()
			->onlyMethods(['syncListing'])
			->getMock();
		$service->expects($this->never())->method('syncListing');

		$results = (new ReflectionMethod(DirectoryService::class, 'runListingSyncs'))->invoke($service, [], self::PEER);

		$this->assertSame([], $results);
	}
}
