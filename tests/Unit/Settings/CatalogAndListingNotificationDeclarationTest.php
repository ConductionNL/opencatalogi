<?php

/**
 * The catalogue and listing schemas declare their notifications.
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
 *
 * @spec openspec/specs/notifications/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The rules OpenRegister's notification engine reads off the shipped register.
 *
 * @coversNothing
 */
final class CatalogAndListingNotificationDeclarationTest extends TestCase {

	/**
	 * The notification rules a shipped schema declares.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return array<string, array<string, mixed>> The rules by name.
	 */
	private static function rules(string $schema): array {
		$register = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/lib/Settings/publication_register.json'), true, flags: JSON_THROW_ON_ERROR);

		return $register['components']['schemas'][$schema]['x-openregister-notifications'];
	}//end rules()

	public function testACatalogueReachingStableNotifiesItsManagersInDutchAndEnglish(): void {
		$rule = self::rules('catalog')['catalog-stable'];

		$this->assertSame(['type' => 'transition', 'action' => 'stable'], $rule['trigger']);
		$this->assertTrue($rule['enabled']);
		$this->assertSame(['nc-notification'], $rule['channels']);
		$this->assertSame([['kind' => 'object-acl', 'permission' => 'manage']], $rule['recipients']);
		foreach (['nl', 'en'] as $language) {
			$this->assertStringContainsString('{{title}}', $rule['subject'][$language]);
		}
	}//end testACatalogueReachingStableNotifiesItsManagersInDutchAndEnglish()

	public function testAFailedListingSyncNotifiesThePublicationOfficers(): void {
		$rule = self::rules('listing')['listing-sync-failed'];

		$this->assertSame(['type' => 'transition', 'action' => 'obsolete'], $rule['trigger']);
		$this->assertTrue($rule['enabled']);
		$this->assertSame(['nc-notification'], $rule['channels']);
		$this->assertSame([['kind' => 'groups', 'groups' => ['publication-officers']]], $rule['recipients']);
		foreach (['nl', 'en'] as $language) {
			$this->assertStringContainsString('{{title}}', $rule['subject'][$language]);
			$this->assertStringContainsString('{{statusMessage}}', $rule['subject'][$language]);
		}
	}//end testAFailedListingSyncNotifiesThePublicationOfficers()

	public function testOwnerlessConfigSchemasDeclareNoNotifications(): void {
		$register = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/lib/Settings/publication_register.json'), true, flags: JSON_THROW_ON_ERROR);

		foreach (['theme', 'glossary', 'usageCounter'] as $schema) {
			$this->assertArrayHasKey($schema, $register['components']['schemas']);
			$this->assertArrayNotHasKey('x-openregister-notifications', $register['components']['schemas'][$schema], $schema);
		}
	}//end testOwnerlessConfigSchemasDeclareNoNotifications()

	public function testPublicationRetentionNotificationsAreDeclarativeAndBilingual(): void {
		$rules = self::rules('publication');

		$this->assertSame(['retention-expiring-soon', 'retention-review-required'], array_keys($rules));
		foreach ($rules as $name => $rule) {
			$this->assertTrue($rule['enabled'], $name);
			$this->assertSame(['nc-notification'], $rule['channels'], $name);
			$this->assertSame([['kind' => 'object-acl', 'permission' => 'manage']], $rule['recipients'], $name);
			foreach (['nl', 'en'] as $language) {
				$this->assertStringContainsString('{{title}}', $rule['subject'][$language], $name);
			}
		}
	}//end testPublicationRetentionNotificationsAreDeclarativeAndBilingual()

	public function testNoAppCodeDispatchesNotificationsItself(): void {
		$offenders = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/lib', \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$code = (string)file_get_contents($file->getPathname());
			if (str_contains($code, 'INotifier') === true || str_contains($code, 'createNotification(') === true || str_contains($code, 'OCP\\Notification\\IManager') === true) {
				$offenders[] = $file->getFilename();
			}
		}

		$this->assertSame([], $offenders, 'notifications are declared in the register, never dispatched by app code');
	}//end testNoAppCodeDispatchesNotificationsItself()
}//end class
