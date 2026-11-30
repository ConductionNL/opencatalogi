<?php

/**
 * Tests for the listener that adds the DCAT catalogue fetcher to OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Harvest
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

namespace OCA\OpenCatalogi\Tests\Unit\Harvest;

use OCA\OpenCatalogi\Harvest\CkanApiFetcher;
use OCA\OpenCatalogi\Harvest\DcatJsonLdFetcher;
use OCA\OpenCatalogi\Harvest\DcatRdfFetcher;
use OCA\OpenCatalogi\Harvest\OaiPmhFetcher;
use OCA\OpenCatalogi\Harvest\RegisterSourceFetchersListener;
use OCA\OpenCatalogi\Harvest\SchemaOrgDatasetFetcher;
use OCA\OpenCatalogi\Harvest\WebsiteSitemapFetcher;
use OCA\OpenCatalogi\Harvest\WordpressRestFetcher;
use OCA\OpenRegister\Service\Sync\RegisterSourceFetchersEvent;
use OCA\OpenRegister\Service\Sync\SourceFetcherRegistry;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The listener contributes every fetcher on OpenRegister's real registration event.
 */
class RegisterSourceFetchersListenerTest extends TestCase {

	/**
	 * Skip where OpenRegister's harvest classes are not next to the app.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(SourceFetcherRegistry::class) === false) {
			$this->markTestSkipped(message: 'OpenRegister\'s harvest classes are not next to the app.');
		}

	}//end setUp()

	/**
	 * The listener, with a container that builds each fetcher as the app's container would.
	 *
	 * @return RegisterSourceFetchersListener
	 */
	private function listener(): RegisterSourceFetchersListener {
		$logger    = $this->createMock(originalClassName: LoggerInterface::class);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$fetchers  = [
			DcatJsonLdFetcher::class => new DcatJsonLdFetcher(container: $container, logger: $logger),
			DcatRdfFetcher::class => new DcatRdfFetcher(logger: $logger),
			CkanApiFetcher::class => new CkanApiFetcher(logger: $logger),
			OaiPmhFetcher::class => new OaiPmhFetcher(logger: $logger),
			WebsiteSitemapFetcher::class => new WebsiteSitemapFetcher(logger: $logger),
			SchemaOrgDatasetFetcher::class => new SchemaOrgDatasetFetcher(logger: $logger),
			WordpressRestFetcher::class => new WordpressRestFetcher(logger: $logger),
		];
		$container->method('get')->willReturnCallback(static fn (string $id): object => $fetchers[$id]);

		return new RegisterSourceFetchersListener(container: $container);

	}//end listener()

	/**
	 * Every OpenCatalogi type is listed once, with its display name, owned by this app.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-1.1
	 */
	public function testEveryTypeOfThisAppIsListed(): void {
		$registry = new SourceFetcherRegistry();
		$this->listener()->handle(event: new RegisterSourceFetchersEvent(registry: $registry));

		$ours = array_values(
			array_filter(
				$registry->types(),
				static fn (array $type): bool => ($type['application'] ?? null) === 'opencatalogi'
			)
		);
		$names = array_column($ours, 'displayName', 'type');
		ksort($names);
		$this->assertSame(
			expected: [
				'opencatalogi.ckan-api' => 'CKAN portal (package_search)',
				'opencatalogi.dcat-jsonld' => 'DCAT catalogue (JSON-LD)',
				'opencatalogi.dcat-rdf' => 'DCAT catalogue (Turtle or RDF/XML)',
				'opencatalogi.oai-pmh' => 'OAI-PMH repository',
				'opencatalogi.schema-org-dataset' => 'Website datasets (schema.org Dataset)',
				'opencatalogi.website-sitemap' => 'Website (sitemap and schema.org JSON-LD)',
				'opencatalogi.wordpress-rest' => 'WordPress site (REST API)',
			],
			actual: $names
		);
		$this->assertInstanceOf(expected: DcatJsonLdFetcher::class, actual: $registry->get(type: 'opencatalogi.dcat-jsonld'));

	}//end testEveryTypeOfThisAppIsListed()

	/**
	 * Any other event leaves the registry alone.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$registry = new SourceFetcherRegistry();

		$this->listener()->handle(event: new Event());

		$this->assertNull(actual: $registry->get(type: 'opencatalogi.dcat-jsonld'));

	}//end testAnotherEventIsIgnored()
}//end class
