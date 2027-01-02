<?php

/**
 * Reads the sources of one application from OpenRegister's source mapper.
 *
 * OpenRegister lists sources through `findList(ListQuery)` since 22 December 2026 and
 * no longer has `findAll`; an older OpenRegister has `findAll` and no `findList`. The
 * feed service and the obligations read through this class so both work on either.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Harvest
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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Harvest;

/**
 * The sources of one application, on the current or an older OpenRegister.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
 */
final class SourceLister {

	/**
	 * OpenRegister's listing parameter object, named as text so an older OpenRegister without it still loads.
	 */
	private const LIST_QUERY = 'OCA\OpenRegister\Kernel\Contracts\ListQuery';

	/**
	 * The sources of an application, without a limit.
	 *
	 * @param object $mapper      OpenRegister's source mapper.
	 * @param string $application The application that owns the sources.
	 *
	 * @return array<int, object> The sources.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-2.1
	 */
	public static function list(object $mapper, string $application): array {
		$filters = ['application' => $application];

		if (method_exists(object_or_class: $mapper, method: 'findList') === true) {
			$class = self::LIST_QUERY;
			return array_values((array) $mapper->findList($class::unbounded(filters: $filters)));
		}

		return array_values((array) $mapper->findAll(null, null, $filters));
	}//end list()
}//end class
