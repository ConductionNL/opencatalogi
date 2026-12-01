<?php

/**
 * Unit tests for PublicationQueryService::findObjectInCatalog().
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md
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
	 */
	private static function objectService(?array $holder, bool $throws): object {
		return new class($holder, $throws) {
			/** @var list<array{0: mixed, 1: mixed}> */
			public array $asked = [];

			public function __construct(private ?array $holder, private bool $throws) {
			}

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

	private function service(): PublicationQueryService {
		return new PublicationQueryService(container: $this->createMock(ContainerInterface::class));
	}

	public function testEveryPairIsTriedUntilOneHoldsTheObject(): void {
		$objects = self::objectService([2, 6], true);

		$found = $this->service()->findObjectInCatalog(['registers' => ['1', 2], 'schemas' => [5, '6']], 'uuid-1', $objects);

		$this->assertSame('uuid-1', $found->id);
		$this->assertSame([[1, 5], [1, 6], [2, 5], [2, 6]], $objects->asked);
	}

	public function testANullAnswerAlsoMovesOnToTheNextPair(): void {
		$objects = self::objectService([1, 6], false);

		$found = $this->service()->findObjectInCatalog(['registers' => [1], 'schemas' => [5, 6]], 'uuid-1', $objects);

		$this->assertSame('uuid-1', $found->id);
		$this->assertSame([[1, 5], [1, 6]], $objects->asked);
	}

	public function testWithoutRegistersTheSchemasAreTriedWithoutOne(): void {
		$objects = self::objectService(null, true);

		$found = $this->service()->findObjectInCatalog(['registers' => '[]', 'schemas' => '[5,6]'], 'uuid-1', $objects);

		$this->assertNull($found);
		$this->assertSame([[null, 5], [null, 6]], $objects->asked);
	}

	public function testAnUnreadableCatalogueFindsNothing(): void {
		$objects = self::objectService(null, true);

		$found = $this->service()->findObjectInCatalog(['registers' => 'not json', 'schemas' => '5'], 'uuid-1', $objects);

		$this->assertNull($found);
		$this->assertSame([], $objects->asked);
	}
}
