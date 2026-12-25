<?php

/**
 * OpenCatalogi National Index Service.
 *
 * Composes the official notice for the national publication platform and for
 * the local channel, and hands it to integriq's gateway for delivery. It also
 * registers published records with the national Woo index through the same
 * gateway, and records each destination's answer.
 *
 * It implements no transport. No national endpoint is called from this app:
 * the ask is composed here and delivered there, which is the same split every
 * other outbound integration in this app uses.
 *
 * An index we cannot reach is reported as unreachable. It is never reported as
 * an index that answered nothing, because an operator reading "nothing found"
 * concludes the registration is not needed, and an operator reading
 * "unreachable" goes and looks at the connection.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DateTimeInterface;
use OCA\OpenCatalogi\Contract\NationalIndexServiceInterface;
use OCA\OpenCatalogi\Service\DryRunRecorder;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Composes official notices and hands them to the gateway.
 *
 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
 */
class NationalIndexService implements NationalIndexServiceInterface {

	/**
	 * The national publication platform, as a channel name.
	 *
	 * @var string
	 */
	public const CHANNEL_NATIONAL = 'national-publication-platform';

	/**
	 * The local channel of the organisation itself.
	 *
	 * @var string
	 */
	public const CHANNEL_LOCAL = 'local-channel';

	/**
	 * The national Woo index.
	 *
	 * @var string
	 */
	public const CHANNEL_WOO_INDEX = 'national-woo-index';

	/**
	 * PLOOI, the delivery API of open.overheid.nl.
	 *
	 * @var string
	 */
	public const CHANNEL_PLOOI = 'plooi';

	/**
	 * The app config key holding the channel-to-source map.
	 *
	 * A JSON object from channel name to the slug of an integriq source, for
	 * example `{"national-woo-index": "woo-index"}`. A slug, not a uuid, because
	 * integriq's gateway transport addresses its sources by slug.
	 *
	 * @var string
	 */
	public const CHANNEL_SOURCES_KEY = 'channel_sources';

	/**
	 * The channels a source can be set for.
	 *
	 * @var array<int, string>
	 */
	public const CONFIGURABLE_CHANNELS = [
		self::CHANNEL_WOO_INDEX,
		self::CHANNEL_NATIONAL,
		self::CHANNEL_PLOOI,
	];

	/**
	 * The integriq gateway that publishes official notices.
	 *
	 * @var string
	 */
	private const PUBLICATION_GATEWAY = 'publicatie';

	/**
	 * The gateway delivery event classes this app will accept, in order.
	 *
	 * @var array<int, string>
	 */
	private const DELIVERY_EVENTS = [
		'OCA\Integriq\Event\GatewayDeliveryRequestedEvent',
		'OCA\OpenConnector\Event\GatewayDeliveryRequestedEvent',
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container for resolving the gateway.
	 * @param IAppConfig $config App configuration, for the channel sources.
	 * @param IEventDispatcher $dispatcher Dispatcher for the gateway delivery request.
	 * @param LoggerInterface $logger Logger.
	 * @param DryRunRecorder|null $dryRuns Holds every hand-over as a dry run in staging (REQ-STG-002).
	 * @param PipelineIncidents|null $incidents Tells the incident group about a failure (REQ-WNO-004).
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppConfig $config,
		private readonly IEventDispatcher $dispatcher,
		private readonly LoggerInterface $logger,
		// Holds every hand-over in staging (instance-staging-mode REQ-STG-002).
		// Nullable and last, so every existing construction site keeps working.
		private readonly ?DryRunRecorder $dryRuns = null,
		// Tells the incident group about a failed hand-over (REQ-WNO-004). Nullable and last.
		private readonly ?PipelineIncidents $incidents = null,
	) {

	}//end __construct()

