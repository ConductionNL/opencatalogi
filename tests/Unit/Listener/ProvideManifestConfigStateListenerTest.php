<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Listener\ProvideManifestConfigStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ProvideManifestConfigStateListener.
 *
 * Verifies the manifest-config initial state is provided for the OpenCatalogi
 * SPA `index` render (regardless of controller) and never for anything else.
 */
class ProvideManifestConfigStateListenerTest extends TestCase {
	private IAppConfig&MockObject $appConfig;

	private IInitialState&MockObject $initialState;

	private ProvideManifestConfigStateListener $listener;

	/**
	 * Captured key/value pairs passed to provideInitialState().
	 *
	 * @var array<string, mixed>
	 */
	private array $provided = [];

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->initialState->method('provideInitialState')->willReturnCallback(
			function (string $key, $data): void {
				$this->provided[$key] = $data;
			}
		);
		$this->listener = $this->listenerWithFeaturesFile(__DIR__ . '/fixtures/does-not-exist.json');
	}

	/**
	 * A listener reading the Features and roadmap list from the given file.
	 *
	 * @param string $featuresFile Path to a features.json file.
	 *
	 * @return ProvideManifestConfigStateListener
	 */
	private function listenerWithFeaturesFile(string $featuresFile): ProvideManifestConfigStateListener {
		return new ProvideManifestConfigStateListener(
			appConfig: $this->appConfig,
			initialState: $this->initialState,
			featuresFile: $featuresFile
		);
	}

	/**
	 * Render the OpenCatalogi SPA index through the given listener.
	 *
	 * @param ProvideManifestConfigStateListener $listener The listener under test.
	 *
	 * @return void
	 */
	private function renderIndex(ProvideManifestConfigStateListener $listener): void {
		$listener->handle(
			new BeforeTemplateRenderedEvent(true, new TemplateResponse('opencatalogi', 'index'))
		);
	}

	/**
	 * The Features and roadmap list comes from the features file.
	 *
	 * @spec openspec/specs/features-roadmap/spec.md#requirement-the-features-and-roadmap-page-lists-the-shipped-features-frm-001
	 */
	public function testProvidesTheFeaturesFromTheFeaturesFile(): void {
		$this->renderIndex($this->listenerWithFeaturesFile(__DIR__ . '/fixtures/features-roadmap-features.json'));

		$features = $this->provided['features_roadmap_features'];
		$this->assertCount(1, $features);
		$this->assertSame('woo-disclosure-workflow', $features[0]['slug']);
		$this->assertSame('WOO disclosure workflow', $features[0]['title']);
	}

	/**
	 * The default path must point at the docs/features.json the release package ships.
	 *
	 * @spec openspec/specs/features-roadmap/spec.md#requirement-the-features-and-roadmap-page-lists-the-shipped-features-frm-001
	 */
	public function testProvidesTheShippedFeaturesByDefault(): void {
		$this->renderIndex(new ProvideManifestConfigStateListener($this->appConfig, $this->initialState));

		$this->assertNotEmpty($this->provided['features_roadmap_features']);
		$this->assertArrayHasKey('title', $this->provided['features_roadmap_features'][0]);
	}

	/**
	 * A missing features file provides no list, so the page keeps its empty state.
	 *
	 * @spec openspec/specs/features-roadmap/spec.md#requirement-the-features-and-roadmap-page-lists-the-shipped-features-frm-001
	 */
	public function testSkipsTheFeaturesWhenTheFileIsMissing(): void {
		$this->renderIndex($this->listener);

		$this->assertArrayNotHasKey('features_roadmap_features', $this->provided);
	}

	/**
	 * A features file that is not a list provides no list.
	 *
	 * @spec openspec/specs/features-roadmap/spec.md#requirement-the-features-and-roadmap-page-lists-the-shipped-features-frm-001
	 */
	public function testSkipsTheFeaturesWhenTheFileIsNotAList(): void {
		$this->renderIndex($this->listenerWithFeaturesFile(__DIR__ . '/fixtures/features-roadmap-invalid.json'));

		$this->assertArrayNotHasKey('features_roadmap_features', $this->provided);
	}

	public function testProvidesConfigStateForOpencatalogiIndex(): void {
		// Non-empty for every register/schema key; the directory falls back to its default.
		$this->appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = ''): string {
				return $key === 'default_directory_url' ? $default : '42';
			}
		);

		$this->listener->handle(
			new BeforeTemplateRenderedEvent(true, new TemplateResponse('opencatalogi', 'index'))
		);

		// 20 register/schema keys (incl. the 3 WOO, 4 service catalogue and the error report keys;
		// no page or menu keys since the CMS moved to Portaliq) + default_directory_url + instance_mode.
		$this->assertCount(expectedCount: 22, haystack: $this->provided);
		$this->assertArrayNotHasKey(key: 'page_schema', array: $this->provided);
		$this->assertArrayNotHasKey(key: 'menu_schema', array: $this->provided);
		$this->assertSame('42', $this->provided['error_report_schema']);
		// Anything but production reads as staging, so the banner shows.
		$this->assertSame('staging', $this->provided['instance_mode']);
		$this->assertSame('42', $this->provided['catalog_register']);
		$this->assertSame('42', $this->provided['publication_schema']);
		$this->assertSame('42', $this->provided['woo_register']);
		$this->assertSame('42', $this->provided['woo_batch_schema']);
		$this->assertSame('42', $this->provided['woo_assessment_schema']);
		$this->assertSame('42', $this->provided['service_catalogue_register']);
		$this->assertSame('42', $this->provided['knowledge_article_schema']);
		$this->assertArrayHasKey('default_directory_url', $this->provided);
		$this->assertNotSame('', $this->provided['default_directory_url']);
	}

	/**
	 * A production instance tells the pages so, and they show no staging banner.
	 *
	 * @spec openspec/changes/archive/2026-11-25-instance-staging-mode/specs/admin-settings/spec.md#requirement-an-administrator-puts-the-instance-in-staging-req-stg-001
	 */
	public function testProvidesTheInstanceMode(): void {
		$this->appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = ''): string {
				return $key === 'instance_mode' ? 'production' : $default;
			}
		);

		$this->listener->handle(
			new BeforeTemplateRenderedEvent(true, new TemplateResponse('opencatalogi', 'index'))
		);

		$this->assertSame('production', $this->provided['instance_mode']);
	}

	public function testSkipsEmptyConfigValues(): void {
		// Only catalog_register is configured; every other key is empty.
		$this->appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = ''): string {
				if ($key === 'catalog_register') {
					return '18';
				}

				return $key === 'default_directory_url' ? $default : '';
			}
		);

		$this->listener->handle(
			new BeforeTemplateRenderedEvent(true, new TemplateResponse('opencatalogi', 'index'))
		);

		// Only the one non-empty key + default_directory_url + instance_mode are provided.
		$this->assertCount(3, $this->provided);
		$this->assertSame('18', $this->provided['catalog_register']);
		$this->assertArrayNotHasKey('catalog_schema', $this->provided);
		$this->assertArrayHasKey('default_directory_url', $this->provided);
	}

	public function testIgnoresNonIndexTemplate(): void {
		$this->listener->handle(
			new BeforeTemplateRenderedEvent(true, new TemplateResponse('opencatalogi', 'error'))
		);

		$this->assertSame([], $this->provided);
	}

	public function testIgnoresOtherApp(): void {
		$this->listener->handle(
			new BeforeTemplateRenderedEvent(true, new TemplateResponse('openregister', 'index'))
		);

		$this->assertSame([], $this->provided);
	}

	public function testIgnoresUnrelatedEvent(): void {
		$this->listener->handle(new Event());

		$this->assertSame([], $this->provided);
	}
}
