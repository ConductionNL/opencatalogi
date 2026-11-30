<?php

/**
 * PublicationLifecycleReadRuleTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/publications/spec.md#requirement-the-state-of-a-publication-is-one-value-the-server-computes-req-plc-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenRegister\Service\ConditionMatcher;
use OCA\OpenRegister\Service\ConditionUserResolvers;
use OCA\OpenRegister\Service\OperatorEvaluator;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * The shipped public read rule of the publication, evaluated by OpenRegister's own condition matcher.
 *
 * @coversNothing
 */
final class PublicationLifecycleReadRuleTest extends TestCase {

	/**
	 * Whether any public read rule of the shipped publication schema admits the publication.
	 *
	 * @param array<string, mixed> $publication The stored publication.
	 *
	 * @return bool
	 */
	private function isPublic(array $publication): bool {
		if (class_exists(ConditionMatcher::class) === false) {
			self::markTestSkipped('OpenRegister is not installed beside this app, so its condition matcher cannot run.');
		}

		$schema = SettingsService::shippedSchema(dirname(__DIR__, 3) . '/lib/Settings', 'publication');
		$logger = new NullLogger();
		$matcher = new ConditionMatcher(
			new ConditionUserResolvers($this->createMock(IUserSession::class)),
			$this->createMock(ContainerInterface::class),
			new OperatorEvaluator($logger),
			$logger
		);

		foreach ($schema['authorization']['read'] as $rule) {
			if (is_array($rule) === true && ($rule['group'] ?? null) === 'public'
				&& $matcher->objectMatchesConditions($publication, $rule['match']) === true
			) {
				return true;
			}
		}

		return false;
	}//end isPublic()

	/**
	 * REQ-PLC-002: a public publication whose publication date has passed is public, whatever its stored status.
	 *
	 * Archived is not decided here: the query layer drops it from every public surface (RET-006).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-the-state-of-a-publication-is-one-value-the-server-computes-req-plc-002
	 */
	public function testAPastPublicationDateIsPublicWhateverTheStoredStatus(): void {
		$past = '2020-01-01T00:00:00+00:00';
		foreach (['draft', 'in_review', 'approved', 'published', ''] as $status) {
			self::assertTrue($this->isPublic(['status' => $status, 'audience' => 'public', 'publicationDate' => $past]), 'status ' . $status);
		}

		self::assertTrue($this->isPublic(['audience' => 'public', 'publicationDate' => $past]), 'no stored status');
	}//end testAPastPublicationDateIsPublicWhateverTheStoredStatus()

	/**
	 * REQ-PLC-002: the dates and the audience decide; a coming publication date, a passed depublication date or a signed-in audience is not public.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-the-state-of-a-publication-is-one-value-the-server-computes-req-plc-002
	 */
	public function testOnlyThePublicWindowIsPublic(): void {
		$past = '2020-01-01T00:00:00+00:00';

		self::assertTrue($this->isPublic(['audience' => 'public', 'publicationDate' => $past, 'depublicationDate' => '2099-01-01T00:00:00+00:00']), 'withdrawal ahead');
		self::assertFalse($this->isPublic(['audience' => 'signedIn', 'publicationDate' => $past]), 'for signed-in readers');
		self::assertFalse($this->isPublic(['audience' => 'public', 'publicationDate' => $past, 'depublicationDate' => '2021-01-01T00:00:00+00:00']), 'withdrawn');
		self::assertFalse($this->isPublic(['audience' => 'public', 'publicationDate' => '2099-01-01T00:00:00+00:00']), 'scheduled');
		self::assertFalse($this->isPublic(['audience' => 'public']), 'no publication date');
	}//end testOnlyThePublicWindowIsPublic()
}//end class
