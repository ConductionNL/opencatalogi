<?php

/**
 * The harvest conflicts waiting for a decision.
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
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use InvalidArgumentException;
use OCA\OpenCatalogi\Harvest\HarvestConflictList;
use OCA\OpenCatalogi\Harvest\HarvestConflictResolver;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One paginated list of the conflicts of every source. OpenRegister decides who may see a conflict.
 *
 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
 */
class HarvestConflictController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param string              $appName   The app name.
	 * @param IRequest            $request   The request.
	 * @param HarvestConflictList $conflicts The conflict list.
	 * @param LoggerInterface     $logger    Where a failure is logged.
	 * @param HarvestConflictResolver $resolver The bulk resolver.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly HarvestConflictList $conflicts,
		private readonly LoggerInterface $logger,
		private readonly HarvestConflictResolver $resolver,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * The conflicts, one row each.
	 *
	 * @param int $_limit  The page size.
	 * @param int $_offset The first row.
	 *
	 * @return JSONResponse `{results, total, limit, offset, failed}`, or `{error}` with 503.
	 *
	 * @no-admin-idor-exempt Lists no object by id; OpenRegister's own list filters to the objects the caller may update.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	#[NoAdminRequired]
	public function index(int $_limit=50, int $_offset=0): JSONResponse {
		try {
			return new JSONResponse($this->conflicts->list(limit: $_limit, offset: $_offset));
		} catch (Throwable $e) {
			$this->logger->error('Harvest conflicts could not be read', ['exception' => $e]);

			return new JSONResponse(['error' => 'The harvest conflicts cannot be read right now.'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}//end index()

	/**
	 * Resolve a selection of conflicts with one action.
	 *
	 * @param array<int, mixed> $keys   The conflict keys from the list.
	 * @param string            $action keep-local, use-harvested or discard.
	 *
	 * @return JSONResponse `{settled, failed}`, or `{error}` with 422.
	 *
	 * @no-admin-idor-exempt OpenRegister checks the caller's update right on each publication before its write and refuses that key in `failed`.
	 *
	 * @spec openspec/specs/harvest-conflict-policies/spec.md#requirement-people-see-the-conflicts-waiting-for-them-req-hcp-003
	 */
	#[NoAdminRequired]
	public function resolve(array $keys=[], string $action=''): JSONResponse {
		try {
			return new JSONResponse($this->resolver->resolve(keys: $keys, action: $action));
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}//end resolve()
}//end class
