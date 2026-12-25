<?php

/**
 * OpenCatalogi depublication store.
 *
 * The OpenRegister side of a depublication: reading a publication or a stored
 * depublication from its own register and schema, storing a new depublication
 * as the system, and storing a publication or depublication again under its id.
 * A catalogue that cannot be read answers 503; anything else unreadable 404.
 *
 * @category Controller
 * @package  OCA\OpenCatalogi\Controller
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use Closure;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use OCA\OpenCatalogi\Service\ObjectInPair;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use Throwable;

/**
 * Reads and stores publications and depublications as the system.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */
final class DepublicationStore {
	use ReadsOpenRegisterResults;

	/**
	 * Constructor.
	 *
	 * @param PublicationTransitions $registers The configured register pairs and the ObjectService.
	 * @param IL10N $l10n Localisation.
	 */
	public function __construct(
		private readonly PublicationTransitions $registers,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Read an object from the register and schema it must live in.
	 *
	 * @param string $id The object's id.
	 * @param array{config: Closure, unreadable: string, notFound: string} $lookup Gives the register and schema (a failure
	 *                                                                             there reads as not found), and the error
	 *                                                                             codes of the 503 and the 404.
	 *
	 * @return array{config: array<string, mixed>, record: array<string, mixed>}|JSONResponse The record, or the 503 or 404 answer.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectInPair::require() is a pure check of the found object's register and schema.
	 */
	public function findRecord(string $id, array $lookup): array|JSONResponse {
		try {
			$pair = ($lookup['config'])();
			$options = new ObjectFindOptions(register: $pair['register'], schema: $pair['schema']);
			$found = $this->registers->getObjectService()->find(id: $id, options: $options, _rbac: false);
			$record = $this->asArray(object: ObjectInPair::require(found: $found, config: $pair));
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(data: ['error' => $lookup['unreadable']], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (Throwable $e) {
			return new JSONResponse(data: ['error' => $lookup['notFound']], statusCode: Http::STATUS_NOT_FOUND);
		}

		return ['config' => $pair, 'record' => $record];
	}//end findRecord()

	/**
	 * Store an object again under its own id.
	 *
	 * @param array<string, mixed> $record The object.
	 * @param array{register: mixed, schema: mixed, uuid: string} $place The register and schema it lives in, and its id.
	 *
	 * @return array<string, mixed> What was stored.
	 *
	 * @throws Throwable When the store refuses it.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public function saveUnder(array $record, array $place): array {
		return $this->asArray(
			object: $this->registers->getObjectService()->saveObject(
				object: $record,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: $place['register'], schema: $place['schema']),
					uuid: $place['uuid']
				),
				_rbac: false
			)
		);
	}//end saveUnder()

	/**
	 * Store an acknowledged depublication under its own id; a catalogue that cannot be read answers 503.
	 *
	 * @param array<string, mixed> $record The depublication.
	 * @param array{register: mixed, schema: mixed, uuid: string} $place The register and schema it lives in, and its id.
	 *
	 * @return array<string, mixed>|JSONResponse What was stored, or the 503 answer.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public function saveAcknowledged(array $record, array $place): array|JSONResponse {
		try {
			return $this->saveUnder(record: $record, place: $place);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(data: ['error' => 'depublication-unstored'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}//end saveAcknowledged()

	/**
	 * Store a new depublication, owned by the system so whoever wrote it cannot rewrite or delete it.
	 *
	 * @param array<string, mixed> $record The depublication.
	 * @param array<string, mixed> $config The register and schema it lives in.
	 *
	 * @return array<string, mixed>|JSONResponse What was stored, or the 503 answer when the catalogue cannot be read.
	 *
	 * @throws Throwable Anything else the store refuses with.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public function storeNew(array $record, array $config): array|JSONResponse {
		$options = new ObjectSaveOptions(
			target: new ObjectFindTarget(register: $config['register'], schema: $config['schema']),
			actor: new SaveActor(unowned: true)
		);

		try {
			$saved = $this->registers->getObjectService()->saveObject(object: $record, options: $options, _rbac: false);
		} catch (CatalogueUnreadableException $e) {
			$unstored = ['error' => 'depublication-unstored', 'message' => $this->l10n->t('The withdrawals were sent but could not be recorded.')];
			return new JSONResponse(data: $unstored, statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
		}

		return $this->asArray(object: $saved);
	}//end storeNew()
}//end class
