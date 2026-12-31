<?php

/**
 * The review setting: required unless the app config says it is not.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-the-publication-declares-one-lifecycle-with-named-transitions-req-plc-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\PublicationReviewPolicy;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicationReviewPolicy
 */
class PublicationReviewPolicyTest extends TestCase {

	/**
	 * A policy over a config that answers the given value for the setting.
	 *
	 * @param string $value The stored value.
	 *
	 * @return PublicationReviewPolicy
	 */
	private function policyWith(string $value): PublicationReviewPolicy {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default): string => ($app === 'opencatalogi' && $key === 'publication_review_required') ? $value : $default
		);

		return new PublicationReviewPolicy($config);
	}//end policyWith()

	/**
	 * Review is required when the setting is not stored: the default is the string `true`.
	 *
	 * @return void
	 */
	public function testReviewIsRequiredByDefault(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('getValueString')
			->with('opencatalogi', 'publication_review_required', 'true')
			->willReturn('true');

		$this->assertTrue((new PublicationReviewPolicy($config))->isReviewRequired());
	}//end testReviewIsRequiredByDefault()

	/**
	 * Only the value `false` switches review off.
	 *
	 * @return void
	 */
	public function testOnlyFalseSwitchesReviewOff(): void {
		$this->assertFalse($this->policyWith('false')->isReviewRequired());
		$this->assertTrue($this->policyWith('true')->isReviewRequired());
		$this->assertTrue($this->policyWith('0')->isReviewRequired());
		$this->assertTrue($this->policyWith('')->isReviewRequired());
	}//end testOnlyFalseSwitchesReviewOff()
}//end class
