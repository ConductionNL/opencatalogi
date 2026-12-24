<?php

/**
 * Unit tests for the first-use walkthrough the manifest declares.
 *
 * The app shell (nextcloud-vue CnAppRoot) opens a tour whose trigger is
 * first-visit once and stores the version seen under the manifest's
 * completion key; the menu's replay-walkthrough item opens it again. These
 * tests pin OpenCatalogi's half of that: the declaration the shell reads.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Manifest;

use PHPUnit\Framework\TestCase;

/**
 * Tests for the walkthrough block of src/manifest.json.
 *
 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-first-use-walkthrough-req-shell-005
 */
final class WalkthroughManifestTest extends TestCase {
	/**
	 * The bundled manifest.
	 *
	 * @return array<string, mixed>
	 */
	private static function manifest(): array {
		return json_decode((string) file_get_contents(__DIR__ . '/../../../src/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
	}//end manifest()

	/**
	 * The getting-started tour opens on a user's first visit and is remembered as seen.
	 *
	 * @return void
	 */
	public function testTheGettingStartedTourOpensOnTheFirstVisitOnly(): void {
		$walkthrough = self::manifest()['walkthrough'];
		$tours       = array_column($walkthrough['tours'], null, 'id');

		$this->assertTrue($walkthrough['enabled']);
		$this->assertSame('walkthrough_seen_version', $walkthrough['completionConfigKey']);
		$this->assertArrayHasKey('opencatalogi:getting-started', $tours);
		$this->assertSame('first-visit', $tours['opencatalogi:getting-started']['trigger']);
		$this->assertNotEmpty($tours['opencatalogi:getting-started']['steps']);
	}//end testTheGettingStartedTourOpensOnTheFirstVisitOnly()

	/**
	 * The footer menu offers an item that replays that same tour.
	 *
	 * @return void
	 */
	public function testTheMenuReplaysTheGettingStartedTour(): void {
		$manifest = self::manifest();
		$replays  = array_values(array_filter($manifest['menu'], static fn (array $item): bool => ($item['action'] ?? '') === 'replay-walkthrough'));
		$tourIds  = array_column($manifest['walkthrough']['tours'], 'id');

		$this->assertCount(1, $replays);
		$this->assertSame('opencatalogi:getting-started', $replays[0]['tourId']);
		$this->assertSame('footer', $replays[0]['section']);
		$this->assertContains($replays[0]['tourId'], $tourIds);
	}//end testTheMenuReplaysTheGettingStartedTour()
}//end class
