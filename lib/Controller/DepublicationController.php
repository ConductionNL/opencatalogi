<?php

/**
 * OpenCatalogi Depublication Controller.
 *
 * Taking a publication back, and recording that each channel it reached has
 * acknowledged the withdrawal. The two write paths REQ-PIN-106 asks for.
 * Without the acknowledgement half, a withdrawal can be sent and can never be
 * acknowledged, so every depublication stays outstanding for ever and the
 * organisation cannot leave that state.
 *
 * Both paths STORE. A depublication that only ever existed inside one response
 * cannot carry an acknowledgement, so the failure to store is answered as a
 * failure (503, "the withdrawals were sent but could not be recorded") and
 * never swallowed: the letter goes out either way, and it is the evidence that
 * would otherwise be lost.
 *
 * Split out of PublicationRulesController on 2026-09-19. Both routes keep
 * their URL and their verb; only the route NAME changed, from
 * `publicationRules#<action>` to `depublication#<action>`, and no code
 * resolves these by name.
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\DepublicationServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Service\CapabilityRights;
use OCA\OpenCatalogi\Service\Catalogue\CatalogueUnreadableException;
use OCA\OpenCatalogi\Service\ObjectInPair;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Depublication and its acknowledgements. Every write here is admin-gated.
 *
 * The depublication schema names group admin, which leaves out the delegated
 * administrators the routes' admin-setting check lets in. That check is the
 * gate, so these reads and saves skip RBAC.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */
class DepublicationController extends Controller {
	use CapabilityGuard;
	use ReadsOpenRegisterResults;
	use ResolvesRegisterConfiguration;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IL10N $l10n Localisation.
	 * @param IUserSession $userSession The current session.
	 * @param DepublicationServiceInterface $depublicationService Taking a publication back.
	 * @param PublicationTransitions $registers The configured register pairs and the ObjectService, refusing rather
	 *                                          than defaulting, and the publication's state and its withdrawn record.
	 * @param CapabilityRights|null $capabilities The capability rights (REQ-WAB-004).
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IL10N $l10n,
		private readonly IUserSession $userSession,
		private readonly DepublicationServiceInterface $depublicationService,
		private readonly PublicationTransitions $registers,
		private readonly ?CapabilityRights $capabilities=null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Who is acting, for the record.
	 *
	 * @return string The user id, or an empty string.
	 */
	private function actor(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return '';
		}

