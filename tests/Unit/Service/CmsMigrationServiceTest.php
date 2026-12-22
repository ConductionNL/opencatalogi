<?php

/**
 * Unit tests for the CMS-to-Portaliq mapping rules.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\CmsMigrationService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Locks what a migrated page keeps, and what it refuses to guess.
 */
class CmsMigrationServiceTest extends TestCase {

	/**
	 * @var CmsMigrationService
	 */
	private CmsMigrationService $service;

	/**
	 * Build the service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->service = new CmsMigrationService(
			container: $this->createMock(ContainerInterface::class),
			logger: $this->createMock(LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * A bare slug becomes an in-portal route with a leading slash.
	 *
	 * @return void
	 */
	public function testASlugBecomesARoute(): void {
		$this->assertSame('/about', $this->service->routeFor(slug: 'about'));
		$this->assertSame('/about', $this->service->routeFor(slug: '/about'));

	}//end testASlugBecomesARoute()

	/**
	 * A page with no slug becomes the portal root, which is what it already
	 * behaved as.
	 *
	 * @return void
	 */
	public function testAnEmptySlugBecomesTheRoot(): void {
		foreach (['', '   ', '/', null, ['x']] as $slug) {
			$this->assertSame('/', $this->service->routeFor(slug: $slug));
		}

	}//end testAnEmptySlugBecomesTheRoot()

	/**
	 * A text block becomes a markdown widget, and its content lands under the
	 * key that widget actually reads.
	 *
	 * This is the assertion that matters most in the file. Passing the block
	 * through unchanged would save cleanly and render an EMPTY widget, because
	 * Portaliq's markdown widget reads `markdown` and the source wrote
	 * `content`.
	 *
	 * @return void
	 */
	public function testATextBlockBecomesAMarkdownWidgetWithTheRightPropKey(): void {
		$built = $this->service->bodyFor(
			blocks: [['type' => 'text', 'data' => ['content' => 'Hello there.']]],
			pageId: 'home'
		);

		$widget = $built['body']['widgets'][0];
		$this->assertSame('markdown', $widget['widgetKey']);
		$this->assertSame('Hello there.', $widget['props']['markdown']);
		$this->assertArrayNotHasKey('content', $widget['props']);

	}//end testATextBlockBecomesAMarkdownWidgetWithTheRightPropKey()

	/**
	 * A hero block keeps its props, because Portaliq's hero reads the same
	 * names.
	 *
	 * @return void
	 */
	public function testAHeroBlockKeepsItsProps(): void {
		$built = $this->service->bodyFor(
			blocks: [['type' => 'hero', 'data' => ['title' => 'Welcome']]],
			pageId: 'home'
		);

		$widget = $built['body']['widgets'][0];
		$this->assertSame('hero', $widget['widgetKey']);
		$this->assertSame('Welcome', $widget['props']['title']);

	}//end testAHeroBlockKeepsItsProps()

	/**
	 * A hero subtitle is REPORTED, because Portaliq's hero declares none and it
	 * will not render. It is still carried, so the text is not destroyed.
	 *
	 * @return void
	 */
	public function testAHeroSubtitleIsReportedRatherThanSilentlyLost(): void {
		$built = $this->service->bodyFor(
			blocks: [['type' => 'hero', 'data' => ['title' => 'Welcome', 'subtitle' => 'To the catalog']]],
			pageId: 'home'
		);

		$this->assertContains('hero.subtitle', $built['dropped']);
		$this->assertSame('To the catalog', $built['body']['widgets'][0]['props']['subtitle']);

	}//end testAHeroSubtitleIsReportedRatherThanSilentlyLost()

	/**
	 * An unknown block type is REPORTED, not guessed. A guessed widget key
	 * saves a page that renders nothing and reports no error.
	 *
	 * @return void
	 */
	public function testAnUnknownBlockTypeIsRefusedRatherThanGuessed(): void {
		$built = $this->service->bodyFor(
			blocks: [
				['type' => 'text', 'data' => ['content' => 'kept']],
				['type' => 'carousel', 'data' => ['images' => []]],
			],
			pageId: 'home'
		);

		$this->assertSame(['carousel'], $built['unmapped']);
		$this->assertCount(1, $built['body']['widgets'], 'the mappable block is still built');

	}//end testAnUnknownBlockTypeIsRefusedRatherThanGuessed()

	/**
	 * Blocks stack down the grid in authored order, which is how they rendered
	 * before. A widget placed at the same gridY as the one above it would
	 * overlap it.
	 *
	 * @return void
	 */
	public function testBlocksStackInOrderWithoutOverlapping(): void {
		$built = $this->service->bodyFor(
			blocks: [
				['type' => 'hero', 'data' => ['title' => 'A']],
				['type' => 'text', 'data' => ['content' => 'B']],
				['type' => 'text', 'data' => ['content' => 'C']],
			],
			pageId: 'home'
		);

		$rows = array_map(static fn (array $w) => $w['gridY'], $built['body']['widgets']);
		$this->assertSame([0, 4, 8], $rows);
		foreach ($built['body']['widgets'] as $widget) {
			$this->assertSame(0, $widget['gridX']);
			$this->assertSame(12, $widget['gridWidth']);
		}

	}//end testBlocksStackInOrderWithoutOverlapping()

