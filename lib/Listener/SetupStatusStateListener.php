<?php

/**
 * OpenCatalogi Setup Status State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Hands the OpenCatalogi SPA page the first-time-setup status the shell reads
 * on every page, so that page's boot burst loses one request.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Controller\Setup\SetupStatusReport;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Provides `setup_status` when the OpenCatalogi SPA page renders for a signed-in user.
 *
 * nextcloud-vue's useSetupStatus takes `setup_status` from the page before it
 * asks `GET /api/setup/status`; carried here, that request leaves every page's
 * boot burst. The value is the endpoint's own answer (SetupStatusReport). When
 * it cannot be built the page carries nothing and the shell asks as before.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */
class SetupStatusStateListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param IInitialState      $initialState The initial state of the page.
	 * @param IUserSession       $userSession  Names the caller.
	 * @param ContainerInterface $container    Builds the status report only when the page is rendered.
	 * @param LoggerInterface    $logger       Notes a report that could not be built.
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Provide the setup status, lazily, on the OpenCatalogi SPA page of a signed-in user only.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
	 */
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== 'index') {
			return;
		}

		$this->initialState->provideLazyInitialState('setup_status', fn (): ?array => $this->status());
	}//end handle()

	/**
	 * The status `GET /api/setup/status` answers, or null with no user or when it cannot be built.
	 *
	 * @return array<string, mixed>|null The status, or null.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
	 */
	public function status(): ?array {
		if ($this->userSession->getUser() === null) {
			return null;
		}

		try {
			return $this->container->get(SetupStatusReport::class)->payload();
		} catch (Throwable $e) {
			$this->logger->debug('Setup status not carried in the page: '.$e->getMessage(), ['exception' => $e]);
			return null;
		}
	}//end status()
}//end class
