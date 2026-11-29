<?php

/**
 * Contract of the DiWoo value-list lookups a sitemap document's axes need.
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
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

/**
 * The informatiecategorie, soortHandeling and organisatie lookups of the TOOI
 * value lists (implemented by TooiVocabularyService). The classes that build a
 * DiWoo element depend on this interface instead of on the class.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
 */
interface DiwooValueListsInterface {

	/**
	 * Required prefix of a valid TOOI organisatie identifier.
	 *
	 * @var string
	 */
	public const ORG_ID_BASE = 'https://identifier.overheid.nl/tooi/id/';

	/**
	 * The informatiecategorie member a URI, code or label names.
	 *
	 * @param string|null $value The publication's category value.
	 *
	 * @return array{uri: string, label: string}|null The resolved member, or null.
	 *
	 * @throws \RuntimeException When the vocabulary register cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function resolveInformatiecategorie(?string $value): ?array;

	/**
	 * The soortHandeling member a value names, the default for none.
	 *
	 * @param string|null $value The declared handling type, or null for the default.
	 *
	 * @return array{uri: string, label: string}|null The resolved member, or null.
	 *
	 * @throws \RuntimeException When the vocabulary register cannot be read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function resolveSoortHandeling(?string $value): ?array;

	/**
	 * The valid TOOI organisatie URI an identifier names.
	 *
	 * @param string|null $tooiIdentifier The candidate identifier.
	 *
	 * @return string|null The valid TOOI organisatie URI, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function resolveOrganisatie(?string $tooiIdentifier): ?string;

	/**
	 * Whether an organisation may be named: activation is not in use, or it is activated.
	 *
	 * @param string $uri A TOOI organisatie uri, as resolveOrganisatie() answers it.
	 *
	 * @return bool True when it may be named.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function isActivatedOrganisatie(string $uri): bool;
}//end interface
