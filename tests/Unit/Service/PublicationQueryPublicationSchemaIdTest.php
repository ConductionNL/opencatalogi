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
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-2.3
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
			/**
			 * How often find() was called.
			 *
			 * @var integer
			 */
			public int $lookups = 0;

			/**
			 * The mapper over these slugs.
			 *
			 * @param array<int, mixed> $slugs The slug per schema id.
			 */
			public function __construct(private array $slugs) {
			}

			/**
			 * The schema with this id.
			 *
			 * @param int $id The schema id.
			 *
			 * @return object
			 */
			public function find(int $id): object {
				$this->lookups++;
				if (array_key_exists($id, $this->slugs) === false) {
					throw new RuntimeException(message: 'no schema ' . $id);
				}

				return new class($this->slugs[$id]) {
					/**
					 * The schema with this slug.
					 *
					 * @param mixed $slug The slug.
					 */
					public function __construct(private mixed $slug) {
					}

					/**
					 * The slug.
					 *
					 * @return mixed
					 */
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
		$service = new PublicationQueryService(container: $this->createMock(originalClassName: ContainerInterface::class));
		$method = new ReflectionMethod(objectOrMethod: PublicationQueryService::class, method: 'resolvePublicationSchemaId');

		return $method->invokeArgs($service, [$mapper, $scope, &$cache]);
	}

	/**
	 * The first publication schema in scope wins; every visited slug is cached, a failed or non-string one as null.
	 *
	 * @return void
	 */
	public function testTheFirstPublicationSchemaIsFoundAndEverySlugCached(): void {
		$mapper = self::mapper(slugs: [3 => 'besluit', 5 => 'publication', 6 => 42, 8 => 'publication']);
		$cache = [];

		self::assertSame(expected: 5, actual: $this->resolve(mapper: $mapper, scope: ['3', 4, 5, 6, 8], cache: $cache));
		self::assertSame(expected: [3 => 'besluit', 4 => null, 5 => 'publication', 6 => null, 8 => 'publication'], actual: $cache);
		self::assertSame(expected: 5, actual: $mapper->lookups);
	}

	/**
	 * A slug already in the cache is not looked up again.
	 *
	 * @return void
	 */
	public function testACachedSlugIsNotLookedUpAgain(): void {
		$mapper = self::mapper(slugs: [5 => 'publication']);
		$cache = [5 => 'besluit', 7 => 'publication'];

		self::assertSame(expected: 7, actual: $this->resolve(mapper: $mapper, scope: [5, 7], cache: $cache));
		self::assertSame(expected: 0, actual: $mapper->lookups);
	}

	/**
	 * Without a publication schema in scope there is none.
	 *
	 * @return void
	 */
	public function testWithoutAPublicationSchemaInScopeThereIsNone(): void {
		$mapper = self::mapper(slugs: [3 => 'besluit']);
		$cache = [];

		self::assertNull(actual: $this->resolve(mapper: $mapper, scope: [3, 9], cache: $cache));
		self::assertSame(expected: [3 => 'besluit', 9 => null], actual: $cache);
	}
}
