<?php

/**
 * The DCAT serialization a request asks for.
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

namespace OCA\OpenCatalogi\Service;

/**
 * Picks the DCAT serialization from the `?format=` query parameter
 * (authoritative) and the `Accept` header (fallback).
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-content-negotiation-across-rdf-serializations-dcat-007
 */
final class DcatFormatNegotiation {

	/**
	 * The `?format=` values understood, each with its canonical format name.
	 */
	private const FORMAT_ALIASES = [
		'jsonld' => 'jsonld',
		'json-ld' => 'jsonld',
		'json' => 'jsonld',
		'turtle' => 'turtle',
		'ttl' => 'turtle',
		'rdfxml' => 'rdfxml',
		'rdf+xml' => 'rdfxml',
		'rdf' => 'rdfxml',
		'xml' => 'rdfxml',
	];

	/**
	 * The Accept media types understood, in the order they are tried, each with
	 * its canonical format name.
	 */
	private const ACCEPT_FORMATS = [
		'text/turtle' => 'turtle',
		'application/rdf+xml' => 'rdfxml',
		'application/ld+json' => 'jsonld',
		'application/json' => 'jsonld',
	];

	/**
	 * Resolve the requested serialization format.
	 *
	 * @param string|null $formatParam  The `?format=` query value (jsonld|turtle|rdfxml).
	 * @param string|null $acceptHeader The HTTP Accept header value.
	 *
	 * @return string|null The canonical format name, or null when an explicit
	 *                     unsupported format was requested (caller emits 406).
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-content-negotiation-across-rdf-serializations-dcat-007
	 */
	public function negotiate(?string $formatParam, ?string $acceptHeader): ?string {
		// Explicit query parameter wins.
		if ($this->namesExplicitFormat(formatParam: $formatParam) === true) {
			// Unknown explicit format → signal 406.
			return $this->formatFromAlias(formatParam: (string) $formatParam);
		}

		return $this->formatFromAcceptHeader(acceptHeader: $acceptHeader);
	}//end negotiate()

	/**
	 * Whether the `?format=` query parameter was given a value.
	 *
	 * @param string|null $formatParam The `?format=` query value.
	 *
	 * @return bool True when the parameter decides the format.
	 */
	private function namesExplicitFormat(?string $formatParam): bool {
		return $formatParam !== null && $formatParam !== '';
	}//end namesExplicitFormat()

	/**
	 * The canonical format a `?format=` value names, case and whitespace
	 * insensitive.
	 *
	 * @param string $formatParam The `?format=` query value.
	 *
	 * @return string|null The canonical format name, or null for an unknown one.
	 */
	private function formatFromAlias(string $formatParam): ?string {
		return (self::FORMAT_ALIASES[strtolower(trim($formatParam))] ?? null);
	}//end formatFromAlias()

	/**
	 * The format the Accept header asks for, JSON-LD when it leaves it open.
	 *
	 * @param string|null $acceptHeader The HTTP Accept header value.
	 *
	 * @return string|null The canonical format name, or null when none matched.
	 */
	private function formatFromAcceptHeader(?string $acceptHeader): ?string {
		if ($acceptHeader === null || $this->acceptsAnyFormat(acceptHeader: $acceptHeader) === true) {
			return 'jsonld';
		}

		return $this->formatFromAccept(accept: strtolower($acceptHeader));
	}//end formatFromAcceptHeader()

	/**
	 * Whether an Accept header leaves the format open: empty, or a wildcard.
	 *
	 * @param string $acceptHeader The HTTP Accept header value.
	 *
	 * @return bool True when any format will do.
	 */
	private function acceptsAnyFormat(string $acceptHeader): bool {
		return $acceptHeader === '' || str_contains($acceptHeader, '*/*') === true;
	}//end acceptsAnyFormat()

	/**
	 * The format of the first supported media type the Accept header names.
	 *
	 * @param string $accept The lower-cased Accept header value.
	 *
	 * @return string|null The canonical format name, or null when none matched.
	 */
	private function formatFromAccept(string $accept): ?string {
		foreach (self::ACCEPT_FORMATS as $mediaType => $format) {
			if (str_contains($accept, $mediaType) === true) {
				return $format;
			}
		}

		// Accept header present but none of the supported types matched.
		return null;
	}//end formatFromAccept()
}//end class
