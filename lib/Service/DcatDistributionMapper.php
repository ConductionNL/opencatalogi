<?php

/**
 * Maps a published file attachment to a DCAT-AP-NL distribution.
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
 * Turns one formatFiles-shape file entry into a `dcat:Distribution` node whose
 * IRI is the file's public download URL.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
 */
final class DcatDistributionMapper {

	/**
	 * The IANA media type of each known file extension.
	 *
	 * @var array<string, string>
	 */
	private const MEDIA_TYPES = [
		'pdf' => 'application/pdf',
		'csv' => 'text/csv',
		'json' => 'application/json',
		'xml' => 'application/xml',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'zip' => 'application/zip',
		'txt' => 'text/plain',
		'html' => 'text/html',
		'odt' => 'application/vnd.oasis.opendocument.text',
		'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
	];

	/**
	 * The SPDX checksum algorithm individual for SHA-256 (DCAT-AP `spdx:algorithm`).
	 *
	 * @var string
	 */
	private const SPDX_SHA256 = 'http://spdx.org/rdf/terms#checksumAlgorithm_sha256';

	/**
	 * Constructor.
	 *
	 * With `$fileFacts`, a distribution's `dcat:mediaType` is the type of the
	 * stored bytes, never the listed name or type (REQ-PFF-001); without it, the
	 * listed type or the extension, as before.
	 *
	 * @param FileFacts|null $fileFacts Reads a stored file's type from its bytes.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-a-files-type-comes-from-its-bytes-req-pff-001
	 */
	public function __construct(
		private readonly ?FileFacts $fileFacts = null,
	) {
	}//end __construct()

	/**
	 * Map a single published file attachment to a `dcat:Distribution`.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry.
	 * @param string|null $defaultLicense Fallback license URI for the distribution.
	 *
	 * @return array<string, mixed>|null The distribution node, or null when the
	 *                                   file has no public download URL.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	public function map(array $file, ?string $defaultLicense): ?array {
		$downloadUrl = ($file['downloadUrl'] ?? $file['accessUrl'] ?? null);
		if (is_string($downloadUrl) === false || $downloadUrl === '') {
			return null;
		}

		return array_replace(
			$this->distributionNode(file: $file, downloadUrl: $downloadUrl),
			$this->fileDetails(file: $file),
			$this->licenseNode(license: $defaultLicense),
			$this->dictionaryNode(file: $file),
			$this->checksumNode(file: $file)
		);
	}//end map()

	/**
	 * The distribution's own node: its IRI, type, download URL and access URL.
	 *
	 * @param array<string, mixed> $file        The formatFiles entry.
	 * @param string               $downloadUrl The public download URL.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function distributionNode(array $file, string $downloadUrl): array {
		return [
			// IRI is the stable public download URL → harvesters dedupe across runs.
			'@id' => $downloadUrl,
			'@type' => 'dcat:Distribution',
			'dcat:downloadURL' => ['@id' => $downloadUrl],
			'dcat:accessURL' => ['@id' => (string)($file['accessUrl'] ?? $downloadUrl)],
		];
	}//end distributionNode()

	/**
	 * The `spdx:checksum` of a published file: the SHA-256 OpenRegister recorded when it was published.
	 *
	 * Read from `publishedDigest.sha256` of the formatFiles entry (OpenRegister
	 * published-file-digest); a file without a digest, or with anything but a
	 * 64-character hex value, gets no checksum rather than a wrong one.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry.
	 *
	 * @return array<string, mixed> The property, or an empty array.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function checksumNode(array $file): array {
		$sha256 = self::sha256Of(file: $file);
		if (is_string($sha256) === false || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
			return [];
		}

		return [
			'spdx:checksum' => [
				'@type' => 'spdx:Checksum',
				'spdx:algorithm' => ['@id' => self::SPDX_SHA256],
				'spdx:checksumValue' => $sha256,
			],
		];
	}//end checksumNode()

	/**
	 * The published SHA-256 digest a file carries, if any.
	 *
	 * @param array<string, mixed> $file The file entry.
	 *
	 * @return mixed The digest as stored; null without one.
	 */
	private static function sha256Of(array $file): mixed {
		$digest = ($file['publishedDigest'] ?? null);
		if (is_array($digest) === true) {
			return ($digest['sha256'] ?? null);
		}

		return null;
	}//end sha256Of()

	/**
	 * The `dct:conformsTo` of a file published as a table: its data dictionary URL.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry, with `dataDictionaryUrl` when it is a table.
	 *
	 * @return array<string, mixed> The property, or an empty array.
	 *
	 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-readers-see-what-each-column-means-req-odt-003
	 */
	private function dictionaryNode(array $file): array {
		$url = ($file['dataDictionaryUrl'] ?? null);
		if (is_string($url) === false || $url === '') {
			return [];
		}

		return ['dct:conformsTo' => ['@id' => $url]];
	}//end dictionaryNode()

