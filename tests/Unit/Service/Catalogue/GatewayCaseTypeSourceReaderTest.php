<?php

/**
 * Unit tests for GatewayCaseTypeSourceReader's public reads.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Catalogue
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Catalogue;

use OCA\OpenCatalogi\Service\Catalogue\ExternalCatalogueUnreachableException;
use OCA\OpenCatalogi\Service\Catalogue\GatewayCaseTypeSourceReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Reading case type definitions from an external catalogue through the gateway.
 */
#[CoversClass(GatewayCaseTypeSourceReader::class)]
final class GatewayCaseTypeSourceReaderTest extends TestCase {

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Wire the logger.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A gateway answering $answer (or throwing it) and recording each call.
	 *
	 * It stands in for integriq's ConnectionStore (findSource, findSourceBySlug) and its
	 * CallService (call on the source object, answering a call log), as both are shaped.
	 *
	 * @param mixed $answer The response body, an older gateway's getResponse() object, or a Throwable call() throws.
	 *
	 * @return object
	 */
	private function gateway(mixed $answer): object {
		return new class($answer) {
			/**
			 * Every call as [source, endpoint, method].
			 *
			 * @var list<array{0:string,1:string,2:string}>
			 */
			public array $calls = [];

			/**
			 * Constructor.
			 *
			 * @param mixed $answer The answer.
			 */
			public function __construct(private readonly mixed $answer) {
			}

			/**
			 * The source a uuid names.
			 *
			 * @param string $uuid The uuid.
			 *
			 * @return object
			 */
			public function findSource(string $uuid): object {
				return (object) ['name' => 'uuid:'.$uuid];
			}

			/**
			 * The source a slug names.
			 *
			 * @param string $slug The slug.
			 *
			 * @return object
			 */
			public function findSourceBySlug(string $slug): object {
				return (object) ['name' => $slug];
			}

			/**
			 * Answer a call on a source object with a call log.
			 *
			 * @param object $source   The source.
			 * @param string $endpoint The endpoint.
			 * @param string $method   The HTTP method.
			 *
			 * @return object
			 */
			public function call(object $source, string $endpoint='', string $method='GET'): object {
				$this->calls[] = [(string) $source->name, $endpoint, $method];
				if ($this->answer instanceof \Throwable) {
					throw $this->answer;
				}

				if (is_object($this->answer) === true) {
					return $this->answer;
				}

				return new class($this->answer) {
					/**
					 * Constructor.
					 *
					 * @param mixed $body The response body.
					 */
					public function __construct(private readonly mixed $body) {
					}

					/**
					 * The call log record.
					 *
					 * @return array<string, mixed>
					 */
					public function getObject(): array {
						return ['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => $this->body]];
					}
				};
			}
		};
	}//end gateway()

	/**
	 * A reader whose container offers the gateway under the given call-service ids and their connection stores.
	 *
	 * @param object|null          $gateway  The gateway, or null for none.
	 * @param array<int,string>    $services The call-service ids it is offered under.
	 *
	 * @return GatewayCaseTypeSourceReader
	 */
	private function reader(?object $gateway, array $services = ['OCA\Integriq\Service\CallService']): GatewayCaseTypeSourceReader {
		$offered = [];
		foreach ($services as $service) {
			$offered[] = $service;
			$offered[] = str_replace('CallService', 'ConnectionStore', $service);
		}

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($gateway, $offered): object {
				if ($gateway !== null && in_array($id, $offered, true) === true) {
					return $gateway;
				}

				throw new RuntimeException('not installed: ' . $id);
			}
		);

		return new GatewayCaseTypeSourceReader(container: $container, logger: $this->logger);
	}//end reader()

	/**
	 * A source named by uuid is looked up by uuid, and an error status is refused.
	 *
	 * @return void
	 */
	public function testAUuidSourceIsCalledAndAnErrorStatusIsRefused(): void {
		$gateway = $this->gateway(answer: '{"identificatie":"A"}');
		$uuid    = '0b1e0000-0000-4000-8000-000000000001';

		$definition = $this->reader(gateway: $gateway)->fetchDefinition(sourceId: $uuid, externalId: 'A');
		self::assertSame(expected: ['identificatie' => 'A'], actual: $definition);
		self::assertSame(expected: [['uuid:'.$uuid, 'zaaktypen/A', 'GET']], actual: $gateway->calls);

		$failing = $this->gateway(
			answer: new class() {
				/**
				 * A call log of a refused call.
				 *
				 * @return array<string, mixed>
				 */
				public function getObject(): array {
					return ['statusCode' => 503, 'response' => ['body' => 'down']];
				}
			}
		);
		try {
			$this->reader(gateway: $failing)->listDefinitions(sourceId: 's');
			self::fail(message: 'An error status was accepted.');
		} catch (ExternalCatalogueUnreachableException $e) {
			self::assertStringContainsString(needle: 'answered with status 503', haystack: $e->getMessage());
		}
	}//end testAUuidSourceIsCalledAndAnErrorStatusIsRefused()

