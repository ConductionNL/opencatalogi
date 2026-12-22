<?php

/**
 * The publisher and responsible-organisation elements of a DiWoo document.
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
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\OpenRegisterServicesInterface;

/**
 * Reads the organisations a publication names, once per organisation per request,
 * and builds the publisher and verantwoordelijke elements of its DiWoo document
 * for {@see SitemapDocumentMapper}.
 *
 * An organisation that resolves to a TOOI identifier which is not activated is
 * left out and remembered per role until {@see reset()}, so the mapper can say why.
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
 */
class SitemapOrganisationElements {
	use ReadsNonEmptyStrings;

	/**
	 * Per-request cache of organisation rows, by organisation uuid; an empty array when not found.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $organisationCache = [];

	/**
	 * The TOOI identifiers left out of the document being mapped because they are not activated, by role.
	 *
	 * @var array<string, string>
	 */
	private array $notActivated = [];

	/**
	 * Constructor.
	 *
	 * @param DiwooValueListsInterface      $tooiVocabulary Resolves organisations to TOOI and knows which are activated.
	 * @param OpenRegisterServicesInterface $openRegister   Reaches OpenRegister for the organisation lookup.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function __construct(
		private readonly DiwooValueListsInterface $tooiVocabulary,
		private readonly OpenRegisterServicesInterface $openRegister,
	) {
	}//end __construct()

	/**
	 * Forget which organisations were left out for activation: a new document starts.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function reset(): void {
		$this->notActivated = [];
	}//end reset()

	/**
	 * The publisher element: the owning organisation's name as text, with `@resource`
	 * bound to a valid TOOI organisatie URI, or without `@resource` when there is none.
	 *
	 * The text is never a user: no owner id and no display name reach the public
	 * sitemap. Without an organisation name it is empty, and the mapper reports it.
	 *
	 * @param array       $publication     The publication as returned from ObjectService
	 * @param string|null $mappedPublisher The publisher URI integriq's mapping gave; it replaces the built-in identifier.
	 *
	 * @return array{'#text': string, '@resource'?: string} The publisher element.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function publisher(array $publication, ?string $mappedPublisher = null): array {
		$organisation = $this->row(publication: $publication);
		$publisher = ['#text' => trim((string)$this->stringOrNull(value: ($organisation['name'] ?? null)))];
		$tooiIdentifier = ($mappedPublisher ?? $this->resolveOrganisationTooiIdentifier(publication: $publication, organisation: $organisation));
		$orgUri = $this->onlyActivated(uri: $this->tooiVocabulary->resolveOrganisatie($tooiIdentifier), role: 'publisher');
		if ($orgUri !== null) {
			$publisher['@resource'] = $orgUri;
		}

		return $publisher;
	}//end publisher()

	/**
	 * The responsible organisation: the one `responsibleOrganization` names, or
	 * the publisher when the publication names none (REQ-PRO-001).
	 *
	 * The element is returned as read; the mapper omits it when it has no TOOI
	 * identifier or no name, and {@see responsibleGaps()} reports why.
	 *
	 * @param array $publication The publication.
	 * @param array $publisher   The publisher element.
	 *
	 * @return array{'#text': string, '@resource'?: string} The responsible organisation's element.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function responsible(array $publication, array $publisher): array {
		$responsible = $this->stringOrNull(value: ($publication['responsibleOrganization'] ?? null));
		if ($responsible === null) {
			return $publisher;
		}

		$organisation = $this->organisationByUuid(uuid: $responsible);
		$element = ['#text' => trim((string)$this->stringOrNull(value: ($organisation['name'] ?? null)))];
		$tooiUri = $this->tooiVocabulary->resolveOrganisatie($this->stringOrNull(value: ($organisation['tooiIdentifier'] ?? null)));
		$orgUri = $this->onlyActivated(uri: $tooiUri, role: 'verantwoordelijke');
		if ($orgUri !== null) {
			$element['@resource'] = $orgUri;
		}

		return $element;
	}//end responsible()

	/**
	 * Why a responsible organisation the publication names apart from its
	 * publisher is not in the document: not activated, no TOOI identifier, or no name.
	 *
	 * Without a separate one the publisher is responsible, and its own gaps
	 * are reported as the publisher's.
	 *
	 * @param array                $publication The publication.
	 * @param array<string, mixed> $diwoo       The core DiWoo element.
	 *
	 * @return array<int, array{0: string, 1: string}> The gap, or none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function responsibleGaps(array $publication, array $diwoo): array {
		$responsible = $this->stringOrNull(value: ($publication['responsibleOrganization'] ?? null));
		if ($responsible === null || isset($diwoo['diwoo:verantwoordelijke']) === true) {
			return [];
		}

		if (isset($this->notActivated['verantwoordelijke']) === true) {
			return [['verantwoordelijke', 'responsible organisation is not activated']];
		}

		$organisation = $this->organisationByUuid(uuid: $responsible);
		if ($this->stringOrNull(value: ($organisation['tooiIdentifier'] ?? null)) === null) {
			return [['verantwoordelijke', 'responsible organisation has no TOOI identifier']];
		}

		return [['verantwoordelijke', 'responsible organisation has no name']];
	}//end responsibleGaps()

	/**
	 * Why an element has no TOOI identifier: it is not activated, or the given reason.
	 *
	 * @param string $role   The DiWoo element.
	 * @param string $reason The reason when it was not left out for activation.
	 *
	 * @return string The reason.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function missingIdentifierReason(string $role, string $reason): string {
		if (isset($this->notActivated[$role]) === true) {
			return 'organisation is not activated';
		}

		return $reason;
	}//end missingIdentifierReason()

	/**
	 * The publication's organisation row, looked up once per organisation uuid for the
	 * request; empty when the envelope names none, names a TOOI id, or nothing is found.
	 *
	 * @param array<string, mixed> $publication The publication object.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function row(array $publication): array {
		$organisation = $this->stringOrNull(value: ($publication['@self']['organisation'] ?? null));
		if ($organisation === null || str_starts_with($organisation, DiwooValueListsInterface::ORG_ID_BASE) === true) {
			return [];
		}

		return $this->organisationByUuid(uuid: $organisation);
	}//end row()

	/**
	 * A TOOI organisation uri while it may be named: activation is not in use, or it is activated (REQ-WVL-005).
	 *
	 * @param string|null $uri  The resolved TOOI uri.
	 * @param string      $role The DiWoo element it is for, to report a refusal.
	 *
	 * @return string|null The uri, or null when it is not activated.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	private function onlyActivated(?string $uri, string $role): ?string {
		if ($uri === null || $this->tooiVocabulary->isActivatedOrganisatie(uri: $uri) === true) {
			return $uri;
		}

		$this->notActivated[$role] = $uri;
		return null;
	}//end onlyActivated()

	/**
	 * Resolve the TOOI organisatie identifier for a publication's owning organisation.
	 *
	 * Prefers a publication-level `tooiIdentifier`, then a `@self.organisation` value
	 * that is already a TOOI id URI, and finally the TOOI identifier of the
	 * OpenRegister organisation. Returns null when none resolves.
	 *
	 * @param array<string, mixed> $publication  The publication object.
	 * @param array<string, mixed> $organisation The organisation row, empty when there is none.
	 *
	 * @return string|null The candidate TOOI organisatie identifier, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	private function resolveOrganisationTooiIdentifier(array $publication, array $organisation): ?string {
		$direct = $this->stringOrNull(value: ($publication['tooiIdentifier'] ?? null));
		$envelope = $this->stringOrNull(value: ($publication['@self']['organisation'] ?? null));
		if ($direct !== null || $envelope === null) {
			return $direct;
		}

		// Already a TOOI id URI on the publication envelope.
		if (str_starts_with($envelope, DiwooValueListsInterface::ORG_ID_BASE) === true) {
			return $envelope;
		}

		return $this->stringOrNull(value: ($organisation['tooiIdentifier'] ?? null));
	}//end resolveOrganisationTooiIdentifier()

	/**
	 * An organisation's name and TOOI identifier by its uuid, looked up once per request.
	 *
	 * @param string $uuid The organisation uuid.
	 *
	 * @return array<string, mixed> The organisation, or empty when it is not found.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function organisationByUuid(string $uuid): array {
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
