<?php

/**
 * The properties of an object as OpenRegister answers it.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

/**
 * Reads an object entity, or a plain object, as its property array.
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */
final class ObjectProperties {

	/**
	 * The properties of an object: its serialisation when it has one, else its public fields.
	 *
	 * @param object $object The object, an OpenRegister entity or a plain object.
	 *
	 * @return array<string, mixed> Its properties.
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
	 */
	public static function fromObject(object $object): array {
		$serialised = null;
		if (method_exists($object, 'jsonSerialize') === true) {
			$serialised = $object->jsonSerialize();
		}

		if (is_array($serialised) === true) {
			return $serialised;
		}

		return get_object_vars($object);
	}//end fromObject()
}//end class
