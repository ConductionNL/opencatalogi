<?php

/**
 * Reads an external case type catalogue through integriq's gateway.
 *
 * This class holds no transport: it asks integriq's CallService for the
 * registered source and reads what comes back. When integriq is absent, or
 * the call fails, it raises ExternalCatalogueUnreachableException. It never
 * returns an empty list to stand in for "we could not ask", because that is
 * the reading an administrator would act on by assuming the national
 * catalogue had nothing for them.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Catalogue
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Catalogue;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The gateway-backed reader for an external case type catalogue.
 *
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
 */
class GatewayCaseTypeSourceReader implements CaseTypeSourceReader {

	/**
	 * The integriq services this reader will accept as its gateway, in order.
	 *
	 * The app id moves per app, so both the old and the new class name are
	 * tried. Pointing at one name nothing answers to would make the whole
	 * import a silent no-op.
	 *
	 * @var array<int, string>
	 */
	private const GATEWAY_SERVICES = [
		'OCA\Integriq\Service\CallService',
		'OCA\OpenConnector\Service\CallService',
	];

	/**
	 * The integriq stores that find a registered source, in the same order.
	 *
	 * The call service takes the source object, not its name, so the name
	 * is resolved here first.
	 *
	 * @var array<int, string>
	 */
	private const SOURCE_STORES = [
		'OCA\Integriq\Service\ConnectionStore',
		'OCA\OpenConnector\Service\ConnectionStore',
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container for resolving the gateway.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Resolve integriq's call service, or say the source is unreachable.
	 *
	 * @return object The gateway call service.
	 *
	 * @throws ExternalCatalogueUnreachableException When no gateway is installed.
	 */
	private function gateway(): object {
		foreach (self::GATEWAY_SERVICES as $service) {
			try {
				return $this->container->get($service);
			} catch (\Throwable $e) {
				continue;
			}
		}

		$this->logger->warning('[GatewayCaseTypeSourceReader] No gateway is installed, so no external catalogue can be asked.');

		throw new ExternalCatalogueUnreachableException(
			message: 'The external case type catalogue cannot be asked: the gateway is not installed.'
		);

	}//end gateway()

	/**
	 * Read one definition from the source.
	 *
	 * @param string $sourceId The registered external catalogue.
	 * @param string $externalId The identifier of the definition at the source.
	 *
	 * @return array<string, mixed> The definition.
	 *
	 * @throws ExternalCatalogueUnreachableException When the source cannot be asked.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	public function fetchDefinition(string $sourceId, string $externalId): array {
		$answer = $this->call(sourceId: $sourceId, endpoint: 'zaaktypen/' . rawurlencode($externalId));

		if (isset($answer['results']) === true && is_array($answer['results']) === true) {
			$answer = ($answer['results'][0] ?? []);
		}

		if (is_array($answer) === false || $answer === []) {
			throw new ExternalCatalogueUnreachableException(
				message: 'The external case type catalogue answered nothing readable for ' . $externalId . '.'
			);
		}

		return $answer;
	}//end fetchDefinition()

	/**
	 * List the definitions the source offers.
	 *
	 * @param string $sourceId The registered external catalogue.
	 *
	 * @return array<int, array<string, mixed>> The definitions.
	 *
	 * @throws ExternalCatalogueUnreachableException When the source cannot be asked.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	public function listDefinitions(string $sourceId): array {
		$answer = $this->call(sourceId: $sourceId, endpoint: 'zaaktypen');

		$results = ($answer['results'] ?? $answer);
		if (is_array($results) === false) {
			throw new ExternalCatalogueUnreachableException(
				message: 'The external case type catalogue answered something this app cannot read.'
			);
		}

		return array_values(array_filter($results, 'is_array'));
	}//end listDefinitions()

	/**
	 * Hand the ask to the gateway and read the answer.
	 *
	 * @param string $sourceId The registered external catalogue.
	 * @param string $endpoint The endpoint at the source.
	 *
	 * @return array<string, mixed> The decoded answer.
	 *
	 * @throws ExternalCatalogueUnreachableException When the call fails.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
	 */
	private function call(string $sourceId, string $endpoint): array {
		$gateway = $this->gateway();

		try {
			$response = $gateway->call(source: $this->sourceObject(sourceId: $sourceId), endpoint: $endpoint, method: 'GET');
		} catch (\Throwable $e) {
			$this->logger->warning('[GatewayCaseTypeSourceReader] The gateway call failed: ' . $e->getMessage());
			throw new ExternalCatalogueUnreachableException(
				message: 'The external case type catalogue could not be reached: ' . $e->getMessage(),
				code: 0,
				previous: $e
			);
		}

		return $this->decode(response: $this->answerOf(response: $response));
	}//end call()

	/**
	 * The registered source object a source id names: a uuid, or a slug.
	 *
	 * @param string $sourceId The registered external catalogue.
	 *
	 * @return object The source object integriq's call service takes.
	 *
	 * @throws RuntimeException When no store is installed or it has no such source.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
	 */
	private function sourceObject(string $sourceId): object {
		$store = $this->sourceStore();
		if ($store === null) {
			throw new RuntimeException('the gateway has no source store to find "' . $sourceId . '" in');
		}

		$source = $store->findSourceBySlug(slug: $sourceId);
		if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $sourceId) === 1) {
			$source = $store->findSource(uuid: $sourceId);
		}