	/**
	 * Widget ids are unique within a page, so two blocks of the same type do
	 * not collide.
	 *
	 * @return void
	 */
	public function testWidgetIdsAreUniqueWithinAPage(): void {
		$built = $this->service->bodyFor(
			blocks: [
				['type' => 'text', 'data' => ['content' => 'one']],
				['type' => 'text', 'data' => ['content' => 'two']],
			],
			pageId: 'home'
		);

		$ids = array_map(static fn (array $w) => $w['id'], $built['body']['widgets']);
		$this->assertSame($ids, array_unique($ids));

	}//end testWidgetIdsAreUniqueWithinAPage()

	/**
	 * A migrated page is PUBLISHED. OpenCatalogi had no draft state, so every
	 * source page was live; importing them as drafts would take a working site
	 * offline.
	 *
	 * @return void
	 */
	public function testAMigratedPageIsPublished(): void {
		$built = $this->service->pageFor(
			page: ['title' => 'Home', 'slug' => 'home', 'contents' => []],
			portal: 'demo'
		);

		$this->assertSame('published', $built['page']['status']);
		$this->assertSame('demo', $built['page']['portal']);
		$this->assertSame('/home', $built['page']['route']);
		$this->assertSame('Home', $built['page']['title']);

	}//end testAMigratedPageIsPublished()

	/**
	 * A menu keeps its items and position, and the fields Portaliq has no
	 * counterpart for are reported.
	 *
	 * @return void
	 */
	public function testAMenuKeepsItsItemsAndReportsWhatItCannotCarry(): void {
		$built = $this->service->menuFor(
			menu: [
				'title' => 'Main Menu',
				'position' => 2,
				'items' => [['name' => 'Home', 'link' => '/']],
				'groups' => ['admin'],
				'icon' => 'home',
			],
			portal: 'demo'
		);

		$this->assertSame('Main Menu', $built['menu']['title']);
		$this->assertSame('demo', $built['menu']['portal']);
		$this->assertSame(2, $built['menu']['position']);
		$this->assertCount(1, $built['menu']['items']);
		$this->assertContains('groups', $built['dropped']);
		$this->assertContains('icon', $built['dropped']);

	}//end testAMenuKeepsItsItemsAndReportsWhatItCannotCarry()

	/**
	 * A menu that uses none of the unmappable fields reports nothing, so the
	 * report means something when it does appear.
	 *
	 * @return void
	 */
	public function testACleanMenuReportsNothing(): void {
		$built = $this->service->menuFor(
			menu: ['title' => 'Footer', 'position' => 1, 'items' => []],
			portal: 'demo'
		);

		$this->assertSame([], $built['dropped']);

	}//end testACleanMenuReportsNothing()

	/**
	 * Widget ids carry the page's trimmed route, and the root page's is `root`.
	 *
	 * @return void
	 */
	public function testWidgetIdsStartWithThePageRouteOrRoot(): void {
		$contents = [['type' => 'text', 'data' => ['content' => 'one']]];
		$root     = $this->service->pageFor(page: ['title' => 'Home', 'slug' => '/', 'contents' => $contents], portal: 'demo');
		$news     = $this->service->pageFor(page: ['title' => 'News', 'slug' => 'news/', 'contents' => $contents], portal: 'demo');

		$this->assertSame('root-0-markdown', $root['page']['body']['widgets'][0]['id']);
		$this->assertSame('news-0-markdown', $news['page']['body']['widgets'][0]['id']);

	}//end testWidgetIdsStartWithThePageRouteOrRoot()

	/**
	 * Each unsupported menu field is reported when set, in order, and not when null, empty or an empty list.
	 *
	 * @return void
	 */
	public function testEveryUnsupportedMenuFieldIsReportedOnlyWhenSet(): void {
		$set = $this->service->menuFor(
			menu: ['groups' => ['a'], 'hideBeforeLogin' => true, 'icon' => 'home'],
			portal: 'demo'
		);
		$unset = $this->service->menuFor(
			menu: ['groups' => [], 'hideBeforeLogin' => null, 'icon' => ''],
			portal: 'demo'
		);

		$this->assertSame(['groups', 'hideBeforeLogin', 'icon'], $set['dropped']);
		$this->assertSame([], $unset['dropped']);

	}//end testEveryUnsupportedMenuFieldIsReportedOnlyWhenSet()

