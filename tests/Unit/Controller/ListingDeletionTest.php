<?php

/**
 * Unit tests for ListingDeletion.
 *
 * Covers the configured listing scope, the refusal when it is missing, the
 * delete that stays inside the scope and the answer to a delete.
 *
 * @category Test
 * @package  Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Controller\ListingDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for ListingDeletion.
 */
class ListingDeletionTest extends TestCase {

	private IAppConfig|MockObject $config;

	private OpenRegisterLookupInterface|MockObject $registers;

	private LoggerInterface|MockObject $logger;

	/**
	 * Build the unit with a config that answers from `$values` and an l10n that returns the English text.
	 *
	 * @param array<string,string> $values The configured values by key.
	 *
	 * @return ListingDeletion
	 */
	private function deletion(array $values=[]): ListingDeletion {
		$this->config    = $this->createMock(IAppConfig::class);
		$this->registers = $this->createMock(OpenRegisterLookupInterface::class);
		$this->logger    = $this->createMock(LoggerInterface::class);
		$l10n            = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default): string => ($values[$key] ?? $default)
		);

		return new ListingDeletion(config: $this->config, registers: $this->registers, l10n: $l10n, logger: $this->logger);
	}//end deletion()

	/**
	 * The scope is the configured register and schema.
	 *
	 * @return void
	 */
	public function testScopeIsTheConfiguredRegisterAndSchema(): void {
		$target = $this->deletion(['listing_register' => 'listings', 'listing_schema' => 'listing'])->scope();

		$this->assertInstanceOf(ObjectFindTarget::class, $target);
		$this->assertSame('listings', $target->register);
		$this->assertSame('listing', $target->schema);
	}//end testScopeIsTheConfiguredRegisterAndSchema()

	/**
	 * With the register or the schema missing there is no scope.
	 *
	 * @return void
	 */
	public function testScopeIsNullWhenEitherKeyIsMissing(): void {
		$this->assertNull($this->deletion(['listing_register' => 'listings'])->scope());
		$this->assertNull($this->deletion(['listing_schema' => 'listing'])->scope());
		$this->assertNull($this->deletion()->scope());
	}//end testScopeIsNullWhenEitherKeyIsMissing()

	/**
	 * A delete without a scope is refused with a 409 and logged with the listing id.
	 *
	 * @return void
	 */
	public function testScopelessRefusalIsAConflictAndIsLogged(): void {
		$deletion = $this->deletion();
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('Refusing scope-less delete'), ['id' => 'abc']);

		$response = $deletion->scopelessRefusal(id: 'abc');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'Listing register/schema is not configured. Run the setup wizard.'], $response->getData());
	}//end testScopelessRefusalIsAConflictAndIsLogged()

	/**
	 * A removed listing answers 200 with success and a message.
	 *
	 * @return void
	 */
	public function testResponseWhenRemoved(): void {
		$response = $this->deletion()->response(removed: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['success' => true, 'message' => 'Listing removed'], $response->getData());
	}//end testResponseWhenRemoved()

	/**
	 * A listing that was not removed answers 404 with the same shape.
	 *
	 * @return void
	 */
	public function testResponseWhenNotRemoved(): void {
		$response = $this->deletion()->response(removed: false);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['success' => false, 'message' => 'Listing not found'], $response->getData());
	}//end testResponseWhenNotRemoved()

	/**
	 * The delete goes to the installed object service with the uuid and the scope, and returns its answer.
	 *
	 * @return void
	 */
	public function testDeleteInScopePassesTheUuidAndTargetToTheObjectService(): void {
		if (class_exists(ObjectDeletion::class) === false) {
			$this->markTestSkipped('OpenRegister is not installed: ObjectDeletion is not available.');
		}

		$target  = new ObjectFindTarget(register: 'listings', schema: 'listing');
		$service = new class {
			/** @var array<int,object> */
			public array $received = [];

			public function deleteObject(object $deletion): bool {
				$this->received[] = $deletion;
				return true;
			}
		};
		$deletion = $this->deletion();
		$this->registers->method('installedObjectService')->willReturn($service);

		$this->assertTrue($deletion->deleteInScope(uuid: 'u-1', target: $target));
		$this->assertCount(1, $service->received);
		$this->assertSame('u-1', $service->received[0]->uuid);
		$this->assertSame($target, $service->received[0]->target);
	}//end testDeleteInScopePassesTheUuidAndTargetToTheObjectService()
}//end class
