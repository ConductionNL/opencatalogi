<?php
/**
 * Catalogue scope lookup against OpenRegister.
 *
 * Resolves the register and schema slugs of one catalogue scope through the
 * OpenRegister mappers. Split out of CatalogScopeBackfiller to keep that
 * class within the maintainability coupling bound.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenCatalogi.nl
 *
 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use Closure;

/**
 * Resolves the slugs in a catalogue scope against OpenRegister.
 */
class CatalogScopeRegisterLookup {

	/**
	 * Constructor.
	 *
	 * @param Closure $registerMapper Returns the OpenRegister register mapper, or null.
	 * @param Closure $schemaMapper Returns the OpenRegister schema mapper, or null.
	 */
	public function __construct(
		private readonly Closure $registerMapper,
		private readonly Closure $schemaMapper,
	) {
	}//end __construct()

	/**
	 * Resolve the slugs in one catalogue scope against OpenRegister.
	 *
	 * Registers resolve by slug. Schemas resolve only among the schemas those
	 * registers list (see CatalogScopeSlugResolver::resolveScope()). Lookups
	 * bypass RBAC and multitenancy: this runs from the import and from register
	 * events, where there is often no user session.
	 *
	 * @param array<int, mixed> $registers The scope's registers as stored.
	 * @param array<int, mixed> $schemas The scope's schemas as stored.
	 *
	 * @return array{registers: array<int, mixed>, schemas: array<int, mixed>, changed: bool, pending: list<string>}
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-002-a-schema-slug-resolves-only-inside-the-catalogues-own-registers
	 */
	public function resolve(array $registers, array $schemas): array {
		$registerMapper = ($this->registerMapper)();
		$schemaMapper = ($this->schemaMapper)();

		return (new CatalogScopeSlugResolver())->resolveScope(
			registers: $registers,
			schemas: $schemas,
			lookups: new CatalogScopeLookups(
				findRegisterId: static fn (string $slug) => $registerMapper?->find($slug, _rbac: false, _multitenancy: false)?->getId(),
				schemaIdsOfRegister: static fn (int $registerId): array => (
					$registerMapper?->find($registerId, _rbac: false, _multitenancy: false)?->getSchemas() ?? []
				),
				schemaSlugOf: static fn (int $schemaId): ?string => $schemaMapper?->find($schemaId, _rbac: false, _multitenancy: false)?->getSlug()
			)
		);
	}//end resolve()
}//end class
