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
	 * @param array{objects: object, register: string, schema: string} $scope The object service, register id and schema id.
	 * @param string                                                    $id    The publication's uuid.
	 *
	 * @return ObjectEntity|null The publication, or null when it is not an object entity.
	 *
	 * @spec exclude internal helper split out of CompletenessSweepService.
	 */
	public function find(array $scope, string $id): ?ObjectEntity {
		$options = new ObjectFindOptions(register: $scope['register'], schema: $scope['schema']);
		$entity  = $scope['objects']->find(id: $id, options: $options, _rbac: false, _multitenancy: false);
		if ($entity instanceof ObjectEntity === false) {
			return null;
		}

		return $entity;
	}//end find()

	/**
	 * Save one publication's data.
	 *
	 * @param array{objects: object, register: string, schema: string, id: string} $scope The object service, ids and uuid.
	 * @param array<string, mixed>                                                  $data  The publication data to save.
	 *
	 * @return void
	 *
	 * @spec exclude internal helper split out of CompletenessSweepService.
	 */
	public function save(array $scope, array $data): void {
		$scope['objects']->saveObject(
			object: $data,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $scope['register'], schema: $scope['schema']), uuid: $scope['id']),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()

}//end class
