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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use OCA\OpenRegister\Service\Sync\RegisterSourceFetchersEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;

/**
 * Registers this app's fetchers, one per protocol, when OpenRegister asks.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-a-dcat-json-ld-fetcher-req-hfi-001
 * @spec openspec/changes/harvest-protocol-plugins/specs/harvest-feed-intake/spec.md#requirement-opencatalogi-registers-one-fetcher-per-protocol-req-hpp-001
 */
class RegisterSourceFetchersListener implements IEventListener {

	/**
	 * The fetchers this app contributes, in the order forms list them.
	 *
	 * @var array<int, class-string<PagedBatchFetcher>>
	 */
	public const FETCHERS = [
		DcatJsonLdFetcher::class,
		DcatRdfFetcher::class,
		CkanApiFetcher::class,
		OaiPmhFetcher::class,
		WebsiteSitemapFetcher::class,
		SchemaOrgDatasetFetcher::class,
		WordpressRestFetcher::class,
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Builds each fetcher.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Contribute every fetcher, owned by this app.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-1.2
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function handle(Event $event): void {
		if (($event instanceof RegisterSourceFetchersEvent) === false) {
			return;
		}

		foreach (self::FETCHERS as $fetcher) {
			$event->registerFetcher(fetcher: $this->container->get($fetcher), appId: 'opencatalogi');
		}
	}//end handle()
}//end class