	/**
	 * Every widget the block map can produce has a declared height.
	 *
	 * The height lookup is no longer defended by a fallback, because a fallback
	 * hid the real requirement. Adding a block type without a height would now
	 * be an undefined-index at migration time, on real data. This turns that
	 * into a test failure instead.
	 *
	 * @return void
	 */
	public function testEveryMappedWidgetHasADeclaredHeight(): void {
		$reflection = new \ReflectionClass(CmsMigrationService::class);
		$blocks = $reflection->getConstant('WIDGET_FOR_BLOCK');
		$heights = $reflection->getConstant('WIDGET_HEIGHT');

		$missing = array_diff(array_values($blocks), array_keys($heights));

		$this->assertSame([], $missing, 'a widget with no height would overlap the one above it');

	}//end testEveryMappedWidgetHasADeclaredHeight()

	/**
	 * A page whose contents are not an array yields an empty grid rather than
	 * throwing mid-migration.
	 *
	 * @return void
	 */
	public function testMalformedContentsYieldAnEmptyGrid(): void {
		$built = $this->service->pageFor(page: ['title' => 'X', 'contents' => 'oops'], portal: 'demo');

		$this->assertSame([], $built['page']['body']['widgets']);
		$this->assertSame('grid', $built['page']['body']['type']);

	}//end testMalformedContentsYieldAnEmptyGrid()

	/**
	 * Every block shape gives the recorded body, unmapped types and dropped fields.
	 *
	 * @return void
	 */
	public function testTheBodyOfEveryBlockShapeMatchesTheRecording(): void {
		$blocks = [
			'not a block',
			['type' => 'text', 'data' => ['content' => 'Hallo']],
			['type' => 'text', 'data' => ['title' => 'no content']],
			['type' => 'text', 'data' => 'not data'],
			['type' => 'text'],
			['type' => 'hero', 'data' => ['title' => 'Welkom', 'subtitle' => 'Ondertitel']],
			['type' => 'hero', 'data' => ['title' => 'Welkom', 'subtitle' => '']],
			['type' => 'hero', 'data' => ['title' => 'Again', 'subtitle' => 'Twice']],
			['type' => 'carousel', 'data' => []],
			['data' => ['content' => 'no type']],
			['type' => 'carousel'],
			20 => ['type' => 'text', 'data' => ['content' => 5]],
			'key' => ['type' => 'hero', 'data' => ['subtitle' => null]],
		];
		$quiet = [['type' => 'hero', 'data' => ['subtitle' => '']], ['type' => 'hero', 'data' => 'scalar data']];
		$actual = json_decode((string)json_encode(['page' => $this->service->bodyFor($blocks, 'page-1'), 'quiet' => $this->service->bodyFor($quiet, 'page-2')]), true);
		$fixture = __DIR__ . '/fixtures/cms-migration-body-golden.json';
		if (getenv('GOLDEN_RECORD') === '1') {
			file_put_contents($fixture, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertSame(json_decode((string)file_get_contents($fixture), true), $actual);
	}//end testTheBodyOfEveryBlockShapeMatchesTheRecording()

	/**
	 * A menu whose items are not a list carries an empty item list rather
	 * than a scalar the portal cannot render.
	 *
	 * @return void
	 */
	public function testAMenuWithScalarItemsGetsAnEmptyItemList(): void {
		$built = $this->service->menuFor(menu: ['items' => 'broken'], portal: 'demo');

		$this->assertSame([], $built['menu']['items']);
		$this->assertSame('Untitled', $built['menu']['title']);
		$this->assertSame(0, $built['menu']['position']);

	}//end testAMenuWithScalarItemsGetsAnEmptyItemList()

	/**
	 * A resolvable OpenRegister service is handed back as-is.
	 *
	 * @return void
	 */
	public function testOpenRegisterReturnsTheResolvedService(): void {
		$resolved  = new \stdClass();
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with('svc')->willReturn($resolved);
		$service = new CmsMigrationService(container: $container, logger: $this->createMock(LoggerInterface::class));

		$this->assertSame($resolved, $service->openRegister(id: 'svc'));

	}//end testOpenRegisterReturnsTheResolvedService()

	/**
	 * A service the container cannot build is logged and yields null.
	 *
	 * @return void
	 */
	public function testOpenRegisterLogsAndReturnsNullWhenTheServiceCannotBeResolved(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('missing'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'OpenCatalogi: CMS migration could not resolve an OpenRegister service',
			['service' => 'svc', 'error' => 'missing']
		);
		$service = new CmsMigrationService(container: $container, logger: $logger);

		$this->assertNull($service->openRegister(id: 'svc'));

	}//end testOpenRegisterLogsAndReturnsNullWhenTheServiceCannotBeResolved()

	/**
	 * A container entry that is not an object yields null.
	 *
	 * @return void
	 */
	public function testOpenRegisterReturnsNullForANonObjectEntry(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn('not-an-object');
		$service = new CmsMigrationService(container: $container, logger: $this->createMock(LoggerInterface::class));

		$this->assertNull($service->openRegister(id: 'svc'));

	}//end testOpenRegisterReturnsNullForANonObjectEntry()
}//end class
