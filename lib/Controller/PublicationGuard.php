<?php

/**
 * OpenCatalogi publication guard.
 *
 * Every write loads the publication by the id in the route, with OpenRegister's
 * RBAC on, and asks OpenRegister whether the caller may update that object
 * BEFORE anything is sent or saved.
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
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDown;
use OCA\OpenCatalogi\Service\Publication\PublicationTakeDownRefused;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IUserSession;

/**
 * Loads a publication for a move, or the answer that refuses it, and saves it.
 *
 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
 */
final class PublicationGuard {
	use ReadsOpenRegisterResults;
	use ResolvesRegisterConfiguration;

	/**
	 * The answers that refuse a move.
	 *
	 * @var PublicationRefusals
	 */
	private readonly PublicationRefusals $answers;

	/**
	 * Constructor.
	 *
	 * @param IUserSession $userSession The current session.
	 * @param PublicationRightsInterface $rights The update right on one publication, and the publish right.
	 * @param PublicationTransitions $registers The register pairs, the ObjectService and the take-down's collaborators.
	 * @param IL10N $l10n Localisation, for the refusals.
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly PublicationRightsInterface $rights,
		private readonly PublicationTransitions $registers,
		IL10N $l10n,
	) {
		$this->answers = new PublicationRefusals(l10n: $l10n);
	}//end __construct()

	/**
	 * The answers that refuse a move.
	 *
	 * @return PublicationRefusals The answers.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function answers(): PublicationRefusals {
		return $this->answers;
	}//end answers()

	/**
	 * The current session.
	 *
	 * @return IUserSession The session.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function session(): IUserSession {
		return $this->userSession;
	}//end session()

	/**
	 * Load the publication for reading its state, or the answer that refuses it.
	 *
	 * Refuses a caller without a session (401) and a publication the caller
	 * cannot read (404), in that order.
	 *
	 * @param string $id The publication id.
	 *
	 * @return array{0: object|null, 1: JSONResponse|null} The publication, or the refusal.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-the-server-tells-the-page-whether-a-publication-is-public-req-ppw-001
	 */
	public function forRead(string $id): array {
		if ($this->userSession->getUser() === null) {
			return [null, new JSONResponse(data: ['error' => 'not-logged-in'], statusCode: Http::STATUS_UNAUTHORIZED)];
		}

		try {
			$publication = $this->load(id: $id);
		} catch (\Throwable $e) {
			return [null, $this->registerConfigErrorResponse(e: $e)];
		}

		if ($publication === null) {
			return [null, $this->answers->notFound()];
		}

		return [$publication, null];
	}//end forRead()

	/**
	 * Load the publication for a write, or the answer that refuses it.
	 *
	 * Every refusal of forRead() first, then 403 for a publication the caller
	 * may not update, before anything is sent or saved.
	 *
	 * @param string $id The publication id.
	 *
	 * @return array{0: object|null, 1: JSONResponse|null} The publication, or the refusal.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function forWrite(string $id): array {
		[$publication, $refusal] = $this->forRead(id: $id);
		if ($refusal !== null) {
			return [null, $refusal];
		}

		if ($this->rights->mayUpdate(publication: $publication) === false) {
			return [null, $this->answers->forbidden()];
		}

		return [$publication, null];
	}//end forWrite()

	/**
	 * Load the publication for publishing or withdrawing, or the answer that refuses it.
	 *
	 * Every refusal of forWrite() first, then 403 naming the publishers group
	 * for a caller who may edit but not publish, before anything is sent or saved.
	 *
	 * @param string $id The publication id.
	 *
	 * @return array{0: object|null, 1: JSONResponse|null} The publication, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-24-operations-publish-rights/specs/publications/spec.md#requirement-the-publish-endpoints-refuse-a-caller-without-the-right-req-opr-003
	 */
	public function forPublish(string $id): array {
		[$publication, $refusal] = $this->forWrite(id: $id);
		if ($refusal !== null) {
			return [null, $refusal];
		}

		if ($this->rights->mayPublish() === false) {
			return [null, $this->answers->notAPublisher()];
		}

		return [$publication, null];
	}//end forPublish()

	/**
	 * Store the unlisted flag only: no depublication, no withdrawal sent (REQ-PLC-006).
	 *
	 * @param string $id       The publication id.
	 * @param bool   $unlisted The flag.
	 *
	 * @return JSONResponse The flag, or the refusal.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-public-publication-can-be-unlisted-and-put-back-req-plc-006
	 */
	public function setUnlisted(string $id, bool $unlisted): JSONResponse {
		[$publication, $refusal] = $this->forWrite(id: $id);
		if ($refusal !== null) {
			return $refusal;
		}

		$record = $this->asArray(object: $publication);
		unset($record['@self']);
		$record['unlisted'] = $unlisted;
		try {
			$this->save(id: $id, record: $record);
		} catch (\Throwable $e) {
			return $this->answers->refused(e: $e);
		}

		return new JSONResponse(['unlisted' => $unlisted]);
	}//end setUnlisted()

	/**
	 * Who is acting, for the record.
	 *
	 * @return string The user id.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function actor(): string {
		// No session user is an anonymous actor: the empty id.
		return (string)$this->userSession->getUser()?->getUID();
	}//end actor()

	/**
	 * The withdraw button's path, shared with the completion of an agent's withdrawal task.
	 *
	 * @return PublicationTakeDown The take-down over these registers.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function takeDowns(): PublicationTakeDown {
		return new PublicationTakeDown(registers: $this->registers);
	}//end takeDowns()

	/**
	 * Save the publication's record, with RBAC on.
	 *
	 * @param string $id The publication id.
	 * @param array<string, mixed> $record The properties.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-an-editor-publishes-or-withdraws-a-publication-in-one-action-req-ppw-002
	 */
	public function save(string $id, array $record): void {
		$this->takeDowns()->save(id: $id, record: $record);

	}//end save()

	/**
	 * Store the depublication and answer it with the outstanding channels.
	 *
	 * The depublication schema is writable by administrators only. Callers reach
	 * this only after forWrite() found the publication and the update right
	 * on it, so the save skips RBAC and stores this one depublication. The system
	 * owns the record, so the editor who wrote it cannot rewrite or delete it.
	 *
	 * @param array<string, mixed> $depublication The depublication.
	 *
	 * @return JSONResponse The stored depublication, or 503 when it could not be stored.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
	 */
	public function record(array $depublication): JSONResponse {
		try {
			return new JSONResponse($this->takeDowns()->store(depublication: $depublication));
		} catch (PublicationTakeDownRefused) {
			return $this->answers->unstored();
		}

	}//end record()

	/**
	 * Load a publication by id with RBAC on.
	 *
	 * @param string $id The publication id.
	 *
	 * @return object|null The publication, or null when the caller cannot read it.
	 */
	private function load(string $id): ?object {
		$configuration = $this->resolveRegisterConfiguration(
			registerKey: 'publication_register',
			schemaKey: 'publication_schema'
		);

		try {
			return $this->registers->getObjectService()->find(
				id: $id,
				options: new ObjectFindOptions(register: $configuration['register'], schema: $configuration['schema']),
				_rbac: true
			);
		} catch (\Throwable $e) {
			// Not there, or not readable by this caller: both answer 404, so
			// an id nobody may read does not confirm that it exists.
			if (str_ends_with(get_class($e), 'DoesNotExistException') === true || str_ends_with(get_class($e), 'NotAuthorizedException') === true) {
				return null;
			}

			throw $e;
		}

	}//end load()
}//end class
