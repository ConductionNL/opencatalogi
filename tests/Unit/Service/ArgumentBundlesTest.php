<?php

/**
 * Tests the units slice twenty-eight of the maintainability change narrowed to one bundle of arguments.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
 */

declare(strict_types=1);

namespace Unit\Service;

use GuzzleHttp\Client;
use OCA\OpenCatalogi\Service\BroadcastService;
use OCA\OpenCatalogi\Service\Federation\FederationHostPolicy;
use OCA\OpenCatalogi\Service\Portal\PortalObjectStore;
use OCA\OpenCatalogi\Service\Portal\SavedSearchNoticeWriter;
use OCA\OpenCatalogi\Service\Withheld\WithheldFromPublication;
use OCA\OpenCatalogi\Service\Withheld\WithheldFromPublicationStore;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The broadcast's direct client made on first use, a withheld batch entry without its position,
 * and the saved-search notice text read from one bundle.
 */
class ArgumentBundlesTest extends TestCase {

	/**
	 * Call a private method.
	 *
	 * @param object               $object The object.
	 * @param string               $method The method.
	 * @param array<string, mixed> $args   Its named arguments.
	 *
	 * @return mixed What it answers.
	 */
	private static function call(object $object, string $method, array $args): mixed {
		$helper = new ReflectionMethod($object, $method);
		return $helper->invokeArgs($object, $args);
	}

	/**
	 * The constructor makes no client; the first direct delivery makes it, with the fixed
	 * timeout, and every later one reuses it.
	 *
	 * @return void
	 */
	public function testTheDirectClientIsMadeOnFirstUseAndKept(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$service = new BroadcastService(
			urlGenerator: $this->createMock(originalClassName: IURLGenerator::class),
			container: $this->createMock(originalClassName: ContainerInterface::class),
			appManager: $this->createMock(originalClassName: IAppManager::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			config: $config,
			hostPolicy: new FederationHostPolicy(config: $config)
		);
		$property = new ReflectionProperty($service, 'client');
		$this->assertNull(actual: $property->getValue($service));

		$first = self::call(object: $service, method: 'directClient', args: []);
		$second = self::call(object: $service, method: 'directClient', args: []);

		$this->assertInstanceOf(expected: Client::class, actual: $first);
		$this->assertSame(expected: $first, actual: $second);
		$this->assertSame(expected: $first, actual: $property->getValue($service));
		$this->assertSame(expected: 30, actual: $first->getConfig('timeout'));
		$this->assertSame(expected: 10, actual: $first->getConfig('connect_timeout'));
	}

	/**
	 * A batch entry carries the grounds, their details (a code the list does not hold with empty
	 * article and label) and a public title, and leaves the position to the caller.
	 *
	 * @return void
	 */
	public function testABatchEntryLeavesThePositionToTheCaller(): void {
		$service = new WithheldFromPublication(
			store: $this->createMock(originalClassName: WithheldFromPublicationStore::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
		$known = ['code' => '5.1.2e', 'article' => '5.1 lid 2 e', 'label' => 'Privacy'];

		$entry = self::call(
			object: $service,
			method: 'batchEntry',
			args: [
				'assessment' => ['weigeringsgronden' => ['5.1.2e', 'x-unknown'], 'titlePublic' => true, 'fileName' => 'besluit.pdf'],
				'grounds' => ['5.1.2e' => $known],
			]
		);

		$this->assertSame(
			expected: [
				'grounds' => ['5.1.2e', 'x-unknown'],
				'groundDetails' => [$known, ['code' => 'x-unknown', 'article' => '', 'label' => '']],
				'title' => 'besluit.pdf',
			],
			actual: $entry
		);
		$this->assertSame(expected: ['position', 'grounds'], actual: array_slice(array_keys(['position' => 1] + $entry), 0, 2));
	}

	/**
	 * The subject names the one publication, or counts them; the body lists the batch and how many more.
	 *
	 * @return void
	 */
	public function testTheNoticeTextReadsSearchBatchAndCountFromOneBundle(): void {
		$writer = new SavedSearchNoticeWriter(
			store: $this->createMock(originalClassName: PortalObjectStore::class),
			l10nFactory: $this->createMock(originalClassName: IFactory::class)
		);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);
		$one = ['title' => 'Besluit A', 'url' => 'https://example.org/a'];
		$two = ['title' => 'Besluit B', 'url' => 'https://example.org/b'];

		$single = ['search' => 'parkeren', 'batch' => [$one], 'count' => 1];
		$this->assertSame(
			expected: 'New publication for your search "parkeren": Besluit A',
			actual: self::call(object: $writer, method: 'subject', args: ['l10n' => $l10n, 'notice' => $single])
		);

		$more = ['search' => 'parkeren', 'batch' => [$one, $two], 'count' => 5];
		$this->assertSame(
			expected: '5 new publications for your search "parkeren"',
			actual: self::call(object: $writer, method: 'subject', args: ['l10n' => $l10n, 'notice' => $more])
		);
		$this->assertSame(
			expected: "These publications match your search \"parkeren\".\n\n"
				. "- Besluit A: https://example.org/a\n- Besluit B: https://example.org/b\n\n"
				. 'And 3 more. Search again to see them all.',
			actual: self::call(object: $writer, method: 'body', args: ['l10n' => $l10n, 'notice' => $more])
		);
	}
}
