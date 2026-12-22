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
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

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
	use ResolvesRegisterConfiguration;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app name.
	 * @param IRequest $request The request.
	 * @param IL10N $l10n Localisation.
	 * @param CallerRights $caller The signed-in user and the capability rights they hold (REQ-WAB-004).
	 * @param DepublicationServiceInterface $depublicationService Taking a publication back.
	 * @param PublicationTransitions $registers The configured register pairs and the ObjectService, refusing rather
	 *                                          than defaulting, and the publication's state and its withdrawn record.
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IL10N $l10n,
		private readonly CallerRights $caller,
		private readonly DepublicationServiceInterface $depublicationService,
		private readonly PublicationTransitions $registers,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Who is acting, for the record.
	 *
	 * @return string The user id, or an empty string.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function actor(): string {
		$user = $this->caller->user();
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

		$publication = $this->postedPublication();
		if ($publication instanceof JSONResponse) {
			return $publication;
		}

		$outcome = $this->depublicationOutcome(publication: $publication, reason: trim((string)$this->request->getParam('reason', '')));
		if ($outcome instanceof JSONResponse) {
			return $outcome;
		}

		return $this->storeDepublication(depublication: $outcome['depublication'], takenDown: $outcome['takenDown']);
	}//end depublish()

	/**
	 * Take the publication down when a reason is given, then record its depublication.
	 *
	 * @param array<array-key, mixed> $publication The publication named in the request.
	 * @param string                  $reason      The trimmed reason; blank means record only.
	 *
	 * @return array{depublication: array<string, mixed>, takenDown: array}|JSONResponse The recorded depublication with
	 *                                                                                    what was taken down, or the refusal.
	 */
	private function depublicationOutcome(array $publication, string $reason): array|JSONResponse {
		$takenDown = $this->takeDownWhenReasoned(publication: $publication, reason: $reason);
		if ($takenDown instanceof JSONResponse) {
			return $takenDown;
		}

		if ($takenDown !== []) {
			$publication = $takenDown['record'];
		}

		$depublication = $this->recordDepublication(publication: $publication, reason: $reason);
		if ($depublication instanceof JSONResponse) {
			return $depublication;
		}

		return ['depublication' => $depublication, 'takenDown' => $takenDown];
	}//end depublicationOutcome()

	/**
	 * The publication the request names, or the 400 answer when it names none.
	 *
	 * @return array<array-key, mixed>|JSONResponse The posted publication, or the refusal.
	 */
	private function postedPublication(): array|JSONResponse {
		$publication = $this->request->getParam('publication', []);
		if (is_array($publication) === false || $publication === []) {
			return new JSONResponse(data: ['error' => 'missing-publication'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return $publication;
	}//end postedPublication()

	/**
	 * The stored record as withdrawn: saved withdrawn unless it already is.
	 *
	 * @param array<string, mixed> $found The `id`, `config` and `publication` of the stored publication.
	 * @param string               $state The publication's current state.
	 *
	 * @return array<string, mixed>|JSONResponse The withdrawn record, or the refusal when saving failed.
	 */
	private function withdrawnUnlessAlready(array $found, string $state): array|JSONResponse {
		$record = $found['publication'];
		if ($state === PublicationStateServiceInterface::STATE_WITHDRAWN) {
			return $record;
		}

		$record = $this->registers->states()->withdrawnRecord(publication: $record);
		$saved  = $this->saveWithdrawnPublication(found: $found, record: $record);
		if ($saved instanceof JSONResponse) {
			return $saved;
		}

		return $record;
	}//end withdrawnUnlessAlready()

	/**
	 * Take the publication itself off the public side, but only when a reason is given.
	 *
	 * @param array<array-key, mixed> $publication The publication named in the request.
	 * @param string                  $reason      The trimmed reason; blank means record only.
	 *
	 * @return array|JSONResponse An empty array when no reason was given, else the take-down
	 *                            outcome, or the refusal response.
	 */
	private function takeDownWhenReasoned(array $publication, string $reason): array|JSONResponse {
		if ($reason === '') {
			return [];
		}

		return $this->takeDown(publication: $publication);
	}//end takeDownWhenReasoned()

	/**
	 * The depublication the service records for a publication, or its refusal as a 400.
	 *
	 * @param array<string, mixed> $publication The publication, as taken down when there is a reason.
	 * @param string $reason The reason; empty lets the service refuse.
	 *
	 * @return array<string, mixed>|JSONResponse The depublication, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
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
			return $this->missingPublication();
		}

		$found = $this->findPublication(id: $id);
		if ($found instanceof JSONResponse) {
			return $found;
		}

		$state = $this->registers->states()->stateOf(publication: $found['publication']);
		$record = $this->withdrawnUnlessAlready(found: $found, state: $state);
		if ($record instanceof JSONResponse) {
			return $record;
		}

		return $this->takenDown(record: $record, state: $state, id: $id);
	}//end takeDown()

	/**
	 * What a take-down answers with: the withdrawn record, the state it came from and its depublication date.
	 *
	 * @param array<string, mixed> $record The withdrawn record.
	 * @param mixed                $state  The publication's state before the take-down.
	 * @param string               $id     The publication's id.
	 *
	 * @return array{record: array<string, mixed>, state: mixed, depublicationDate: mixed} The outcome.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	private function takenDown(array $record, mixed $state, string $id): array {
		$record['id'] = $id;

		return ['record' => $record, 'state' => $state, 'depublicationDate' => ($record['depublicationDate'] ?? null)];
	}//end takenDown()

	/**
	 * The 400 answer for a take-down that names no publication.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	private function missingPublication(): JSONResponse {
		return $this->badRequest(
			error: 'missing-publication',
			message: $this->l10n->t('Name the publication to take down by its id.')
		);
	}//end missingPublication()

	/**
	 * Read a stored publication with the register and schema it lives in.
	 *
	 * @param string $id The publication's id.
	 *
	 * @return array<string, mixed>|JSONResponse The `id`, `config` and `publication`, or the 503 or 404 answer.
	 */
	private function findPublication(string $id): array|JSONResponse {
		$config = $this->publicationConfig();
		if ($config instanceof JSONResponse) {
			return $config;
		}

		$record = $this->publicationRecord(id: $id, config: $config);
		if ($record instanceof JSONResponse) {
			return $record;
		}

		return ['id' => $id, 'config' => $config, 'publication' => $record];
	}//end findPublication()

	/**
	 * The stored record of a publication, or the 503 or 404 answer.
	 *
	 * @param string $id     The publication id.
	 * @param array  $config The register configuration.
	 *
	 * @return array<string, mixed>|JSONResponse The record, or the refusal.
	 */
	private function publicationRecord(string $id, array $config): array|JSONResponse {
		$found = $this->store()->find(id: $id, lookup: self::publicationLookup(config: $config));
		if ($found instanceof JSONResponse) {
			return $found;
		}

		if ($found['record'] === []) {
			return new JSONResponse(data: ['error' => 'publication-not-found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		return $found['record'];
	}//end publicationRecord()

	/**
	 * How the store looks a publication up: its register configuration and the two refusals.
	 *
	 * @param array $config The register and schema the publications live in.
	 *
	 * @return array<string, mixed> The lookup.
	 */
	private static function publicationLookup(array $config): array {
		return [
			'config' => static fn (): array => $config,
			'unreadable' => 'publication-unreadable',
			'notFound' => 'publication-not-found',
		];
	}//end publicationLookup()

	/**
	 * The register and schema the publications live in, or the refusal when they are not configured.
	 *
	 * @return array|JSONResponse The register configuration, or the error response.
	 */
	private function publicationConfig(): array|JSONResponse {
		try {
			return $this->resolveRegisterConfiguration(
				registerKey: 'publication_register',
				schemaKey: 'publication_schema'
			);
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}
	}//end publicationConfig()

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
			$this->store()->saveUnder(record: $record, place: $found['config'] + ['uuid' => $found['id']]);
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
			$saved = $this->store()->storeNew(record: $depublication, config: $this->depublicationConfiguration());
		} catch (\Throwable $e) {
			return $this->registerConfigErrorResponse(e: $e);
		}

		if ($saved instanceof JSONResponse) {
			return $saved;
		}

		return $this->withOutstanding(stored: $saved, publication: $this->publicationState(takenDown: $takenDown));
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
	 * @param array<string, mixed> $stored The stored depublication.
	 * @param array<string, mixed> $publication The publication's state after the action, if it changed.
	 *
	 * @return JSONResponse The depublication.
	 */
	private function withOutstanding(array $stored, array $publication = []): JSONResponse {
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
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	#[NoAdminRequired]
	public function acknowledgeWithdrawal(): JSONResponse {
		$refusal = $this->requireCapability(verb: 'depublish');
		if ($refusal !== null) {
			return $refusal;
		}

		[$id, $channel] = $this->acknowledgementTarget();
		if ($id === '' || $channel === '') {
			return $this->missingParameters();
		}

		$found = $this->sentTo(id: $id, channel: $channel);
		if ($found instanceof JSONResponse) {
			return $found;
		}

		return $this->storeAcknowledgement(found: $this->withAcknowledgement(found: $found, channel: $channel));
	}//end acknowledgeWithdrawal()

	/**
	 * The 400 answer for an acknowledgement that names no depublication or no channel.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-one-document-comes-down-without-its-publication-req-ppw-004
	 */
	private function missingParameters(): JSONResponse {
		return $this->badRequest(
			error: 'missing-parameters',
			message: $this->l10n->t('Name the depublication and the channel that acknowledged.')
		);
	}//end missingParameters()

	/**
	 * The depublication and the channel the request says acknowledged, trimmed.
	 *
	 * @return array{0: string, 1: string} The depublication id and the channel.
	 */
	private function acknowledgementTarget(): array {
		return [trim((string)$this->request->getParam('depublication', '')), trim((string)$this->request->getParam('channel', ''))];
	}//end acknowledgementTarget()

	/**
	 * The found depublication with the channel's acknowledgement (and its answer) recorded.
	 *
	 * @param array  $found   The depublication, as found.
	 * @param string $channel The acknowledging channel.
	 *
	 * @return array The same, with the acknowledgement recorded.
	 */
	private function withAcknowledgement(array $found, string $channel): array {
		$found['depublication'] = $this->depublicationService->recordAcknowledgement(
			depublication: $found['depublication'],
			channel: $channel,
			answer: trim((string)$this->request->getParam('answer', ''))
		);

		return $found;
	}//end withAcknowledgement()

	/**
	 * The depublication with this id, when a withdrawal was sent to the channel; otherwise the refusal.
	 *
	 * @param string $id      The depublication.
	 * @param string $channel The channel that acknowledged.
	 *
	 * @return array<string, mixed>|JSONResponse The found depublication, or a 404/400 answer.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function sentTo(string $id, string $channel): array|JSONResponse {
		$found = $this->findDepublication(id: $id);
		if ($found instanceof JSONResponse || $this->withdrawalWasSent(depublication: $found['depublication'], channel: $channel) === true) {
			return $found;
		}

		return $this->badRequest(
			error: 'unknown-channel',
			message: $this->l10n->t('No withdrawal was sent to that channel, so there is nothing for it to acknowledge.')
		);
	}//end sentTo()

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
		$found = $this->store()->find(
			id: $id,
			lookup: [
				'config' => fn (): array => $this->depublicationConfiguration(),
				'unreadable' => 'depublication-unreadable',
				'notFound' => 'not-found',
			]
		);
		if ($found instanceof JSONResponse) {
			return $found;
		}

		return ['id' => $id, 'config' => $found['config'], 'depublication' => $found['record']];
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
		$saved = $this->store()->saveAcknowledged(record: $found['depublication'], place: $found['config'] + ['uuid' => $found['id']]);
		if ($saved instanceof JSONResponse) {
			return $saved;
		}

		return $this->withOutstanding(stored: $saved);
	}//end storeAcknowledgement()

	/**
	 * The OpenRegister side of a depublication.
	 *
	 * @return DepublicationStore The store.
	 */
	private function store(): DepublicationStore {
		return new DepublicationStore(registers: $this->registers, l10n: $this->l10n);
	}//end store()
}//end class
