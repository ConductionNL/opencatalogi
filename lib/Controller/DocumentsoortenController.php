<?php

/**
 * OpenCatalogi DiWoo documentsoorten controller.
 *
 * Serves the national list of document types a publication's document type is
 * chosen from (REQ-DWP-002).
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
 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-document-type-comes-from-the-national-documentsoorten-list-req-dwp-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\DocumentTypeVocabularyInterface;
use OCA\OpenCatalogi\Service\ValueList\ValueListChoiceStore;
use OCA\OpenCatalogi\Service\ValueList\ValueListMerge;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The DiWoo documentsoorten value list.
 *
 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-document-type-comes-from-the-national-documentsoorten-list-req-dwp-002
 */
class DocumentsoortenController extends Controller {
	/**
	 * The list's name in the organisation's value list choices.
	 */
	public const SCHEME = 'documentsoorten';

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IL10N $l10n The localization service.
	 * @param IUserSession $userSession The current user session.
	 * @param DocumentTypeVocabularyInterface $vocabulary The DiWoo value lists from the vocabulary register.
	 * @param ValueListChoiceStore $choices The organisation's order, own labels and hidden entries.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly DocumentTypeVocabularyInterface $vocabulary,
		private readonly ValueListChoiceStore $choices,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Return the DiWoo documentsoorten a publication's document type is chosen from.
	 *
	 * Read-only; authenticated, with the same posture as the Woo categories. Each row
	 * carries the code, the Dutch label and the resource URI the publication
	 * stores, as the DiWoo value-list XSD enumerates them (REQ-DWP-002).
	 *
	 * The rows come in the administrator's order, under the organisation's own
	 * label where it set one, without the entries it hid, so the publication
	 * form's document type picker (`x-options-from`) offers them as curated
	 * (REQ-WVL-002). When the choices cannot be read, the national list is
	 * answered in its own order, so a picker never empties.
	 *
	 * @return JSONResponse The documentsoorten and their count.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * A list the vocabulary register cannot answer is a 503 `value-list-unavailable`.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-document-type-comes-from-the-national-documentsoorten-list-req-dwp-002
	 * @spec openspec/changes/woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 *
	 * @no-admin-idor-exempt Returns the national documentsoorten value list from the
	 *   vocabulary register, the same rows for every caller. The endpoint takes no
	 *   parameter, so there is no object id to scope.
	 */
	public function index(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['error' => $this->l10n->t('Not logged in')], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$rows = $this->vocabulary->documentsoortList();
		} catch (\RuntimeException) {
			// The list lives in OpenRegister's vocabulary register; no copy stands in for it.
			return new JSONResponse(data: ['error' => 'value-list-unavailable'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$rows = $this->curated(rows: $rows);

		return new JSONResponse(['results' => $rows, 'total' => count($rows)]);
	}//end index()

	/**
	 * The members in the organisation's order and labels, without the hidden ones.
	 *
	 * @param array<int, array{code: string, label: string, uri: string}> $rows The members in the list's own order.
	 *
	 * @return list<array{code: string, label: string, uri: string}> The visible members, curated.
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	private function curated(array $rows): array {
		try {
			$choices = $this->choices->forScheme(scheme: self::SCHEME);
		} catch (\Throwable) {
			// Without the choices the national list still answers, in its own order.
			return array_values($rows);
		}

		$curated = [];
		foreach ((new ValueListMerge())->merge(source: $rows, choices: $choices) as $entry) {
			if ($entry['hidden'] !== true) {
				$curated[] = ['code' => $entry['code'], 'label' => $entry['label'], 'uri' => $entry['uri']];
			}
		}

		return $curated;
	}//end curated()
}//end class
