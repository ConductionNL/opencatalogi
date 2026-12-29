<?php

/**
 * Builds the publisher and contact point of a DCAT-AP-NL dataset.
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
 * @spec openspec/specs/dcat-ap-harvest/spec.md
 */

namespace OCA\OpenCatalogi\Service;

/**
 * Resolves `dct:publisher` and `dcat:contactPoint` from a publication, the
 * catalogue defaults and the owning organisation.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
 */
final class DcatPublisherMapper {

	/**
	 * Build the publisher `foaf:Agent` for a catalog/instance from an Organisation.
	 *
	 * @param array<string, mixed>|null $organisation The owning Organisation object.
	 * @param array<string, mixed> $defaults Catalog-level defaults (publisher name/uri).
	 *
	 * @return array<string, mixed>|null The `foaf:Agent`, or null when nothing resolves.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-instance-level-dcat-catalog-document-dcat-002
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	public function buildPublisher(?array $organisation, array $defaults): ?array {
		$name = ($organisation['title'] ?? $organisation['name'] ?? $defaults['publisherName'] ?? null);
		$uri = ($organisation['oin'] ?? $organisation['tooiUri'] ?? $organisation['uri'] ?? $defaults['publisherUri'] ?? null);

		$named = array_filter(['@id' => $uri, 'foaf:name' => $name], (new DcatValues())->filled(...));
		if ($named === []) {
			return null;
		}

		return ['@type' => 'foaf:Agent'] + array_map('strval', $named);
	}//end buildPublisher()

	/**
	 * Resolve `dct:publisher` from the object, then catalog defaults, then Organisation.
	 *
	 * @param array<string, mixed> $publication The source publication object.
	 * @param array<string, mixed> $defaults Catalog-level defaults incl. an optional `organisation` object.
	 *
	 * @return array<string, mixed>|null The publisher agent, or null when nothing resolves.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	public function resolvePublisher(array $publication, array $defaults): ?array {
		$objectPublisher = ($publication['publisher'] ?? $publication['organisation'] ?? null);
		if (is_string($objectPublisher) === true && $objectPublisher !== '') {
			return [
				'@type' => 'foaf:Agent',
				'foaf:name' => $objectPublisher,
			];
		}

		$agent = null;
		if (is_array($objectPublisher) === true) {
			$agent = $this->buildPublisher(organisation: $objectPublisher, defaults: $defaults);
		}

		return ($agent ?? $this->buildPublisher(organisation: ($defaults['organisation'] ?? null), defaults: $defaults));
	}//end resolvePublisher()

	/**
	 * The `dcat:contactPoint` from the object's contact email or the catalog default.
	 *
	 * @param array<string, mixed> $publication The source publication object.
	 * @param array<string, mixed> $defaults Catalog-level defaults.
	 *
	 * @return array<string, mixed>|null The contact point, or null when no email is set.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-dcat-ap-nl-mandatory-property-completion-dcat-005
	 */
	public function contactPoint(array $publication, array $defaults): ?array {
		$email = ($publication['contactEmail'] ?? $defaults['contactPoint'] ?? null);
		if (is_string($email) === false || $email === '') {
			return null;
		}

		// Strip a leading `mailto:` as a prefix; a character set would eat the first letters of "tom@x.nl".
		$address = preg_replace('/^mailto:/i', '', $email);

		return [
			'@type' => 'vcard:Organization',
			'vcard:hasEmail' => ['@id' => 'mailto:' . $address],
		];
	}//end contactPoint()
}//end class
