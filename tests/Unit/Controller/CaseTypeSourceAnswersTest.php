<?php

/**
 * Unit tests for the answers a case type import gives when its source is read.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\CaseTypeCatalogueServiceInterface;
use OCA\OpenCatalogi\Controller\CaseTypeSourceAnswers;
use OCA\OpenCatalogi\Service\Catalogue\ExternalCatalogueUnreachableException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A definition is read from its source, or the refusal says why it could not be.
 *
 * @covers \OCA\OpenCatalogi\Controller\CaseTypeSourceAnswers
 */
class CaseTypeSourceAnswersTest extends TestCase {

	private CaseTypeCatalogueServiceInterface&MockObject $service;

	private CaseTypeSourceAnswers $answers;

	protected function setUp(): void {
		$this->service = $this->createMock(CaseTypeCatalogueServiceInterface::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->answers = new CaseTypeSourceAnswers($this->service, $l10n);
	}

	public function testTheImportedDefinitionIsPassedThrough(): void {
		$this->service->expects($this->once())
			->method('importDefinition')
			->with('src-1', 'ext-9')
			->willReturn(['id' => 'ext-9']);

		$this->assertSame(['id' => 'ext-9'], $this->answers->importedDefinition(['sourceId' => 'src-1', 'externalId' => 'ext-9']));
	}

	public function testAnUnreachableCatalogueAnswersBadGatewayWithItsDetail(): void {
		$this->service->method('importDefinition')->willThrowException(new ExternalCatalogueUnreachableException('timeout'));

		$response = $this->answers->importedDefinition(['sourceId' => 's', 'externalId' => 'e']);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame('external-catalogue-unreachable', $response->getData()['error']);
		$this->assertSame('timeout', $response->getData()['detail']);
	}

	public function testADefinitionWithoutASourceIsRefusedWithTheGivenBody(): void {
		$this->service->expects($this->never())->method('diffAgainstSource');

		foreach ([[], ['source' => []], ['source' => ['sourceId' => '']], ['source' => 'text']] as $local) {
			$response = $this->answers->importedDiff($local, ['error' => 'not-imported']);

			$this->assertInstanceOf(JSONResponse::class, $response);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame(['error' => 'not-imported'], $response->getData());
		}
	}

	public function testAnImportedDefinitionIsComparedWithItsSource(): void {
		$local = ['source' => ['sourceId' => 'src-1', 'externalId' => 'ext-9']];
		$this->service->expects($this->once())
			->method('diffAgainstSource')
			->with($local, 'src-1', 'ext-9')
			->willReturn(['changed' => ['title']]);

		$this->assertSame(['changed' => ['title']], $this->answers->importedDiff($local, []));
	}

	public function testAMissingExternalIdIsComparedAsEmptyText(): void {
		$local = ['source' => ['sourceId' => 'src-1']];
		$this->service->expects($this->once())
			->method('diffAgainstSource')
			->with($local, 'src-1', '')
			->willReturn([]);

		$this->assertSame([], $this->answers->importedDiff($local, []));
	}

	public function testAnUnreachableSourceDuringTheDiffAnswersBadGateway(): void {
		$this->service->method('diffAgainstSource')->willThrowException(new ExternalCatalogueUnreachableException('down'));

		$response = $this->answers->importedDiff(['source' => ['sourceId' => 's']], []);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame('down', $response->getData()['detail']);
	}
}//end class
