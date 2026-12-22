<?php

/**
 * Unit tests for making a publication as the system and publishing it.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-publication-is-public-only-in-the-published-state-and-every-publish-path-moves-the-lifecycle-req-plc-003
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\Publication\SystemPublicationStore;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Tests for {@see SystemPublicationStore}.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\SystemPublicationStore
 * @uses \OCA\OpenCatalogi\Service\Publication\PublishTransition
 */
class SystemPublicationStoreTest extends TestCase {

	/**
	 * The lifecycle moves the store asked for, as `[transition, id, stored]`.
	 *
	 * @var array<int, array<int, string>>
	 */
	private array $moves = [];

	/**
	 * A store over an object service that finds the given publications and saves new ones as `new-1`.
	 *
	 * @param array<string, array<string, mixed>|null> $found   Uuid => stored properties; null throws.
	 * @param mixed                                    $catalog The category registry the container answers, or a Throwable.
	 * @param bool                                     $installed Whether OpenRegister is installed.
	 *
	 * @return SystemPublicationStore
	 */
	private function store(array $found = [], mixed $catalog = null, bool $installed = true): SystemPublicationStore {
		$objects = new class($found) {
			/**
			 * The objects saved.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $saved = [];

			/**
			 * @param array<string, array<string, mixed>|null> $found The publications found.
			 */
			public function __construct(private array $found) {
			}

			/**
			 * @param string $id            The uuid.
			 * @param mixed  $options       The find options.
			 * @param bool   $_rbac         Whether RBAC applies.
			 * @param bool   $_multitenancy Whether multitenancy applies.
			 * @return array<string, mixed>
			 */
			public function find(string $id, mixed $options, bool $_rbac, bool $_multitenancy): array {
				if (isset($this->found[$id]) === false) {
					throw new RuntimeException(message: 'not found');
				}

				return $this->found[$id];
			}

			/**
			 * @param array<string, mixed> $object        The properties.
			 * @param mixed                $options       The save options.
			 * @param bool                 $_rbac         Whether RBAC applies.
			 * @param bool                 $_multitenancy Whether multitenancy applies.
			 * @return array<string, mixed>
			 */
			public function saveObject(array $object, mixed $options, bool $_rbac, bool $_multitenancy): array {
				$this->saved[] = $object;
				return array_merge($object, ['@self' => ['id' => 'new-1']]);
			}
		};
		$transition = $this->createMock(originalClassName: PublishTransition::class);
		$transition->method('approveAsSystem')->willReturnCallback(
			callback: function (string $id, string $stored): string {
				$this->moves[] = ['approve', $id, $stored];
				return 'approved';
			}
		);
		$transition->method('publishAsSystem')->willReturnCallback(
			callback: function (string $id, string $stored, string $publicationDate): object {
				$this->moves[] = ['publish', $id, $stored];
				return new \stdClass();
			}
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			callback: static function (string $id) use ($objects, $transition, $catalog): mixed {
				if ($id === PublishTransition::class) {
					return $transition;
				}

				if ($id === InformationCategoryRegistryInterface::class) {
					if ($catalog instanceof \Throwable) {
						throw $catalog;
					}

					return $catalog;
				}

				return $objects;
			}
		);
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('isInstalled')->willReturn(value: $installed);

		return new SystemPublicationStore(container: $container, appManager: $apps);
	}//end store()

	/**
	 * A new publication is saved and moved through approval to published.
	 *
	 * @return void
	 */
	public function testANewPublicationIsSavedAndPublished(): void {
		$store = $this->store();
		$result = $store->publish(record: $store->create(properties: ['title' => 'Besluit']), now: '2026-11-29T10:00:00+00:00');

		$this->assertSame(expected: 'new-1', actual: $result['id']);
		$this->assertSame(expected: 'Besluit', actual: $result['title']);
		$this->assertSame(expected: [['approve', 'new-1', 'draft'], ['publish', 'new-1', 'approved']], actual: $this->moves);
	}//end testANewPublicationIsSavedAndPublished()

	/**
	 * An earlier publication is found with its title; one already published is not moved.
	 *
	 * @return void
	 */
	public function testAnEarlierPublicationIsTakenWithoutAPayload(): void {
		$store = $this->store(found: ['pub-1' => ['title' => 'Eerder', 'status' => 'published']]);
		$payload = static function (): array {
			throw new RuntimeException(message: 'no payload for an earlier publication');
		};

		$result = $store->publish(record: (array)$store->find(id: 'pub-1'), now: 'now');

		$this->assertSame(expected: ['pub-1', 'Eerder'], actual: [$result['id'], $result['title']]);
		$this->assertSame(expected: [], actual: $this->moves);
	}//end testAnEarlierPublicationIsTakenWithoutAPayload()

