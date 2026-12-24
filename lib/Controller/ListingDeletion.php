<?php

/**
 * The scoped delete of a listing, for the listings controller.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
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
 * @spec openspec/specs/dashboard/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Deletes a listing only inside the configured listing register and schema, refuses when that scope is not configured, and answers the result.
 *
 * @spec openspec/specs/dashboard/spec.md
 */
class ListingDeletion {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config The app configuration.
	 * @param OpenRegisterLookupInterface $registers Resolves OpenRegister's ObjectService.
	 * @param IL10N $l10n Localisation.
	 * @param LoggerInterface|null $logger PSR-3 logger.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly OpenRegisterLookupInterface $registers,
		private readonly IL10N $l10n,
		private readonly ?LoggerInterface $logger = null,
	) {
	}//end __construct()

	/**
	 * The refusal of a delete when the listing register/schema are not configured.
	 *
	 * @param string $id The listing id the caller asked to delete.
	 *
	 * @return JSONResponse A 409 asking for the setup wizard.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function scopelessRefusal(string $id): JSONResponse {
		$this->logger?->warning(
			'[ListingsController::destroy] Refusing scope-less delete — listing_register/listing_schema not configured',
			['id' => $id]
		);
		return new JSONResponse(
			data: ['message' => $this->l10n->t('Listing register/schema is not configured. Run the setup wizard.')],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end scopelessRefusal()
	/**
	 * The configured listing register and schema as a delete target.
	 *
	 * @return ObjectFindTarget|null The target, or null when either key is not configured.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function scope(): ?ObjectFindTarget {
		$register = $this->config->getValueString('opencatalogi', 'listing_register', '');
		$schema = $this->config->getValueString('opencatalogi', 'listing_schema', '');
		if ($register === '' || $schema === '') {
			return null;
		}

		return new ObjectFindTarget(register: $register, schema: $schema);
	}//end scope()
	/**
	 * Delete a listing object, scoped to the listing register and schema.
	 *
	 * @param string $uuid The listing uuid.
	 * @param ObjectFindTarget $target The listing register and schema the delete is scoped to.
	 *
	 * @return mixed The object service's answer; `true` when the object was removed.
	 *
	 * @throws DoesNotExistException When the uuid is not in the (register, schema) scope.
	 *
	 * @spec openspec/specs/dashboard/spec.md
	 */
	public function deleteInScope(string $uuid, ObjectFindTarget $target): mixed {
		return $this->registers->installedObjectService()->deleteObject(
			new ObjectDeletion(
				uuid: $uuid,
				target: $target
			)
		);
	}//end deleteInScope()
	/**
	 * The answer to a delete. Both success and fall-through-404 carry a `message`
	 * field so consumers get a consistent shape across all exit paths of destroy()
	 * (the DoesNotExistException branch already does — PR #86 round-3 review).
	 *
	 * @param bool $removed Whether the listing was removed.
	 *
	 * @return JSONResponse 200 when removed, else 404.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function response(bool $removed): JSONResponse {
		if ($removed === true) {
			return new JSONResponse(
				data: ['success' => true, 'message' => $this->l10n->t('Listing removed')],
				statusCode: Http::STATUS_OK
			);
		}

		return new JSONResponse(
			data: ['success' => false, 'message' => $this->l10n->t('Listing not found')],
			statusCode: Http::STATUS_NOT_FOUND
		);
	}//end response()
}//end class
