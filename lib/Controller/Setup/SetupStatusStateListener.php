<?php

/**
 * OpenCatalogi setup-status initial-state listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Controller\Setup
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

namespace OCA\OpenCatalogi\Controller\Setup;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Throwable;

/**
 * Puts the setup status into every SPA page. Without it the app shell
 * (nextcloud-vue useSetupStatus) asks GET /api/setup/status on every page
 * open; it reads `setup_status` instead when the page carries it, and asks as
 * before when the value is null.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */
class SetupStatusStateListener implements IEventListener
{

    /**
     * Constructor.
     *
     * @param IInitialState     $initialState This app's initial state.
     * @param SetupStatusReport $setupStatus  The document GET /api/setup/status answers.
     */
    public function __construct(
        private readonly IInitialState $initialState,
        private readonly SetupStatusReport $setupStatus,
    ) {

    }//end __construct()

    /**
     * Provide the setup status, lazily, for this app's SPA `index` page of a signed-in user.
     *
     * @param Event $event The dispatched event.
     *
     * @return void
     *
     * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
     */
    public function handle(Event $event): void
    {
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
     * The document GET /api/setup/status answers, or null when the report fails,
     * so the shell asks the endpoint (which reports the error) and the page never fails on it.
     *
     * @return array<string, mixed>|null The setup status, or null.
     *
     * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
     */
    public function status(): ?array
    {
        try {
            return $this->setupStatus->payload();
        } catch (Throwable) {
            return null;
        }

    }//end status()
}//end class
