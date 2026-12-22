<?php

/**
 * OpenCatalogi federation tombstones.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationServiceInterface;
use OCA\OpenCatalogi\Http\TombstoneResponse;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;

/**
 * The 410 of a withdrawn publication on the federation endpoint (REQ-PWA-002).
 *
 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
 */
final class FederationTombstones {

	/**
	 * Constructor.
	 *
	 * @param OptionalServices $services Resolves the tombstone lookup; without one every miss stays a 404.
	 * @param PublicationServiceInterface $publicationService The catalogue scope a tombstone is looked up in.
	 * @param LoggerInterface|null $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly OptionalServices $services,
		private readonly PublicationServiceInterface $publicationService,
		private readonly ?LoggerInterface $logger = null,
	) {
	}//end __construct()

	/**
	 * The tombstone answer of a withdrawn publication of this instance, or null for the 404.
	 *
	 * Asked only when neither this instance nor a peer serves the id. The portal
	 * reads a publication through this route, so a withdrawn link must answer
	 * the same 410 here as on `/api/{catalogSlug}/{id}`. The lookup covers the
	 * registers and schemas of every catalogue of this instance, reads as the
	 * system and answers only the withdrawal; any failure keeps the 404.
	 *
	 * @param string $id The publication id from the URL.
	 *
	 * @return JSONResponse|null The tombstone answer, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
	 */
	public function tombstone(string $id): ?JSONResponse {
		try {
			$tombstones = $this->services->get(class: PublicationTombstone::class);
			if ($tombstones instanceof PublicationTombstone === false) {
				return null;
			}

			$tombstone = $tombstones->tombstone(query: $this->tombstoneQuery(id: $id));
		} catch (\Throwable $e) {
			$this->logger?->warning('[FederationController::publication] The tombstone lookup failed: ' . $e->getMessage());
			return null;
		}

		if ($tombstone === null) {
			return null;
		}

		return new TombstoneResponse(tombstone: $tombstone);
	}//end tombstone()

	/**
	 * The query that looks a publication up by slug in the catalogs this instance serves.
	 *
	 * @param string $id The slug or id the caller asked for.
	 *
	 * @return CatalogSlugQuery The slug query, scoped to the served registers and schemas.
	 */
	private function tombstoneQuery(string $id): CatalogSlugQuery {
		$scope = $this->publicationService->getCatalogFilters();

		return new CatalogSlugQuery(
			slug: $id,
			catalogSlug: '',
			registers: (array)($scope['registers'] ?? []),
			schemas: (array)($scope['schemas'] ?? [])
		);
	}//end tombstoneQuery()
}//end class
