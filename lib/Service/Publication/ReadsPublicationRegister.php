<?php

/**
 * OpenCatalogi publication register read helpers.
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
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Throwable;

/**
 * Find the publication register and read one publication in it with the caller's rights.
 *
 * The using class holds `$openRegister` (an OpenRegisterLookupInterface).
 *
 * @spec exclude pure adaptation over the consumed OR registerConfiguration() and ObjectService::find().
 */
trait ReadsPublicationRegister {
	/**
	 * The publication register and schema as find options, or null when they are not configured.
	 *
	 * @return ObjectFindOptions|null The options.
	 */
	private function publicationOptions(): ?ObjectFindOptions {
		try {
			$target = $this->openRegister->registerConfiguration(registerKey: 'publication_register', schemaKey: 'publication_schema');
		} catch (Throwable) {
			return null;
		}

		$register = (string)($target['register'] ?? '');
		$schema   = (string)($target['schema'] ?? '');
		if ($register === '' || $schema === '') {
			return null;
		}

		return new ObjectFindOptions(register: $register, schema: $schema);
	}//end publicationOptions()

	/**
	 * Read one publication with the caller's rights, or null when it cannot be read.
	 *
	 * @param string            $id      The publication id.
	 * @param ObjectFindOptions $options The publication register and schema.
	 *
	 * @return object|null The publication.
	 */
	private function readPublication(string $id, ObjectFindOptions $options): ?object {
		try {
			$publication = $this->openRegister->objectService()->find(id: $id, options: $options, _rbac: true);
		} catch (Throwable) {
			return null;
		}

		if (is_object($publication) === true) {
			return $publication;
		}

		return null;
	}//end readPublication()
}//end trait
