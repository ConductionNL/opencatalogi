<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests for CatalogAccessListener: a staff access change by a non-administrator
 * is refused before the write, and every catalogue save recomputes the
 * schemas it covered and covers.
 */

declare(strict_types=1);

namespace Unit\Listener;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Listener\CatalogAccessListener;
use OCA\OpenCatalogi\Service\CatalogAccessService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectDeletingEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for CatalogAccessListener.
 */
class CatalogAccessListenerTest extends TestCase {

	private CatalogAccessService|MockObject $access;

	private IUserSession|MockObject $session;

	private IGroupManager|MockObject $groups;

	private CatalogAccessListener $listener;

	private CatalogiServiceInterface|MockObject $catalogi;

	private LoggerInterface|MockObject $logger;

	protected function setUp(): void {
		$this->access = $this->getMockBuilder(CatalogAccessService::class)
			->disableOriginalConstructor()
			->onlyMethods(['recompute', 'recomputeMany', 'restrictedSchemaIds'])
			->getMock();
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ['catalog_register' => '19', 'catalog_schema' => '172'][$key] ?? $default
		);
		$this->session = $this->createMock(IUserSession::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->catalogi = $this->createMock(CatalogiServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new CatalogAccessListener($this->access, $config, $this->session, $this->groups, $this->catalogi, $this->logger);

	}//end setUp()

	/**
	 * A catalogue entity.
	 *
	 * @param array<string, mixed> $data The catalogue.
	 * @param string $schema Its schema id.
	 *
	 * @return ObjectEntity The entity.
	 */
	private function catalog(array $data, string $schema = '172'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setRegister('19');
		$entity->setSchema($schema);
		$entity->setObject($data);
		return $entity;
	}//end catalog()

	/**
	 * Sign in as a user who is or is not an administrator.
	 *
	 * @param bool $admin Whether the user is an administrator.
	 *
	 * @return void
	 */
	private function signIn(bool $admin): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('pieter');
		$this->session->method('getUser')->willReturn($user);
		$this->groups->method('isAdmin')->with('pieter')->willReturn($admin);

	}//end signIn()

	public function testANonAdministratorCannotRestrictACatalogue(): void {
		$this->signIn(admin: false);
		$event = new ObjectUpdatingEvent(
			$this->catalog(['title' => 'Raadsstukken', 'staffAccess' => ['restricted' => true, 'editGroups' => ['griffie']]]),
			$this->catalog(['title' => 'Raadsstukken'])
		);

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(CatalogAccessListener::REFUSAL, $event->getErrors()['message']);

	}//end testANonAdministratorCannotRestrictACatalogue()

