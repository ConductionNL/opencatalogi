<?php

/**
 * Content negotiation on a dataset IRI of the DCAT feed.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\DcatDereferenceInterface;
use OCA\OpenCatalogi\Contract\DcatSerializerInterface;
use OCA\OpenCatalogi\Http\DcatNegotiation;
use OCA\OpenCatalogi\Http\DcatResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Answers a dataset IRI in the representation its Accept header puts first.
 *
 * The dataset IRI the feed emits is the public publication URL. Asked for
 * Turtle or RDF/XML it answers that one dataset's DCAT graph, built from the
 * same search with RBAC on as the catalogue feed, so a publication the caller
 * cannot read is a 404. Asked for HTML it redirects to the publication page.
 * Any other Accept header leaves the publication answer as it is.
 *
 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
 */
class DcatDereference implements DcatDereferenceInterface {


	/**
	 * Constructor.
	 *
	 * @param DcatService $dcat Builds the dataset graph.
	 * @param DcatSerializerInterface $serializer Writes the graph in the asked format.
	 * @param IURLGenerator $urls Builds the publication page URL.
	 * @param IL10N $l10n Translates the refusal.
	 */
	public function __construct(
		private readonly DcatService $dcat,
		private readonly DcatSerializerInterface $serializer,
		private readonly IURLGenerator $urls,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The representation the Accept header puts first, when this IRI answers it itself.
	 *
	 * @param string|null $accept The Accept header.
	 *
	 * @return string|null `turtle`, `rdfxml` or `html`; null for anything else, the publication JSON answers that.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) DcatNegotiation::preferred() is a pure reading of the Accept header.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 */
	public static function preferred(?string $accept): ?string {
		return DcatNegotiation::preferred(accept: $accept);
	}//end preferred()

	/**
	 * Answer a dataset IRI in a representation `preferred()` named.
	 *
	 * The caller has guarded the catalogue with the read-rule guard, as for the feed.
	 *
	 * @param array<string, mixed> $catalog The guarded catalogue.
	 * @param string $catalogSlug The catalogue slug.
	 * @param string $id The publication uuid from the IRI.
	 * @param string $kind `turtle`, `rdfxml` or `html`.
	 *
	 * @return Response The graph, the redirect, or a 404.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function answer(array $catalog, string $catalogSlug, string $id, string $kind): Response {
		return $this->answerAs(dataset: ['catalog' => $catalog, 'catalogSlug' => $catalogSlug, 'id' => $id], kind: $kind);
	}//end answer()

	/**
	 * Answer one dataset of a guarded catalogue in the named representation.
	 *
	 * @param array{catalog: array<string, mixed>, catalogSlug: string, id: string} $dataset The catalogue, its slug and the publication uuid.
	 * @param string                                                                 $kind    `turtle`, `rdfxml` or `html`.
	 *
	 * @return Response The graph, the redirect, or a 404.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function answerAs(array $dataset, string $kind): Response {
		if ($kind === 'html') {
			return $this->pageRedirect(dataset: $dataset);
		}

		$document = $this->datasetDocument(dataset: $dataset);
		if ($document === null) {
			return new JSONResponse(['error' => $this->l10n->t('Publication not found')], 404);
		}

		return new DcatResponse(
			body: $this->serializer->serialize($document, $kind),
			contentType: DcatSerializerInterface::FORMATS[$kind],
			status: 200,
			headers: ['Vary' => 'Accept']
		);
	}//end answerAs()

	/**
	 * The dataset's DCAT document, or null when its catalogue does not publish DCAT or the dataset is not found.
	 *
	 * @param array{catalog: array<string, mixed>, catalogSlug: string, id: string} $dataset The resolved dataset.
	 *
	 * @return array<string, mixed>|null The document, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 */
	private function datasetDocument(array $dataset): ?array {
		if ($this->dcat->isDcatEnabled($dataset['catalog']) === false) {
			return null;
		}

		return $this->dcat->buildDatasetDocument(catalog: $dataset['catalog'], catalogSlug: $dataset['catalogSlug'], uuid: $dataset['id']);
	}//end datasetDocument()

	/**
	 * The redirect a browser gets: the publication's page in its catalogue.
	 *
	 * @param array{catalog: array<string, mixed>, catalogSlug: string, id: string} $dataset The resolved dataset.
	 *
	 * @return RedirectResponse
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-catalogue-and-dataset-iris-dereference-as-linked-data-req-dcc-003
	 */
	private function pageRedirect(array $dataset): RedirectResponse {
		return new RedirectResponse(
			$this->urls->linkToRoute('opencatalogi.ui.publicationsPage', ['catalogSlug' => $dataset['catalogSlug'], 'id' => $dataset['id']])
		);
	}//end pageRedirect()
}//end class
