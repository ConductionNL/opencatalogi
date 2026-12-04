<?php

/**
 * OpenCatalogi catalog scope rewriter.
 *
 * Rewrites the registers and schemas a catalog names, as slugs or ids, to the
 * numeric ids OpenRegister stores, a schema slug resolving only inside the
 * catalog's own registers.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/catalogs/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use Closure;
use OCP\Common\Exception\NotFoundException;
use RuntimeException;

/**
 * Resolves a catalog's register and schema references to ids.
 *
 * @spec openspec/specs/catalogs/spec.md
 */
final class CatalogScopeRewriter {

	/**
	 * Constructor.
	 *
	 * @param Closure $schemaMapper Gives OpenRegister's SchemaMapper when it is first needed.
	 * @param Closure $registerMapper Gives OpenRegister's RegisterMapper when it is first needed.
	 */
	public function __construct(
		private readonly Closure $schemaMapper,
		private readonly Closure $registerMapper,
	) {
	}//end __construct()

	/**
	 * Compute rewritten register and schema arrays for a catalog object.
	 *
	 * Resolves slug-or-id values in `registers` and `schemas` to integer ids. Returns
	 * only the keys that actually changed, so callers can pass the result straight
	 * into a pre-save hook's `setModifiedData(...)` without overwriting unrelated fields.
	 *
	 * @param array<string, mixed> $object The decoded catalog object payload.
	 *
	 * @return array<string, array<int|string>> Map containing only the changed keys
	 *                                          (`registers` and/or `schemas`). Empty
	 *                                          when nothing needs rewriting.
	 *
	 * @throws \RuntimeException When a slug cannot be resolved to a register/schema.
	 * @throws \Psr\Container\ContainerExceptionInterface
	 * @throws \Psr\Container\NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	public function computeRewrittenRegistersAndSchemas(array $object): array {
		$modified = [];

		$registers = $this->rewrittenIds(
			values: ($object['registers'] ?? null),
			resolve: fn (mixed $register): mixed => $this->registerIdOf(register: $register)
		);
		if ($registers !== null) {
			$modified['registers'] = $registers;
		}

		$schemas = $this->rewrittenSchemaIds(object: $object, modified: $modified);
		if ($schemas !== null) {
			$modified['schemas'] = $schemas;
		}

		return $modified;
	}//end computeRewrittenRegistersAndSchemas()

	/**
	 * Resolve every value of a register or schema list, and report the list only when it changed.
	 *
	 * @param mixed $values The list from the catalogue payload, or anything else.
	 * @param callable $resolve Maps one value to its id; throws when it cannot.
	 *
	 * @return array<int|string, mixed>|null The rewritten list, or null when the
	 *                                       value is not a list or nothing changed.
	 */
	private function rewrittenIds(mixed $values, callable $resolve): ?array {
		if (is_array($values) === false) {
			return null;
		}

		$rewritten = array_map($resolve, $values);
		if ($rewritten === $values) {
			return null;
		}

		return $rewritten;
	}//end rewrittenIds()

	/**
	 * Rewrite the payload's schema list, scoped to the registers after their own rewrite.
	 *
	 * @param array<string, mixed> $object The catalogue payload.
	 * @param array<string, mixed> $modified The keys rewritten so far (`registers` when it changed).
	 *
	 * @return array<int|string, mixed>|null The rewritten schemas, or null when unchanged or absent.
	 */
	private function rewrittenSchemaIds(array $object, array $modified): ?array {
		if (isset($object['schemas']) === false || is_array($object['schemas']) === false) {
			return null;
		}

		$schemaLookup = $this->schemaLookupFor(registers: ($modified['registers'] ?? ($object['registers'] ?? [])));

		return $this->rewrittenIds(
			values: $object['schemas'],
			resolve: fn (mixed $schema): mixed => $this->schemaIdOf(schema: $schema, lookup: $schemaLookup)
		);
	}//end rewrittenSchemaIds()

	/**
	 * Resolve one register slug or id to its id.
	 *
	 * @param mixed $register A register id or slug.
	 *
	 * @return mixed The value itself when it is already an id, otherwise the register's id.
	 *
	 * @throws \RuntimeException When no register has that slug.
	 */
	private function registerIdOf(mixed $register): mixed {
		if ($this->isNumericId(value: $register) === true) {
			return $register;
		}

		try {
			return ($this->registerMapper)()->find($register)->getId();
		} catch (NotFoundException $e) {
			throw new RuntimeException('Register ' . $register . ' not found.');
		}
	}//end registerIdOf()

