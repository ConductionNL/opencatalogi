<?php

/**
 * Finds and saves one publication for the completeness sweep.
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
 * @spec exclude internal helper split out of CompletenessSweepService (the OpenRegister calls).
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * The two OpenRegister calls the completeness sweep makes on one publication,
 * both outside RBAC and multitenancy because the sweep is a system job.
 */
final class CompletenessObjects {

	/**
	 * Find one publication.
	 *
	 * @param object $objects The OpenRegister object service.
	 * @param string $register The publication register id.
	 * @param string $schema The publication schema id.
	 * @param string $id The publication's uuid.
	 *
	 * @return ObjectEntity|null The publication, or null when it is not an object entity.
	 *
	 * @spec exclude internal helper split out of CompletenessSweepService.
	 */
	public function find(object $objects, string $register, string $schema, string $id): ?ObjectEntity {
		$entity = $objects->find(id: $id, options: new ObjectFindOptions(register: $register, schema: $schema), _rbac: false, _multitenancy: false);
		if ($entity instanceof ObjectEntity === false) {
			return null;
		}

		return $entity;
	}//end find()

	/**
	 * Save one publication's data.
	 *
	 * @param object $objects The OpenRegister object service.
	 * @param string $register The publication register id.
	 * @param string $schema The publication schema id.
	 * @param string $id The publication's uuid.
	 * @param array<string, mixed> $data The publication data to save.
	 *
	 * @return void
	 *
	 * @spec exclude internal helper split out of CompletenessSweepService.
	 */
	public function save(object $objects, string $register, string $schema, string $id, array $data): void {
		$objects->saveObject(
			object: $data,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $register, schema: $schema), uuid: $id),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()

}//end class
