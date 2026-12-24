<?php

/**
 * What the external source of a case type definition answers, for the service catalogue controller.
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
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\CaseTypeCatalogueServiceInterface;
use OCA\OpenCatalogi\Service\Catalogue\ExternalCatalogueUnreachableException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;

/**
 * Reads a case type definition, or its difference, from the external catalogue it came from,
 * and answers the refusal when the source cannot be asked.
 *
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
 */
class CaseTypeSourceAnswers {

	/**
	 * Constructor.
	 *
	 * @param CaseTypeCatalogueServiceInterface $caseTypeService The case type importer.
	 * @param IL10N $l10n Localisation.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly CaseTypeCatalogueServiceInterface $caseTypeService,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Ask the external catalogue for the case type definition, or answer why it could not be asked.
	 *
	 * @param array{sourceId: string, externalId: string} $source The source id and the external id.
	 *
	 * @return array|JSONResponse The definition, or the unreachable answer.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	public function importedDefinition(array $source): array|JSONResponse {
		try {
			return $this->caseTypeService->importDefinition(sourceId: $source['sourceId'], externalId: $source['externalId']);
		} catch (ExternalCatalogueUnreachableException $e) {
			return $this->unreachableResponse(e: $e);
		}
	}//end importedDefinition()

	/**
	 * The difference against the source of an imported definition, or the refusal for one that was not imported.
	 *
	 * @param array<string, mixed> $local The local case type definition.
	 * @param array<string, mixed> $refusal The body answered when the definition was not imported.
	 *
	 * @return array<string, mixed>|JSONResponse The difference, or the response that refuses.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	public function importedDiff(array $local, array $refusal): array|JSONResponse {
		if ($this->isImported(local: $local) === false) {
			return new JSONResponse(data: $refusal, statusCode: Http::STATUS_BAD_REQUEST);
		}

		return $this->sourceDiff(local: $local);
	}//end importedDiff()

	/**
	 * Whether a definition was imported, so it has a source to resynchronise against.
	 *
	 * @param array<string, mixed> $local The local definition.
	 *
	 * @return bool True when it names a source id.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	private function isImported(array $local): bool {
		$source = ($local['source'] ?? []);
		return is_array($source) === true && ($source['sourceId'] ?? '') !== '';
	}//end isImported()

	/**
	 * The difference between an imported definition and its source.
	 *
	 * @param array<string, mixed> $local The imported local definition.
	 *
	 * @return array<string, mixed>|JSONResponse The difference, or the 502 when the source cannot be reached.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	private function sourceDiff(array $local): array|JSONResponse {
		try {
			return $this->caseTypeService->diffAgainstSource(
				local: $local,
				sourceId: (string)$local['source']['sourceId'],
				externalId: (string)($local['source']['externalId'] ?? '')
			);
		} catch (ExternalCatalogueUnreachableException $e) {
			return $this->unreachableResponse(e: $e);
		}
	}//end sourceDiff()

	/**
	 * The unreachable answer for an external catalogue we could not ask.
	 *
	 * 502, not 200 with an empty list: an administrator told "no definitions"
	 * looks at the national catalogue, and an administrator told "unreachable"
	 * looks at the gateway.
	 *
	 * @param ExternalCatalogueUnreachableException $e The failure.
	 *
	 * @return JSONResponse The refusal.
	 */
	private function unreachableResponse(ExternalCatalogueUnreachableException $e): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'external-catalogue-unreachable',
				'message' => $this->l10n->t('The external catalogue could not be reached, so nothing is known about it right now.'),
				'detail' => $e->getMessage(),
			],
			statusCode: Http::STATUS_BAD_GATEWAY
		);

	}//end unreachableResponse()
}//end class