	/**
	 * Resolve one schema slug or id to its id through the catalogue's schema lookup.
	 *
	 * @param mixed $schema A schema id or slug.
	 * @param callable $lookup Slug to schema id, null when not found (see schemaLookupFor()).
	 *
	 * @return mixed The value itself when it is already an id, otherwise the schema's id.
	 *
	 * @throws \RuntimeException When the lookup finds no schema for the slug.
	 */
	private function schemaIdOf(mixed $schema, callable $lookup): mixed {
		if ($this->isNumericId(value: $schema) === true) {
			return $schema;
		}

		$schemaId = $lookup((string)$schema);
		if ($schemaId === null) {
			throw new RuntimeException('Schema ' . $schema . ' not found.');
		}

		return $schemaId;
	}//end schemaIdOf()

	/**
	 * Build the schema slug lookup for one catalogue.
	 *
	 * When the catalogue names at least one register by id, a schema slug only
	 * resolves to a schema one of those registers lists. A bare slug such as
	 * `module` can name a schema of another app, and the catalogue would then
	 * publish that app's objects. A catalogue without a register keeps the old
	 * global lookup, because there is nothing to scope it to.
	 *
	 * @param array<int, mixed> $registers The catalogue's registers, after rewriting.
	 *
	 * @return callable(string): (int|null) Slug to schema id, null when not found.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function schemaLookupFor(array $registers): callable {
		$registerIds = $this->numericRegisterIds(registers: $registers);
		if ($registerIds === []) {
			return $this->globalSchemaId(...);
		}

		$slugMap = null;
		return function (string $slug) use (&$slugMap, $registerIds): ?int {
			$slugMap ??= $this->scopedSchemaSlugMap(registerIds: $registerIds);
			return ($slugMap[strtolower($slug)] ?? null);
		};
	}//end schemaLookupFor()

	/**
	 * The registers of a catalogue that are given by id, as integers.
	 *
	 * @param array<int, mixed> $registers The catalogue's registers, after rewriting.
	 *
	 * @return array<int, int> The register ids, in list order.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function numericRegisterIds(array $registers): array {
		$registerIds = [];
		foreach ($registers as $register) {
			if ($this->isNumericId(value: $register) === true) {
				$registerIds[] = (int)$register;
			}
		}

		return $registerIds;
	}//end numericRegisterIds()

	/**
	 * The id of the schema with this slug anywhere, for a catalogue without registers.
	 *
	 * @param string $slug The schema slug.
	 *
	 * @return int|null The schema id, or null when no schema has the slug.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function globalSchemaId(string $slug): ?int {
		try {
			return ($this->schemaMapper)()->find($slug)->getId();
		} catch (\Exception) {
			return null;
		}
	}//end globalSchemaId()

	/**
	 * Schema id by lower-cased slug, for the schemas the given registers list.
	 *
	 * @param array<int, int> $registerIds The catalogue's register ids.
	 *
	 * @return array<string, int> The slug map.
	 *
	 * @spec openspec/changes/publish-from-stackiq/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	private function scopedSchemaSlugMap(array $registerIds): array {
		$registerMapper = ($this->registerMapper)();
		$schemaMapper = ($this->schemaMapper)();
		return (new CatalogScopeSlugResolver())->schemaSlugMap(
			registerIds: $registerIds,
			schemaIdsOfRegister: static fn (int $registerId): array => $registerMapper->find($registerId, _rbac: false, _multitenancy: false)->getSchemas(),
			schemaSlugOf: static fn (int $schemaId): ?string => $schemaMapper->find($schemaId, _rbac: false, _multitenancy: false)->getSlug()
		);
	}//end scopedSchemaSlugMap()

	/**
	 * Determine whether a value is already a numeric integer ID (not a slug).
	 *
	 * Used inside computeRewrittenRegistersAndSchemas() to short-circuit
	 * mapper lookups when the value is already a resolved integer ID.
	 *
	 * @param mixed $value The register or schema value to test.
	 *
	 * @return bool True when the value consists entirely of digits.
	 *
	 * @spec openspec/specs/catalogs/spec.md
	 */
	private function isNumericId($value): bool {
		return preg_match("/^\d+$/", (string)$value) === 1;
	}//end isNumericId()
}//end class