	/**
	 * A call log is refused from status 400 up, whether the status sits on the log or only on its response.
	 *
	 * @return void
	 */
	public function testTheRefusalStartsAtFourHundredOnTheLogOrItsResponse(): void {
		$log = static fn (array $record): object => new class($record) {
			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $record The call log record.
			 */
			public function __construct(private readonly array $record) {
			}

			/**
			 * The call log record.
			 *
			 * @return array<string, mixed>
			 */
			public function getObject(): array {
				return $this->record;
			}
		};

		$refused = [
			['statusCode' => 400, 'response' => ['body' => '{}']],
			['response' => ['statusCode' => 502, 'body' => '{}']],
		];
		foreach ($refused as $record) {
			try {
				$this->reader(gateway: $this->gateway(answer: $log($record)))->listDefinitions(sourceId: 's');
				self::fail(message: 'An error status was accepted.');
			} catch (ExternalCatalogueUnreachableException $e) {
				self::assertStringContainsString(needle: 'answered with status', haystack: $e->getMessage());
			}
		}

		$read = $this->reader(gateway: $this->gateway(answer: $log(['statusCode' => 399, 'response' => ['body' => '{"identificatie":"A"}']])));
		self::assertSame(expected: ['identificatie' => 'A'], actual: $read->fetchDefinition(sourceId: 's', externalId: 'A'));
	}//end testTheRefusalStartsAtFourHundredOnTheLogOrItsResponse()

	/**
	 * A definition is read from its own endpoint, its external id URL-encoded.
	 *
	 * @return void
	 */
	public function testFetchDefinitionAsksForTheEncodedId(): void {
		$gateway = $this->gateway('{"identificatie":"VERG 1","omschrijving":"Vergunning"}');

		$definition = $this->reader($gateway)->fetchDefinition(sourceId: 'src-1', externalId: 'VERG 1/a');

		self::assertSame(['identificatie' => 'VERG 1', 'omschrijving' => 'Vergunning'], $definition);
		self::assertSame([['src-1', 'zaaktypen/VERG%201%2Fa', 'GET']], $gateway->calls);
	}//end testFetchDefinitionAsksForTheEncodedId()

	/**
	 * A paged answer yields its first result; the older gateway is used when the new one is absent.
	 *
	 * @return void
	 */
	public function testFetchDefinitionTakesTheFirstResultFromTheOlderGateway(): void {
		$response = new class() {
			/**
			 * The raw response.
			 *
			 * @return array<string,mixed>
			 */
			public function getResponse(): array {
				return ['body' => '{"results":[{"id":"first"},{"id":"second"}]}', 'status' => 200];
			}
		};
		$gateway = $this->gateway($response);

		$definition = $this->reader($gateway, ['OCA\OpenConnector\Service\CallService'])->fetchDefinition(sourceId: 's', externalId: 'x');

		self::assertSame(['id' => 'first'], $definition);
	}//end testFetchDefinitionTakesTheFirstResultFromTheOlderGateway()

	/**
	 * An empty answer, or an empty page, is unreadable for that id.
	 *
	 * @return void
	 */
	public function testFetchDefinitionRefusesAnEmptyAnswer(): void {
		foreach (['{"results":[]}', '{}'] as $answer) {
			try {
				$this->reader($this->gateway($answer))->fetchDefinition(sourceId: 's', externalId: 'ZT-9');
				self::fail('An empty answer was accepted.');
			} catch (ExternalCatalogueUnreachableException $e) {
				self::assertSame('The external case type catalogue answered nothing readable for ZT-9.', $e->getMessage());
			}
		}
	}//end testFetchDefinitionRefusesAnEmptyAnswer()

	/**
	 * listDefinitions keeps only the array entries of the results, or of a bare list.
	 *
	 * @return void
	 */
	public function testListDefinitionsKeepsTheArrayEntries(): void {
		$paged = $this->gateway(['results' => [['id' => 'a'], 'junk', ['id' => 'b']]]);
		self::assertSame([['id' => 'a'], ['id' => 'b']], $this->reader($paged)->listDefinitions(sourceId: 's'));
		self::assertSame([['s', 'zaaktypen', 'GET']], $paged->calls);

		$bare = $this->gateway('[{"id":"c"},7]');
		self::assertSame([['id' => 'c']], $this->reader($bare)->listDefinitions(sourceId: 's'));
	}//end testListDefinitionsKeepsTheArrayEntries()

