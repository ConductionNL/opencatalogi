<?php

/**
 * PublicationOrganisationAnnotationTest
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
 * @spec openspec/changes/archive/2026-12-07-publications-reference-the-shared-organisation/tasks.md#task-6.1
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Settings;

use OCA\OpenCatalogi\Service\RegisterConfigurationFile;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Organisation;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Exception\OrganisationFromPropertyException;
use OCA\OpenRegister\Service\Organisation\OrganisationAnnotation;
use OCA\OpenRegister\Service\Organisation\OrganisationFromProperty;
use OCA\OpenRegister\Service\OrganisationServiceInterface;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The publication's rights follow the organisation it names (REQ-SHO-102).
 *
 * @coversNothing
 */
final class PublicationOrganisationAnnotationTest extends TestCase {

	/**
	 * The publication schema as it is imported: the base register with every register.d fragment merged.
	 *
	 * @return array<string, mixed>
	 */
	private static function publication(): array {
		$root = dirname(__DIR__, 3) . '/lib/Settings';
		$base = json_decode((string)file_get_contents($root . '/publication_register.json'), true, flags: JSON_THROW_ON_ERROR);
		$merge = new ReflectionMethod(RegisterConfigurationFile::class, 'mergeRegisterFragments');

		return $merge->invoke(new RegisterConfigurationFile(), $base, $root . '/register.d')['components']['schemas']['publication'];
	}//end publication()

	/**
	 * The publication schema hydrated the way OpenRegister's import stores it.
	 *
	 * @return Schema
	 */
	private static function importedSchema(): Schema {
		return (new Schema())->hydrate(object: self::publication());
	}//end importedSchema()

	/**
	 * After import, the stored schema says its objects take their organisation from `organization`.
	 *
	 * @return void
	 */
	public function testTheFromPropertyAnnotationSurvivesTheImport(): void {
		$publication = self::publication();

		self::assertSame(['fromProperty' => 'organization'], $publication['x-openregister-organisation'] ?? null);
		self::assertSame([], OrganisationAnnotation::refusals(declaration: $publication['x-openregister-organisation'], properties: $publication['properties']));
		self::assertSame('organization', OrganisationAnnotation::propertyOf(schema: self::importedSchema()));
	}//end testTheFromPropertyAnnotationSurvivesTheImport()

	/**
	 * A colleague who is not a member of the unit a publication names cannot save it under that unit.
	 *
	 * @return void
	 */
	public function testANonMemberIsRefused(): void {
		$agency = '6f1c3a52-1111-4c3e-9a55-0d7a8b2c4e10';

		$organisations = $this->createMock(OrganisationServiceInterface::class);
		$organisations->method('findContextOrganisation')->willReturn(new Organisation());
		$organisations->method('hasAccessToOrganisation')->with($agency)->willReturn(false);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('femke.de.vries');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$object = new ObjectEntity();
		// Entity setters are magic (__call): a named argument would reach it under a string key.
		$object->setObject(['title' => 'Besluit op Woo-verzoek', 'organization' => $agency]);

		$this->expectException(OrganisationFromPropertyException::class);
		(new OrganisationFromProperty(organisations: $organisations, userSession: $session))->apply(object: $object, schema: self::importedSchema(), selfData: []);
	}//end testANonMemberIsRefused()
}//end class
