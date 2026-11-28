<?php

/**
 * Adds OpenCatalogi's DCAT catalogue fetcher to OpenRegister's source types.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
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
 * @spec openspec/changes/harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCA\OpenRegister\Service\Sync\RegisterSourceFetchersEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers this app's fetchers (DCAT JSON-LD, CKAN, OAI-PMH, WordPress) when OpenRegister asks.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */
class RegisterSourceFetchersListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param DcatJsonLdFetcher    $fetcher   The DCAT catalogue fetcher.
	 * @param CkanApiFetcher       $ckan      The CKAN portal fetcher.
	 * @param OaiPmhFetcher        $oaiPmh    The OAI-PMH repository fetcher.
	 * @param WordpressRestFetcher $wordpress The WordPress site fetcher.
	 */
	public function __construct(
		private readonly DcatJsonLdFetcher $fetcher,
		private readonly CkanApiFetcher $ckan,
		private readonly OaiPmhFetcher $oaiPmh,
		private readonly WordpressRestFetcher $wordpress,
	) {
	}//end __construct()

	/**
	 * Contribute the fetcher, owned by this app.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-1.2
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function handle(Event $event): void {
		if (($event instanceof RegisterSourceFetchersEvent) === false) {
			return;
		}

		foreach ([$this->fetcher, $this->ckan, $this->oaiPmh, $this->wordpress] as $fetcher) {
			$event->registerFetcher(fetcher: $fetcher, appId: 'opencatalogi');
		}
	}//end handle()
}//end class
