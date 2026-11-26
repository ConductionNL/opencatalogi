<?php

/**
 * OpenCatalogi channel gateway.
 *
 * Reaches the national channels through integriq's gateway, and reads what
 * they answered: a delivery the gateway made, a destination's
 * answer that acknowledges it, and the identifier PLOOI gave. Anything else is
 * refused as an unreachable channel, never recorded as delivered.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Calls the national channels through the gateway and checks their answers.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
 */
final class ChannelGateway {

	/**
	 * The gateway services this app will accept, in order.
	 *
	 * Both names are tried because the app id moves per app. Pointing at one
	 * name nothing answers to would turn every delivery into a silent no-op.
	 *
	 * @var array<int, string>
	 */
	private const GATEWAY_SERVICES = [
		'OCA\Integriq\Service\CallService',
		'OCA\OpenConnector\Service\CallService',
	];

	/**
	 * The source stores this app will accept, in order, for the same reason.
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
	 * @param ContainerInterface $container Resolves integriq's services.
	 * @param LoggerInterface $logger The logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The delivery the gateway made, refusing anything that is not one.
	 *
	 * @param object $event The dispatched delivery request.
	 *
	 * @return array<string, mixed> The delivery integriq returned.
	 *
	 * @throws IndexUnreachableException When the gateway refused, nobody took the request, or it did not deliver.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function acknowledgedDelivery(object $event): array {
		$refusal = $event->getRefusal();
		if (is_array($refusal) === true) {
			throw new IndexUnreachableException(
				message: 'The channel "' . NationalIndexService::CHANNEL_NATIONAL . '" refused the notice ('
					. (string)($refusal['code'] ?? '') . '): ' . (string)($refusal['reason'] ?? '')
			);
		}

		$delivery = $event->getDelivery();
		if (is_array($delivery) === false) {
			// Nobody took the request. That is an unreachable channel, never an
			// acknowledged one.
			throw new IndexUnreachableException(
				message: 'No integriq gateway took the notice, so the channel "' . NationalIndexService::CHANNEL_NATIONAL . '" could not be reached.'
			);
		}

		if (($delivery['delivered'] ?? false) !== true) {
			throw new IndexUnreachableException(
				message: 'The channel "' . NationalIndexService::CHANNEL_NATIONAL . '" did not take the notice: ' . (string)($delivery['reason'] ?? '')
			);
		}

		return $delivery;
	}//end acknowledgedDelivery()

	/**
	 * The identifier PLOOI answered with, or null when the answer carries none.
	 *
	 * @param string $answer The raw answer.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function identifierOf(string $answer): ?string {
		$decoded = json_decode($answer, true);
		if (is_array($decoded) === false) {
			return null;
		}

		$found = ($decoded['identificatie'] ?? $decoded['identifier'] ?? $decoded['id'] ?? null);
		if (is_scalar($found) === true && (string)$found !== '') {
			return (string)$found;
		}

		return null;
	}//end identifierOf()

	/**
	 * The destination's answer, when its status and body acknowledge the
	 * delivery.
	 *
	 * @param ChannelHandOver $handOver The hand-over.
	 * @param mixed $response The gateway's call log.
	 *
	 * @return string The destination's answer, as it came back.
	 *
	 * @throws IndexUnreachableException When it answered an error status or nothing readable.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function acknowledgedAnswer(ChannelHandOver $handOver, mixed $response): string {
		[$status, $response] = $this->statusAndBody(response: $response);
		if ($status >= 300) {
			throw new IndexUnreachableException(
				message: 'The channel "' . $handOver->channel . '" answered HTTP ' . $status
					. ', so the delivery cannot be called acknowledged: ' . (string)$response
			);
		}

		if (is_string($response) === false || trim($response) === '') {
			// A delivery that answered nothing is not a delivery that was
			// acknowledged. Returning an empty string here would let the caller
			// record it as done.
			throw new IndexUnreachableException(
				message: 'The channel "' . $handOver->channel . '" answered nothing, so the delivery cannot be called acknowledged.'
			);
		}

		return $response;
	}//end acknowledgedAnswer()

	/**
	 * The status and the body the destination gave. The gateway returns its
	 * call log; its object carries both.
	 *
	 * @param mixed $response The gateway's call log.
	 *
	 * @return array{0: int, 1: mixed} The status (0 when unknown) and the body.
	 */
	private function statusAndBody(mixed $response): array {
		if (is_object($response) === false || method_exists($response, 'getObject') === false) {
			return [0, $response];
		}

		$log = $response->getObject();
		return [(int)($log['statusCode'] ?? ($log['response']['statusCode'] ?? 0)), ($log['response']['body'] ?? '')];
	}//end statusAndBody()

	/**
	 * Resolve one of integriq's services, or say the destination is unreachable.
	 *
	 * @param array<int, string> $services The class names to try, in order.
	 *
	 * @return object The service.
	 *
	 * @throws IndexUnreachableException When no gateway is installed.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function gateway(array $services = self::GATEWAY_SERVICES): object {
		foreach ($services as $service) {
			try {
				return $this->container->get($service);
			} catch (\Throwable $e) {
				continue;
			}
		}

		throw new IndexUnreachableException(
			message: 'No gateway is installed, so nothing can be delivered to a national channel from here.'
		);

	}//end gateway()

	/**
	 * The integriq source object set for a channel.
	 *
	 * @param string $channel The channel.
	 * @param string $slug The slug of the source set for it.
	 *
	 * @return object The source.
	 *
	 * @throws IndexUnreachableException When the channel's source does not exist.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function channelSource(string $channel, string $slug): object {
		$source = $this->gateway(services: self::SOURCE_STORES)->findSourceBySlug(slug: $slug);
		if ($source === null) {
			throw new IndexUnreachableException(
				message: 'The integriq source "' . $slug . '" set for the channel "' . $channel . '" does not exist.'
			);
		}

		return $source;
	}//end channelSource()

	/**
	 * POST the payload to the channel's source through the gateway.
	 *
	 * @param ChannelHandOver $handOver The hand-over.
	 *
	 * @return mixed The gateway's call log.
	 *
	 * @throws IndexUnreachableException When the call failed.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function callGateway(ChannelHandOver $handOver): mixed {
		$gateway = $this->gateway();

		try {
			return $gateway->call(
				source: $handOver->source,
				endpoint: $handOver->endpoint,
				method: 'POST',
				config: [
					'body' => json_encode($handOver->payload),
					'headers' => ['Content-Type' => 'application/json'],
				]
			);
		} catch (\Throwable $e) {
			$this->logger->warning('[NationalIndexService] The delivery to "' . $handOver->channel . '" failed: ' . $e->getMessage());
			throw new IndexUnreachableException(
				message: 'The channel "' . $handOver->channel . '" could not be reached: ' . $e->getMessage(),
				code: 0,
				previous: $e
			);
		}
	}//end callGateway()
}//end class
