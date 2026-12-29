<?php

/**
 * Unit tests for the cross-origin allowlist parsed from `cors_allowed_origins`.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters -- PHPUnit assertion and mock helpers take positional arguments.

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\CorsAllowlist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A blank setting or `*` names the wildcard; otherwise a listed caller is named
 * back, anyone else gets the first entry, and an unlisted Origin is never echoed.
 *
 * @covers \OCA\OpenCatalogi\Controller\CorsAllowlist
 *
 * @spec openspec/specs/cross-origin-api-access/spec.md#requirement-answer-cors-preflight-requests-on-public-api-controllers-cor-001
 */
class CorsAllowlistTest extends TestCase {

	/**
	 * Settings that mean "any origin".
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function wildcardSettings(): array {
		return [
			'blank'           => [''],
			'only whitespace' => ['   '],
			'star'            => ['*'],
			'padded star'     => ['  *  '],
			'only commas'     => [' , ,, '],
		];
	}//end wildcardSettings()

	/**
	 * A wildcard setting answers `*` whatever the caller sends, even an Origin.
	 *
	 * @param string $setting The configured value.
	 *
	 * @return void
	 */
	#[DataProvider('wildcardSettings')]
	public function testAWildcardSettingAnswersStar(string $setting): void {
		$allowlist = new CorsAllowlist(configured: $setting);

		$this->assertSame('*', $allowlist->allowedFor(callerOrigin: ''));
		$this->assertSame('*', $allowlist->allowedFor(callerOrigin: 'https://other.example'));
	}//end testAWildcardSettingAnswersStar()

	/**
	 * A caller on the list is named back, whichever entry it is.
	 *
	 * @return void
	 */
	public function testAListedCallerIsNamedBack(): void {
		$allowlist = new CorsAllowlist(configured: 'https://a.example, https://b.example ,https://c.example');

		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: 'https://a.example'));
		$this->assertSame('https://b.example', $allowlist->allowedFor(callerOrigin: 'https://b.example'));
		$this->assertSame('https://c.example', $allowlist->allowedFor(callerOrigin: 'https://c.example'));
	}//end testAListedCallerIsNamedBack()

	/**
	 * An unlisted caller gets the first entry and its own Origin is never echoed.
	 *
	 * @return void
	 */
	public function testAnUnlistedCallerGetsTheFirstEntry(): void {
		$allowlist = new CorsAllowlist(configured: 'https://a.example,https://b.example');

		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: 'https://evil.example'));
		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: ''));
	}//end testAnUnlistedCallerGetsTheFirstEntry()

	/**
	 * Blank entries are dropped, so the first real entry is the fallback.
	 *
	 * @return void
	 */
	public function testBlankEntriesAreSkipped(): void {
		$allowlist = new CorsAllowlist(configured: ' , https://a.example,, https://b.example');

		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: 'https://nobody.example'));
		$this->assertSame('https://b.example', $allowlist->allowedFor(callerOrigin: 'https://b.example'));
	}//end testBlankEntriesAreSkipped()

	/**
	 * Origins match exactly: a different scheme, a port or a case change is not listed.
	 *
	 * @return void
	 */
	public function testOriginsMatchExactly(): void {
		$allowlist = new CorsAllowlist(configured: 'https://a.example');

		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: 'http://a.example'));
		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: 'https://a.example:8080'));
		$this->assertSame('https://a.example', $allowlist->allowedFor(callerOrigin: 'https://A.example'));
	}//end testOriginsMatchExactly()
}//end class
