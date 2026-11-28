<?php

/**
 * Contract tests for the integriq source call the harvest's source slug reads through.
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
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-1.3
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\IntegriqSourceReader;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;

require_once __DIR__.'/IntegriqDoubles.php';

/**
 * The method, its arguments and the return keys this side reads, held against integriq's own classes.
 *
 * The matching test on integriq's side: `CallServiceWithheldBodiesTest::testAnAnsweredCallIsARecordWithoutBodiesEvenInsideAWindow`
 * (the call log's `statusCode` and `getObject()['response']['body']`).
 */
class IntegriqSourceReaderTest extends TestCase {

	/**
	 * Where integriq sits when it is checked out beside this app (apps/integriq, as CI installs it).
	 */
	private const SIBLING = __DIR__.'/../../../../integriq/lib';

	/**
	 * Make integriq's classes loadable from the sibling checkout, or skip with the reason.
	 *
	 * @param string $class The integriq class the test reflects.
	 *
	 * @return void
	 */
	private function requireIntegriq(string $class): void {
		if (class_exists($class) === false && is_dir(self::SIBLING) === true) {
			spl_autoload_register(
				static function (string $name): void {
					$prefix = 'OCA\\Integriq\\';
					if (str_starts_with($name, $prefix) === false) {
						return;
					}

					$file = self::SIBLING.'/'.str_replace('\\', '/', substr($name, strlen($prefix))).'.php';
					if (is_file($file) === true) {
						require_once $file;
					}
				}
			);
		}

		if (class_exists($class) === false) {
			$this->markTestSkipped(message: 'integriq is neither installed nor checked out beside the app, so its '.$class.' cannot be read.');
		}

	}//end requireIntegriq()

	/**
	 * The name of a parameter's or return's single type.
	 *
	 * @param mixed $type The reflected type.
	 *
	 * @return string The type name, `?` first when nullable.
	 */
	private static function typeName(mixed $type): string {
		if (($type instanceof ReflectionNamedType) === false) {
			return '';
		}

		$name = $type->getName();
		if ($type->allowsNull() === true && $name !== 'mixed') {
			$name = '?'.$name;
		}

		return $name;

	}//end typeName()

	/**
	 * integriq's CallService::call() takes the source object first and the endpoint and method by name,
	 * and answers its call log.
	 *
	 * @return void
	 */
	public function testTheIntegriqCallContract(): void {
		$this->requireIntegriq(class: 'OCA\\Integriq\\Service\\CallService');

		$call   = new ReflectionMethod('OCA\\Integriq\\Service\\CallService', 'call');
		$params = [];
		foreach ($call->getParameters() as $param) {
			$params[$param->getName()] = self::typeName(type: $param->getType());
		}

		$this->assertSame(expected: ['source', 'endpoint', 'method'], actual: array_slice(array_keys($params), 0, 3));
		$this->assertSame(expected: 'OCA\\OpenRegister\\Db\\ObjectEntity', actual: $params['source']);
		$this->assertSame(expected: 'string', actual: $params['endpoint']);
		$this->assertSame(expected: 'string', actual: $params['method']);
		foreach (array_slice($call->getParameters(), 3) as $optional) {
			$this->assertTrue(condition: $optional->isOptional(), message: $optional->getName().' must stay optional: this side does not pass it.');
		}

		$this->assertSame(expected: 'OCA\\OpenRegister\\Db\\ObjectEntity', actual: self::typeName(type: $call->getReturnType()));

	}//end testTheIntegriqCallContract()

	/**
	 * integriq's ConnectionStore finds a source by slug and by uuid, each by name, answering the source object or null.
	 *
	 * @return void
	 */
	public function testTheIntegriqSourceLookupContract(): void {
		$this->requireIntegriq(class: 'OCA\\Integriq\\Service\\ConnectionStore');

		foreach (['findSourceBySlug' => 'slug', 'findSource' => 'uuid'] as $method => $parameter) {
			$find = new ReflectionMethod('OCA\\Integriq\\Service\\ConnectionStore', $method);

			$this->assertSame(expected: [$parameter], actual: array_map(static fn ($param): string => $param->getName(), $find->getParameters()), message: $method);
			$this->assertSame(expected: 'string', actual: self::typeName(type: $find->getParameters()[0]->getType()), message: $method);
			$this->assertSame(expected: '?OCA\\OpenRegister\\Db\\ObjectEntity', actual: self::typeName(type: $find->getReturnType()), message: $method);
		}

	}//end testTheIntegriqSourceLookupContract()

	/**
	 * The reader resolves the slug, calls the source object with a GET on its base, and reads status and body.
	 *
	 * @return void
	 */
	public function testTheReaderAsksAndReadsWhatTheContractSays(): void {
		$store     = new IntegriqStoreDouble();
		$call      = new IntegriqCallDouble(record: ['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => '{"@graph": []}']]);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => match ($id) {
				'OCA\\Integriq\\Service\\ConnectionStore' => $store,
				'OCA\\Integriq\\Service\\CallService' => $call,
			}
		);

		$body = (new IntegriqSourceReader(container: $container))->read(slug: 'data-overheid');

		$this->assertSame(expected: '{"@graph": []}', actual: $body);
		$this->assertSame(expected: ['data-overheid'], actual: $store->asked);
		$this->assertSame(expected: [['source' => 'source:data-overheid', 'endpoint' => '', 'method' => 'GET']], actual: $call->calls);

	}//end testTheReaderAsksAndReadsWhatTheContractSays()

	/**
	 * Without integriq the reader says what is missing.
	 *
	 * @return void
	 */
	public function testWithoutIntegriqTheReaderSaysSo(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('not found'));

		$this->expectExceptionMessage(message: IntegriqSourceReader::NO_INTEGRIQ);
		(new IntegriqSourceReader(container: $container))->read(slug: 'data-overheid');

	}//end testWithoutIntegriqTheReaderSaysSo()
}//end class