	/**
	 * Compose the official notice for one channel.
	 *
	 * The composition is this app's and is testable without any gateway at
	 * all, which is why it is a method of its own rather than a step inside
	 * the delivery.
	 *
	 * @param array<string, mixed> $decision The decision being made known.
	 * @param string $channel The channel the notice is for.
	 * @param DateTimeInterface|null $now The moment; defaults to now.
	 *
	 * @return array<string, mixed> The notice.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function composeNotice(array $decision, string $channel, ?DateTimeInterface $now = null): array {
		return [
			'channel' => $channel,
			'subject' => trim((string)($decision['title'] ?? 'Bekendmaking')),
			'body' => trim((string)($decision['publicationText'] ?? ($decision['description'] ?? ''))),
			'reference' => (string)($decision['id'] ?? ''),
			'publicationDate' => (string)($decision['publicationDate'] ?? ''),
			'responseDate' => (string)($decision['responseDate'] ?? ''),
			'organisation' => (string)($decision['organisation'] ?? ''),
			'url' => (string)($decision['url'] ?? ''),
			'publicationType' => (string)($decision['publicationType'] ?? ''),
			'effectiveDate' => self::effectiveDate(decision: $decision),
			'composedAt' => $this->stamp(now: $now),
		];

	}//end composeNotice()

	/**
	 * The day a decision takes effect: the editor's, else the stored validFrom (REQ-DWP-001), else the publication date.
	 *
	 * @param array<string, mixed> $decision The decision.
	 *
	 * @return string The first non-empty date, or ''.
	 */
	private static function effectiveDate(array $decision): string {
		$given = array_filter([$decision['effectiveDate'] ?? null, $decision['validFrom'] ?? null, $decision['publicationDate'] ?? null], 'is_string');
		return (string)(array_values(array_filter(array_map('trim', $given)))[0] ?? '');
	}//end effectiveDate()

	/**
	 * Compose the notice for both channels at once.
	 *
	 * @param array<string, mixed> $decision The decision.
	 * @param DateTimeInterface|null $now The moment.
	 *
	 * @return array<int, array<string, mixed>> The two notices.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function composeNotices(array $decision, ?DateTimeInterface $now = null): array {
		return [
			$this->composeNotice(decision: $decision, channel: self::CHANNEL_NATIONAL, now: $now),
			$this->composeNotice(decision: $decision, channel: self::CHANNEL_LOCAL, now: $now),
		];

	}//end composeNotices()

	/**
	 * Hand a notice to the gateway and record what the destination answered.
	 *
	 * @param array<string, mixed> $notice The composed notice.
	 * @param DateTimeInterface|null $now The moment.
	 *
	 * A notice for the national publication platform goes through integriq's
	 * `publicatie` gateway by reference; every other channel is called through
	 * its configured source.
	 *
	 * @return array{channel: string, deliveredAt: ?string, answer: string, delivery?: array<string, mixed>, dryRun?: true, reason?: string}
	 *
	 * @throws IndexUnreachableException When the delivery could not be made.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-official-notices-travel-by-reference-through-the-publication-gateway-req-wnd-002
	 */
	public function deliver(array $notice, ?DateTimeInterface $now = null): array {
		$channel = (string)($notice['channel'] ?? '');
		// In staging nothing leaves: the notice is kept as a dry run and nothing claims it was delivered.
		$held = $this->dryRuns?->hold(channel: 'national-index', payload: $notice);
		if ($held !== null) {
			return ['channel' => $channel, 'deliveredAt' => null] + self::dryRunAnswer(held: $held);
		}

		[$answer, $delivery] = $this->handOverNotice(channel: $channel, notice: $notice);

		return $this->deliveredResult(handOver: ['channel' => $channel, 'answer' => $answer, 'delivery' => $delivery], now: $now);
	}//end deliver()

	/**
	 * What a delivered notice answers with.
	 *
	 * @param array                  $handOver The channel (`channel`), what the index answered (`answer`)
	 *                                         and the delivery record, if any (`delivery`).
	 * @param DateTimeInterface|null $now      The clock, for tests.
	 *
	 * @return array The delivery result.
	 */
	private function deliveredResult(array $handOver, ?DateTimeInterface $now): array {
		$result = [
			'channel' => $handOver['channel'],
			'deliveredAt' => $this->stamp(now: $now),
			'answer' => $handOver['answer'],
		];
		if ($handOver['delivery'] !== null) {
			$result['delivery'] = $handOver['delivery'];
		}

		return $result;
	}//end deliveredResult()

