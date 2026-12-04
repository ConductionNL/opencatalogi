<?php

/**
 * OpenCatalogi federation reads.
 *
 * The optional collaborators of the federation endpoints, resolved from the
 * container, and what the endpoints add to a publication of this instance:
 * its withheld list, its documents, its tombstone and its usage count.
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
 * @spec openspec/specs/federation/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\LocalPublicationStateInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicDocumentsInterface;
use OCA\OpenCatalogi\Service\AppliedFilters;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * What the federation endpoints add to a publication of this instance.
 *
 * @spec openspec/specs/federation/spec.md
 */
final class FederationReads {

	/**
	 * Resolves the optional collaborators.
	 *
	 * @var OptionalServices
	 */
	private readonly OptionalServices $services;

	/**
	 * Negotiates the visitor's language (REQ-PTR-002); null leaves the response untranslated.
	 *
	 * @var PublicationQueryServiceInterface|null
	 */
	private readonly ?PublicationQueryServiceInterface $queryService;

	/**
	 * The request's collector of applied filters (REQ-ASF-001).
	 *
	 * @var AppliedFilters|null
	 */
	private readonly ?AppliedFilters $appliedFilters;

	/**
	 * Adds each document's id, metadata and links to a local attachment list (REQ-PDP-002); null leaves the list as is.
	 *
	 * @var PublicDocumentsInterface|null
	 */
	private readonly ?PublicDocumentsInterface $documents;

	/**
	 * Counts a served local publication and download (ANA-001).
	 *
	 * @var FederationUsage
	 */
	private readonly FederationUsage $usage;

	/**
	 * Constructor.
	 *
	 * @param PublicationServiceInterface $publicationService The catalogue scope a tombstone is looked up in.
	 * @param LoggerInterface|null $logger PSR-3 logger.
	 * @param LocalPublicationStateInterface|null $localState Adds the withheld list (REQ-WDW-003) and the comment period state (REQ-PDP-003).
	 * @param ContainerInterface|null $container DI container for the optional collaborators; null leaves each of them out.
	 */
	public function __construct(
		private readonly PublicationServiceInterface $publicationService,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?LocalPublicationStateInterface $localState = null,
		?ContainerInterface $container = null,
	) {
		$this->services = new OptionalServices(container: $container);
		$this->appliedFilters = $this->services->get(class: AppliedFilters::class);
		$this->documents = $this->services->get(class: PublicDocumentsInterface::class);
		$this->usage = new FederationUsage(services: $this->services, logger: $logger);
		$this->queryService = $this->services->get(class: PublicationQueryServiceInterface::class);
	}//end __construct()

	/**
	 * One optional collaborator, or null when there is none or it is not of the class.
	 *
	 * @param string $class The service to resolve.
	 *
	 * @return object|null The service, or null.
	 *
	 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-search-and-federation-endpoints-answer-cross-origin-calls-req-sco-001
	 */
	public function optional(string $class): ?object {
		return $this->services->get(class: $class);
	}//end optional()

	/**
	 * The query service that negotiates the visitor's language (REQ-PTR-002), or null.
	 *
	 * @return PublicationQueryServiceInterface|null The query service.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function queryService(): ?PublicationQueryServiceInterface {
		return $this->queryService;
	}//end queryService()

	/**
	 * The filters this request applied, as the response states them (REQ-ASF-001).
	 *
	 * @return array<int, array{name: string, value: mixed, reason: string}> The applied filters.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppliedFilters::forResponse() is a pure fail-closed reader.
	 *
	 * @spec openspec/changes/archive/2026-11-24-api-says-what-it-filtered/specs/search/spec.md
	 */
	public function appliedFilters(): array {
		return AppliedFilters::forResponse(appliedFilters: $this->appliedFilters);
	}//end appliedFilters()

	/**
	 * A publication of this instance with the `withheld` list publications#show answers (REQ-WDW-003).
	 *
	 * @param array<string, mixed> $publication The publication.
	 *
	 * @return array<string, mixed> The publication, with its withheld list when its catalogue opted in.
	 *
	 * @spec openspec/specs/federation/spec.md
	 */
	public function withLocalState(array $publication): array {
		if ($this->localState === null) {
			return $publication;
		}

		return $this->localState->addTo(publication: $publication);
	}//end withLocalState()

	/**
	 * A local attachment list with each document's id, metadata and links (REQ-PDP-002).
	 *
	 * @param JSONResponse $response The attachment list.
	 * @param string $id The publication id.
	 *
	 * @return JSONResponse The described list, or the list as it was without the documents service.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/tasks.md#2.1
	 */
	public function describedDocuments(JSONResponse $response, string $id): JSONResponse {
		if ($this->documents === null) {
			return $response;
		}

		return $this->documents->describe(response: $response, catalogSlug: null, publicationId: $id);
	}//end describedDocuments()

	/**
	 * The tombstones of withdrawn publications of this instance (REQ-PWA-002).
	 *
	 * @return FederationTombstones The tombstones.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
	 */
	public function tombstones(): FederationTombstones {
		return new FederationTombstones(services: $this->services, publicationService: $this->publicationService, logger: $this->logger);
	}//end tombstones()

	/**
	 * The usage count of publications of this instance (ANA-001).
	 *
	 * @return FederationUsage The usage count.
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/tasks.md#task-2.1
	 */
	public function usage(): FederationUsage {
		return $this->usage;
	}//end usage()
}//end class
