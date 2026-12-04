<?php

/**
 * OpenCatalogi visitor language.
 *
 * The language a public visitor asks for, handed to OpenRegister before a
 * public read, and the language headers of the answer read back after it
 * (publication-translations REQ-PTR-002).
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
 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\VisitorLanguageInterface;
use Psr\Container\ContainerInterface;

/**
 * Negotiates the visitor's language with OpenRegister's language service.
 *
 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
 */
class VisitorLanguage implements VisitorLanguageInterface {

	/**
	 * Basic BCP 47 shape, the same check OpenRegister's own negotiation applies.
	 *
	 * @var string
	 */
	private const LANGUAGE_TAG = '/^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})*$/';

	/**
	 * OpenRegister's request-scoped language service, which its object reads
	 * consult when they pick a translation.
	 *
	 * @var string
	 */
	private const OR_LANGUAGE_SERVICE = 'OCA\OpenRegister\Service\LanguageService';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's language service.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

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
	public function visitorLanguage(array $queryParams, string $acceptLanguage): array {
		$accepted = $this->acceptedLanguageTags(header: $acceptLanguage);

		foreach (['_lang', 'language'] as $name) {
			$value = $queryParams[$name] ?? null;
			if (is_string($value) === true && preg_match(self::LANGUAGE_TAG, trim($value)) === 1) {
				return ['language' => trim($value), 'source' => 'query', 'accepted' => $accepted];
			}
		}

		if ($accepted !== []) {
			return ['language' => $accepted[0], 'source' => 'header', 'accepted' => $accepted];
		}

		return ['language' => PublicationQueryService::SOURCE_LANGUAGE, 'source' => 'default', 'accepted' => []];
	}//end visitorLanguage()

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
	public function applyVisitorLanguage(array $queryParams, string $acceptLanguage): string {
		$languageService = $this->orLanguageService();
		if ($languageService === null) {
			return PublicationQueryService::SOURCE_LANGUAGE;
		}

		$visitor = $this->visitorLanguage(queryParams: $queryParams, acceptLanguage: $acceptLanguage);
		$languageService->setAcceptedLanguages($visitor['accepted']);
		$languageService->setPreferredLanguage($visitor['language']);
		$languageService->setRequestedLanguageSource($visitor['source']);

		return $visitor['language'];
	}//end applyVisitorLanguage()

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
	public function languageHeaders(): array {
		$languageService = $this->orLanguageService();
		if ($languageService === null) {
			return ['Content-Language' => PublicationQueryService::SOURCE_LANGUAGE, 'X-Source-Language' => PublicationQueryService::SOURCE_LANGUAGE];
		}

		$headers = [
			'Content-Language' => (string)$languageService->getPreferredLanguage(),
			'X-Source-Language' => PublicationQueryService::SOURCE_LANGUAGE,
		];
		if ($languageService->isFallbackUsed() === true) {
			$headers['X-Content-Language-Fallback'] = 'true';
		}

		return $headers;
	}//end languageHeaders()

	/**
	 * The valid language tags of an Accept-Language header, by descending q-value.
	 *
	 * @param string $header The header value.
	 *
	 * @return list<string> The tags, lower-cased primary subtag first; `*` and malformed ranges dropped.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function acceptedLanguageTags(string $header): array {
		$ranges = [];
		foreach (explode(',', $header) as $position => $part) {
			$range = $this->languageRange(part: $part, position: $position);
			if ($range !== null) {
				$ranges[] = $range;
			}
		}

		usort(
			$ranges,
			static fn (array $left, array $right): int => [$right['quality'], $left['position']] <=> [$left['quality'], $right['position']]
		);

		return array_values(array_column($ranges, 'tag'));
	}//end acceptedLanguageTags()

	/**
	 * One range of an Accept-Language header with its q-value and position.
	 *
	 * @param string $part     The range as written, parameters included.
	 * @param int    $position Its position in the header.
	 *
	 * @return array{tag: string, quality: float, position: int}|null The range; null for `*`, a malformed tag or q=0.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function languageRange(string $part, int $position): ?array {
		$pieces = array_map('trim', explode(';', $part));
		$tag = $pieces[0];
		if ($tag === '' || $tag === '*' || preg_match(self::LANGUAGE_TAG, $tag) !== 1) {
			return null;
		}

		$quality = $this->rangeQuality(parameters: array_slice($pieces, 1));
		if ($quality > 0.0) {
			return ['tag' => $tag, 'quality' => $quality, 'position' => $position];
		}

		return null;
	}//end languageRange()

	/**
	 * The q-value among a range's parameters; the last one wins, 1.0 without one.
	 *
	 * @param list<string> $parameters The trimmed parameters after the tag.
	 *
	 * @return float The q-value.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-the-public-api-answers-in-the-visitor-s-language-req-ptr-002
	 */
	private function rangeQuality(array $parameters): float {
		$quality = 1.0;
		foreach ($parameters as $parameter) {
			if (str_starts_with($parameter, 'q=') === true) {
				$quality = (float)substr($parameter, 2);
			}
		}

		return $quality;
	}//end rangeQuality()

	/**
	 * OpenRegister's request-scoped language service, or null when OpenRegister
	 * is absent or predates translations.
	 *
	 * @return object|null The service.
	 *
	 * @spec exclude Lazy dependency-injection accessor for the OR LanguageService; framework plumbing.
	 */
	private function orLanguageService(): ?object {
		try {
			$service = $this->container->get(self::OR_LANGUAGE_SERVICE);
		} catch (\Throwable) {
			return null;
		}

		if (is_object($service) === false || method_exists($service, 'setPreferredLanguage') === false) {
			return null;
		}

		return $service;
	}//end orLanguageService()
}//end class
