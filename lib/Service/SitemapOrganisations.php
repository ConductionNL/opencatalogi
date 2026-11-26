<?php

/**
 * OpenCatalogi sitemap organisations.
 *
 * The organisation a publication names, read from OpenRegister once per
 * sitemap, and the TOOI identifier it carries.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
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
 * @spec openspec/specs/woo-compliance/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

/**
 * Reads the organisations of a sitemap's publications.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
final class SitemapOrganisations {

	/**
	 * Per-request cache of organisation rows, by organisation uuid; an empty array when not found.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $organisationCache = [];

	/**
	 * Constructor.
	 *
	 * @param OpenRegisterLookup $openRegister Reaches OpenRegister for the organisation lookup.
	 * @param SitemapValues $values The value shapes.
	 */
	public function __construct(
		private readonly OpenRegisterLookup $openRegister,
		private readonly SitemapValues $values,
	) {
	}//end __construct()

	/**
	 * Resolve the TOOI organisatie identifier for a publication's owning organisation.
	 *
	 * Prefers a publication-level `tooiIdentifier`, then a `@self.organisation` value
	 * that is already a TOOI id URI, and finally the TOOI identifier of the
	 * OpenRegister organisation. Returns null when none resolves.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 * @param array<string, mixed> $organisation The organisation row, empty when there is none.
	 *
	 * @return string|null The candidate TOOI organisatie identifier, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function resolveOrganisationTooiIdentifier(array $publication, array $organisation): ?string {
		$direct = $this->values->stringOrNull(value: ($publication['tooiIdentifier'] ?? null));
		$envelope = $this->values->stringOrNull(value: ($publication['@self']['organisation'] ?? null));
		if ($direct !== null || $envelope === null) {
			return $direct;
		}

		// Already a TOOI id URI on the publication envelope.
		if (str_starts_with($envelope, TooiVocabularyService::ORG_ID_BASE) === true) {
			return $envelope;
		}

		return $this->values->stringOrNull(value: ($organisation['tooiIdentifier'] ?? null));
	}//end resolveOrganisationTooiIdentifier()

	/**
	 * The publication's organisation row, looked up once per organisation uuid for the
	 * request; empty when the envelope names none, names a TOOI id, or nothing is found.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function organisationRow(array $publication): array {
		$organisation = $this->values->stringOrNull(value: ($publication['@self']['organisation'] ?? null));
		if ($organisation === null || str_starts_with($organisation, TooiVocabularyService::ORG_ID_BASE) === true) {
			return [];
		}

		return $this->organisationByUuid(uuid: $organisation);
	}//end organisationRow()

	/**
	 * An organisation's name and TOOI identifier by its uuid, looked up once per request.
	 *
	 * @param string $uuid The organisation uuid.
	 *
	 * @return array<string, mixed> The organisation, or empty when it is not found.
	 *
	 * @spec openspec/changes/publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function organisationByUuid(string $uuid): array {
		if (array_key_exists($uuid, $this->organisationCache) === false) {
			$this->organisationCache[$uuid] = $this->fetchOrganisation(organisation: $uuid);
		}

		return $this->organisationCache[$uuid];
	}//end organisationByUuid()

	/**
	 * Read an OpenRegister organisation's name and TOOI identifier by its UUID.
	 *
	 * `@self.organisation` names an OpenRegister organisation, not an object, so it
	 * is read through the OrganisationMapper. Only the name and the TOOI identifier
	 * leave this method.
	 *
	 * @param string $organisation The organisation UUID.
	 *
	 * @return array{name?: mixed, tooiIdentifier?: mixed} The organisation, or empty when unresolved or unavailable.
	 *
	 * @spec exclude Organisation-lookup plumbing for the DIWOO publisher binding.
	 */
	private function fetchOrganisation(string $organisation): array {
		try {
			$found = $this->openRegister
				->installedService('OCA\OpenRegister\Db\OrganisationMapper', 'OpenRegister organisations are not available.')
				->findByUuidFollowingMerge($organisation);

			return ['name' => $found->getName(), 'tooiIdentifier' => $found->getTooi()];
		} catch (\Throwable $e) {
			return [];
		}
	}//end fetchOrganisation()
}//end class
