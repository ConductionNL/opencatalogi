<?php

/**
 * Taking a stored publication off the public side, for the depublication controller.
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Controller;

use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;

/**
 * Reads the publication a depublication names from the configured publication register and
 * schema, saves it withdrawn unless it already is, and answers what was taken down or why not.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
 */
class PublicationTakeDown {
	use ResolvesRegisterConfiguration;

	/**
	 * The OpenRegister side of a depublication.
	 *
	 * @var DepublicationStore
	 */
	private readonly DepublicationStore $store;

	/**
	 * Constructor.
	 *
	 * @param PublicationTransitions $registers The configured register pairs, the ObjectService and the publication state.
	 * @param IL10N $l10n Localisation.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly PublicationTransitions $registers,
		private readonly IL10N $l10n,
	) {
		$this->store = new DepublicationStore(registers: $registers, l10n: $l10n);
	}//end __construct()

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
	public function takeDown(array $publication): array|JSONResponse {
		$id = trim((string)($publication['id'] ?? ''));
		if ($id === '') {
			return $this->missingPublication();
		}

		$found = $this->findPublication(id: $id);
		if ($found instanceof JSONResponse) {
			return $found;
		}

		return $this->takeDownFound(found: $found);
	}//end takeDown()

	/**
	 * Withdraw a found publication unless it already is, and answer what was taken down.
	 *
	 * @param array<string, mixed> $found The `id`, `config` and `publication` from findPublication().
	 *
	 * @return array{record: array<string, mixed>, state: mixed, depublicationDate: mixed}|JSONResponse What was taken down, or the refusal.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	private function takeDownFound(array $found): array|JSONResponse {
		$state  = $this->registers->states()->stateOf(publication: $found['publication']);
		$record = $this->withdrawnUnlessAlready(found: $found, state: $state);
		if ($record instanceof JSONResponse) {
			return $record;
		}

		return $this->takenDown(record: array_merge($record, ['id' => $found['id']]), state: $state);
	}//end takeDownFound()

	/**
	 * What a take-down answers with: the withdrawn record, the state it came from and its depublication date.
	 *
	 * @param array<string, mixed> $record The withdrawn record.
	 * @param mixed $state The publication's state before the take-down.
	 *
	 * @return array{record: array<string, mixed>, state: mixed, depublicationDate: mixed} The outcome.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	private function takenDown(array $record, mixed $state): array {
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
		return new JSONResponse(
			data: ['error' => 'missing-publication', 'message' => $this->l10n->t('Name the publication to take down by its id.')],
			statusCode: Http::STATUS_BAD_REQUEST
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
	 * @param string $id The publication id.
	 * @param array $config The register configuration.
	 *
	 * @return array<string, mixed>|JSONResponse The record, or the refusal.
	 */
	private function publicationRecord(string $id, array $config): array|JSONResponse {
		$found = $this->store->findRecord(id: $id, lookup: self::publicationLookup(config: $config));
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
	 * The stored record as withdrawn: saved withdrawn unless it already is.
	 *
	 * @param array<string, mixed> $found The `id`, `config` and `publication` of the stored publication.
	 * @param string $state The publication's current state.
	 *
	 * @return array<string, mixed>|JSONResponse The withdrawn record, or the refusal when saving failed.
	 */
	private function withdrawnUnlessAlready(array $found, string $state): array|JSONResponse {
		$record = $found['publication'];
		if ($state === PublicationStateServiceInterface::STATE_WITHDRAWN) {
			return $record;
		}

		$record = $this->registers->states()->withdrawnRecord(publication: $record);
		$saved = $this->saveWithdrawnPublication(found: $found, record: $record);
		if ($saved instanceof JSONResponse) {
			return $saved;
		}

		return $record;
	}//end withdrawnUnlessAlready()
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
			$this->store->saveUnder(record: $record, place: $found['config'] + ['uuid' => $found['id']]);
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
}//end class
