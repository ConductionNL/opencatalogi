<?php

/**
 * Unit tests for ListingDeletion.
 *
 * Pins how a listing delete is scoped and answered: the configured listing
 * register and schema as the delete target, no target when either is
 * missing, the 409 refusal of a delete without a scope, the delete handed to
 * OpenRegister inside that scope, and the 200 and 404 answers.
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

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Controller\ListingDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * How a listing delete is scoped and answered.
 */
#[CoversClass(ListingDeletion::class)]
class ListingDeletionTest extends TestCase {

	/**
	 * The app configuration.
	 *
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $config;

	/**
	 * The OpenRegister lookup.
	 *
	 * @var OpenRegisterLookupInterface&MockObject
	 */
	private OpenRegisterLookupInterface&MockObject $registers;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The class under test.
	 *
	 * @var ListingDeletion
	 */
	private ListingDeletion $deletion;

	/**
	 * Build the deletion over mocked collaborators and a marking translator.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->config    = $this->createMock(originalClassName: IAppConfig::class);
		$this->registers = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$this->logger    = $this->createMock(originalClassName: LoggerInterface::class);
		$l10n            = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => 'T:' . $text);
		$this->deletion = new ListingDeletion(
			config: $this->config,
			registers: $this->registers,
			l10n: $l10n,
			logger: $this->logger
		);
	}//end setUp()

	/**
	 * Answer the two listing config keys with the given values.
	 *
	 * @param string $register The listing register.
	 * @param string $schema   The listing schema.
	 *
	 * @return void
	 */
	private function configure(string $register, string $schema): void {
		$this->config->method('getValueString')->willReturnMap(
			[
				['opencatalogi', 'listing_register', '', false, $register],
				['opencatalogi', 'listing_schema', '', false, $schema],
			]
		);
	}//end configure()

	/**
	 * The configured register and schema are the delete target.
	 *
	 * @return void
	 */
	public function testScopeIsTheConfiguredListingRegisterAndSchema(): void {
		$this->configure(register: '7', schema: 'listing');

		$target = $this->deletion->scope();

		$this->assertInstanceOf(expected: ObjectFindTarget::class, actual: $target);
		$this->assertSame(expected: '7', actual: $target->register);
		$this->assertSame(expected: 'listing', actual: $target->schema);
	}//end testScopeIsTheConfiguredListingRegisterAndSchema()

	/**
	 * Configurations that leave the delete without a scope.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function incompleteScopes(): array {
		return [
			'nothing configured' => ['', ''],
			'no register'        => ['', 'listing'],
			'no schema'          => ['7', ''],
		];
	}//end incompleteScopes()

	/**
	 * A missing register or schema leaves no target, so nothing is deleted unscoped.
	 *
	 * @param string $register The listing register.
	 * @param string $schema   The listing schema.
	 *
	 * @return void
	 */
	#[DataProvider('incompleteScopes')]
	public function testScopeIsNullWhenTheRegisterOrSchemaIsMissing(string $register, string $schema): void {
		$this->configure(register: $register, schema: $schema);

		$this->assertNull(actual: $this->deletion->scope());
	}//end testScopeIsNullWhenTheRegisterOrSchemaIsMissing()

	/**
	 * A delete without a scope is refused with 409 and a translated message, and logged with its id.
	 *
	 * @return void
	 */
	public function testScopelessRefusalAnswersConflictAndLogsTheId(): void {
		$this->logger->expects($this->once())
			->method('warning')
			->with($this->stringContains(string: 'Refusing scope-less delete'), ['id' => 'abc']);

		$response = $this->deletion->scopelessRefusal(id: 'abc');

		$this->assertSame(expected: 409, actual: $response->getStatus());
		$this->assertSame(
			expected: ['message' => 'T:Listing register/schema is not configured. Run the setup wizard.'],
			actual: $response->getData()
		);
	}//end testScopelessRefusalAnswersConflictAndLogsTheId()

	/**
	 * The delete goes to OpenRegister for the uuid inside the given target, and its result is returned.
	 *
	 * @return void
	 */
	public function testDeleteInScopeDeletesTheUuidInsideTheTarget(): void {
		$service = new class {

			/**
			 * The deletions asked for.
			 *
			 * @var list<ObjectDeletion>
			 */
			public array $deletions = [];

			/**
			 * Record the deletion.
			 *
			 * @param ObjectDeletion $deletion The deletion.
			 *
			 * @return bool Removed.
			 */
			public function deleteObject(ObjectDeletion $deletion): bool {
				$this->deletions[] = $deletion;
				return true;
			}//end deleteObject()
		};
		$this->registers->method('installedObjectService')->willReturn($service);
		$target = new ObjectFindTarget(register: '7', schema: 'listing');

		$result = $this->deletion->deleteInScope(uuid: 'uuid-1', target: $target);

		$this->assertTrue(condition: $result);
		$this->assertCount(expectedCount: 1, haystack: $service->deletions);
		$this->assertSame(expected: 'uuid-1', actual: $service->deletions[0]->uuid);
		$this->assertSame(expected: $target, actual: $service->deletions[0]->target);
		$this->assertTrue(condition: $service->deletions[0]->isScoped());
	}//end testDeleteInScopeDeletesTheUuidInsideTheTarget()

	/**
	 * A removed listing answers 200 with success and a message.
	 *
	 * @return void
	 */
	public function testResponseForARemovedListingIsOk(): void {
		$response = $this->deletion->response(removed: true);

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: ['success' => true, 'message' => 'T:Listing removed'], actual: $response->getData());
	}//end testResponseForARemovedListingIsOk()

	/**
	 * A listing that was not removed answers 404 in the same shape.
	 *
	 * @return void
	 */
	public function testResponseForAListingNotRemovedIsNotFound(): void {
		$response = $this->deletion->response(removed: false);

		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertSame(expected: ['success' => false, 'message' => 'T:Listing not found'], actual: $response->getData());
	}//end testResponseForAListingNotRemovedIsNotFound()
}//end class