		return $user->getUID();
	}//end actor()

	/**
	 * The register and schema the depublications live in.
	 *
	 * @return array<string, string> The register and schema identifiers.
	 */
	private function depublicationConfiguration(): array {
		return $this->resolveRegisterConfiguration(
			registerKey: 'publication_register',
			schemaKey: 'depublication_schema'
		);

	}//end depublicationConfiguration()

	/**
	 * Depublish in one action and withdraw from every channel it reached.
	 *
	 * The publication itself comes off the public side in the same action: its
	 * stored record gets a `depublicationDate` of now, before any withdrawal is
	 * sent, so a public read answers 404 whatever the channels answer after. A
	 * publication that is already withdrawn keeps the date it has. Without a
	 * reason nothing is taken down and the service's refusal is answered.
	 *
	 * @return JSONResponse The depublication, with any outstanding channel named.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	#[NoAdminRequired]
	public function depublish(): JSONResponse {
		$refusal = $this->requireCapability(verb: 'depublish');
		if ($refusal !== null) {
			return $refusal;
		}

		$publication = $this->request->getParam('publication', []);
		if (is_array($publication) === false || $publication === []) {
			return new JSONResponse(data: ['error' => 'missing-publication'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		$reason    = trim((string)$this->request->getParam('reason', ''));
		$takenDown = [];
		if ($reason !== '') {
			$takenDown = $this->takeDown(publication: $publication);
			if ($takenDown instanceof JSONResponse) {
				return $takenDown;
			}

			$publication = $takenDown['record'];
		}

		$depublication = $this->recordDepublication(publication: $publication, reason: $reason);
		if ($depublication instanceof JSONResponse) {
			return $depublication;
		}

		return $this->storeDepublication(depublication: $depublication, takenDown: $takenDown);
	}//end depublish()

	/**
	 * The depublication the service records for a publication, or its refusal as a 400.
	 *
	 * @param array<string, mixed> $publication The publication, as taken down when there is a reason.
	 * @param string $reason The reason; empty lets the service refuse.
	 *
	 * @return array<string, mixed>|JSONResponse The depublication, or the refusal.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function recordDepublication(array $publication, string $reason): array|JSONResponse {
		try {
			return $this->depublicationService->depublish(
				publication: $publication,
				reason: $reason,
				depublishedBy: $this->actor(),
				channels: $this->requestedChannels()
			);
		} catch (\DomainException $e) {
			return new JSONResponse(
				data: ['error' => 'depublication-refused', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

	}//end recordDepublication()

	/**
	 * Take the stored publication off the public side by setting its depublication date.
	 *
	 * The publication is read from the configured publication register and
	 * schema by the id the request names, never from the posted properties, so
	 * what is saved is the stored record with only the depublication date set.
	 *
	 * @param array<string, mixed> $publication The posted publication, read for its id.
	 *
	 * @return array{record: array<string, mixed>, state: string, depublicationDate: mixed}|JSONResponse What was taken down, or the refusal.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	private function takeDown(array $publication): array|JSONResponse {
		$id = trim((string)($publication['id'] ?? ''));
		if ($id === '') {
			return $this->badRequest(
				error: 'missing-publication',
				message: $this->l10n->t('Name the publication to take down by its id.')
			);
		}

		$found = $this->findPublication(id: $id);
		if ($found instanceof JSONResponse) {
			return $found;
		}

		$record = $found['publication'];
		$state = $this->registers->stateOf(publication: $record);
		if ($state !== PublicationStateServiceInterface::STATE_WITHDRAWN) {
			$record = $this->registers->withdrawnRecord(publication: $record);
			$saved = $this->saveWithdrawnPublication(found: $found, record: $record);
			if ($saved instanceof JSONResponse) {
				return $saved;
			}
		}

		$record['id'] = $id;

		return ['record' => $record, 'state' => $state, 'depublicationDate' => ($record['depublicationDate'] ?? null)];
	}//end takeDown()

	/**
	 * Read a stored publication with the register and schema it lives in.
	 *
	 * @param string $id The publication's id.
	 *
	 * @return array<string, mixed>|JSONResponse The `id`, `config` and `publication`, or the 503 or 404 answer.
	 */
	private function findPublication(string $id): array|JSONResponse {
		try {
			$config = $this->resolveRegisterConfiguration(
				registerKey: 'publication_register',
				schemaKey: 'publication_schema'
			);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		$publication = $this->readPublication(id: $id, config: $config);
		if ($publication instanceof JSONResponse) {
			return $publication;
		}

		return ['id' => $id, 'config' => $config, 'publication' => $publication];
	}//end findPublication()

	/**
	 * One stored publication in its pair, read past RBAC; a missing or empty one is a 404.
	 *
	 * @param string $id The publication's id.
	 * @param array<string, mixed> $config The publication register and schema.
	 *
	 * @return array<string, mixed>|JSONResponse The publication, or the 503 or 404 answer.
	 *
	 * @spec openspec/changes/maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function readPublication(string $id, array $config): array|JSONResponse {
		try {
			$publication = $this->asArray(
				object: ObjectInPair::require(
					found: $this->registers->getObjectService()->find(
						id: $id,
						options: new ObjectFindOptions(register: $config['register'], schema: $config['schema']),
						_rbac: false
					),
					config: $config
				)
			);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(
				data: ['error' => 'publication-unreadable'],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => 'publication-not-found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		if ($publication === []) {
			return new JSONResponse(data: ['error' => 'publication-not-found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		return $publication;

	}//end readPublication()

	/**
	 * Save the withdrawn record of a publication under its own id.
	 *
	 * @param array<string, mixed> $found The `id`, `config` and `publication` from findPublication().
	 * @param array<string, mixed> $record The withdrawn record.
	 *
	 * @return JSONResponse|null The 503 answer when it could not be saved, null when it was.
	 */
	private function saveWithdrawnPublication(array $found, array $record): ?JSONResponse {
		unset($record['id']);

		try {
			$this->registers->getObjectService()->saveObject(
				object: $record,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: $found['config']['register'],
							schema: $found['config']['schema']
						),
					uuid: $found['id']
				),
				_rbac: false
			);
		} catch (\Throwable $e) {
			return new JSONResponse(
				data: [
					'error' => 'publication-not-taken-down',
					'message' => $this->l10n->t('The publication could not be taken down, so no withdrawal was sent.'),
				],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		}

		return null;
	}//end saveWithdrawnPublication()

	/**
	 * The channels the request asks to withdraw from, as strings; none when it names no list.
	 *
	 * @return array<int, string> The channels.
	 */
	private function requestedChannels(): array {
		$channels = $this->request->getParam('channels', []);
		if (is_array($channels) === false) {
			return [];
		}

		return array_map('strval', $channels);
	}//end requestedChannels()

	/**
	 * Store a new depublication and answer it with what is still outstanding.
	 *
	 * The depublication is STORED, not just returned. REQ-PIN-106 says each
	 * channel's acknowledgement is recorded and an unacknowledged withdrawal is
	 * shown as outstanding; neither is possible against a value that only ever
	 * existed inside one response.
	 *
	 * The system owns the record, so whoever wrote it cannot rewrite or delete it.
	 *
	 * @param array<string, mixed> $depublication The depublication.
	 * @param array<string, mixed> $takenDown What takeDown() answered, empty when nothing was taken down.
	 *
	 * @return JSONResponse The stored depublication, or why it could not be stored.
	 */
	private function storeDepublication(array $depublication, array $takenDown = []): JSONResponse {
		try {
			$saved = $this->registers->getObjectService()->saveObject(
				object: $depublication,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: $this->depublicationConfiguration()['register'],
							schema: $this->depublicationConfiguration()['schema']
						),
					actor: new SaveActor(unowned: true)
				),
				_rbac: false
			);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(
				data: [
					'error' => 'depublication-unstored',
					'message' => $this->l10n->t('The withdrawals were sent but could not be recorded.'),
				],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		return $this->withOutstanding(saved: $saved, publication: $this->publicationState(takenDown: $takenDown));
	}//end storeDepublication()

	/**
	 * The publication's state after the action, for the answer.
	 *
	 * @param array<string, mixed> $takenDown What takeDown() answered, empty when nothing was taken down.
	 *
	 * @return array<string, mixed> The state and depublication date, or nothing.
	 */
	private function publicationState(array $takenDown): array {
		if ($takenDown === []) {
			return [];
		}

		return [
			'publicationState' => PublicationStateServiceInterface::STATE_WITHDRAWN,
			'publicationDepublicationDate' => $takenDown['depublicationDate'],
		];
	}//end publicationState()

	/**
	 * A stored depublication with its outstanding channels and whether it is complete.
	 *
	 * @param mixed $saved What the object store answered.
	 * @param array<string, mixed> $publication The publication's state after the action, if it changed.
	 *
	 * @return JSONResponse The depublication.
	 */
	private function withOutstanding(mixed $saved, array $publication = []): JSONResponse {
		$stored = $this->asArray(object: $saved);
		$outstanding = $this->depublicationService->outstandingChannels(depublication: $stored);

		return new JSONResponse(
			array_merge(
				$stored,
				[
					'outstandingChannels' => $outstanding,
					'complete' => ($outstanding === []),
				],
				$publication
			)
		);

	}//end withOutstanding()

	/**
	 * Record that a channel acknowledged its withdrawal.
	 *
	 * The write path REQ-PIN-106 asks for. Without it a withdrawal can be sent
	 * and can never be acknowledged, so every depublication stays outstanding
	 * for ever and the organisation cannot leave that state.
	 *
	 * An acknowledgement is only ever recorded against a channel the
	 * depublication actually sent a withdrawal to. A channel nobody wrote to
	 * cannot acknowledge on its behalf, which is the failure that would let a
	 * document be reported as gone from a harvester that still holds it.
	 *
	 * @return JSONResponse The depublication with what is still outstanding.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	#[NoAdminRequired]
	public function acknowledgeWithdrawal(): JSONResponse {
		$refusal = $this->requireCapability(verb: 'depublish');
		if ($refusal !== null) {
			return $refusal;
		}

		$id = trim((string)$this->request->getParam('depublication', ''));
		$channel = trim((string)$this->request->getParam('channel', ''));
		if ($id === '' || $channel === '') {
			return $this->badRequest(
				error: 'missing-parameters',
				message: $this->l10n->t('Name the depublication and the channel that acknowledged.')
			);
		}

		$found = $this->findDepublication(id: $id);
		if ($found instanceof JSONResponse) {
			return $found;
		}

		if ($this->withdrawalWasSent(depublication: $found['depublication'], channel: $channel) === false) {
			return $this->badRequest(
				error: 'unknown-channel',
				message: $this->l10n->t('No withdrawal was sent to that channel, so there is nothing for it to acknowledge.')
			);
		}

		$found['depublication'] = $this->depublicationService->recordAcknowledgement(
			depublication: $found['depublication'],
			channel: $channel,
			answer: trim((string)$this->request->getParam('answer', ''))
		);

		return $this->storeAcknowledgement(found: $found);
	}//end acknowledgeWithdrawal()

	/**
	 * A 400 answer naming the error and explaining it.
	 *
	 * @param string $error The error code.
	 * @param string $message The translated explanation.
	 *
	 * @return JSONResponse The 400 answer.
	 */
	private function badRequest(string $error, string $message): JSONResponse {
		return new JSONResponse(
			data: ['error' => $error, 'message' => $message],
			statusCode: Http::STATUS_BAD_REQUEST
		);

	}//end badRequest()

	/**
	 * Read a stored depublication with the register and schema it lives in.
	 *
	 * @param string $id The depublication's id.
	 *
	 * @return array<string, mixed>|JSONResponse The `id`, `config` and `depublication`, or the 503 or 404 answer.
	 */
	private function findDepublication(string $id): array|JSONResponse {
		try {
			$config = $this->depublicationConfiguration();
			$objectService = $this->registers->getObjectService();
			$depublication = $this->asArray(
				object: ObjectInPair::require(
					found: $objectService->find(
						id: $id,
						options: new ObjectFindOptions(register: $config['register'], schema: $config['schema']),
						_rbac: false
					),
					config: $config
				)
			);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(
				data: ['error' => 'depublication-unreadable'],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		} catch (\Throwable $e) {
			return new JSONResponse(data: ['error' => 'not-found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		return ['id' => $id, 'config' => $config, 'depublication' => $depublication];
	}//end findDepublication()

	/**
	 * Whether a depublication sent a withdrawal to a channel.
	 *
	 * A channel nobody wrote to cannot acknowledge on its behalf, which is the
	 * failure that would let a document be reported as gone from a harvester
	 * that still holds it.
	 *
	 * @param array<string, mixed> $depublication The stored depublication.
	 * @param string $channel The channel that acknowledged.
	 *
	 * @return bool True when a withdrawal was sent to the channel.
	 */
	private function withdrawalWasSent(array $depublication, string $channel): bool {
		$channels = array_map(
			static fn (array $withdrawal): string => (string)($withdrawal['channel'] ?? ''),
			array_filter((array)($depublication['withdrawals'] ?? []), 'is_array')
		);

		return in_array($channel, $channels, true);
	}//end withdrawalWasSent()

	/**
	 * Store an acknowledged depublication under its own id and answer it with what is still outstanding.
	 *
	 * @param array<string, mixed> $found The `id`, `config` and `depublication` from findDepublication().
	 *
	 * @return JSONResponse The depublication, or the 503 answer.
	 */
	private function storeAcknowledgement(array $found): JSONResponse {
		try {
			$saved = $this->registers->getObjectService()->saveObject(
				object: $found['depublication'],
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: $found['config']['register'],
							schema: $found['config']['schema']
						),
					uuid: $found['id']
				),
				_rbac: false
			);
		} catch (CatalogueUnreadableException $e) {
			return new JSONResponse(
				data: ['error' => 'depublication-unstored'],
				statusCode: Http::STATUS_SERVICE_UNAVAILABLE
			);
		}

		return $this->withOutstanding(saved: $saved);
	}//end storeAcknowledgement()
}//end class
