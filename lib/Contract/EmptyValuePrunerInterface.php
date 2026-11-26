<?php

/**
 * OpenCatalogi empty value pruner interface.
 *
 * Removes null and empty-string values, recursively, from an API answer to slim
 * its payload; 0, false and "0" are kept because they mean something.
 *
 * @category Contract
 * @package  OCA\OpenCatalogi\Contract
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec exclude Response-shaping plumbing; recursively prunes empty values to slim the payload, no domain behavior.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

/**
 * Prunes the empty values of an API answer.
 *
 * @spec exclude
 */
interface EmptyValuePrunerInterface {

	/**
	 * Recursively strips empty values (null, empty string, empty array) from an array.
	 *
	 * Used to reduce API response payload by omitting properties that have no value.
	 * Values of 0, false, and "0" are preserved as they are meaningful.
	 *
	 * @param array $data The data array to strip empty values from.
	 *
	 * @return array The data with empty values removed.
	 *
	 * @spec exclude Response-shaping plumbing extracted from PublicationsController; recursively
	 *       prunes empty values to slim the payload, no domain behavior.
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
	 */
	public function stripEmptyValues(array $data): array;
}//end interface