	/**
	 * Results that are not a list are refused.
	 *
	 * @return void
	 */
	public function testListDefinitionsRefusesResultsThatAreNotAList(): void {
		$this->expectException(ExternalCatalogueUnreachableException::class);
		$this->expectExceptionMessage('The external case type catalogue answered something this app cannot read.');

		$this->reader($this->gateway(['results' => 'none']))->listDefinitions(sourceId: 's');
	}//end testListDefinitionsRefusesResultsThatAreNotAList()

	/**
	 * A failing gateway call is logged and refused with its cause attached.
	 *
	 * @return void
	 */
	public function testAFailingCallIsLoggedAndRefused(): void {
		$cause = new RuntimeException('connection refused');
		$this->logger->expects(self::once())->method('warning')
			->with('[GatewayCaseTypeSourceReader] The gateway call failed: connection refused');

		try {
			$this->reader($this->gateway($cause))->listDefinitions(sourceId: 's');
			self::fail('A failing call was not refused.');
		} catch (ExternalCatalogueUnreachableException $e) {
			self::assertSame('The external case type catalogue could not be reached: connection refused', $e->getMessage());
			self::assertSame($cause, $e->getPrevious());
		}
	}//end testAFailingCallIsLoggedAndRefused()

	/**
	 * Without any gateway installed the reader says so.
	 *
	 * @return void
	 */
	public function testWithoutAGatewayTheReaderSaysSo(): void {
		$this->logger->expects(self::once())->method('warning')
			->with('[GatewayCaseTypeSourceReader] No gateway is installed, so no external catalogue can be asked.');
		$this->expectException(ExternalCatalogueUnreachableException::class);
		$this->expectExceptionMessage('The external case type catalogue cannot be asked: the gateway is not installed.');

		$this->reader(null)->fetchDefinition(sourceId: 's', externalId: 'x');
	}//end testWithoutAGatewayTheReaderSaysSo()

	/**
	 * A gateway without a source store, or a store that has no such source, refuses the call;
	 * a call that answers a bare value is read as that value.
	 *
	 * @return void
	 */
	public function testMissingSourcesAreRefusedAndABareAnswerIsRead(): void {
		$gateway = new class() {
			/**
			 * The slug it was asked for.
			 *
			 * @var list<string>
			 */
			public array $asked = [];

			/**
			 * A store that has no source by this slug, except `known`.
			 *
			 * @param string $slug The slug.
			 *
			 * @return object|null
			 */
			public function findSourceBySlug(string $slug): ?object {
				$this->asked[] = $slug;
				return ($slug === 'known' ? (object) ['name' => $slug] : null);
			}

			/**
			 * Answer with a bare array, no call log.
			 *
			 * @param object $source   The source.
			 * @param string $endpoint The endpoint.
			 * @param string $method   The HTTP method.
			 *
			 * @return array<string, mixed>
			 */
			public function call(object $source, string $endpoint='', string $method='GET'): array {
				return ['results' => [['id' => 'bare']]];
			}
		};

		$callOnly = $this->createMock(ContainerInterface::class);
		$callOnly->method('get')->willReturnCallback(
			static function (string $id) use ($gateway): object {
				if ($id === 'OCA\Integriq\Service\CallService') {
					return $gateway;
				}

				throw new RuntimeException('not installed: ' . $id);
			}
		);
		try {
			(new GatewayCaseTypeSourceReader(container: $callOnly, logger: $this->logger))->listDefinitions(sourceId: 'src-1');
			self::fail('A gateway without a source store was accepted.');
		} catch (ExternalCatalogueUnreachableException $e) {
			self::assertSame('The external case type catalogue could not be reached: the gateway has no source store to find "src-1" in', $e->getMessage());
		}

		$reader = $this->reader($gateway);
		try {
			$reader->listDefinitions(sourceId: 'unknown');
			self::fail('An unknown source was accepted.');
		} catch (ExternalCatalogueUnreachableException $e) {
			self::assertSame('The external case type catalogue could not be reached: the gateway has no source "unknown"', $e->getMessage());
		}

		self::assertSame([['id' => 'bare']], $reader->listDefinitions(sourceId: 'known'));
		self::assertSame(['unknown', 'known'], $gateway->asked);
	}//end testMissingSourcesAreRefusedAndABareAnswerIsRead()
}//end class
