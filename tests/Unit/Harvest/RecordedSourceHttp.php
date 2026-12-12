<?php

/**
 * A recorded source for the paged fetcher tests.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Harvest
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use GuzzleHttp\Psr7\Response;
use OCA\OpenRegister\Service\Sync\HarvestHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Answers recorded pages by URL and keeps every URL asked, in order.
 */
final class RecordedSourceHttp {

	/**
	 * The URLs asked, in order.
	 *
	 * @var array<int, string>
	 */
	public array $asked = [];

	/**
	 * Constructor.
	 *
	 * @param array<string, array{0: int, 1: array<string, string>, 2: string}> $pages Status, headers and fixture file (or body) per URL.
	 */
	public function __construct(private readonly array $pages) {
	}//end __construct()

	/**
	 * The guarded client double answering the recorded pages; an unknown URL answers 404.
	 *
	 * @param TestCase $test The test that builds the mock.
	 *
	 * @return HarvestHttpClient
	 */
	public function client(TestCase $test): HarvestHttpClient {
		$builder = new \PHPUnit\Framework\MockObject\MockBuilder($test, HarvestHttpClient::class);
		$http    = $builder->disableOriginalConstructor()->getMock();
		$http->method('get')->willReturnCallback(
			function (string $url, array $headers=[]): Response {
				$this->asked[] = $url;
				if (isset($this->pages[$url]) === false) {
					return new Response(status: 404, headers: [], body: 'not recorded');
				}

				[$status, $responseHeaders, $body] = $this->pages[$url];
				$file = __DIR__.'/../../fixtures/harvest/'.$body;
				if (is_file($file) === true) {
					$body = (string) file_get_contents($file);
				}

				return new Response(status: $status, headers: $responseHeaders, body: $body);
			}
		);
		return $http;

	}//end client()
}//end class
