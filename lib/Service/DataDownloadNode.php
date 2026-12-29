<?php

/**
 * The schema.org DataDownload node of one publication attachment.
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
 * @spec openspec/specs/structured-data-discoverability/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

/**
 * Maps one formatted attachment to a schema.org `DataDownload` node: its download url,
 * and its media type, name and size when each is usable.
 *
 * @spec openspec/specs/structured-data-discoverability/spec.md
 */
class DataDownloadNode {

	/**
	 * The `DataDownload` node of one attachment, or null when it has no download url.
	 *
	 * @param array<string, mixed> $file The formatted attachment.
	 *
	 * @return array<string, string>|null The node.
	 *
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	public function forFile(array $file): ?array {
		$downloadUrl = ($file['downloadUrl'] ?? $file['accessUrl'] ?? null);
		if (is_string($downloadUrl) === false || $downloadUrl === '') {
			return null;
		}

		return ['@type' => 'DataDownload', 'contentUrl' => $downloadUrl] + $this->details(file: $file);
	}//end forFile()
	/**
	 * The media type, name and size of an attachment, each only when usable.
	 *
	 * @param array<string, mixed> $file The formatted attachment.
	 *
	 * @return array<string, string> The `encodingFormat`, `name` and `contentSize` fields.
	 *
	 * @spec openspec/specs/structured-data-discoverability/spec.md
	 */
	private function details(array $file): array {
		$details = array_filter(
			[
				'encodingFormat' => ($file['mimetype'] ?? $file['mimeType'] ?? null),
				'name' => ($file['title'] ?? $file['name'] ?? null),
			],
			static fn (mixed $value): bool => is_string($value) === true && $value !== ''
		);
		if (isset($file['size']) === true && is_numeric($file['size']) === true) {
			$details['contentSize'] = (string)((int)$file['size']);
		}

		return $details;
	}//end details()
}//end class
