<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the scoped listing delete.
 *
 * @covers \OCA\OpenCatalogi\Controller\ListingDeletion
 */
class ListingDeletionTest extends TestCase {

	/**
	 * Build the deletion over a config of the given listing keys.
	 *
	 * @param array<string, string>    $keys    The config values by key.
	 * @param object|null              $service The object service the lookup hands out.
	 * @param LoggerInterface|null     $logger  The logger.
	 *
	 * @return ListingDeletion The deletion.
	 */
	private function deletion(array $keys = [], ?object $service = null, ?LoggerInterface $logger = null): ListingDeletion {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($keys[$key] ?? $default)
		);
		$registers = $this->createMock(OpenRegisterLookupInterface::class);
		$registers->method('installedObjectService')->willReturn($service);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);

		return new ListingDeletion(config: $config, registers: $registers, l10n: $l10n, logger: $logger);
	}//end deletion()

	/**
	 * The scope is the configured register and schema, and nothing when either is missing.
	 *
	 * @return void
	 */
	public function testTheScopeNeedsBothKeys(): void {
		$scope = $this->deletion(keys: ['listing_register' => '3', 'listing_schema' => '9'])->scope();
		$this->assertInstanceOf(ObjectFindTarget::class, $scope);
		$this->assertSame('3', $scope->register);
		$this->assertSame('9', $scope->schema);

		$this->assertNull($this->deletion(keys: ['listing_register' => '3'])->scope());
		$this->assertNull($this->deletion(keys: ['listing_schema' => '9'])->scope());
		$this->assertNull($this->deletion()->scope());
	}//end testTheScopeNeedsBothKeys()

	/**
	 * Without a scope the delete is refused with a 409 and a warning that names the listing.
	 *
	 * @return void
	 */
	public function testAScopelessDeleteIsRefusedWithAConflict(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('Refusing scope-less delete'), ['id' => 'abc']);

		$response = $this->deletion(logger: $logger)->scopelessRefusal(id: 'abc');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'Listing register/schema is not configured. Run the setup wizard.'], $response->getData());
	}//end testAScopelessDeleteIsRefusedWithAConflict()

	/**
	 * The delete goes to the object service with the uuid and the listing scope.
	 *
	 * @return void
	 */
	public function testTheDeleteIsSentWithTheUuidAndTheScope(): void {
		if (class_exists(ObjectDeletion::class) === false) {
			$this->markTestSkipped('OpenRegister ObjectDeletion is not available.');
		}

		$service = new class {
			/** @var array<int, ObjectDeletion> */
			public array $asked = [];

			/**
			 * Record the deletion and report it done.
			 *
			 * @param ObjectDeletion $deletion The deletion.
			 *
			 * @return bool True.
			 */
			public function deleteObject(ObjectDeletion $deletion): bool {
				$this->asked[] = $deletion;
				return true;
			}
		};
		$target = new ObjectFindTarget(register: '3', schema: '9');

		$answer = $this->deletion(service: $service)->deleteInScope(uuid: 'u-1', target: $target);

		$this->assertTrue($answer);
		$this->assertCount(1, $service->asked);
		$this->assertSame('u-1', $service->asked[0]->uuid);
		$this->assertSame($target, $service->asked[0]->target);
	}//end testTheDeleteIsSentWithTheUuidAndTheScope()

	/**
	 * A removed listing answers 200 with a success message, any other result a 404.
	 *
	 * @return void
	 */
	public function testTheAnswerIsOkWhenRemovedAndNotFoundOtherwise(): void {
		$deletion = $this->deletion();

		$removed = $deletion->response(removed: true);
		$this->assertSame(Http::STATUS_OK, $removed->getStatus());
		$this->assertSame(['success' => true, 'message' => 'Listing removed'], $removed->getData());

		$missing = $deletion->response(removed: false);
		$this->assertSame(Http::STATUS_NOT_FOUND, $missing->getStatus());
		$this->assertSame(['success' => false, 'message' => 'Listing not found'], $missing->getData());
	}//end testTheAnswerIsOkWhenRemovedAndNotFoundOtherwise()
}//end class
