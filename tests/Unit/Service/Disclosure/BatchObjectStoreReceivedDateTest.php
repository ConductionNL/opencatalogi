<?php

/**
 * Tests the received date a new Woo batch reads from its stored request.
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
 * @spec openspec/specs/woo-transparency/spec.md#scenario-publication-includes-woo-specific-metadata
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\BatchObjectStore;
use OCA\OpenCatalogi\Service\Disclosure\WooRequestStore;
use OCA\OpenCatalogi\Service\RegisterBindings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The day a batch's request was received comes from the stored request, and is empty when there is none.
 */
class BatchObjectStoreReceivedDateTest extends TestCase {

	/**
	 * A store whose container answers WooRequestStore with the given request, or fails.
	 *
	 * @param array<string, mixed>|null $request The request byReference() returns.
	 * @param bool                      $fails   Whether the container cannot give the request store.
	 *
	 * @return BatchObjectStore
	 */
	private function store(?array $request, bool $fails = false): BatchObjectStore {
		$requests = $this->createMock(originalClassName: WooRequestStore::class);
		$requests->method('byReference')->willReturn($request);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		if ($fails === true) {
			$container->method('get')->willThrowException(new RuntimeException('no request store'));
		} else {
			$container->method('get')->willReturnMap([[WooRequestStore::class, $requests]]);
		}

		$bindings = new RegisterBindings(config: $this->createMock(originalClassName: IAppConfig::class), container: $container);

		return new BatchObjectStore(bindings: $bindings, logger: $this->createMock(originalClassName: LoggerInterface::class));
	}//end store()

	/**
	 * A stored request gives its received day, also when receivedAt carries a time.
	 *
	 * @return void
	 */
	public function testTheReceivedDayOfTheStoredRequest(): void {
		$withTime = $this->store(request: ['receivedAt' => '2026-10-01T09:30:00+00:00']);
		$this->assertSame(expected: '2026-10-01', actual: $withTime->receivedDateOf(caseReference: 'Z-1'));

		$dateOnly = $this->store(request: ['receivedAt' => '2026-10-01']);
		$this->assertSame(expected: '2026-10-01', actual: $dateOnly->receivedDateOf(caseReference: 'Z-1'));
	}//end testTheReceivedDayOfTheStoredRequest()

	/**
	 * No stored request, a request without receivedAt, or no request store at all gives an empty date.
	 *
	 * @return void
	 */
	public function testNoKnownRequestGivesAnEmptyDate(): void {
		$this->assertSame(expected: '', actual: $this->store(request: null)->receivedDateOf(caseReference: 'Z-1'));
		$this->assertSame(expected: '', actual: $this->store(request: ['reference' => 'Z-1'])->receivedDateOf(caseReference: 'Z-1'));
		$this->assertSame(expected: '', actual: $this->store(request: null, fails: true)->receivedDateOf(caseReference: 'Z-1'));
	}//end testNoKnownRequestGivesAnEmptyDate()
}//end class
