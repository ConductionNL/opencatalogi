<?php

/**
 * OpenCatalogi federation broadcast through OpenRegister's webhook delivery.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Broadcast
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Broadcast;

use OCA\OpenCatalogi\Contract\BroadcastStatusInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Queues one broadcast to one peer through OpenRegister's per-target webhook delivery.
 *
 * One shared webhook row, created on first use, carries the retry policy, the
 * timeout and the User-Agent; each broadcast names its peer URL
 * (`WebhookService::dispatchTo()`, openregister change
 * `webhook-delivers-to-a-named-target`). OpenRegister then owns the background
 * job, the delivery log, the retries and the outbound address guard. The row is
 * flagged `payloadAsIs`, so a peer receives the same `{directory, timestamp,
 * source}` body it always read.
 *
 * OpenRegister may be absent or older than that change: {@see self::available()}
 * says so and the caller keeps its own delivery.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
 */
class BroadcastWebhook implements BroadcastStatusInterface {

	/**
	 * The event name every broadcast is logged under in OpenRegister.
	 */
	public const EVENT = 'opencatalogi.federation.broadcast';

	/**
	 * The name of the shared webhook row, as an administrator sees it in OpenRegister.
	 */
	public const NAME = 'OpenCatalogi federation broadcast';

	/**
	 * Attempts before a delivery is left as failed (OpenRegister's retry job runs every five minutes).
	 */
	public const MAX_RETRIES = 3;

	/**
	 * Seconds one delivery may take.
	 */
	public const TIMEOUT = 30;

	/**
	 * The row's own URL. Never called: a per-target webhook sends only to the URL a broadcast names.
	 */
	private const TEMPLATE_URL = 'https://opencatalogi.invalid/federation-broadcast';

	private const WEBHOOK_SERVICE = 'OCA\OpenRegister\Service\WebhookService';

	private const WEBHOOK_MAPPER = 'OCA\OpenRegister\Db\WebhookMapper';

	private const WEBHOOK_EVENT = 'OCA\OpenRegister\Service\WebhookEvent';

	private const WEBHOOK = 'OCA\OpenRegister\Db\Webhook';

	private const WEBHOOK_LOG_MAPPER = 'OCA\OpenRegister\Db\WebhookLogMapper';

	private const LIST_QUERY = 'OCA\OpenRegister\Kernel\Contracts\ListQuery';

	/**
	 * How many delivery log rows the status reads.
	 */
	public const STATUS_ROWS = 200;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container DI container (OpenRegister's webhook service and mapper, lazily).
	 * @param LoggerInterface    $logger    Logger.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether the installed OpenRegister delivers a webhook to a URL each delivery names.
	 *
	 * @return bool False when OpenRegister is absent or older than per-target delivery.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
	 */
	public function available(): bool {
		return $this->offers(class: self::WEBHOOK_SERVICE, method: 'dispatchTo')
			&& $this->offers(class: self::WEBHOOK, method: 'deliversPerTarget')
			&& class_exists(self::WEBHOOK_EVENT) === true;
	}//end available()

	/**
	 * Whether a class is loaded and has a method.
	 *
	 * Read at run time: the installed OpenRegister decides, not the version the
	 * analysers were given.
	 *
	 * @param string $class  The class name.
	 * @param string $method The method name.
	 *
	 * @return bool True when both exist.
	 */
	private function offers(string $class, string $method): bool {
		return class_exists($class) === true && method_exists($class, $method) === true;
	}//end offers()

	/**
	 * Queue one broadcast to one peer.
	 *
	 * @param string               $url       The peer's directory URL.
	 * @param array<string, mixed> $payload   The body the peer receives: `{directory, timestamp, source}`.
	 * @param string               $userAgent The User-Agent the delivery carries.
	 * @param bool                 $allowPrivateTargets Whether the shared row lets OpenRegister reach a
	 *                                                  private address (a dev rig's allowlisted peers only).
	 *
	 * @return bool True when OpenRegister queued the delivery; false when it could not (logged).
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	public function enqueue(string $url, array $payload, string $userAgent, bool $allowPrivateTargets): bool {
		try {
			$webhook = $this->template(userAgent: $userAgent, allowPrivateTargets: $allowPrivateTargets);
			$class   = self::WEBHOOK_EVENT;
			$event   = new $class(name: self::EVENT, payload: $payload);

			return $this->container->get(self::WEBHOOK_SERVICE)->dispatchTo(webhook: $webhook, event: $event, url: $url) === true;
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[BroadcastWebhook] OpenRegister did not queue the broadcast',
				context: ['url' => $url, 'error' => $e->getMessage()]
			);
			return false;
		}
	}//end enqueue()

	/**
	 * The shared webhook row, created on first use and kept on the current User-Agent
	 * and private-target setting.
	 *
	 * Two broadcasts that both find no row may both create one; the loser's
	 * failure (a unique constraint, or any other) is answered by reading again,
	 * so the next broadcast finds the row the winner wrote.
	 *
	 * @param string $userAgent           The User-Agent the row's deliveries carry.
	 * @param bool   $allowPrivateTargets Whether OpenRegister may deliver to a private address.
	 *
	 * @return object The OpenRegister webhook.
	 *
	 * @throws Throwable When no row exists and none can be created.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	public function template(string $userAgent, bool $allowPrivateTargets): object {
		$mapper  = $this->container->get(self::WEBHOOK_MAPPER);
		$row     = ['mapper' => $mapper, 'userAgent' => $userAgent, 'allowPrivateTargets' => $allowPrivateTargets];
		$webhook = $this->find(mapper: $mapper);
		if ($webhook === null) {
			return $this->created(row: $row);
		}

		return $this->refreshed(row: $row, webhook: $webhook);

	}//end template()

	/**
	 * Create the shared row, or take (and refresh) the one a concurrent request created first.
	 *
	 * @param array{mapper: object, userAgent: string, allowPrivateTargets: bool} $row OpenRegister's webhook mapper, the
	 *                                                                                User-Agent the row's deliveries carry and
	 *                                                                                whether OpenRegister may deliver to a private address.
	 *
	 * @return object The OpenRegister webhook.
	 *
	 * @throws Throwable When no row exists and none can be created.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
	 */
	private function created(array $row): object {
		try {
			return $row['mapper']->createFromArray($this->definition(userAgent: $row['userAgent'], allowPrivateTargets: $row['allowPrivateTargets']));
		} catch (Throwable $e) {
			$found = ($this->find(mapper: $row['mapper']) ?? throw $e);

			return $this->refreshed(row: $row, webhook: $found);
		}
	}//end created()

	/**
	 * The row with its User-Agent and private-target setting brought up to date.
	 *
	 * @param array{mapper: object, userAgent: string, allowPrivateTargets: bool} $row     OpenRegister's webhook mapper, the
	 *                                                                                    User-Agent the row's deliveries carry and
	 *                                                                                    whether OpenRegister may deliver to a private address.
	 * @param object                                                              $webhook The shared row.
	 *
	 * @return object The OpenRegister webhook.
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001
	 */
	private function refreshed(array $row, object $webhook): object {
		$changes       = [];
		$configuration = (array)$webhook->getConfigurationArray();
		if (($webhook->getHeadersArray()['User-Agent'] ?? null) !== $row['userAgent']) {
			$changes['headers'] = $this->headers(userAgent: $row['userAgent']);
		}

		if ((bool)($configuration['allowPrivateTargets'] ?? false) !== $row['allowPrivateTargets']) {
			$changes['configuration'] = $this->configuration(allowPrivateTargets: $row['allowPrivateTargets']) + $configuration;
		}

		if ($changes === []) {
			return $webhook;
		}

		return $row['mapper']->updateFromArray((int)$webhook->getId(), $changes);
	}//end refreshed()

	/**
	 * Where each peer's latest broadcast stands, from OpenRegister's delivery log.
	 *
	 * One entry per peer URL, from its newest log row: `delivered`, `retrying`
	 * (failed, a retry is scheduled) or `dead-letter` (failed, no retry left).
	 * Dead letters come first, then the newest. Empty when OpenRegister has no
	 * row or log to read.
	 *
	 * @return list<array{url: string, status: string, attempts: int, nextRetryAt: ?string, lastError: ?string, statusCode: ?int, at: ?string}>
	 *
	 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
	 */
	public function status(): array {
		try {
			$logs = $this->deliveryLogs();
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[BroadcastWebhook] The broadcast delivery log could not be read',
				context: ['error' => $e->getMessage()]
			);
			return [];
		}

		return (new BroadcastStatus())->latestPerPeer(logs: $logs);
	}//end status()

