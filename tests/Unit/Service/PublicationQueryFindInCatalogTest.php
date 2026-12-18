<?php

/**
 * Unit tests for PublicationQueryService::findObjectInCatalog().
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\PublicationQueryService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * An object is looked up in every (register, schema) pair of the catalogue,
 * in order, until one answers; a pair that does not hold it is skipped.
 *
 * @covers \OCA\OpenCatalogi\Service\PublicationQueryService
 */
class PublicationQueryFindInCatalogTest extends TestCase {

	/**
	 * An ObjectService double answering the object from one pair only.
	 *
	 * @param array{0: int|null, 1: int}|null $holder The (register, schema) pair holding the object.
	 * @param bool                            $throws Whether a miss throws instead of answering null.
	 *
	 * @return object The double; `asked` lists the pairs it was asked, in order.
	 */
	private static function objectService(?array $holder, bool $throws): object {
		return new class($holder, $throws) {
			/** @var list<array{0: mixed, 1: mixed}> */
			public array $asked = [];

			/**
			 * Keep the holding pair and the miss mode.
			 *
			 * @param array|null $holder The pair holding the object.
			 * @param bool       $throws Whether a miss throws.
			 */
			public function __construct(private ?array $holder, private bool $throws) {
			}

			/**
			 * Answer the object from the holding pair, else miss.
			 *
			 * @param string $id            The object id.
			 * @param object $options       The register and schema asked.
			 * @param bool   $_rbac         Unused.
			 * @param bool   $_multitenancy Unused.
			 *
			 * @return object|null The object, or null on a quiet miss.
			 */
			public function find(string $id, object $options, bool $_rbac, bool $_multitenancy): ?object {
				$this->asked[] = [$options->register, $options->schema];
				if ([$options->register, $options->schema] === $this->holder) {
					return (object)['id' => $id];
				}

				if ($this->throws === true) {
					throw new DoesNotExistException('Not here');
				}

				return null;
			}
		};
	}

	/**
	 * The service; findObjectInCatalog() needs nothing from the container.
	 *
	 * @return PublicationQueryService
	 */
	private function service(): PublicationQueryService {
		return new PublicationQueryService(container: $this->createMock(originalClassName: ContainerInterface::class));
	}

	/**
	 * Every (register, schema) pair is tried in order until one holds the object.
	 *
	 * @return void
	 */
	public function testEveryPairIsTriedUntilOneHoldsTheObject(): void {
		$objects = self::objectService(holder: [2, 6], throws: true);

		$found = $this->service()->findObjectInCatalog(catalog: ['registers' => ['1', 2], 'schemas' => [5, '6']], id: 'uuid-1', objectService: $objects);

		$this->assertSame(expected: 'uuid-1', actual: $found->id);
		$this->assertSame(expected: [[1, 5], [1, 6], [2, 5], [2, 6]], actual: $objects->asked);
	}

	/**
	 * A pair answering null is a miss like a thrown one.
	 *
	 * @return void
	 */
	public function testANullAnswerAlsoMovesOnToTheNextPair(): void {
		$objects = self::objectService(holder: [1, 6], throws: false);

		$found = $this->service()->findObjectInCatalog(catalog: ['registers' => [1], 'schemas' => [5, 6]], id: 'uuid-1', objectService: $objects);

		$this->assertSame(expected: 'uuid-1', actual: $found->id);
		$this->assertSame(expected: [[1, 5], [1, 6]], actual: $objects->asked);
	}

	/**
	 * A catalogue without registers tries its schemas without a register.
	 *
	 * @return void
	 */
	public function testWithoutRegistersTheSchemasAreTriedWithoutOne(): void {
		$objects = self::objectService(holder: null, throws: true);

		$found = $this->service()->findObjectInCatalog(catalog: ['registers' => '[]', 'schemas' => '[5,6]'], id: 'uuid-1', objectService: $objects);

		$this->assertNull(actual: $found);
		$this->assertSame(expected: [[null, 5], [null, 6]], actual: $objects->asked);
	}

	/**
	 * Unreadable id lists find nothing and ask nothing.
	 *
	 * @return void
	 */
	public function testAnUnreadableCatalogueFindsNothing(): void {
		$objects = self::objectService(holder: null, throws: true);

		$found = $this->service()->findObjectInCatalog(catalog: ['registers' => 'not json', 'schemas' => '5'], id: 'uuid-1', objectService: $objects);

		$this->assertNull(actual: $found);
		$this->assertSame(expected: [], actual: $objects->asked);
	}
}
