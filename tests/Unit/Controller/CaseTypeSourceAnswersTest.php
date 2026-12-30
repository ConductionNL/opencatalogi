<?php

/**
 * Unit tests for CaseTypeSourceAnswers.
 *
 * Pins what the service catalogue controller answers for a case type's
 * external source: the imported definition, the difference against the
 * source, the 400 refusal for a definition that was never imported, and the
 * 502 when the external catalogue cannot be reached.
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
 * @spec openspec/changes/published-service-and-case-type-catalogue/specs/published-service-and-case-type-catalogue/spec.md#requirement-case-types-are-imported-from-a-published-external-catalogue-and-resynchronised-req-psc-103
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\CaseTypeCatalogueServiceInterface;
use OCA\OpenCatalogi\Controller\CaseTypeSourceAnswers;
use OCA\OpenCatalogi\Service\Catalogue\ExternalCatalogueUnreachableException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * What the external source of a case type answers, case by case.
 */
#[CoversClass(CaseTypeSourceAnswers::class)]
class CaseTypeSourceAnswersTest extends TestCase {

	/**
	 * The case type importer.
	 *
	 * @var CaseTypeCatalogueServiceInterface&MockObject
	 */
	private CaseTypeCatalogueServiceInterface&MockObject $service;

	/**
	 * The class under test.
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
		$this->service = $this->createMock(originalClassName: CaseTypeCatalogueServiceInterface::class);
		$l10n          = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => 'T:' . $text);
		$this->answers = new CaseTypeSourceAnswers(caseTypeService: $this->service, l10n: $l10n);
	}//end setUp()

	/**
	 * The imported definition is the importer's answer, asked with the given ids.
	 *
	 * @return void
	 */
	public function testImportedDefinitionReturnsTheImportersDefinition(): void {
		$definition = ['identifier' => 'vergunning', 'title' => 'Omgevingsvergunning'];
		$this->service->expects($this->once())
			->method('importDefinition')
			->with('vng', 'ext-1')
			->willReturn($definition);

		$answer = $this->answers->importedDefinition(source: ['sourceId' => 'vng', 'externalId' => 'ext-1']);

		$this->assertSame(expected: $definition, actual: $answer);
	}//end testImportedDefinitionReturnsTheImportersDefinition()

	/**
	 * An unreachable catalogue on import answers 502 with the reason, not an empty list.
	 *
	 * @return void
	 */
	public function testImportedDefinitionAnswersBadGatewayWhenTheSourceIsUnreachable(): void {
		$this->service->method('importDefinition')
			->willThrowException(new ExternalCatalogueUnreachableException('connection refused'));

		$answer = $this->answers->importedDefinition(source: ['sourceId' => 'vng', 'externalId' => 'ext-1']);

		$this->assertUnreachable(answer: $answer, detail: 'connection refused');
	}//end testImportedDefinitionAnswersBadGatewayWhenTheSourceIsUnreachable()

	/**
	 * Definitions that were never imported, each with no usable source id.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function notImported(): array {
		return [
			'no source'            => [['identifier' => 'local-only']],
			'source is not a list' => [['identifier' => 'x', 'source' => 'vng']],
			'source without id'    => [['identifier' => 'x', 'source' => ['sourceId' => '', 'externalId' => 'e']]],
			'source id missing'    => [['identifier' => 'x', 'source' => ['externalId' => 'e']]],
		];
	}//end notImported()

	/**
	 * A definition that was never imported is refused with 400 and the given body, and the source is not asked.
	 *
	 * @param array<string, mixed> $local The local definition.
	 *
	 * @return void
	 */
	#[DataProvider('notImported')]
	public function testImportedDiffRefusesADefinitionThatWasNotImported(array $local): void {
		$this->service->expects($this->never())->method('diffAgainstSource');
		$refusal = ['error' => 'not-imported'];

		$answer = $this->answers->importedDiff(local: $local, refusal: $refusal);

		$this->assertInstanceOf(expected: JSONResponse::class, actual: $answer);
		$this->assertSame(expected: 400, actual: $answer->getStatus());
		$this->assertSame(expected: $refusal, actual: $answer->getData());
	}//end testImportedDiffRefusesADefinitionThatWasNotImported()

	/**
	 * An imported definition is diffed against its own source and external id.
	 *
	 * @return void
	 */
	public function testImportedDiffAsksTheSourceTheDefinitionCameFrom(): void {
		$local = ['identifier' => 'vergunning', 'source' => ['sourceId' => 'vng', 'externalId' => 'ext-1']];
		$diff  = ['title' => ['local' => 'A', 'source' => 'B']];
		$this->service->expects($this->once())
			->method('diffAgainstSource')
			->with($local, 'vng', 'ext-1')
			->willReturn($diff);

		$this->assertSame(expected: $diff, actual: $this->answers->importedDiff(local: $local, refusal: ['error' => 'x']));
	}//end testImportedDiffAsksTheSourceTheDefinitionCameFrom()

	/**
	 * An imported definition without an external id is diffed with an empty one.
	 *
	 * @return void
	 */
	public function testImportedDiffUsesAnEmptyExternalIdWhenNoneIsStored(): void {
		$local = ['identifier' => 'y', 'source' => ['sourceId' => 'vng']];
		$this->service->expects($this->once())
			->method('diffAgainstSource')
			->with($local, 'vng', '')
			->willReturn([]);

		$this->assertSame(expected: [], actual: $this->answers->importedDiff(local: $local, refusal: ['error' => 'x']));
	}//end testImportedDiffUsesAnEmptyExternalIdWhenNoneIsStored()

	/**
	 * An unreachable source on the diff answers 502, not the refusal body.
	 *
	 * @return void
	 */
	public function testImportedDiffAnswersBadGatewayWhenTheSourceIsUnreachable(): void {
		$this->service->method('diffAgainstSource')
			->willThrowException(new ExternalCatalogueUnreachableException('timeout'));
		$local = ['identifier' => 'v', 'source' => ['sourceId' => 'vng', 'externalId' => 'ext-1']];

		$answer = $this->answers->importedDiff(local: $local, refusal: ['error' => 'not-imported']);

		$this->assertUnreachable(answer: $answer, detail: 'timeout');
	}//end testImportedDiffAnswersBadGatewayWhenTheSourceIsUnreachable()

	/**
	 * Assert the 502 unreachable answer with its translated message and the failure's detail.
	 *
	 * @param mixed  $answer The answer under test.
	 * @param string $detail The exception message expected as detail.
	 *
	 * @return void
	 */
	private function assertUnreachable(mixed $answer, string $detail): void {
		$this->assertInstanceOf(expected: JSONResponse::class, actual: $answer);
		$this->assertSame(expected: 502, actual: $answer->getStatus());
		$this->assertSame(
			expected: [
				'error'   => 'external-catalogue-unreachable',
				'message' => 'T:The external catalogue could not be reached, so nothing is known about it right now.',
				'detail'  => $detail,
			],
			actual: $answer->getData()
		);
	}//end assertUnreachable()
}//end class
