<?php

/**
 * OpenCatalogi anonymous read helper.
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

use Closure;

/**
 * Run a read as an anonymous caller where OpenRegister can switch to one.
 *
 * @spec exclude pure adaptation over the consumed OR ObjectService's optional runAsAnonymous().
 */
trait RunsAsAnonymous {
	/**
	 * Run the read as an anonymous caller, or as it is when OpenRegister cannot switch.
	 *
	 * @param object  $objects OpenRegister's ObjectService.
	 * @param Closure $read    The read.
	 *
	 * @return mixed What the read returns.
	 */
	private static function asAnonymous(object $objects, Closure $read): mixed {
		if (method_exists($objects, 'runAsAnonymous') === true) {
			return $objects->runAsAnonymous($read);
		}

		return $read();
	}//end asAnonymous()
}//end trait