	public function testANonAdministratorCannotCreateARestrictedCatalogue(): void {
		$this->signIn(admin: false);
		$event = new ObjectCreatingEvent($this->catalog(['title' => 'Geheim', 'staffAccess' => ['restricted' => true]]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotCreateARestrictedCatalogue()

	public function testANonAdministratorMayEditTheRestOfACatalogue(): void {
		$this->signIn(admin: false);
		$access = ['restricted' => true, 'editGroups' => ['griffie', 'woo-team']];
		$event = new ObjectUpdatingEvent(
			$this->catalog(['title' => 'Nieuwe titel', 'staffAccess' => ['editGroups' => ['woo-team', 'griffie'], 'restricted' => true]]),
			$this->catalog(['title' => 'Oude titel', 'staffAccess' => $access])
		);

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testANonAdministratorMayEditTheRestOfACatalogue()

	public function testAnAdministratorMayRestrictACatalogue(): void {
		$this->signIn(admin: true);
		$event = new ObjectUpdatingEvent(
			$this->catalog(['staffAccess' => ['restricted' => true, 'editGroups' => ['griffie']]]),
			$this->catalog([])
		);

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testAnAdministratorMayRestrictACatalogue()

	public function testAnotherSchemasObjectIsNotGuarded(): void {
		$this->signIn(admin: false);
		$event = new ObjectCreatingEvent($this->catalog(['staffAccess' => ['restricted' => true]], schema: '173'));

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testAnotherSchemasObjectIsNotGuarded()

	public function testANonAdministratorCannotCreateAnOpenCatalogueOnARestrictedSchema(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$event = new ObjectCreatingEvent($this->catalog(['title' => 'Alles open', 'schemas' => [173]]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(CatalogAccessListener::REFUSAL, $event->getErrors()['message']);

	}//end testANonAdministratorCannotCreateAnOpenCatalogueOnARestrictedSchema()

	public function testANonAdministratorCannotRemoveASchemaFromARestrictedCatalogue(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$access = ['restricted' => true, 'editGroups' => ['griffie']];
		$event = new ObjectUpdatingEvent(
			$this->catalog(['title' => 'Raadsstukken', 'schemas' => [], 'staffAccess' => $access]),
			$this->catalog(['title' => 'Raadsstukken', 'schemas' => [173], 'staffAccess' => $access])
		);

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(CatalogAccessListener::REFUSAL, $event->getErrors()['message']);

	}//end testANonAdministratorCannotRemoveASchemaFromARestrictedCatalogue()

	public function testANonAdministratorCannotChangeTheFiltersOfACatalogueOnARestrictedSchema(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$event = new ObjectUpdatingEvent(
			$this->catalog(['schemas' => [173], 'filters' => ['kind' => 'alles']]),
			$this->catalog(['schemas' => [173], 'filters' => ['kind' => 'overig']])
		);

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotChangeTheFiltersOfACatalogueOnARestrictedSchema()

	public function testANonAdministratorCannotDeleteACatalogueOnARestrictedSchema(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$event = new ObjectDeletingEvent($this->catalog(['title' => 'Overig', 'schemas' => [173], 'filters' => ['kind' => 'overig']]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotDeleteACatalogueOnARestrictedSchema()

	public function testANonAdministratorCannotDeleteARestrictedCatalogue(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([]);
		$event = new ObjectDeletingEvent($this->catalog(['title' => 'Geheim', 'staffAccess' => ['restricted' => true]]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotDeleteARestrictedCatalogue()

	public function testANonAdministratorMayScopeACatalogueOnUnrestrictedSchemas(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([999]);
		$event = new ObjectUpdatingEvent(
			$this->catalog(['schemas' => [173, 184], 'filters' => ['kind' => 'raad']]),
			$this->catalog(['schemas' => [173]])
		);

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testANonAdministratorMayScopeACatalogueOnUnrestrictedSchemas()

	public function testAScopeChangeIsRefusedWhenTheCataloguesCannotBeRead(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn(null);
		$event = new ObjectCreatingEvent($this->catalog(['schemas' => [173]]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testAScopeChangeIsRefusedWhenTheCataloguesCannotBeRead()

	public function testAnAdministratorMayChangeTheScopeOfACatalogueOnARestrictedSchema(): void {
		$this->signIn(admin: true);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$event = new ObjectCreatingEvent($this->catalog(['schemas' => [173]]));

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testAnAdministratorMayChangeTheScopeOfACatalogueOnARestrictedSchema()

	public function testANonAdministratorCannotCoverARestrictedSchemaBySlug(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$this->catalogi->method('computeRewrittenRegistersAndSchemas')->willReturn(['schemas' => [173]]);
		$event = new ObjectCreatingEvent($this->catalog(['title' => 'Alles open', 'schemas' => ['publicatie']]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotCoverARestrictedSchemaBySlug()

	public function testANonAdministratorCannotCoverARestrictedSchemaByUuid(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$this->catalogi->method('computeRewrittenRegistersAndSchemas')->willReturn(['schemas' => [173]]);
		$event = new ObjectCreatingEvent($this->catalog(['schemas' => ['4f1c9a2e-8a43-4e57-9d4e-2b0c6a1f7e10']]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotCoverARestrictedSchemaByUuid()

	public function testAnUnresolvableSchemaEntryIsRefused(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$this->catalogi->method('computeRewrittenRegistersAndSchemas')->willThrowException(new \RuntimeException('Schema x not found.'));
		$event = new ObjectCreatingEvent($this->catalog(['schemas' => ['x']]));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testAnUnresolvableSchemaEntryIsRefused()

	public function testANonAdministratorMayCoverAnUnrestrictedSchemaBySlug(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$this->catalogi->method('computeRewrittenRegistersAndSchemas')->willReturn(['schemas' => [190]]);
		$event = new ObjectCreatingEvent($this->catalog(['schemas' => ['nieuws']]));

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testANonAdministratorMayCoverAnUnrestrictedSchemaBySlug()

	public function testANonAdministratorCannotSoftDeleteARestrictedCatalogue(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$data = ['title' => 'Raadsstukken', 'schemas' => [173], 'staffAccess' => ['restricted' => true, 'editGroups' => ['griffie']]];
		$deleted = $this->catalog($data);
		$deleted->setDeleted(['deleted' => '2026-10-30T10:00:00+00:00', 'deletedBy' => 'pieter']);
		$event = new ObjectUpdatingEvent($deleted, $this->catalog($data));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotSoftDeleteARestrictedCatalogue()

	public function testANonAdministratorCannotSoftDeleteACatalogueOnARestrictedSchema(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$data = ['title' => 'Overig', 'schemas' => [173], 'filters' => ['kind' => 'overig']];
		$deleted = $this->catalog($data);
		$deleted->setDeleted(['deleted' => '2026-10-30T10:00:00+00:00']);
		$event = new ObjectUpdatingEvent($deleted, $this->catalog($data));

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotSoftDeleteACatalogueOnARestrictedSchema()

	public function testANonAdministratorCannotRestoreARestrictedCatalogue(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([]);
		$data = ['title' => 'Raadsstukken', 'schemas' => [173], 'staffAccess' => ['restricted' => true, 'editGroups' => ['griffie']]];
		$deleted = $this->catalog($data);
		$deleted->setDeleted(['deleted' => '2026-10-30T10:00:00+00:00']);
		$event = new ObjectUpdatingEvent($this->catalog($data), $deleted);

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotRestoreARestrictedCatalogue()

	public function testANonAdministratorCannotRestoreACatalogueOntoARestrictedSchema(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$data = ['title' => 'Alles open', 'schemas' => [173]];
		$deleted = $this->catalog($data);
		$deleted->setDeleted(['deleted' => '2026-10-30T10:00:00+00:00']);
		$event = new ObjectUpdatingEvent($this->catalog($data), $deleted);

		$this->listener->handle($event);

		$this->assertTrue($event->isPropagationStopped());

	}//end testANonAdministratorCannotRestoreACatalogueOntoARestrictedSchema()

	public function testUnrestrictedLeftoverGroupsAreNotAnAccessChange(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$event = new ObjectUpdatingEvent(
			$this->catalog(['title' => 'Nieuw', 'staffAccess' => ['restricted' => false, 'editGroups' => ['griffie'], 'readGroups' => ['juridisch']]]),
			$this->catalog(['title' => 'Oud'])
		);

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testUnrestrictedLeftoverGroupsAreNotAnAccessChange()

	public function testDeletingAnUnrestrictedCatalogueWithLeftoverGroupsElsewhereIsAllowed(): void {
		$this->signIn(admin: false);
		$this->access->method('restrictedSchemaIds')->willReturn([173]);
		$event = new ObjectDeletingEvent($this->catalog(['schemas' => [190], 'staffAccess' => ['restricted' => false, 'editGroups' => ['griffie']]]));

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testDeletingAnUnrestrictedCatalogueWithLeftoverGroupsElsewhereIsAllowed()

	public function testARecomputeThatCouldNotFinishIsLoggedAsAnError(): void {
		$this->access->method('recomputeMany')->willReturn(['written' => 0, 'failed' => [173, 174]]);
		$this->logger->expects($this->once())->method('error')->with($this->stringContains('schema(s) 173, 174 after a catalogue save'));

		$this->listener->handle(new ObjectUpdatedEvent($this->catalog(['schemas' => [173]]), $this->catalog(['schemas' => [173]])));

	}//end testARecomputeThatCouldNotFinishIsLoggedAsAnError()

	public function testASavedCatalogueRecomputesItsOldAndNewSchemasInOneCall(): void {
		$recomputed = [];
		$this->access->expects($this->never())->method('recompute');
		$this->access->expects($this->once())->method('recomputeMany')->willReturnCallback(
			function (array $schemaIds) use (&$recomputed): array {
				$recomputed = array_values(array_unique($schemaIds));
				return ['written' => count($recomputed), 'failed' => []];
			}
		);

		$this->listener->handle(
			new ObjectUpdatedEvent($this->catalog(['schemas' => [173, 184]]), $this->catalog(['schemas' => [173, 190]]))
		);

		sort($recomputed);
		$this->assertSame([173, 184, 190], $recomputed);

	}//end testASavedCatalogueRecomputesItsOldAndNewSchemasInOneCall()

	public function testADeletedCatalogueRecomputesItsSchemas(): void {
		$this->access->expects($this->once())->method('recomputeMany')->with([173])->willReturn(['written' => 1, 'failed' => []]);

		$this->listener->handle(new ObjectDeletedEvent($this->catalog(['schemas' => ['173']])));

	}//end testADeletedCatalogueRecomputesItsSchemas()

	public function testThePostSaveHandlerCarriesAnAdr078Placement(): void {
		$doc = (string)(new \ReflectionMethod(CatalogAccessListener::class, 'handle'))->getDocComment();

		$this->assertMatchesRegularExpression('/@listener-placement inline correctness — \S/u', $doc);

	}//end testThePostSaveHandlerCarriesAnAdr078Placement()

	public function testAnotherSchemasSaveOrAnotherEventRecomputesNothing(): void {
		$this->access->expects($this->never())->method('recomputeMany');

		$this->listener->handle(new ObjectDeletedEvent($this->catalog(['schemas' => [173]], schema: '173')));
		$this->listener->handle(new \OCP\EventDispatcher\Event());

	}//end testAnotherSchemasSaveOrAnotherEventRecomputesNothing()

	public function testAFilterChangeOfACatalogueWithoutSchemasIsAllowed(): void {
		$this->signIn(admin: false);
		$this->access->expects($this->never())->method('restrictedSchemaIds');
		$this->catalogi->expects($this->never())->method('computeRewrittenRegistersAndSchemas');
		$event = new ObjectUpdatingEvent(
			$this->catalog(['title' => 'Raadsstukken', 'filters' => ['type' => 'besluit']]),
			$this->catalog(['title' => 'Raadsstukken', 'filters' => ['type' => 'brief']])
		);

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testAFilterChangeOfACatalogueWithoutSchemasIsAllowed()

	public function testAGroupListThatIsNotAListCountsAsNoGroups(): void {
		$this->signIn(admin: false);
		$event = new ObjectUpdatingEvent(
			$this->catalog(['title' => 'Nieuw', 'staffAccess' => ['restricted' => true, 'readGroups' => 'griffie', 'editGroups' => ['woo-team']]]),
			$this->catalog(['title' => 'Oud', 'staffAccess' => ['restricted' => true, 'editGroups' => ['woo-team']]])
		);

		$this->listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());

	}//end testAGroupListThatIsNotAListCountsAsNoGroups()

	/**
	 * Staff access reads as one comparable shape: effective groups only, sorted, as strings.
	 *
	 * @return void
	 */
	public function testStaffAccessNormalisesToOneComparableShape(): void {
		$method = new \ReflectionMethod(CatalogAccessListener::class, 'normalise');

		$unrestricted = ['restricted' => false, 'readGroups' => [], 'editGroups' => []];
		$this->assertSame($unrestricted, $method->invoke($this->listener, null));
		$this->assertSame($unrestricted, $method->invoke($this->listener, ['restricted' => false, 'readGroups' => ['a']]));
		$this->assertSame(
			['restricted' => true, 'readGroups' => ['1', 'a', 'b'], 'editGroups' => []],
			$method->invoke($this->listener, ['restricted' => true, 'readGroups' => ['b', 1, 'a'], 'editGroups' => 'x'])
		);
		$this->assertSame(
			['restricted' => true, 'readGroups' => [], 'editGroups' => ['z', 'zz']],
			$method->invoke($this->listener, ['restricted' => true, 'editGroups' => ['zz', 'z']])
		);

	}//end testStaffAccessNormalisesToOneComparableShape()
}//end class
