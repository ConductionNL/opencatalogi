<?php

/**
 * Nextcloud's template output helper, for rendering an app template in a unit test.
 *
 * Mirrors `p()` in Nextcloud's lib/private/Template/functions.php: it prints
 * its argument HTML-escaped. Loaded only where the real one is absent.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

if (function_exists('p') === false) {
	/**
	 * Print a string HTML-escaped.
	 *
	 * @param mixed $string The value.
	 *
	 * @return void
	 */
	function p($string): void {
		echo htmlspecialchars(string: (string)$string, flags: ENT_QUOTES, encoding: 'UTF-8');
	}
}
