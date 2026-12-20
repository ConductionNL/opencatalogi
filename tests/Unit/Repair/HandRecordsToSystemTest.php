<?php

/**
 * Unit tests for the HandRecordsToSystem repair step.
 *
 * Pins that every record an owner other than the system holds in the
 * system-owned schemas is handed over through OpenRegister's release call
 * inside a system operation, that unowned records and unconfigured schemas
 * are skipped, and that an OpenRegister without the call changes nothing.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Repair;

use OCA\OpenCatalogi\Repair\HandRecordsToSystem;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

if (class_exists('OCA\\OpenRegister\\Service\\Rbac\\OwnedRecord') === false) {
	require_once __DIR__ . '/../../Stubs/OpenRegister/Service/Rbac/OwnedRecord.php';
}

final class HandRecordsToSystemTest extends TestCase {

	/**
	 * Whether the fake OpenRegister ran a system operation.
	 */
	private bool $inSystem = false;

	/**
	 * The uuids handed to the system, with whether the call ran inside a system operation.
	 *
	 * @var array<string, bool>
	 */
	private array $released = [];

	/**
	 * Extra rows the fake OpenRegister lists for the `dep` schema.
	 *
	 * @var array<int, mixed>
	 */
	public array $extraRows = [];

	/**
	 * The pages the fake OpenRegister was asked for on the `dep` schema.
	 *
	 * @var array<int, int>
	 */
	public array $pages = [];

	private function step(object $ownership, array $config, bool $enabled = true, ?\Throwable $containerFailure = null): HandRecordsToSystem {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('openregister')->willReturn($enabled);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key): string => ($config[$key] ?? '')
		);

		$test = $this;
		$objects = new class ($test) {
			public function __construct(private readonly HandRecordsToSystemTest $test) {
			}

			public function runAsSystem(callable $operation): mixed {
				return $this->test->inSystem(operation: $operation);
			}

			public function searchObjectsPaginated(array $query, bool $_rbac = true, bool $_multitenancy = true): array {
				if ($query['@self']['schema'] !== 'dep') {
					return ['results' => []];
				}

				$this->test->pages[] = ($query['_page'] ?? 0);
				// Every row is on page 1; a later page is empty, and a stuck pager stops after a few reads.
				if (($query['_page'] ?? 1) !== 1 || count($this->test->pages) > 3) {
					return ['results' => []];
				}

				return ['results' => array_merge([['@self' => ['id' => 'u-editor']], ['@self' => ['id' => 'u-none']], ['id' => 'u-system']], $this->test->extraRows)];
			}

			public function find(int|string $id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true): ObjectEntity {
				$this->test->assertSame(
					['reg', 'dep', false, false, false, false],
					[$options?->register?->getSlug(), $options?->schema?->getSlug(), $options?->render, $options?->audit, $_rbac, $_multitenancy]
				);
				$object = new ObjectEntity();
				$object->setUuid($id);
				$owners = ['u-editor' => 'editor', 'u-none' => null, 'u-system' => '__system__'];
				$object->setOwner(array_key_exists($id, $owners) === true ? $owners[$id] : 'editor');
				return $object;
			}
		};

		$registers = new class {
			public function find(string $id): Register {
				$register = new Register();
				$register->setSlug($id);
				return $register;
			}
		};
		$schemas = new class {
			public function find(string $id): Schema {
				if ($id === 'broken') {
					throw new \RuntimeException('schema broken not found');
				}

				$schema = new Schema();
				$schema->setSlug($id);
				return $schema;
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		if ($containerFailure !== null) {
			$container->method('get')->willThrowException($containerFailure);
		}

		$container->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
			'OCA\OpenRegister\Service\ObjectService' => $objects,
			'OCA\OpenRegister\Service\Rbac\ObjectOwnershipServiceInterface' => $ownership,
			'OCA\OpenRegister\Db\RegisterMapper' => $registers,
			default => $schemas,
		});

		return new HandRecordsToSystem(appManager: $apps, config: $appConfig, container: $container);
	}//end step()

	/**
	 * Run an operation as the fake OpenRegister's system operation.
	 *
	 * @param callable $operation The operation.
	 *
	 * @return mixed What it returns.
	 */
	public function inSystem(callable $operation): mixed {
		$this->inSystem = true;
		try {
			return $operation();
		} finally {
			$this->inSystem = false;
		}
	}//end inSystem()

	/**
	 * Record a release call.
	 *
	 * @param object $record The record.
	 *
	 * @return array The outcome.
	 */
	public function release(object $record): array {
		$this->released[$record->object->getUuid()] = $this->inSystem;
		return ['changed' => $record->object->getOwner() !== '__system__'];
	}//end release()

	private function ownership(): object {
		return new class ($this) {
			public function __construct(private readonly HandRecordsToSystemTest $test) {
			}

			public function releaseToSystem(object $record): array {
				return $this->test->release(record: $record);
			}
		};
	}//end ownership()

	public function testOwnedRecordsAreHandedToTheSystemInsideASystemOperation(): void {
		$step = $this->step(ownership: $this->ownership(), config: ['publication_register' => 'reg', 'depublication_schema' => 'dep', 'woo_request_schema' => 'woo']);
		$info = [];
		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(static function (string $message) use (&$info): void {
			$info[] = $message;
		});

		$step->run($output);

		$this->assertSame(['u-editor' => true, 'u-system' => true], $this->released);
		$this->assertSame(['Handed 1 record(s) to the system.'], $info);
	}//end testOwnedRecordsAreHandedToTheSystemInsideASystemOperation()

	public function testAnOpenRegisterWithoutTheReleaseCallChangesNothing(): void {
		$step = $this->step(ownership: new class {
		}, config: ['publication_register' => 'reg', 'depublication_schema' => 'dep']);
		$info = [];
		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(static function (string $message) use (&$info): void {
			$info[] = $message;
		});

		$step->run($output);

		$this->assertSame([], $this->released);
		$this->assertStringContainsString('cannot hand records to the system yet', $info[0]);
	}//end testAnOpenRegisterWithoutTheReleaseCallChangesNothing()

	/**
	 * An IOutput that records its info and warning messages.
	 *
	 * @param array<int, string> $messages The recorded messages, `level: message`.
	 *
	 * @return IOutput
	 */
	private function recordingOutput(array &$messages): IOutput {
		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(static function (string $message) use (&$messages): void {
			$messages[] = 'info: ' . $message;
		});
		$output->method('warning')->willReturnCallback(static function (string $message) use (&$messages): void {
			$messages[] = 'warning: ' . $message;
		});

		return $output;
	}//end recordingOutput()

	public function testTheStepNamesWhatItHandsOver(): void {
		$step = $this->step(ownership: $this->ownership(), config: []);

		$this->assertSame(
			'Hand depublication, inspection, comment-period, community and Woo-request records to the system',
			$step->getName()
		);
	}//end testTheStepNamesWhatItHandsOver()

	public function testWithoutAPublicationRegisterNothingIsHanded(): void {
		$step = $this->step(ownership: $this->ownership(), config: ['depublication_schema' => 'dep']);
		$messages = [];

		$step->run($this->recordingOutput($messages));

		$this->assertSame([], $this->released);
		$this->assertSame(['info: No publication register configured; no records to hand to the system'], $messages);
	}//end testWithoutAPublicationRegisterNothingIsHanded()

	public function testAFailingSchemaIsSkippedWithAWarningAndTheOthersStillRun(): void {
		$step = $this->step(ownership: $this->ownership(), config: ['publication_register' => 'reg', 'inspection_schema' => 'broken', 'depublication_schema' => 'dep']);
		$messages = [];

		$step->run($this->recordingOutput($messages));

		$this->assertSame(['u-editor' => true, 'u-system' => true], $this->released);
		$this->assertSame(
			['warning: inspection_schema: skipped, schema broken not found', 'info: Handed 1 record(s) to the system.'],
			$messages
		);
	}//end testAFailingSchemaIsSkippedWithAWarningAndTheOthersStillRun()

	public function testEntityRowsAreReadByUuidAndRowsWithoutAUuidAreSkipped(): void {
		$entity = new ObjectEntity();
		$entity->setUuid('u-entity');
		$this->extraRows = [$entity, ['@self' => ['id' => '']], ['id' => 42], 'not a row'];
		$step = $this->step(ownership: new class ($this) {
			public function __construct(private readonly HandRecordsToSystemTest $test) {
			}

			public function releaseToSystem(object $record): array {
				$this->test->release(record: $record);
				return ['changed' => true];
			}
		}, config: ['publication_register' => 'reg', 'depublication_schema' => 'dep']);
		$messages = [];

		$step->run($this->recordingOutput($messages));

		$this->assertSame(['u-editor' => true, 'u-system' => true, 'u-entity' => true], $this->released);
		$this->assertSame(['info: Handed 3 record(s) to the system.'], $messages);
	}//end testEntityRowsAreReadByUuidAndRowsWithoutAUuidAreSkipped()

	public function testADisabledOpenRegisterChangesNothing(): void {
		$step = $this->step(ownership: $this->ownership(), config: ['publication_register' => 'reg', 'depublication_schema' => 'dep'], enabled: false);
		$messages = [];

		$step->run($this->recordingOutput($messages));

		$this->assertSame([], $this->released);
		$this->assertSame(['warning: OpenRegister is not enabled; no records were handed to the system'], $messages);
	}//end testADisabledOpenRegisterChangesNothing()

	public function testUnavailableOpenRegisterServicesChangeNothing(): void {
		$step = $this->step(
			ownership: $this->ownership(),
			config: ['publication_register' => 'reg', 'depublication_schema' => 'dep'],
			containerFailure: new \RuntimeException('no ObjectService')
		);
		$messages = [];

		$step->run($this->recordingOutput($messages));

		$this->assertSame([], $this->released);
		$this->assertSame(['warning: OpenRegister services unavailable; no records were handed to the system: no ObjectService'], $messages);
	}//end testUnavailableOpenRegisterServicesChangeNothing()

	public function testAFullPageIsFollowedByTheNextPage(): void {
		// The three listed rows plus 197 more fill one page of 200 exactly.
		$this->extraRows = array_map(static fn (int $n): array => ['id' => 'u-more-' . $n], range(1, 197));
		$step = $this->step(ownership: $this->ownership(), config: ['publication_register' => 'reg', 'depublication_schema' => 'dep']);

		$step->run($this->createMock(IOutput::class));

		$this->assertSame([1, 2], $this->pages);
	}//end testAFullPageIsFollowedByTheNextPage()
}//end class