	/**
	 * The title, media type, format and byte size of a distribution, each only when known.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry.
	 *
	 * @return array<string, mixed> The distribution properties, in DCAT output order.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function fileDetails(array $file): array {
		$details = [];
		$title = ($file['title'] ?? $file['name'] ?? null);
		if ($this->filled(value: $title) === true) {
			$details['dct:title'] = (string)$title;
		}

		$details += $this->mediaTypeNodes(file: $file);
		if (isset($file['size']) === true && is_numeric($file['size']) === true) {
			$details['dcat:byteSize'] = (int)$file['size'];
		}

		return $details;
	}//end fileDetails()

	/**
	 * The `dcat:mediaType` and `dct:format` of a file, or none when the media type is unknown.
	 *
	 * @param array<string, mixed> $file A formatFiles-shape file entry.
	 *
	 * @return array<string, mixed> The two properties, or an empty array.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function mediaTypeNodes(array $file): array {
		if ($this->fileFacts !== null) {
			return $this->detectedMediaTypeNodes(file: $file, fileFacts: $this->fileFacts);
		}

		$extension = strtolower((string)($file['extension'] ?? ''));
		$mediaType = $this->mediaTypeFor(extension: $extension, mimetype: ($file['mimetype'] ?? $file['mimeType'] ?? null));
		if ($mediaType === null) {
			return [];
		}

		return [
			'dcat:mediaType' => $mediaType,
			'dct:format' => $this->formatUriFor(extension: $extension),
		];
	}//end mediaTypeNodes()

	/**
	 * The `dct:license` node, or none when no license is set.
	 *
	 * @param string|null $license The license URI.
	 *
	 * @return array<string, array{'@id': string}> The license property, or an empty array.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function licenseNode(?string $license): array {
		if ($this->filled(value: $license) === false) {
			return [];
		}

		return ['dct:license' => ['@id' => $license]];
	}//end licenseNode()

	/**
	 * Resolve a media type for a file from its extension or supplied mimetype.
	 *
	 * @param string $extension The lowercase file extension.
	 * @param string|null $mimetype An explicit mimetype when available.
	 *
	 * @return string|null The IANA media type, or null when unknown.
	 */
	private function mediaTypeFor(string $extension, ?string $mimetype): ?string {
		if (is_string($mimetype) === true && $mimetype !== '') {
			return $mimetype;
		}

		return (self::MEDIA_TYPES[$extension] ?? null);
	}//end mediaTypeFor()

	/**
	 * The `dcat:mediaType` and `dct:format` from the stored bytes.
	 *
	 * Bytes that cannot be read give neither: the extension is not a fallback
	 * (REQ-PFF-001). `dct:format` is added only for a type this mapper knows the
	 * EU file-type for.
	 *
	 * @param array<string, mixed> $file      A formatFiles-shape file entry, with its Nextcloud `id`.
	 * @param FileFacts            $fileFacts Reads the stored bytes.
	 *
	 * @return array<string, mixed> The nodes, or none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-a-files-type-comes-from-its-bytes-req-pff-001
	 */
	private function detectedMediaTypeNodes(array $file, FileFacts $fileFacts): array {
		$mediaType = $fileFacts->mimeTypeOfListedFile(file: $file);
		if ($mediaType === null) {
			return [];
		}

		$nodes = ['dcat:mediaType' => $mediaType];
		$extension = array_search($mediaType, self::MEDIA_TYPES, true);
		if ($extension !== false) {
			$nodes['dct:format'] = $this->formatUriFor(extension: $extension);
		}

		return $nodes;
	}//end detectedMediaTypeNodes()

	/**
	 * Build the EU file-type authority URI for an extension (DCAT `dct:format`).
	 *
	 * @param string $extension The lowercase file extension.
	 *
	 * @return array<string, string> A `dct:format` node referencing the EU authority.
	 */
	private function formatUriFor(string $extension): array {
		return [
			'@id' => 'http://publications.europa.eu/resource/authority/file-type/' . strtoupper($extension),
		];

	}//end formatUriFor()

	/**
	 * Whether a value is set and not the empty string.
	 *
	 * @param mixed $value The value to test.
	 *
	 * @return bool False for null and for ''.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-attachments-rendered-as-distributions-with-stable-iris-dcat-006
	 */
	private function filled(mixed $value): bool {
		return $value !== null && $value !== '';
	}//end filled()
}//end class