	/**
	 * A publication that is gone, or no uuid, is none.
	 *
	 * @return void
	 */
	public function testAGonePublicationIsNone(): void {
		$this->assertNull(actual: $this->store()->find(id: 'gone'));
		$this->assertNull(actual: $this->store()->find(id: ''));
	}//end testAGonePublicationIsNone()

	/**
	 * Without OpenRegister nothing is looked up.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterItRefuses(): void {
		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'OpenRegister is not installed');
		$this->store(installed: false)->find(id: 'pub-1');
	}//end testWithoutOpenRegisterItRefuses()

	/**
	 * A code the registry serves is kept; an unknown code, no code or no registry gives the fallback.
	 *
	 * @return void
	 */
	public function testACategoryIsKeptOnlyWhenTheRegistryServesIt(): void {
		$registry = $this->createMock(originalClassName: InformationCategoryRegistryInterface::class);
		$registry->method('find')->willReturnCallback(callback: static fn (string $code): ?array => ['known' => ['code' => 'known']][$code] ?? null);

		$this->assertSame(expected: 'known', actual: $this->store(catalog: $registry)->servedCategory(code: 'known', fallback: 'default'));
		$this->assertSame(expected: 'default', actual: $this->store(catalog: $registry)->servedCategory(code: 'unknown', fallback: 'default'));
		$this->assertSame(expected: 'default', actual: $this->store(catalog: $registry)->servedCategory(code: '', fallback: 'default'));
		$this->assertSame(
			expected: 'default',
			actual: $this->store(catalog: new RuntimeException(message: 'no registry'))->servedCategory(code: 'known', fallback: 'default')
		);
		$this->assertSame(expected: 'default', actual: $this->store(catalog: new \stdClass())->servedCategory(code: 'known', fallback: 'default'));
	}//end testACategoryIsKeptOnlyWhenTheRegistryServesIt()

	/**
	 * A store over an object service whose find() and saveObject() answer the given values in turn.
	 *
	 * @param array<int, mixed> $finds The values find() answers, in turn.
	 * @param array<int, mixed> $saves The values saveObject() answers, in turn.
	 *
	 * @return SystemPublicationStore
	 */
	private function entityStore(array $finds = [], array $saves = []): SystemPublicationStore {
		$objects = new class($finds, $saves) {
			/**
			 * @param array<int, mixed> $finds The find answers.
			 * @param array<int, mixed> $saves The save answers.
			 */
			public function __construct(private array $finds, private array $saves) {
			}

			/**
			 * @return mixed
			 */
			public function find(string $id, mixed $options, bool $_rbac, bool $_multitenancy): mixed {
				return array_shift($this->finds);
			}

			/**
			 * @return mixed
			 */
			public function saveObject(array $object, mixed $options, bool $_rbac, bool $_multitenancy): mixed {
				return array_shift($this->saves);
			}
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($objects);

		return new SystemPublicationStore(container: $container);
	}//end entityStore()

	/**
	 * Entities are read through getObject(), jsonSerialize() or getUuid(), and a null find is none.
	 *
	 * @return void
	 */
	public function testEntitiesAreReadThroughTheirAccessors(): void {
		$withObject = new class {
			/**
			 * @return array<string, string>
			 */
			public function getObject(): array {
				return ['title' => 'Uit getObject'];
			}

			/**
			 * @return string
			 */
			public function getUuid(): string {
				return 'uuid-7';
			}
		};
		$serialisable = new class {
			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['title' => 'Uit jsonSerialize', 'id' => 'json-3'];
			}
		};
		$store = $this->entityStore(finds: [null, $withObject, $serialisable], saves: [$withObject, $serialisable]);

		$this->assertNull(actual: $store->find(id: 'pub-1'));
		$this->assertSame(expected: 'Uit getObject', actual: $store->find(id: 'pub-2')['title']);
		$this->assertSame(expected: 'Uit jsonSerialize', actual: $store->find(id: 'pub-3')['title']);
		$this->assertSame(expected: 'uuid-7', actual: $store->create(properties: ['title' => 'a'])['id']);
		$this->assertSame(expected: 'json-3', actual: $store->create(properties: ['title' => 'b'])['id']);
	}//end testEntitiesAreReadThroughTheirAccessors()
}//end class
