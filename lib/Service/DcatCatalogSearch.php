<?php

/**
 * DcatCatalogSearch
 *
 * Reads the publications of a catalog's DCAT scope from OpenRegister: one page of
 * the feed, or one publication by uuid. Split out of DcatService so that class
 * stays under the phpmd length limit.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Service\Publication\UnlistedPublications;

/**
 * Searches the publications of a catalog's DCAT scope.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope and UnlistedPublications expose pure static helpers.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md
 */
class DcatCatalogSearch {
	/**
	 * Constructor for DcatCatalogSearch.
	 *
	 * @param OpenRegisterLookup $openRegister The guarded OpenRegister services
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
	) {
	}//end __construct()

	/**
	 * The publication carrying the given uuid.
	 *
	 * @param array  $publications The publications as arrays
	 * @param string $uuid         The uuid to find
	 *
	 * @return array|null The publication, or null when none carries the uuid
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	private function publicationWithUuid(array $publications, string $uuid): ?array {
		foreach ($publications as $publication) {
			if (self::uuidOf(publication: $publication) === $uuid) {
				return $publication;
			}
		}

		return null;
	}//end publicationWithUuid()

	/**
	 * The publication with this uuid in the catalogue scope, as the caller may read it.
	 *
	 * Fails closed on an empty scope or uuid, and on a result that is not that uuid.
	 *
	 * @param array<string, mixed> $scope The resolved catalogue scope.
	 * @param string $uuid The publication uuid.
	 *
	 * @return array<string, mixed>|null The publication, or null.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::writeScope() is a pure static function.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 */
	public function findInScope(array $scope, string $uuid): ?array {
		if ($uuid === '' || $scope['schemas'] === [] || $scope['registers'] === []) {
			return null;
		}

		$query = ['_limit' => 1, '_page' => 1, '_ids' => [$uuid]];
		$query = CallerScope::writeScope(query: $query, registers: $scope['registers'], schemas: $scope['schemas']);
		$result = $this->objectService()->searchObjectsPaginated(query: $query, _rbac: true, _multitenancy: false);

		return $this->publicationWithUuid(publications: array_map(self::toArray(...), ($result['results'] ?? [])), uuid: $uuid);
	}//end findInScope()

	/**
	 * The query for one page of a catalogue's publications, newest first.
	 *
	 * One schema in one register is the scalar fast path; anything else keeps the
	 * lists OR's routers read (CallerScope::writeScope()).
	 *
	 * @param array $scope The catalogue scope (registers, schemas)
	 * @param int   $page  The page number
	 *
	 * @return array The search query
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md
	 */
	private function catalogPageQuery(array $scope, int $page): array {
		$searchQuery = CallerScope::writeScope(
			query: ['_limit' => DcatService::MAX_PER_PAGE, '_page' => $page],
			registers: $scope['registers'],
			schemas: $scope['schemas']
		);
		$searchQuery['_order']['updated'] = 'desc';

		return $searchQuery;
	}//end catalogPageQuery()

	/**
	 * Search one page of the catalog's publications, newest first.
	 *
	 * FAILS CLOSED on an empty scope: no schema or no register yields zero datasets,
	 * never a register-wide search (WOO-581). RBAC governs visibility (PUB-001 /
	 * WOO-001): anonymous callers receive only publicly visible objects.
	 *
	 * @param array $scope The resolved catalog scope.
	 * @param int $page The 1-based page number.
	 *
	 * @return array The paginated search result.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CallerScope::writeScope() is a pure static function.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-only-publicly-visible-objects-appear-in-the-feed-dcat-003
	 */
	public function searchCatalogPage(array $scope, int $page): array {
		if ($scope['schemas'] === [] || $scope['registers'] === []) {
			return ['results' => [], 'next' => null];
		}

		$searchQuery = $this->catalogPageQuery(scope: $scope, page: $page);

		// Every translation of the translatable fields, so each language becomes its
		// own tagged literal (publication-translations REQ-PTR-002); reset after.
		$languageService = $this->languageService();
		$languageService?->setReturnAllTranslations(true);
		try {
			// REQ-PLC-006: the DCAT feed never carries an unlisted publication.
			$found = $this->objectService()->searchObjectsPaginated(query: $searchQuery, _rbac: true, _multitenancy: false);

			return UnlistedPublications::withoutUnlisted(page: $found);
		} finally {
			$languageService?->setReturnAllTranslations(false);
		}
	}//end searchCatalogPage()

	/**
	 * OpenRegister's request-scoped language service, or null when OpenRegister
	 * is absent or predates translations (the feed then stays in the source language).
	 *
	 * @return object|null The service.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function languageService(): ?object {
		try {
			$service = $this->openRegister->installedService('OCA\OpenRegister\Service\LanguageService', 'OpenRegister is not available.');
		} catch (\Throwable) {
			return null;
		}

		if (is_object($service) === false || method_exists($service, 'setReturnAllTranslations') === false) {
			return null;
		}

		return $service;
	}//end languageService()

	/**
	 * Resolve the OpenRegister ObjectService from the container.
	 *
	 * @return \OCA\OpenRegister\Service\ObjectService The OpenRegister ObjectService.
	 *
	 * @throws \RuntimeException When OpenRegister is not installed.
	 */
	private function objectService(): \OCA\OpenRegister\Service\ObjectService {
		return $this->openRegister->installedService('OCA\OpenRegister\Service\ObjectService', 'OpenRegister service is not available.');
	}//end objectService()

	/**
	 * The uuid of a publication: its `@self.uuid`, else its `id`, else ''.
	 *
	 * @param array $publication The publication.
	 *
	 * @return string The uuid.
	 */
	private static function uuidOf(array $publication): string {
		return (string)($publication['@self']['uuid'] ?? $publication['id'] ?? '');
	}//end uuidOf()

	/**
	 * Normalise an OpenRegister entity or array result to an array.
	 *
	 * @param mixed $item An ObjectEntity (jsonSerialize) or a plain array.
	 *
	 * @return array<string, mixed> The array representation.
	 */
	private static function toArray(mixed $item): array {
		if (is_array($item) === true) {
			return $item;
		}

		if (is_object($item) === true && method_exists($item, 'jsonSerialize') === true) {
			return $item->jsonSerialize();
		}

		return [];
	}//end toArray()
}//end class
