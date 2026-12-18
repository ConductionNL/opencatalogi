<?php

/**
 * Unit tests for GrantCapabilitiesToDelegatedAdmins.
 *
 * @category Test
 * @package  Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\GrantCapabilitiesToDelegatedAdmins;
use OCA\OpenCatalogi\Service\CapabilityRights;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\App\IAppManager;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The groups delegated the admin section keep every capability on upgrade (REQ-WAB-004).
 */
#[CoversClass(GrantCapabilitiesToDelegatedAdmins::class)]
#[UsesClass(CapabilityRights::class)]
class GrantCapabilitiesToDelegatedAdminsTest extends TestCase {

	/**
	 * The query parameters asked, to prove the delegation is read for this app's section.
	 *
	 * @var array<int, mixed>
	 */
	private array $parameters = [];

	/**
	 * A database answering the given delegated groups.
	 *
	 * @param array<int,string> $groups The group ids.
	 *
	 * @return IDBConnection The database.
	 */
	private function db(array $groups): IDBConnection {
		$rows   = array_map(static fn (string $g): array => ['group_id' => $g], $groups);
		$rows[] = false;
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnOnConsecutiveCalls(...$rows);

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('class = :p');

		$query = $this->createMock(IQueryBuilder::class);
		$query->method('select')->willReturnSelf();
		$query->method('from')->willReturnCallback(
			function (string $table) use ($query): IQueryBuilder {
				$this->parameters[] = $table;
				return $query;
			}
		);
		$query->method('where')->willReturnSelf();
		$query->method('expr')->willReturn($expr);
		$query->method('createNamedParameter')->willReturnCallback(
			function (mixed $value): string {
				$this->parameters[] = $value;
				return ':p';
			}
		);
		$query->method('executeQuery')->willReturn($result);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($query);

		return $db;

	}//end db()

	/**
	 * The step over the given groups and catalog schema mapper.
	 *
	 * @param array<int,string> $groups The delegated groups.
	 * @param SchemaMapper      $mapper The mapper.
	 * @param bool              $or     Whether OpenRegister is enabled.
	 *
	 * @return GrantCapabilitiesToDelegatedAdmins The step.
	 */
	private function step(array $groups, SchemaMapper $mapper, bool $or = true): GrantCapabilitiesToDelegatedAdmins {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn($or);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\OpenRegister\Db\SchemaMapper')->willReturn($mapper);

		return new GrantCapabilitiesToDelegatedAdmins($apps, $this->db($groups), $container);

	}//end step()

	/**
	 * A catalog schema without an authorization block is granted from an empty one.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 *
	 * @return void
	 */
	public function testASchemaWithoutAnAuthorizationBlockIsGrantedFromNothing(): void {
		$schema = new Schema();
		$schema->setSlug('catalog');

		$mapper = $this->createMock(originalClassName: SchemaMapper::class);
		$mapper->method('find')->willReturn($schema);
		$mapper->expects($this->once())->method('update')->with($schema);

		$this->step(groups: ['woo-beheer'], mapper: $mapper)->run($this->createMock(originalClassName: IOutput::class));

		$this->assertSame(expected: array_keys(CapabilityRights::VERBS), actual: array_keys($schema->getAuthorization()));
	}

	/**
	 * Every verb lists the delegated groups; other keys and existing grants are kept.
	 *
	 * @return void
	 */
	public function testTheDelegatedGroupsGetEveryRight(): void {
		$schema = new Schema();
		$schema->setSlug('catalog');
		$schema->setAuthorization(['read' => ['public'], 'openInspection' => ['ter-inzage']]);

		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->method('find')->with('catalog')->willReturn($schema);
		$mapper->expects($this->once())->method('update')->with($schema);

		$this->step(['woo-beheer', 'woo-beheer'], $mapper)->run($this->createMock(IOutput::class));

		$authorization = $schema->getAuthorization();
		$this->assertSame(['public'], $authorization['read']);
		$this->assertSame(['ter-inzage', 'woo-beheer'], $authorization['openInspection']);
		foreach (array_keys(CapabilityRights::VERBS) as $verb) {
			$this->assertContains('woo-beheer', $authorization[$verb], $verb);
		}

		$this->assertSame(['authorized_groups', 'OCA\OpenCatalogi\Settings\OpenCatalogiAdmin'], $this->parameters);

	}//end testTheDelegatedGroupsGetEveryRight()

