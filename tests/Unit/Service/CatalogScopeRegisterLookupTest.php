<?php

/**
 * Tests for CatalogScopeRegisterLookup: a catalogue scope that names registers
 * and schemas by slug is resolved to ids through the OpenRegister mappers, and
 * a missing mapper leaves the scope as it was.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\CatalogScopeRegisterLookup;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\CatalogScopeRegisterLookup
 * @uses   \OCA\OpenCatalogi\Service\CatalogScopeLookups
 * @uses   \OCA\OpenCatalogi\Service\CatalogScopeSlugResolver
 * @uses   \OCA\OpenCatalogi\Service\SchemaSlugIndex
 */
class CatalogScopeRegisterLookupTest extends TestCase {

	/**
	 * A mapper stub: `find` answers a register by slug or id, or a schema by id.
	 *
	 * @param array<string|int, object> $rows The rows by slug or id.
	 *
	 * @return object
	 */
	private function mapper(array $rows): object {
		return new class($rows) {
			public function __construct(private array $rows) {
			}

			public function find(string|int $key, bool $_rbac = true, bool $_multitenancy = true): ?object {
				// The lookups must bypass RBAC and multitenancy.
				if ($_rbac === true || $_multitenancy === true) {
					throw new \LogicException('The lookup must bypass RBAC and multitenancy.');
				}

				return ($this->rows[$key] ?? null);
			}
		};
	}//end mapper()

	/**
	 * A register or schema row.
	 *
	 * @param int         $id      The row id.
	 * @param string|null $slug    The slug.
	 * @param array       $schemas The schema ids a register lists.
	 *
	 * @return object
	 */
	private function row(int $id, ?string $slug=null, array $schemas=[]): object {
		return new class($id, $slug, $schemas) {
			public function __construct(private int $id, private ?string $slug, private array $schemas) {
			}

			public function getId(): int {
				return $this->id;
			}

			public function getSlug(): ?string {
				return $this->slug;
			}

			public function getSchemas(): array {
				return $this->schemas;
			}
		};
	}//end row()

	/**
	 * Register and schema slugs become ids, the schema only inside the register's own schemas.
	 *
	 * @return void
	 */
	public function testSlugsResolveToIdsInsideTheRegistersOwnSchemas(): void {
		$register = $this->row(id: 5, slug: 'publications', schemas: [9]);
		$registers = $this->mapper(['publications' => $register, 5 => $register]);
		$schemas = $this->mapper([9 => $this->row(id: 9, slug: 'publication')]);

		$lookup = new CatalogScopeRegisterLookup(
			registerMapper: static fn () => $registers,
			schemaMapper: static fn () => $schemas
		);

		$result = $lookup->resolve(registers: ['publications'], schemas: ['publication']);

		$this->assertSame(['5'], $result['registers']);
		$this->assertSame(['9'], $result['schemas']);
		$this->assertTrue($result['changed']);
		$this->assertSame([], $result['pending']);
	}//end testSlugsResolveToIdsInsideTheRegistersOwnSchemas()

	/**
	 * Without OpenRegister mappers nothing resolves, and the slugs stay pending.
	 *
	 * @return void
	 */
	public function testWithoutMappersTheScopeStaysAsStored(): void {
		$lookup = new CatalogScopeRegisterLookup(
			registerMapper: static fn () => null,
			schemaMapper: static fn () => null
		);

		$result = $lookup->resolve(registers: ['publications'], schemas: ['publication']);

		$this->assertSame(['publications'], $result['registers']);
		$this->assertSame(['publication'], $result['schemas']);
		$this->assertFalse($result['changed']);
		$this->assertContains('publications', $result['pending']);
	}//end testWithoutMappersTheScopeStaysAsStored()
}//end class
