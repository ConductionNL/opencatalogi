<?php

/**
 * Unit tests for the scope and answers of a listing delete.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Controller\ListingDeletion;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A listing is deleted only inside the configured register and schema.
 *
 * @covers \OCA\OpenCatalogi\Controller\ListingDeletion
 */
class ListingDeletionTest extends TestCase {

	private IAppConfig&MockObject $config;

	private LoggerInterface&MockObject $logger;

	private ListingDeletion $deletion;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->deletion = new ListingDeletion(
			$this->config,
			$this->createMock(OpenRegisterLookupInterface::class),
			$l10n,
			$this->logger
		);
	}

	/**
	 * Configure the stored listing register and schema.
	 *
	 * @param string $register The register.
	 * @param string $schema The schema.
	 */
	private function configured(string $register, string $schema): void {
		$this->config->method('getValueString')->willReturnMap([
			['opencatalogi', 'listing_register', '', false, $register],
			['opencatalogi', 'listing_schema', '', false, $schema],
		]);
	}

	public function testTheScopeIsTheConfiguredRegisterAndSchema(): void {
		$this->configured('reg-1', 'sch-1');

		$scope = $this->deletion->scope();

		$this->assertNotNull($scope);
		$this->assertSame('reg-1', $scope->register);
		$this->assertSame('sch-1', $scope->schema);
	}

	public function testThereIsNoScopeWhenEitherSideIsNotConfigured(): void {
		foreach ([['', 'sch-1'], ['reg-1', ''], ['', '']] as [$register, $schema]) {
			$config = $this->createMock(IAppConfig::class);
			$config->method('getValueString')->willReturnMap([
				['opencatalogi', 'listing_register', '', false, $register],
				['opencatalogi', 'listing_schema', '', false, $schema],
			]);
			$deletion = new ListingDeletion($config, $this->createMock(OpenRegisterLookupInterface::class), $this->createMock(IL10N::class));

			$this->assertNull($deletion->scope());
		}
	}

	public function testAScopelessDeleteIsRefusedWithAConflictAndLogged(): void {
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('Refusing scope-less delete'), ['id' => 'abc']);

		$response = $this->deletion->scopelessRefusal('abc');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertStringContainsString('not configured', $response->getData()['message']);
	}

	public function testARemovedListingAnswersSuccess(): void {
		$response = $this->deletion->response(true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['success' => true, 'message' => 'Listing removed'], $response->getData());
	}

	public function testAListingThatWasNotThereAnswersNotFound(): void {
		$response = $this->deletion->response(false);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['success' => false, 'message' => 'Listing not found'], $response->getData());
	}
}//end class
