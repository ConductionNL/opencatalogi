<?php

/**
 * OpenRegister NewOrganisation stub for static analysis.
 *
 * Mirrors openregister/lib/Service/Organisation/NewOrganisation.php
 * (OrganisationService::createOrganisation() takes it since
 * openregister faf28f97b). OpenRegisterOrganisations names it by string
 * and constructs it; psalm analyses this app without OpenRegister
 * installed and needs the class to exist. The real class ships in
 * openregister.
 *
 * @category Tests
 * @package  OCA\OpenRegister\Service\Organisation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Organisation;

/**
 * The details of an organisation to create.
 */
final class NewOrganisation {

	/**
	 * @param string $name        Organisation name.
	 * @param string $description Organisation description.
	 * @param string $uuid        Optional specific UUID to use.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $description = '',
		public readonly string $uuid = '',
	) {
	}//end __construct()
}//end class