	/**
	 * Hand a notice over on its channel: the national one through the publication gateway, any other as a notice.
	 *
	 * A failed hand-over raises an incident and is thrown on, so nothing claims it was delivered.
	 *
	 * @param string $channel The channel.
	 * @param array<string, mixed> $notice The notice.
	 *
	 * @return array{0: string, 1: array<string, mixed>|null} The channel's answer and the gateway delivery, if any.
	 *
	 * @throws IndexUnreachableException When the channel cannot be reached.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function handOverNotice(string $channel, array $notice): array {
		try {
			if ($channel === self::CHANNEL_NATIONAL) {
				$delivery = $this->deliverThroughPublicationGateway(notice: $notice);
				return [(string)json_encode($delivery), $delivery];
			}

			return [$this->handOver(channel: $channel, endpoint: 'notices', payload: $notice), null];
		} catch (IndexUnreachableException $e) {
			$message = 'The hand-over to ' . $channel . ' failed: ' . $e->getMessage();
			$this->incidents?->raise(kind: 'national-delivery', subject: $channel, message: $message);
			throw $e;
		}

	}//end handOverNotice()

	/**
	 * Read the channel-to-source map from the app configuration.
	 *
	 * @return array<string, string> Channel name to integriq source slug; unreadable or empty entries are left out.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-hand-over-to-a-national-channel-calls-the-gateway-with-a-real-source-req-wnd-001
	 */
	public function channelSources(): array {
		$decoded = json_decode($this->config->getValueString('opencatalogi', self::CHANNEL_SOURCES_KEY, '{}'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		$sources = [];
		foreach ($decoded as $channel => $slug) {
			if (is_string($channel) === true && is_string($slug) === true && trim($slug) !== '') {
				$sources[$channel] = trim($slug);
			}
		}

		return $sources;
	}//end channelSources()

	/**
	 * The source slug set for one channel, or a failure that names the setting.
	 *
	 * @param string $channel The channel.
	 *
	 * @return string The source slug.
	 *
	 * @throws IndexUnreachableException When no source is set for the channel.
	 */
	private function sourceSlugFor(string $channel): string {
		$slug = ($this->channelSources()[$channel] ?? '');
		if ($slug === '') {
			throw new IndexUnreachableException(
				message: 'No integriq source is set for the channel "' . $channel . '". Set one in the Woo settings (' . self::CHANNEL_SOURCES_KEY . ').'
			);
		}

		return $slug;
	}//end sourceSlugFor()

	/**
	 * The gateway delivery event class to instantiate, or null when integriq does not ship it.
	 *
	 * Named by string so this app stays installable without integriq (ADR-041).
	 *
	 * @param array<int, string> $candidates Fully qualified class names, in order.
	 *
	 * @return string|null The class name, or null when none exists.
	 */
	private function resolveDeliveryEvent(array $candidates): ?string {
		foreach ($candidates as $candidate) {
			$qualified = '\\' . $candidate;
			if (class_exists($qualified) === true) {
				return $qualified;
			}
		}

		return null;
	}//end resolveDeliveryEvent()

	/**
	 * Send an official notice through integriq's `publicatie` gateway.
	 *
	 * The notice travels as a document reference and a publication
	 * instruction, never as the document itself, because that is what the
	 * gateway accepts.
	 *
	 * @param array<string, mixed> $notice The composed notice.
	 *
	 * @return array<string, mixed> The delivery integriq returned.
	 *
	 * @throws IndexUnreachableException When integriq is absent, took nothing, refused, or did not deliver.
	 */
	private function deliverThroughPublicationGateway(array $notice): array {
		$slug = $this->sourceSlugFor(channel: self::CHANNEL_NATIONAL);

		$eventClass = $this->resolveDeliveryEvent(candidates: self::DELIVERY_EVENTS);
		if ($eventClass === null) {
			throw new IndexUnreachableException(message: 'integriq is not installed, so the channel "' . self::CHANNEL_NATIONAL . '" cannot be reached.');
		}

		/*
		 * @var Event&object $event
		 */
		$event = new $eventClass(
			gatewayId: self::PUBLICATION_GATEWAY,
			request: $this->publicationRequest(notice: $notice),
			sourceApp: 'opencatalogi',
			config: ['source' => $slug]
		);
		$this->dispatcher->dispatchTyped($event);

		return $this->channelGateway()->acknowledgedDelivery(event: $event);
	}//end deliverThroughPublicationGateway()

	/**
	 * The `publicatie` gateway request: the notice by reference, and the
	 * publication instruction.
	 *
	 * @param array<string, mixed> $notice The composed notice.
	 *
	 * @return array{reference: array{app: string, id: string, url: string}, instruction: array{publicationType: string, effectiveDate: string}}
	 */
	private function publicationRequest(array $notice): array {
		return [
			'reference' => [
				'app' => 'opencatalogi',
				'id' => (string)($notice['reference'] ?? ''),
				'url' => (string)($notice['url'] ?? ''),
			],
			'instruction' => [
				'publicationType' => (string)($notice['publicationType'] ?? ''),
				'effectiveDate' => (string)($notice['effectiveDate'] ?? ''),
			],
		];
	}//end publicationRequest()

	/**
	 * Register this instance with the national Woo index.
	 *
	 * The request names the organisation, the root robots.txt and every sitemap
	 * index (WooRegistrationService::compose()); the index harvests from there.
	 *
	 * @param array<string, mixed> $request The composed registration request.
	 * @param DateTimeInterface|null $now The moment.
	 *
	 * @return array{channel: string, registeredAt: ?string, answer: string, dryRun?: true, reason?: string}
	 *
	 * @throws IndexUnreachableException When the index could not be asked.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-official-notices-reach-the-national-platform-and-the-local-channel-req-pin-107
	 */
	public function registerWithWooIndex(array $request, ?DateTimeInterface $now = null): array {
		$held = $this->dryRuns?->hold(channel: 'woo-registration', payload: $request);
		if ($held !== null) {
			return ['channel' => self::CHANNEL_WOO_INDEX, 'registeredAt' => null] + self::dryRunAnswer(held: $held);
		}

		$answer = $this->handOver(channel: self::CHANNEL_WOO_INDEX, endpoint: 'registrations', payload: $request);

		return ['channel' => self::CHANNEL_WOO_INDEX, 'registeredAt' => $this->stamp(now: $now), 'answer' => $answer];

	}//end registerWithWooIndex()

	/**
	 * Deliver one publication to PLOOI, the delivery API of open.overheid.nl.
	 *
	 * @param array<string, mixed> $document The DiWoo metadata and document links.
	 *
	 * @return array{answer: string, identifier: string|null} The platform's answer and the identifier it gave.
	 *
	 * @throws IndexUnreachableException When PLOOI has no source, could not be reached, or refused.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-publication-that-turns-public-is-delivered-to-plooi-when-the-catalogue-asks-for-it-req-wnd-003
	 * @SuppressWarnings(PHPMD.StaticAccess) PipelineIncidents::plooiFailure() is a pure message helper.
	 */
	public function deliverToPlooi(array $document): array {
		$held = $this->dryRuns?->hold(channel: 'plooi', payload: $document);
		if ($held !== null) {
			return ['identifier' => null] + self::dryRunAnswer(held: $held);
		}

		try {
			$answer = $this->handOver(channel: self::CHANNEL_PLOOI, endpoint: '', payload: $document);
		} catch (IndexUnreachableException $e) {
			$title = (string)($document['title'] ?? '');
			$message = PipelineIncidents::plooiFailure(title: $title, reason: $e->getMessage());
			$this->incidents?->raise(kind: PipelineIncidents::KIND_PLOOI, subject: (string)($document['identifier'] ?? ''), message: $message);
			throw $e;
		}

		return ['answer' => $answer, 'identifier' => $this->channelGateway()->identifierOf(answer: $answer)];
	}//end deliverToPlooi()

	/**
	 * Withdraw a publication from one channel.
	 *
	 * @param string $channel The channel.
	 * @param string $publicationId The publication.
	 * @param string $reason Why it is coming down.
	 * @param DateTimeInterface|null $now The moment.
	 *
	 * @return array{channel: string, acknowledgedAt: ?string, answer: string, dryRun?: true, reason?: string}
	 *
	 * @throws IndexUnreachableException When the channel could not be reached.
	 *
	 * @spec openspec/specs/publication-inspection-and-the-national-indexes/spec.md#requirement-something-published-in-error-is-depublished-with-one-action-req-pin-106
	 */
	public function withdraw(string $channel, string $publicationId, string $reason, ?DateTimeInterface $now = null): array {
		$held = $this->dryRuns?->hold(channel: 'national-index', payload: ['channel' => $channel, 'reference' => $publicationId, 'reason' => $reason]);
		if ($held !== null) {
			return ['channel' => $channel, 'acknowledgedAt' => null] + self::dryRunAnswer(held: $held);
		}

		$answer = $this->handOver(channel: $channel, endpoint: 'withdrawals', payload: ['reference' => $publicationId, 'reason' => $reason]);

		return ['channel' => $channel, 'acknowledgedAt' => $this->stamp(now: $now), 'answer' => $answer];

	}//end withdraw()

	/**
	 * Hand one payload to the gateway and read the answer.
	 *
	 * The channel is resolved to the integriq source set for it in
	 * `channel_sources`, and that source OBJECT is what the gateway is called
	 * with: integriq's CallService::call() takes an ObjectEntity, and passing
	 * the channel name made every hand-over fail with a TypeError.
	 *
	 * @param string $channel The channel.
	 * @param string $endpoint The endpoint at the destination.
	 * @param array<string, mixed> $payload What is being sent.
	 *
	 * @return string The destination's answer, as it came back.
	 *
	 * @throws IndexUnreachableException When the call failed or answered nothing readable.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-hand-over-to-a-national-channel-calls-the-gateway-with-a-real-source-req-wnd-001
	 */
	private function handOver(string $channel, string $endpoint, array $payload): string {
		$handOver = new ChannelHandOver();
		$handOver->channel = $channel;
		$handOver->endpoint = $endpoint;
		$handOver->payload = $payload;
		$handOver->source = $this->channelGateway()->channelSource(channel: $channel, slug: $this->sourceSlugFor(channel: $channel));

		return $this->channelGateway()->acknowledgedAnswer(handOver: $handOver, response: $this->channelGateway()->callGateway(handOver: $handOver));
	}//end handOver()

	/**
	 * The answer a held hand-over gives: marked as a dry run, with why, and no destination answer.
	 *
	 * @param array<string, mixed> $held What DryRunRecorder::hold() answered.
	 *
	 * @return array{answer: string, dryRun: true, reason: string}
	 *
	 * @spec openspec/changes/archive/2026-11-25-instance-staging-mode/specs/admin-settings/spec.md#requirement-nothing-leaves-the-instance-in-staging-req-stg-002
	 */
	private static function dryRunAnswer(array $held): array {
		return ['answer' => '', 'dryRun' => true, 'reason' => (string)($held['reason'] ?? '')];
	}//end dryRunAnswer()

	/**
	 * A moment as ATOM: the one given, or now in UTC.
	 *
	 * @param DateTimeInterface|null $now The moment, now when omitted.
	 *
	 * @return string The moment.
	 */
	private function stamp(?DateTimeInterface $now): string {
		if ($now === null) {
			return gmdate(DATE_ATOM);
		}

		return $now->format(DATE_ATOM);
	}//end stamp()

	/**
	 * The gateway the national channels are reached through.
	 *
	 * @return ChannelGateway The gateway.
	 */
	private function channelGateway(): ChannelGateway {
		return new ChannelGateway(container: $this->container, logger: $this->logger);
	}//end channelGateway()
}//end class
