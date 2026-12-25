<?php

/**
 * OpenCatalogi connection reporter.
 *
 * Tells integriq's connection registry what only OpenCatalogi can see about
 * its outside connections: what the last directory sync, broadcast and
 * Woo-index readiness check met, and which connection a settings save
 * touched. Integriq owns the rows the Integrations page lists and works out
 * each status itself (hydra change connection-registry, design D4).
 * OpenCatalogi reports, and asks for a fresh resolve after a save.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Connection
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
 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Connection;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Contract\ConnectionReporterInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends connection reports and refresh requests to integriq.
 *
 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
 */
class ConnectionReporter implements ConnectionReporterInterface {

	/**
	 * The app id integriq keys the rows by.
	 *
	 * @var string
	 */
	public const APP_ID = AppIdentity::APP_ID;

	/**
	 * Integriq's report event (ADR-041). Named by string so OpenCatalogi stays
	 * installable without integriq: the class only exists when integriq does.
	 *
	 * @var string
	 */
	public const STATUS_EVENT = 'OCA\Integriq\Event\ConnectionStatusReportedEvent';

	/**
	 * Integriq's refresh event. Named by string for the same reason.
	 *
	 * @var string
	 */
	public const REFRESH_EVENT = 'OCA\Integriq\Event\ConnectionRefreshRequestedEvent';

	/**
	 * The federation directory sync connection key.
	 *
	 * @var string
	 */
	public const KEY_DIRECTORY = 'directory';

	/**
	 * The directory broadcast connection key.
	 *
	 * @var string
	 */
	public const KEY_BROADCAST = 'broadcast';

	/**
	 * The Woo-index harvester connection key.
	 *
	 * @var string
	 */
	public const KEY_WOO_INDEX = 'woo-index';

	/**
	 * The keys `lib/Settings/connections.json` declares, in declared order.
	 *
	 * A unit test keeps the two equal.
	 *
	 * @var array<int, string>
	 */
	public const KEYS = [self::KEY_DIRECTORY, self::KEY_BROADCAST, self::KEY_WOO_INDEX];

	/**
	 * App-config keys per connection whose save asks integriq to resolve again.
	 *
	 * @var array<string, array<int, string>>
	 */
	public const REFRESH_KEYS = [
		self::KEY_DIRECTORY => ['default_directory_url'],
		self::KEY_WOO_INDEX => [
			'woo_index_registration_status',
			'woo_index_registration_url',
			'woo_index_registration_at',
		],
	];

	/**
	 * The connections whose reports are throttled.
	 *
	 * A broadcast runs every four hours from cron, and again for every new
	 * directory a sync finds, so one sync can send many. A sync and a
	 * readiness check are bounded by their own interval or by an admin's
	 * button, so they report every time.
	 *
	 * @var array<int, string>
	 */
	public const THROTTLED_KEYS = [self::KEY_BROADCAST];

	/**
	 * Prefix of the app-config key that remembers the last report per connection.
	 *
	 * @var string
	 */
	public const MEMORY_KEY_PREFIX = 'connection_report_';

	/**
	 * Seconds after which the same status is reported again.
	 *
	 * @var int
	 */
	public const REPEAT_SECONDS = 3600;

	/**
	 * Seconds that must pass before a different status is reported.
	 *
	 * @var int
	 */
	public const CHANGE_SECONDS = 300;

