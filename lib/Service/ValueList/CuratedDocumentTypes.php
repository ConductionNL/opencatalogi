<?php

/**
 * OpenCatalogi Curated Document Types.
 *
 * The national document types (DiWoo documentsoorten) as an officer is
 * offered them: in the administrator's order, under the organisation's own
 * label where it set one, without the types it hid. The national list itself
 * stays in OpenRegister's vocabulary register; when the organisation's
 * choices cannot be read, the list is answered in its own order, so a
 * picker never empties. Ordering and hiding decide what an officer is
 * offered, never what a stored publication may carry.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\ValueList
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/woo-value-list-curation/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\ValueList;

use OCA\OpenCatalogi\Contract\CuratedDocumentTypesInterface;
use OCA\OpenCatalogi\Contract\DocumentTypeVocabularyInterface;
use RuntimeException;
use Throwable;

/**
 * Orders the national document types by the administrator's choices.
 *
 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */
class CuratedDocumentTypes implements CuratedDocumentTypesInterface {

	/**
	 * The list's name in the organisation's value list choices.
	 */
	public const SCHEME = 'documentsoorten';

	/**
	 * Constructor.
	 *
	 * @param DocumentTypeVocabularyInterface $vocabulary The DiWoo value lists from the vocabulary register.
	 * @param ValueListChoiceStore            $choices    The organisation's order, own labels and hidden entries.
	 */
	public function __construct(
		private readonly DocumentTypeVocabularyInterface $vocabulary,
		private readonly ValueListChoiceStore $choices,
	) {

	}//end __construct()

	/**
	 * The visible document types, curated.
	 *
	 * @return list<array{code: string, label: string, uri: string}> The members, first first.
	 *
	 * @throws RuntimeException When the vocabulary register cannot be read.
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function visible(): array {
		$members = array_values($this->vocabulary->documentsoortList());

		try {
			$choices = $this->choices->forScheme(scheme: self::SCHEME);
		} catch (Throwable) {
			// Without the choices the national list still answers, in its own order.
			return $members;
		}

		$curated = [];
		foreach ((new ValueListMerge())->merge(source: $members, choices: $choices) as $entry) {
			if ($entry['hidden'] !== true) {
				$curated[] = ['code' => $entry['code'], 'label' => $entry['label'], 'uri' => $entry['uri']];
			}
		}

		return $curated;

	}//end visible()
}//end class