		if (is_object($source) === false) {
			throw new RuntimeException('the gateway has no source "' . $sourceId . '"');
		}

		return $source;
	}//end sourceObject()

	/**
	 * The first source store the gateway offers, or null when it offers none.
	 *
	 * @return object|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
	 */
	private function sourceStore(): ?object {
		foreach (self::SOURCE_STORES as $service) {
			try {
				return $this->container->get($service);
			} catch (\Throwable) {
				continue;
			}
		}

		return null;
	}//end sourceStore()

	/**
	 * What the gateway's call answered: the response body of integriq's call log, or an older gateway's response.
	 *
	 * @param mixed $response What the call returned.
	 *
	 * @return mixed The answer to decode.
	 *
	 * @throws ExternalCatalogueUnreachableException When the source answered an error status.
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.3
	 */
	private function answerOf(mixed $response): mixed {
		if (is_object($response) === true && method_exists($response, 'getObject') === true) {
			return $this->bodyOf(log: $response->getObject());
		}

		if (is_object($response) === true && method_exists($response, 'getResponse') === true) {
			return $response->getResponse();
		}

		return $response;
	}//end answerOf()

	/**
	 * The body of a gateway call log, refused when the call itself answered with an error status.
	 *
	 * @param array<string, mixed> $log The call log.
	 *
	 * @return mixed The response body, or null when it has none.
	 *
	 * @throws ExternalCatalogueUnreachableException When the gateway answered with a 4xx or 5xx.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	private function bodyOf(array $log): mixed {
		$status = (int) ($log['statusCode'] ?? ($log['response']['statusCode'] ?? 0));
		if ($status >= 400) {
			throw new ExternalCatalogueUnreachableException(
				message: 'The external case type catalogue could not be reached: it answered with status ' . $status . '.'
			);
		}

		return ($log['response']['body'] ?? null);
	}//end bodyOf()

	/**
	 * Read what the gateway handed back, in whichever of its shapes it came.
	 *
	 * The gateway answers with a decoded array, an array carrying a `body`
	 * string, or a raw JSON string, depending on how the source is configured.
	 * An answer this app cannot read is raised as unreachable rather than
	 * returned as an empty definition: a definition nobody could read is not a
	 * definition with no properties.
	 *
	 * @param mixed $response Whatever the gateway returned.
	 *
	 * @return array<string, mixed> The decoded answer.
	 *
	 * @throws ExternalCatalogueUnreachableException When the answer cannot be read.
	 *
	 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
	 */
	private function decode(mixed $response): array {
		if (is_string($response) === true) {
			return $this->decodeJson(json: $response);
		}

		if (is_array($response) === true) {
			return $this->bodyOrAnswer(response: $response);
		}

		throw $this->unreadableAnswer();

	}//end decode()

	/**
	 * A raw JSON answer, decoded.
	 *
	 * @param string $json The answer.
	 *
	 * @return array<string, mixed> The decoded answer.
	 *
	 * @throws ExternalCatalogueUnreachableException When it is not a JSON object or list.
	 */
	private function decodeJson(string $json): array {
		$decoded = json_decode($json, true);
		if (is_array($decoded) === false) {
			throw $this->unreadableAnswer();
		}

		return $decoded;
	}//end decodeJson()

	/**
	 * An array answer: its JSON `body` decoded when it carries one, else the
	 * answer itself.
	 *
	 * @param array<string, mixed> $response The answer.
	 *
	 * @return array<string, mixed> The decoded answer.
	 */
	private function bodyOrAnswer(array $response): array {
		if (isset($response['body']) === true && is_string($response['body']) === true) {
			$decoded = json_decode($response['body'], true);
			if (is_array($decoded) === true) {
				return $decoded;
			}
		}

		return $response;
	}//end bodyOrAnswer()

	/**
	 * The refusal of an answer this app cannot read.
	 *
	 * @return ExternalCatalogueUnreachableException The refusal.
	 */
	private function unreadableAnswer(): ExternalCatalogueUnreachableException {
		return new ExternalCatalogueUnreachableException(
			message: 'The external case type catalogue answered something this app cannot read.'
		);
	}//end unreadableAnswer()
}//end class
