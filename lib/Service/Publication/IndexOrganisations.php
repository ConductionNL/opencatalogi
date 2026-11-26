<?php

/**
 * OpenCatalogi index organisations.
 *
 * The name and TOOI identifier of the organisation a catalog names, read from
 * OpenRegister, for the registration request to the national index.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-woo-index-registration-is-requested-through-the-gateway-req-wih-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Service\SettingsService;
use Throwable;

/**
 * Reads the organisation of a catalog from OpenRegister.
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-woo-index-registration-is-requested-through-the-gateway-req-wih-003
 */
final class IndexOrganisations {

	/**
	 * Constructor.
	 *
	 * @param SettingsService $settings The OpenRegister reader.
	 */
	public function __construct(
		private readonly SettingsService $settings,
	) {
	}//end __construct()

	/**
	 * The organisation a catalog names, read from OpenRegister.
	 *
	 * @param object $catalog The catalog.
	 *
	 * @return array{name: string, tooiIdentifier: string}|null The organisation, or null when it cannot be read.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-the-woo-index-registration-is-requested-through-the-gateway-req-wih-003
	 */
	public function ofCatalog(object $catalog): ?array {
		return $this->organisation(uuid: (string)($catalog->jsonSerialize()['organization'] ?? ''));
	}//end ofCatalog()

	/**
	 * An organisation's name and TOOI identifier, read from OpenRegister.
	 *
	 * @param string $uuid The organisation.
	 *
	 * @return array{name: string, tooiIdentifier: string}|null The organisation, or null when it cannot be read.
	 */
	private function organisation(string $uuid): ?array {
		if ($uuid === '') {
			return null;
		}

		try {
			$results = $this->settings->getObjectService()->searchObjects(
				query: ['@self' => ['uuid' => $uuid]],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}

		return $this->organisationFields(found: ($results[0] ?? null));

	}//end organisation()

	/**
	 * The name and TOOI identifier of a found organisation, or null when it is no object.
	 *
	 * @param mixed $found The first search result.
	 *
	 * @return array{name: string, tooiIdentifier: string}|null
	 */
	private function organisationFields(mixed $found): ?array {
		if (is_object($found) === true && method_exists($found, 'jsonSerialize') === true) {
			$found = $found->jsonSerialize();
		}

		if (is_array($found) === false) {
			return null;
		}

		return [
			'name' => (string)($found['name'] ?? ($found['title'] ?? '')),
			'tooiIdentifier' => (string)($found['tooiIdentifier'] ?? ''),
		];
	}//end organisationFields()
}//end class