	/**
	 * The pure outcome mapper.
	 *
	 * @var ConnectionObservations
	 */
	private readonly ConnectionObservations $observations;

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $eventDispatcher Sends the integriq events (ADR-041).
	 * @param IAppConfig $appConfig Keeps the report memory of throttled connections.
	 * @param ITimeFactory $timeFactory Tells the time for the report memory.
	 * @param LoggerInterface $logger Records what could not be sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IAppConfig $appConfig,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
		$this->observations = new ConnectionObservations();
	}//end __construct()

	/**
	 * Report what a directory sync met.
	 *
	 * @param array<string, mixed> $results The result of DirectoryService::doCronSync().
	 *
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function reportDirectorySync(array $results): bool {
		return $this->reportObserved(
			key: self::KEY_DIRECTORY,
			observe: fn (): array => $this->observations->directorySync(results: $results)
		);
	}//end reportDirectorySync()

	/**
	 * Report what a broadcast met. Throttled.
	 *
	 * @param array<string, bool> $results Target URL to whether it accepted the broadcast.
	 *
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function reportBroadcast(array $results): bool {
		return $this->reportObserved(
			key: self::KEY_BROADCAST,
			observe: fn (): array => $this->observations->broadcast(results: $results)
		);
	}//end reportBroadcast()

	/**
	 * Report a broadcast refused because this instance advertises a local address. Throttled.
	 *
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function reportBroadcastFromLocalAddress(): bool {
		return $this->reportObserved(
			key: self::KEY_BROADCAST,
			observe: fn (): array => $this->observations->broadcastFromLocalAddress()
		);
	}//end reportBroadcastFromLocalAddress()

	/**
	 * Report what a Woo-index readiness check met.
	 *
	 * @param array<string, mixed> $report The report WooReadinessService::runCheck() returns.
	 *
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function reportWooReadiness(array $report): bool {
		return $this->reportObserved(
			key: self::KEY_WOO_INDEX,
			observe: fn (): array => $this->observations->wooReadiness(report: $report)
		);
	}//end reportWooReadiness()

	/**
	 * Report a readiness check refused because no catalog has Woo sitemaps switched on.
	 *
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function reportWooNotConfigured(): bool {
		return $this->reportObserved(
			key: self::KEY_WOO_INDEX,
			observe: fn (): array => $this->observations->wooNotConfigured()
		);
	}//end reportWooNotConfigured()

	/**
	 * Report a readiness check that stopped with an exception.
	 *
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	public function reportWooCheckStopped(): bool {
		return $this->reportObserved(
			key: self::KEY_WOO_INDEX,
			observe: fn (): array => $this->observations->wooCheckStopped()
		);
	}//end reportWooCheckStopped()

	/**
	 * Ask integriq to resolve every connection whose config keys a save wrote.
	 *
	 * Only a throttled connection keeps a report memory, and none of the
	 * connections a save refreshes is throttled today, so a refresh leaves
	 * the broadcast memory alone and their next outcome reports at once
	 * anyway. Should a refreshed connection become throttled, its memory is
	 * cleared here so its next outcome does not wait out the hour. Integriq
	 * decides the status (design D6). Never throws.
	 *
	 * @param array<int, string> $savedKeys The app-config keys the save wrote.
	 *
	 * @return array<int, string> The connection keys a refresh was sent for.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-002-a-save-asks-integriq-to-look-again
	 */
	public function refreshFromSave(array $savedKeys): array {
		$eventClass = $this->resolveEventClass(eventClass: self::REFRESH_EVENT);
		if ($eventClass === null) {
			return [];
		}

		$refreshed = [];
		$save = ['savedKeys' => $savedKeys, 'eventClass' => $eventClass];
		foreach (self::REFRESH_KEYS as $key => $configKeys) {
			if ($this->refreshWhenSaved(connection: ['key' => $key, 'configKeys' => $configKeys], save: $save) === true) {
				$refreshed[] = $key;
			}
		}

		return $refreshed;
	}//end refreshFromSave()

	/**
	 * Refresh one connection when one of its config keys was saved.
	 *
	 * @param array $connection The connection key (`key`) and the config keys it depends on (`configKeys`).
	 * @param array $save       The config keys that were saved (`savedKeys`) and the refresh event class (`eventClass`).
	 *
	 * @return bool True when it was refreshed.
	 */
	private function refreshWhenSaved(array $connection, array $save): bool {
		if (array_intersect($connection['configKeys'], $save['savedKeys']) === []) {
			return false;
		}

		return $this->refresh(key: $connection['key'], eventClass: $save['eventClass']) === true;
	}//end refreshWhenSaved()

	/**
	 * Clear one connection's report memory, when it keeps one, and ask integriq to resolve it again.
	 *
	 * @param string $key The connection key.
	 * @param string $eventClass The refresh event class.
	 *
	 * @return bool True when the refresh was sent.
	 *
	 * @spec openspec/specs/app-connections/spec.md#requirement-req-oc-conn-002-a-save-asks-integriq-to-look-again
	 */
	private function refresh(string $key, string $eventClass): bool {
		$this->forget(key: $key);

		return $this->send(
			key: $key,
			build: static fn (): object => new $eventClass(
				app: self::APP_ID,
				key: $key,
			)
		);
	}//end refresh()

	/**
	 * The event class to instantiate, or null when integriq does not ship it.
	 *
	 * @param string $eventClass The fully qualified class name, without a leading backslash.
	 *
	 * @return string|null The class name to instantiate, or null when absent.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-oc-conn-003-opencatalogi-reports-what-a-sync-a-broadcast-and-a-readiness-check-met
	 */
	protected function resolveEventClass(string $eventClass): ?string {
		$qualified = '\\' . $eventClass;
		if (class_exists($qualified) === false) {
			return null;
		}

		return $qualified;
	}//end resolveEventClass()

	/**
	 * Observe, throttle when the key asks for it, and send one status report. Never throws.
	 *
	 * Without integriq the class check fails first, so nothing is read,
	 * stored, sent or logged.
	 *
	 * @param string $key One of {@see self::KEYS}.
	 * @param callable(): array{0: string, 1: string} $observe Works out the status and message.
	 *
	 * @return bool True when a report was sent.
	 */
	private function reportObserved(string $key, callable $observe): bool {
		$eventClass = $this->resolveEventClass(eventClass: self::STATUS_EVENT);
		if ($eventClass === null) {
			return false;
		}

		try {
			[$status, $message] = $observe();

			$build = static fn (): object => new $eventClass(app: self::APP_ID, key: $key, status: $status, message: $message);
			return $this->sendStatus(report: new StatusReport(key: $key, status: $status), build: $build);
		} catch (Throwable $e) {
			return $this->reportFailed(key: $key, exception: $e);
		}
	}//end reportObserved()

	/**
	 * Send one status report unless the throttle holds it back, and remember a
	 * sent report of a throttled key with the moment read before the send.
	 *
	 * @param StatusReport $report The key and the status.
	 * @param callable(): object $build Builds the status event.
	 *
	 * @return bool True when a report was sent.
	 */
	private function sendStatus(StatusReport $report, callable $build): bool {
		$throttled = in_array($report->key, self::THROTTLED_KEYS, true);
		$now = $this->timeFactory->getTime();
		if ($throttled === true && $this->isDue(report: $report, now: $now) === false) {
			return false;
		}

		$sent = $this->send(key: $report->key, build: $build);
		if ($sent === true && $throttled === true) {
			$this->appConfig->setValueString(self::APP_ID, self::MEMORY_KEY_PREFIX . $report->key, $report->status . '|' . $now);
		}

		return $sent;
	}//end sendStatus()

	/**
	 * Log a report whose outcome could not be worked out or sent. Never throws.
	 *
	 * @param string $key The connection key.
	 * @param Throwable $exception What went wrong.
	 *
	 * @return bool Always false: no report was sent.
	 */
	private function reportFailed(string $key, Throwable $exception): bool {
		$this->logger->warning(
			'OpenCatalogi: could not report a connection to integriq',
			['key' => $key, 'exception' => $exception->getMessage()]
		);
		return false;
	}//end reportFailed()

	/**
	 * Whether the report memory allows a report with this status now.
	 *
	 * A different status waits five minutes after the last report, so peers
	 * that disagree cannot report on every broadcast. The same status reports
	 * again after an hour.
	 *
	 * @param StatusReport $report The connection key and the status the outcome says.
	 * @param int          $now    The current Unix time.
	 *
	 * @return bool
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function isDue(StatusReport $report, int $now): bool {
		$memory = $this->appConfig->getValueString(self::APP_ID, self::MEMORY_KEY_PREFIX . $report->key, '');
		$parts = explode('|', $memory, 2);
		if (count($parts) !== 2 || ctype_digit($parts[1]) === false) {
			return true;
		}

		$elapsed = ($now - (int)$parts[1]);
		if ($parts[0] === $report->status) {
			return $elapsed >= self::REPEAT_SECONDS;
		}

		return $elapsed >= self::CHANGE_SECONDS;
	}//end isDue()

	/**
	 * Clear the report memory of one connection.
	 *
	 * Only a throttled connection keeps one; for any other key this does
	 * nothing, so no app-config write follows a refresh.
	 *
	 * @param string $key The connection key.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-connections/spec.md#requirement-req-oc-conn-002-a-save-asks-integriq-to-look-again
	 */
	private function forget(string $key): void {
		if (in_array($key, self::THROTTLED_KEYS, true) === false) {
			return;
		}

		try {
			$this->appConfig->deleteKey(self::APP_ID, self::MEMORY_KEY_PREFIX . $key);
		} catch (Throwable $e) {
			$this->logger->warning(
				'OpenCatalogi: could not clear a connection report memory',
				['key' => $key, 'exception' => $e->getMessage()]
			);
		}
	}//end forget()

	/**
	 * Build and dispatch one event, swallowing anything a listener throws.
	 *
	 * @param string $key The connection the event is about, for the log.
	 * @param callable(): object $build Builds the event.
	 *
	 * @return bool True when the event was dispatched without an exception.
	 */
	private function send(string $key, callable $build): bool {
		try {
			return $this->dispatch(event: $build());
		} catch (Throwable $e) {
			$this->logger->warning(
				'OpenCatalogi: could not send a connection event to integriq',
				['key' => $key, 'exception' => $e->getMessage()]
			);
			return false;
		}
	}//end send()

	/**
	 * Dispatch what a builder returned when it is an event.
	 *
	 * @param mixed $event What the builder returned.
	 *
	 * @return bool True when an event was dispatched.
	 */
	private function dispatch(mixed $event): bool {
		if (($event instanceof Event) === false) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped($event);
		return true;
	}//end dispatch()
}//end class