	/**
	 * A second run writes nothing.
	 *
	 * @return void
	 */
	public function testItIsIdempotent(): void {
		$complete = GrantCapabilitiesToDelegatedAdmins::granted(authorization: ['read' => ['public']], groups: ['woo-beheer']);
		$schema   = new Schema();
		$schema->setAuthorization($complete);

		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->method('find')->willReturn($schema);
		$mapper->expects($this->never())->method('update');

		$this->step(['woo-beheer'], $mapper)->run($this->createMock(IOutput::class));

		$this->assertSame($complete, $schema->getAuthorization());

	}//end testItIsIdempotent()

	/**
	 * No delegation, no OpenRegister, or a failing mapper: nothing is written and the upgrade goes on.
	 *
	 * @return void
	 */
	public function testNothingIsWrittenWithoutDelegationOrOpenRegister(): void {
		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->expects($this->never())->method('update');
		$this->step([], $mapper)->run($this->createMock(IOutput::class));
		$this->step(['woo-beheer'], $mapper, false)->run($this->createMock(IOutput::class));

		$failing = $this->createMock(SchemaMapper::class);
		$failing->method('find')->willThrowException(new \RuntimeException('gone'));
		$failing->expects($this->never())->method('update');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('could not be granted'));
		$this->step(['woo-beheer'], $failing)->run($output);

	}//end testNothingIsWrittenWithoutDelegationOrOpenRegister()

	/**
	 * The step is registered in appinfo/info.xml, after InitializeSettings.
	 *
	 * @return void
	 */
	public function testItIsRegistered(): void {
		$xml   = (string) file_get_contents(__DIR__.'/../../../appinfo/info.xml');
		$init  = strpos($xml, '<step>OCA\OpenCatalogi\Repair\InitializeSettings</step>');
		$grant = strpos($xml, '<step>OCA\OpenCatalogi\Repair\GrantCapabilitiesToDelegatedAdmins</step>');

		$this->assertIsInt($grant);
		$this->assertIsInt($init);
		$this->assertGreaterThan($init, $grant);

	}//end testItIsRegistered()

	/**
	 * The step names itself for the upgrade output.
	 *
	 * @return void
	 */
	public function testItNamesItself(): void {
		$this->assertSame(
			'Grant the capability rights to the groups delegated the OpenCatalogi admin section',
			$this->step([], $this->createMock(SchemaMapper::class))->getName()
		);

	}//end testItNamesItself()

	/**
	 * A schema whose authorization is not an array is granted from an empty block.
	 *
	 * @return void
	 */
	public function testANonArrayAuthorizationIsGrantedFromNothing(): void {
		$schema = new class {
			/** @var mixed */
			public mixed $authorization = null;
			public function getAuthorization(): mixed {
				return $this->authorization;
			}
			public function setAuthorization(mixed $value): void {
				$this->authorization = $value;
			}
		};
		$mapper = new class ($schema) {
			public int $updates = 0;
			public function __construct(public object $schema) {
			}
			public function find(string $slug): object {
				return $this->schema;
			}
			public function update(object $schema): void {
				$this->updates++;
			}
		};

		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($mapper);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Capability rights granted to 1 delegated group(s)');

		(new GrantCapabilitiesToDelegatedAdmins($apps, $this->db(['woo-beheer']), $container))->run($output);

		$this->assertSame(1, $mapper->updates);
		$this->assertSame(array_keys(CapabilityRights::VERBS), array_keys($schema->authorization));

	}//end testANonArrayAuthorizationIsGrantedFromNothing()

	/**
	 * A verb whose grant is not a list is replaced by the delegated groups.
	 *
	 * @return void
	 */
	public function testANonListGrantIsReplacedByTheGroups(): void {
		$verb    = array_keys(CapabilityRights::VERBS)[0];
		$granted = GrantCapabilitiesToDelegatedAdmins::granted(authorization: [$verb => 'everyone'], groups: ['woo-beheer']);

		$this->assertSame(['woo-beheer'], $granted[$verb]);

	}//end testANonListGrantIsReplacedByTheGroups()
}//end class
