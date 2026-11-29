<?php

/**
 * Contract of the DiWoo kinds of handling as the organisation curated them, for callers in other components.
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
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
 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

/**
 * The kinds of handling (soort handeling) an officer is offered (implemented by CuratedHandlingTypes).
 * Callers outside Service/ depend on this interface instead of on the class.
 */
interface CuratedHandlingTypesInterface {
	/**
	 * The visible kinds of handling in the administrator's order, under the organisation's own label.
	 *
	 * @return list<array{code: string, label: string, uri: string}> The members, first first.
	 *
	 * @throws \RuntimeException When the vocabulary register cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrators-order-drives-every-pick-list-req-wvl-002
	 */
	public function visible(): array;
}//end interface
