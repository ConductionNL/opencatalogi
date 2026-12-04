<?php

/**
 * OpenCatalogi visitor language interface.
 *
 * The language a public visitor asks for, handed to OpenRegister before a
 * public read, and the language headers of the answer read back after it
 * (publication-translations REQ-PTR-002).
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
 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Contract;

/**
 * The visitor's language, negotiated with OpenRegister for a public read.
 *
 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
 */
interface VisitorLanguageInterface {

	/**
	 * The language a public visitor asks for: `_lang`, then `language`, then the
	 * first tag of `Accept-Language`, else Dutch.
	 *
	 * A value that is not a language tag is skipped, never refused, so a
	 * nonsense `?_lang=` is read in the next language asked for or in Dutch.
	 *
	 * @param array<string, mixed> $queryParams The request query parameters.
	 * @param string $acceptLanguage The Accept-Language header, or ''.
	 *
	 * @return array{language: string, source: string, accepted: list<string>} The language,
	 *         where it came from (query, header or default) and the header's tags in order.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function visitorLanguage(array $queryParams, string $acceptLanguage): array;

	/**
	 * Hand the visitor's language to OpenRegister before a public read, so the
	 * translatable fields come back in that language and fall back to Dutch per
	 * field where no translation exists.
	 *
	 * Without OpenRegister's language service (an OpenRegister that predates
	 * translations) nothing is set and the read stays in the source language.
	 *
	 * @param array<string, mixed> $queryParams The request query parameters.
	 * @param string $acceptLanguage The Accept-Language header, or ''.
	 *
	 * @return string The language asked of OpenRegister, or Dutch when it could not be passed.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function applyVisitorLanguage(array $queryParams, string $acceptLanguage): string;

	/**
	 * The language headers of a public answer, read back from OpenRegister after
	 * the read: `Content-Language` (the language served), `X-Source-Language`
	 * (the language the text is written in) and, when a field fell back to the
	 * source, `X-Content-Language-Fallback: true`.
	 *
	 * @return array<string, string> Header name to value.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	public function languageHeaders(): array;
}//end interface
