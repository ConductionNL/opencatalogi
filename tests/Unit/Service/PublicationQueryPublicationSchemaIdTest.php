<?php

/**
 * Tests how the publication schema is found inside a search's schema scope.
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
 * @spec openspec/specs/search/spec.md
 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#task-2.3
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\PublicationQueryService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The first `publication` schema in scope is found; every visited slug is cached, a failed or non-string one as null.
 */
class PublicationQueryPublicationSchemaIdTest extends TestCase {

	/**
	 * A schema mapper answering these slugs; a missing id throws. Counts its lookups.
	 *
	 * @param array<int, mixed> $slugs The slug per schema id.
	 *
	 * @return object
	 */
	private static function mapper(array $slugs): object {
		return new class($slugs) {
			public int $lookups = 0;

			/**
			 * @param array<int, mixed> $slugs
			 */
			public function __construct(private array $slugs) {
			}

			public function find(int $id): object {
				$this->lookups++;
				if (array_key_exists($id, $this->slugs) === false) {
					throw new RuntimeException('no schema ' . $id);
				}

				return new class($this->slugs[$id]) {
					public function __construct(private mixed $slug) {
					}

					public function getSlug(): mixed {
						return $this->slug;
					}
				};
			}
		};
	}

	/**
	 * Resolve the publication schema id with this mapper, scope and cache.
	 *
	 * @param object                  $mapper The schema mapper.
	 * @param array<int, int|string>  $scope  The schema ids in scope.
	 * @param array<int, string|null> $cache  The slug cache, filled in place.
	 *
	 * @return int|null
	 */
	private function resolve(object $mapper, array $scope, array &$cache): ?int {
		$service = new PublicationQueryService(container: $this->createMock(ContainerInterface::class));
		$method = new ReflectionMethod(PublicationQueryService::class, 'resolvePublicationSchemaId');

		return $method->invokeArgs($service, [$mapper, $scope, &$cache]);
	}

	public function testTheFirstPublicationSchemaIsFoundAndEverySlugCached(): void {
		$mapper = self::mapper([3 => 'besluit', 5 => 'publication', 6 => 42, 8 => 'publication']);
		$cache = [];

		self::assertSame(5, $this->resolve($mapper, ['3', 4, 5, 6, 8], $cache));
		self::assertSame([3 => 'besluit', 4 => null, 5 => 'publication', 6 => null, 8 => 'publication'], $cache);
		self::assertSame(5, $mapper->lookups);
	}

	public function testACachedSlugIsNotLookedUpAgain(): void {
		$mapper = self::mapper([5 => 'publication']);
		$cache = [5 => 'besluit', 7 => 'publication'];

		self::assertSame(7, $this->resolve($mapper, [5, 7], $cache));
		self::assertSame(0, $mapper->lookups);
	}

	public function testWithoutAPublicationSchemaInScopeThereIsNone(): void {
		$mapper = self::mapper([3 => 'besluit']);
		$cache = [];

		self::assertNull($this->resolve($mapper, [3, 9], $cache));
		self::assertSame([3 => 'besluit', 9 => null], $cache);
	}
}