	/**
	 * The newest delivery log rows of the shared webhook.
	 *
	 * @return array<int, mixed> The rows; empty when there is no shared webhook.
	 */
	private function deliveryLogs(): array {
		$webhook = $this->find(mapper: $this->container->get(self::WEBHOOK_MAPPER));
		if ($webhook === null) {
			return [];
		}

		$class = self::LIST_QUERY;
		return (array)$this->container->get(self::WEBHOOK_LOG_MAPPER)->findByWebhook(
			(int)$webhook->getId(),
			new $class(limit: self::STATUS_ROWS)
		);
	}//end deliveryLogs()

	/**
	 * The shared row, when it exists: enabled, per target, and subscribed to the broadcast event by name.
	 *
	 * @param object $mapper OpenRegister's webhook mapper.
	 *
	 * @return object|null The row, or null.
	 */
	private function find(object $mapper): ?object {
		foreach ((array)$mapper->findForEvent(self::EVENT) as $webhook) {
			if ($webhook->deliversPerTarget() === true
				&& in_array(self::EVENT, (array)$webhook->getEventsArray(), true) === true
			) {
				return $webhook;
			}
		}

		return null;
	}//end find()

	/**
	 * The shared row as it is created.
	 *
	 * @param string $userAgent           The User-Agent the row's deliveries carry.
	 * @param bool   $allowPrivateTargets Whether OpenRegister may deliver to a private address.
	 *
	 * @return array<string, mixed> The webhook fields.
	 */
	private function definition(string $userAgent, bool $allowPrivateTargets): array {
		return [
			'name'          => self::NAME,
			'url'           => self::TEMPLATE_URL,
			'method'        => 'POST',
			'events'        => [self::EVENT],
			'headers'       => $this->headers(userAgent: $userAgent),
			'enabled'       => true,
			'retryPolicy'   => 'exponential',
			'maxRetries'    => self::MAX_RETRIES,
			'timeout'       => self::TIMEOUT,
			'configuration' => $this->configuration(allowPrivateTargets: $allowPrivateTargets),
		];
	}//end definition()

	/**
	 * The row's configuration: per target, the body as is, and private targets only when asked.
	 *
	 * @param bool $allowPrivateTargets Whether OpenRegister may deliver to a private address.
	 *
	 * @return array<string, bool> The configuration.
	 */
	private function configuration(bool $allowPrivateTargets): array {
		return ['perTargetDelivery' => true, 'payloadAsIs' => true, 'allowPrivateTargets' => $allowPrivateTargets];
	}//end configuration()

	/**
	 * The headers every broadcast carries.
	 *
	 * @param string $userAgent The User-Agent.
	 *
	 * @return array<string, string> The headers.
	 */
	private function headers(string $userAgent): array {
		return ['User-Agent' => $userAgent, 'Content-Type' => 'application/json'];
	}//end headers()
}//end class
