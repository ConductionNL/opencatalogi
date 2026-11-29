<?php

/**
 * OpenCatalogi Curated Handling Types.
 *
 * The DiWoo kinds of handling (documenthandelingen) as an officer is offered
 * them on a publication: in the administrator's order, under the
 * organisation's own label where it set one, without the kinds it hid. The
 * publication schema's soortHandeling enum holds the three codes the national
 * index accepts, and the list's members are named by exactly those codes, so
 * a member's label is its code. Only members whose code is one of the three
 * are offered. When the organisation's choices cannot be read, the list is
 * answered in its own order, so the picker never empties.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\ValueList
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
 * @spec openspec/changes/woo-value-list-curation/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\ValueList;

use OCA\OpenCatalogi\Contract\CuratedHandlingTypesInterface;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use RuntimeException;
use Throwable;

/**
 * Orders the kinds of handling by the administrator's choices.
 *
 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */
class CuratedHandlingTypes implements CuratedHandlingTypesInterface {

	/**
	 * The list's name in the organisation's value list choices, as the Woo settings order it.
	 */
	public const SCHEME = 'soortHandeling';

	/**
	 * The codes the publication schema's soortHandeling enum accepts.
	 */
	public const CODES = ['ontvangst', 'vaststelling', 'ondertekening'];

	/**
	 * Constructor.
	 *
	 * @param TooiVocabularyService $vocabulary The DiWoo value lists from the vocabulary register.
	 * @param ValueListChoiceStore  $choices    The organisation's order, own labels and hidden entries.
	 */
	public function __construct(
		private readonly TooiVocabularyService $vocabulary,
		private readonly ValueListChoiceStore $choices,
	) {

	}//end __construct()

	/**
	 * The visible kinds of handling, curated.
	 *
	 * @return list<array{code: string, label: string, uri: string}> The members, first first.
	 *
	 * @throws RuntimeException When the vocabulary register cannot be read.
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function visible(): array {
		$members = [];
		foreach ($this->vocabulary->soortHandelingList() as $label => $uri) {
			$code = mb_strtolower(trim((string)$label));
			if (in_array(needle: $code, haystack: self::CODES, strict: true) === true) {
				$members[] = ['code' => $code, 'label' => (string)$label, 'uri' => (string)$uri];
			}
		}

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
