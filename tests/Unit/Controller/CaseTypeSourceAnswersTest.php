<?php

/**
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
 * Unit tests for the case type source answers.
 *
 * @covers \OCA\OpenCatalogi\Controller\CaseTypeSourceAnswers
 */
class CaseTypeSourceAnswersTest extends TestCase {

	/**
	 * The case type importer.
	 *
	 * @var MockObject&CaseTypeCatalogueServiceInterface
	 */
	private MockObject $service;

	/**
	 * The answers under test.
	 *
	 * @var CaseTypeSourceAnswers
	 */
	private CaseTypeSourceAnswers $answers;

	/**
	 * Build the answers over a mocked importer and a pass-through translator.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = $this->createMock(CaseTypeCatalogueServiceInterface::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$this->answers = new CaseTypeSourceAnswers(caseTypeService: $this->service, l10n: $l10n);
	}//end setUp()

	/**
	 * The definition read from the source is returned as it is.
	 *
	 * @return void
	 */
	public function testTheImportedDefinitionIsReturned(): void {
		$this->service->expects($this->once())->method('importDefinition')->with('src', 'ext-1')->willReturn(['name' => 'Permit']);

		$this->assertSame(['name' => 'Permit'], $this->answers->importedDefinition(source: ['sourceId' => 'src', 'externalId' => 'ext-1']));
	}//end testTheImportedDefinitionIsReturned()

	/**
	 * An unreachable source answers a 502 that says why, not an empty definition.
	 *
	 * @return void
	 */
	public function testAnUnreachableSourceAnswersBadGateway(): void {
		$this->service->method('importDefinition')->willThrowException(new ExternalCatalogueUnreachableException('timeout'));

		$response = $this->answers->importedDefinition(source: ['sourceId' => 'src', 'externalId' => 'ext-1']);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame('external-catalogue-unreachable', $response->getData()['error']);
		$this->assertSame('timeout', $response->getData()['detail']);
		$this->assertSame('The external catalogue could not be reached, so nothing is known about it right now.', $response->getData()['message']);
	}//end testAnUnreachableSourceAnswersBadGateway()

	/**
	 * A definition that was not imported gets the caller's refusal body with a 400, and the source is not asked.
	 *
	 * @return void
	 */
	public function testADefinitionThatWasNotImportedIsRefused(): void {
		$this->service->expects($this->never())->method('diffAgainstSource');
		$refusal = ['error' => 'not-imported'];

		foreach ([[], ['source' => 'text'], ['source' => ['sourceId' => '']], ['source' => ['externalId' => 'x']]] as $local) {
			$response = $this->answers->importedDiff(local: $local, refusal: $refusal);

			$this->assertInstanceOf(JSONResponse::class, $response);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame($refusal, $response->getData());
		}
	}//end testADefinitionThatWasNotImportedIsRefused()

	/**
	 * An imported definition is compared with its source, using the source id and external id it names.
	 *
	 * @return void
	 */
	public function testAnImportedDefinitionIsComparedWithItsSource(): void {
		$local = ['name' => 'Permit', 'source' => ['sourceId' => 'src', 'externalId' => 'ext-1']];
		$this->service->expects($this->once())->method('diffAgainstSource')->with($local, 'src', 'ext-1')->willReturn(['changed' => ['name']]);

		$this->assertSame(['changed' => ['name']], $this->answers->importedDiff(local: $local, refusal: []));
	}//end testAnImportedDefinitionIsComparedWithItsSource()

	/**
	 * A source without an external id is compared with an empty one, and an unreachable source answers 502.
	 *
	 * @return void
	 */
	public function testAMissingExternalIdIsEmptyAndAnUnreachableSourceIsBadGateway(): void {
		$local = ['source' => ['sourceId' => 'src']];
		$this->service->expects($this->once())->method('diffAgainstSource')->with($local, 'src', '')
			->willThrowException(new ExternalCatalogueUnreachableException('down'));

		$response = $this->answers->importedDiff(local: $local, refusal: []);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame('down', $response->getData()['detail']);
	}//end testAMissingExternalIdIsEmptyAndAnUnreachableSourceIsBadGateway()
}//end class
