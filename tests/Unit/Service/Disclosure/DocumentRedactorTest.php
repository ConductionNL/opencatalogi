<?php

/**
 * Unit tests for DocumentRedactor.
 *
 * The redactor hands a partly public Woo document to OpenRegister's redaction
 * pipeline and accepts the result only after verifying it. Every test that
 * does not end in a verified, separate, changed file asserts the same thing:
 * `redactionStatus` is `failed` and `anonymizedDocument` is empty, so there is
 * nothing for the publish to attach and the original never takes its place.
 *
 * The OpenRegister doubles mirror the real signatures (checked against
 * openregister `FileService::anonymizeDocument(Node $node, array $entities, ...)`,
 * `FileService::getLastResidualEntities(): array` and
 * `EntityRelationMapper::findEntitiesForAnonymization(int $fileId): array`).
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
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Redaction\RedactedTextLayer;
use OCA\OpenCatalogi\Service\Redaction\RedactionSetup;
use OCA\OpenCatalogi\Service\Redaction\ScanReader;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Double of OpenRegister's FileService, redaction half, with its real parameter names.
 */
class RedactorFakeFileService {

	public mixed $result = null;

	public ?\Throwable $throw = null;

	/** @var array<int, array<string, mixed>> */
	public array $residuals = [];

	/** @var array<int, array<int, array<string, string>>> */
	public array $calls = [];

	public function anonymizeDocument(Node $node, array $entities, string $scope = 'document', ?string $fileKey = null, ?bool $preserveStructure = null): Node {
		$this->calls[] = $entities;
		if ($this->throw !== null) {
			throw $this->throw;
		}

		return $this->result;
	}//end anonymizeDocument()

	public function getLastResidualEntities(): array {
		return $this->residuals;
	}//end getLastResidualEntities()

	/**
	 * The verdict of openregister FileService::getLastVerification() (REQ-RRS-001).
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $verification = [
		'verdict' => 'clean',
		'outputMode' => 'pdf',
		'routesChecked' => ['text', 'metadata'],
		'findings' => [],
		'mayBePublished' => true,
	];

	/**
	 * Mirrors openregister FileService::getLastVerification().
	 *
	 * @return array<string, mixed>|null
	 */
	public function getLastVerification(): ?array {
		return $this->verification;
	}//end getLastVerification()
}//end class

/**
 * Double of OpenRegister's EntityRelationMapper.
 */
class RedactorFakeEntityRelationMapper {

	/** @var array<int, array<string, mixed>> */
	public array $rows = [];

	/** @var array<int, int> */
	public array $asked = [];

	/** @var array<int, array<string, mixed>> */
	public array $anonymised = [];

	/** @var array<int, int> */
	public array $logAsked = [];

	public ?\Throwable $logThrow = null;

	public function findEntitiesForAnonymization(int $fileId): array {
		$this->asked[] = $fileId;
		return $this->rows;
	}//end findEntitiesForAnonymization()

	public function findAnonymisedEntitiesWithBasesForFile(int $fileId): array {
		$this->logAsked[] = $fileId;
		if ($this->logThrow !== null) {
			throw $this->logThrow;
		}

		return $this->anonymised;
	}//end findAnonymisedEntitiesWithBasesForFile()
}//end class

/**
 * Double of the OpenRegister and filinq services a scan's text layer needs:
 * filinq OcrService::addTextLayer(int), OpenRegister
 * RedactionIrreversibilityVerifier::verify(string, array, string) and
 * RedactionVerdictStore::record(int, array).
 */
class RedactorFakeTextLayerServices {

	/**
	 * The file ids that got a text layer.
	 *
	 * @var array<int, int>
	 */
	public array $layered = [];

	/**
	 * The verdicts kept, by file id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $kept = [];

	/**
	 * Mirrors filinq OcrService::addTextLayer().
	 *
	 * @param int $fileId The PDF.
	 *
	 * @return array{fileId: int, pages: int, pagesWithText: int}
	 */
	public function addTextLayer(int $fileId): array {
		$this->layered[] = $fileId;
		return ['fileId' => $fileId, 'pages' => 1, 'pagesWithText' => 1];
	}//end addTextLayer()

	/**
	 * Mirrors OpenRegister RedactionIrreversibilityVerifier::verify().
	 *
	 * @param string $bytes The file.
	 * @param array<int, string> $redactedValues The values.
	 * @param string $outputMode The mode.
	 *
	 * @return array<string, mixed>
	 */
	public function verify(string $bytes, array $redactedValues, string $outputMode): array {
		unset($bytes, $redactedValues);
		return ['verdict' => 'clean', 'mayBePublished' => true, 'outputMode' => $outputMode, 'routesChecked' => ['text'], 'findings' => []];
	}//end verify()

	/**
	 * Mirrors OpenRegister RedactionVerdictStore::record().
	 *
	 * @param int $fileId The file.
	 * @param array<string, mixed> $verification The verdict.
	 *
	 * @return bool
	 */
	public function record(int $fileId, array $verification): bool {
		$this->kept[$fileId] = $verification;
		return true;
	}//end record()
}//end class

/**
 * Tests for DocumentRedactor.
 *
 * @covers \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactedCopyCheck
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionLogs
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionPublishGate
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactedValues
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactionVerdict
 * @uses \OCA\OpenCatalogi\Service\Redaction\RedactedTextLayer
 * @uses \OCA\OpenCatalogi\Service\Redaction\RedactionSetup
 * @uses \OCA\OpenCatalogi\Service\Redaction\ScanReader
 */
class DocumentRedactorTest extends TestCase {

	private RedactorFakeFileService $files;

	private RedactorFakeEntityRelationMapper $relations;

	private File $original;

	private BatchPublicationWriter $writer;

	private ContainerInterface $container;

	private IL10N $l10n;

	private bool $installed = true;

	private bool $containerBroken = false;

	/**
	 * filinq's text layer and OpenRegister's verifier and verdict store.
	 *
	 * @var RedactorFakeTextLayerServices
	 */
	private RedactorFakeTextLayerServices $layer;

	protected function setUp(): void {
		$this->files = new RedactorFakeFileService();
		$this->layer = new RedactorFakeTextLayerServices();
		$this->relations = new RedactorFakeEntityRelationMapper();
		$this->relations->rows = [
			['entity_value' => 'Jan Jansen', 'entity_type' => 'PERSON'],
			['entity_value' => 'Jan Jansen', 'entity_type' => 'PERSON'],
			['entity_value' => '0612345678', 'entity_type' => 'PHONE'],
		];
		$this->original = $this->file(id: 11, content: 'Jan Jansen belde 0612345678');
		$this->files->result = $this->file(id: 12, content: '[PERSOON: 1] belde [TELEFOON: 2]');

		$this->writer = $this->createMock(BatchPublicationWriter::class);
		$this->writer->method('resolve')->willReturnCallback(
			fn (string $reference, string $owner): ?File => ($reference === 'doc-c' && $owner === 'alice') ? $this->original : null
		);

		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($this->containerBroken === true) {
					throw new \RuntimeException('not registered');
				}

				return match ($id) {
					'OCA\OpenRegister\Service\FileService' => $this->files,
					'OCA\OpenRegister\Db\EntityRelationMapper' => $this->relations,
					IAppManager::class => $this->appManager(),
					ScanReader::OCR_SERVICE, RedactedTextLayer::VERIFIER, RedactedTextLayer::VERDICT_STORE => $this->layer,
				};
			}
		);

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, mixed $parameters = []): string => vsprintf($text, (array)$parameters)
		);

	}//end setUp()

	/**
	 * A file double with an id and content, hashed like Nextcloud does.
	 *
	 * @param int $id The file id.
	 * @param string $content The bytes.
	 *
	 * @return File
	 */
	private function file(int $id, string $content): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('hash')->willReturnCallback(static fn (string $type): string => hash($type, $content));
		return $file;
	}//end file()

	/**
	 * The app manager the container serves, answering whether OpenRegister is installed.
	 *
	 * @return IAppManager
	 */
	private function appManager(): IAppManager {
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(fn (string $app): bool => $this->installed);
		return $apps;
	}//end appManager()

	/**
	 * The redactor under test.
	 *
	 * @return DocumentRedactor
	 */
	private function redactor(): DocumentRedactor {
		return new DocumentRedactor(
			writer: $this->writer,
			container: $this->container,
			l10n: $this->l10n,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end redactor()

	/**
	 * Redact the standard partly public assessment.
	 *
	 * @return array<string, string>
	 */
	private function redact(): array {
		return $this->redactor()->redact(['documentReference' => 'doc-c'], 'alice');
	}//end redact()

	/**
	 * Assert a result leaves nothing to publish.
	 *
	 * @param array<string, string> $result The redaction result.
	 * @param string $reason A fragment of the officer's reason.
	 *
	 * @return void
	 */
	private function assertFailedClosed(array $result, string $reason): void {
		$this->assertSame(DocumentRedactor::FAILED, $result['redactionStatus']);
		$this->assertSame('', $result['anonymizedDocument']);
		$this->assertSame('', $result['anonymizedDocumentHash']);
		$this->assertStringContainsString($reason, $result['redactionMessage']);
	}//end assertFailedClosed()

	public function testAVerifiedRedactionPointsAtTheRedactedFileAndItsBytes(): void {
		$result = $this->redact();

		$this->assertSame(DocumentRedactor::VERIFIED, $result['redactionStatus']);
		$this->assertSame('12', $result['anonymizedDocument']);
		$this->assertSame(hash('sha256', '[PERSOON: 1] belde [TELEFOON: 2]'), $result['anonymizedDocumentHash']);
		$this->assertSame('', $result['redactionMessage']);
		$this->assertSame([11], $this->relations->asked);
	}//end testAVerifiedRedactionPointsAtTheRedactedFileAndItsBytes()

	/**
	 * A scan is read by OCR before OpenRegister's findings are read for it.
	 *
	 * @return void
	 */
	public function testAScanIsReadBeforeDetection(): void {
		$order = [];
		$scans = $this->createMock(originalClassName: ScanReader::class);
		$scans->expects($this->once())->method('read')->with($this->original)->willReturnCallback(
			function () use (&$order): array {
				$order[] = 'ocr:' . count($this->relations->asked);
				return ['state' => ScanReader::READ, 'reason' => '', 'ocr' => ['ran' => true, 'confidence' => 88.0, 'words' => 12, 'pages' => [1]]];
			}
		);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$setup = new RedactionSetup(container: $this->container, l10n: $this->l10n, logger: $logger, scanReader: $scans);
		$redactor = new DocumentRedactor(writer: $this->writer, container: $this->container, l10n: $this->l10n, logger: $logger, setup: $setup);
		$this->relations->rows = [['entity_value' => 'Jan de Vries', 'entity_type' => 'PERSON']];
		$this->files->result = $this->file(id: 12, content: 'burned');

		$result = $redactor->redact(assessment: ['documentReference' => 'doc-c'], owner: 'alice');
		$order[] = 'detection:' . count($this->relations->asked);

		$this->assertSame(expected: ['ocr:0', 'detection:1'], actual: $order);
		$this->assertSame(expected: DocumentRedactor::VERIFIED, actual: $result['redactionStatus']);
		$this->assertSame(expected: [12], actual: $this->layer->layered);
		$this->assertSame(expected: 'clean', actual: $result['redactionText']['layerVerdict']);
		$this->assertSame(expected: 'clean', actual: $this->layer->kept[12]['verdict']);
		$this->assertSame(expected: ['ran' => true, 'confidence' => 88.0, 'words' => 12, 'pages' => [1]], actual: $result['redactionOcr']);
	}//end testAScanIsReadBeforeDetection()

	/**
	 * A scan that cannot be read is not redacted, and nothing reaches OpenRegister.
	 *
	 * @return void
	 */
	public function testAScanThatCannotBeReadIsNotRedacted(): void {
		$scans = $this->createMock(originalClassName: ScanReader::class);
		$scans->method('read')->willReturn(
			[
				'state' => ScanReader::BLOCKED,
				'reason' => 'This document is a scan and no OCR is available, so it cannot be redacted.',
				'ocr' => ScanReader::noOcr(),
			]
		);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$setup = new RedactionSetup(container: $this->container, l10n: $this->l10n, logger: $logger, scanReader: $scans);
		$redactor = new DocumentRedactor(writer: $this->writer, container: $this->container, l10n: $this->l10n, logger: $logger, setup: $setup);

		$result = $redactor->redact(assessment: ['documentReference' => 'doc-c'], owner: 'alice');

		$this->assertFailedClosed(result: $result, reason: 'no OCR is available');
		$this->assertSame(expected: ScanReader::noOcr(), actual: $result['redactionOcr']);
		$this->assertSame(expected: [], actual: $this->relations->asked);
		$this->assertSame(expected: [], actual: $this->files->calls);
	}//end testAScanThatCannotBeReadIsNotRedacted()

	/**
	 * A born-digital document is redacted without OCR.
	 *
	 * @return void
	 */
	public function testABornDigitalDocumentIsRedactedWithoutOcr(): void {
		$result = $this->redact();

		$this->assertSame(expected: DocumentRedactor::VERIFIED, actual: $result['redactionStatus']);
		$this->assertSame(expected: ScanReader::noOcr(), actual: $result['redactionOcr']);
	}//end testABornDigitalDocumentIsRedactedWithoutOcr()

	public function testTheFindingsGoToOpenRegisterOncePerValue(): void {
		$this->redact();

		$this->assertSame(
			[
				['text' => 'Jan Jansen', 'entityType' => 'PERSON', 'key' => substr(md5('Jan JansenPERSON'), 0, 8)],
				['text' => '0612345678', 'entityType' => 'PHONE', 'key' => substr(md5('0612345678PHONE'), 0, 8)],
			],
			$this->files->calls[0]
		);
	}//end testTheFindingsGoToOpenRegisterOncePerValue()

	public function testAFailingRedactionCallFailsClosed(): void {
		$this->files->throw = new \RuntimeException('Jan Jansen survived re-extraction');
		$this->assertFailedClosed($this->redact(), 'Redaction failed in OpenRegister');
	}//end testAFailingRedactionCallFailsClosed()

	public function testWithoutOpenRegisterNothingIsRedactedOrPublishable(): void {
		$this->installed = false;
		$this->assertFailedClosed($this->redact(), 'OpenRegister is not installed');
		$this->assertSame([], $this->files->calls);
	}//end testWithoutOpenRegisterNothingIsRedactedOrPublishable()

	public function testAnUnresolvableRedactionServiceFailsClosed(): void {
		$this->containerBroken = true;
		$this->assertFailedClosed($this->redact(), 'Redaction is unavailable in OpenRegister');
	}//end testAnUnresolvableRedactionServiceFailsClosed()

	public function testAMissingOriginalFailsClosed(): void {
		$result = $this->redactor()->redact(['documentReference' => 'gone'], 'alice');
		$this->assertFailedClosed($result, 'cannot be found');
	}//end testAMissingOriginalFailsClosed()

	public function testUnreadableFindingsFailClosed(): void {
		$relations = $this->createMock(RedactorFakeEntityRelationMapper::class);
		$relations->method('findEntitiesForAnonymization')->willThrowException(new \RuntimeException('db down'));
		$this->relations = $relations;
		$this->assertFailedClosed($this->redact(), 'cannot be read');
	}//end testUnreadableFindingsFailClosed()

	public function testNoFindingsMeansNoRedactedVersionRatherThanTheOriginal(): void {
		$this->relations->rows = [];
		$this->assertFailedClosed($this->redact(), 'no findings to redact');
		$this->assertSame([], $this->files->calls);
	}//end testNoFindingsMeansNoRedactedVersionRatherThanTheOriginal()

	public function testResidualFindingsFailClosed(): void {
		$this->files->residuals = [['text' => 'Jan Jansen', 'type' => 'PERSON', 'id' => '1']];
		$this->assertFailedClosed($this->redact(), '1 findings are still readable');
	}//end testResidualFindingsFailClosed()

	public function testTheOriginalReturnedAsTheRedactedFileFailsClosed(): void {
		$this->files->result = $this->original;
		$this->assertFailedClosed($this->redact(), 'did not return a separate redacted file');
	}//end testTheOriginalReturnedAsTheRedactedFileFailsClosed()

	public function testARedactedFileWithTheOriginalsBytesFailsClosed(): void {
		$this->files->result = $this->file(id: 13, content: 'Jan Jansen belde 0612345678');
		$this->assertFailedClosed($this->redact(), 'cannot be verified');
	}//end testARedactedFileWithTheOriginalsBytesFailsClosed()

	public function testUnreadableResidualsFailClosed(): void {
		$this->assertFailedClosed($this->redactor()->verify($this->original, $this->files->result, null), 'cannot be verified');
	}//end testUnreadableResidualsFailClosed()

	public function testAnUnhashableRedactedFileFailsClosed(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(14);
		$file->method('hash')->willThrowException(new \RuntimeException('storage gone'));
		$this->assertFailedClosed($this->redactor()->verify($this->original, $file, []), 'cannot be verified');
	}//end testAnUnhashableRedactedFileFailsClosed()
	/**
	 * A redacted file whose hash reads as empty cannot be verified.
	 *
	 * @return void
	 */
	public function testAnEmptyHashFailsClosed(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(15);
		$file->method('hash')->willReturn('');
		$this->assertFailedClosed($this->redactor()->verify($this->original, $file, []), 'cannot be verified');
	}//end testAnEmptyHashFailsClosed()

	/**
	 * Each OpenRegister failure is logged with the file and the exception
	 * class only, never the message, which may quote the text to redact.
	 *
	 * @return void
	 */
	public function testFailuresAreLoggedWithoutTheirMessage(): void {
		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$logged): void {
				$logged[] = $message;
			}
		);
		$redactor = new DocumentRedactor($this->writer, $this->container, $this->l10n, $logger);

		$this->files->throw = new \RuntimeException('Jan Jansen could not be removed');
		$redactor->redact(['documentReference' => 'doc-c'], 'alice');

		$this->files->throw = null;
		$broken = new class extends RedactorFakeEntityRelationMapper {
			public function findEntitiesForAnonymization(int $fileId): array {
				throw new \LogicException('Jan Jansen');
			}
		};
		$this->relations = $broken;
		$redactor->redact(['documentReference' => 'doc-c'], 'alice');

		$this->containerBroken = true;
		$redactor->redact(['documentReference' => 'doc-c'], 'alice');

		$this->assertSame(
			[
				'[DocumentRedactor] redaction failed for file 11: RuntimeException',
				'[DocumentRedactor] findings unreadable for file 11: LogicException',
				'[RedactionSetup] OpenRegister redaction unavailable: RuntimeException',
			],
			$logged
		);
	}//end testFailuresAreLoggedWithoutTheirMessage()

	/**
	 * A verified redaction stores what OpenRegister removed, per passage, with its grounds (REQ-WRV-003).
	 *
	 * @return void
	 */
	public function testTheRedactionLogListsEachPassageWithItsGrounds(): void {
		$this->relations->anonymised = [
			['relation_id' => 7, 'entity_type' => 'PERSON', 'entity_value' => 'Jan Jansen', 'position_start' => 0, 'position_end' => 10, 'bases' => ['5.1.2.e']],
			['relation_id' => 8, 'entity_type' => 'PHONE', 'entity_value' => '0612345678', 'position_start' => 17, 'position_end' => 27, 'bases' => ['5.1.2.e']],
		];

		$result = $this->redact();

		$this->assertSame(DocumentRedactor::VERIFIED, $result['redactionStatus']);
		$this->assertSame([11], $this->relations->logAsked);
		$this->assertSame(
			[
				['relationId' => 7, 'entityType' => 'PERSON', 'positionStart' => 0, 'positionEnd' => 10, 'value' => 'Jan Jansen', 'grounds' => ['5.1.2.e']],
				['relationId' => 8, 'entityType' => 'PHONE', 'positionStart' => 17, 'positionEnd' => 27, 'value' => '0612345678', 'grounds' => ['5.1.2.e']],
			],
			$result['redactionLog']
		);
		$this->assertSame(DocumentRedactor::LOG_GROUNDED, DocumentRedactor::redactionLogState($result['redactionLog']));
	}//end testTheRedactionLogListsEachPassageWithItsGrounds()

	/**
	 * A passage OpenRegister holds without bases is logged with no grounds, so the log does not carry a publish.
	 *
	 * @return void
	 */
	public function testAPassageWithoutBasesIsLoggedWithoutAGround(): void {
		$this->relations->anonymised = [
			['relation_id' => 7, 'entity_type' => 'PERSON', 'entity_value' => 'Jan Jansen', 'position_start' => 0, 'position_end' => 10, 'bases' => ['5.1.2.e']],
			['relation_id' => 8, 'entity_type' => 'PHONE', 'entity_value' => '0612345678', 'position_start' => 17, 'position_end' => 27, 'bases' => null],
		];

		$log = $this->redact()['redactionLog'];

		$this->assertSame([], $log[1]['grounds']);
		$this->assertSame(DocumentRedactor::LOG_UNGROUNDED, DocumentRedactor::redactionLogState($log));
	}//end testAPassageWithoutBasesIsLoggedWithoutAGround()

	/**
	 * A log that cannot be read leaves no verified redacted version (fail closed).
	 *
	 * @return void
	 */
	public function testAnUnreadableLogFailsTheRedactionClosed(): void {
		$this->relations->logThrow = new \RuntimeException('Jan Jansen');

		$result = $this->redact();

		$this->assertFailedClosed($result, 'redaction log cannot be read');
		$this->assertSame([], $result['redactionLog']);
	}//end testAnUnreadableLogFailsTheRedactionClosed()

	/**
	 * A failed redaction neither reads nor keeps a log.
	 *
	 * @return void
	 */
	public function testAFailedRedactionReadsNoLog(): void {
		$this->files->result = $this->original;

		$result = $this->redact();

		$this->assertSame([], $result['redactionLog']);
		$this->assertSame([], $this->relations->logAsked);
	}//end testAFailedRedactionReadsNoLog()

	/**
	 * The log states: only a non-empty list whose every entry names a ground carries a publish.
	 *
	 * @return void
	 */
	public function testTheLogStateOfEachShape(): void {
		$this->assertSame(DocumentRedactor::LOG_UNREADABLE, DocumentRedactor::redactionLogState(null));
		$this->assertSame(DocumentRedactor::LOG_UNREADABLE, DocumentRedactor::redactionLogState('[]'));
		$this->assertSame(DocumentRedactor::LOG_UNREADABLE, DocumentRedactor::redactionLogState(['a' => ['grounds' => ['5.1.2.e']]]));
		$this->assertSame(DocumentRedactor::LOG_EMPTY, DocumentRedactor::redactionLogState([]));
		$this->assertSame(DocumentRedactor::LOG_UNGROUNDED, DocumentRedactor::redactionLogState([['grounds' => ['5.1.2.e']], ['grounds' => []]]));
		$this->assertSame(DocumentRedactor::LOG_UNGROUNDED, DocumentRedactor::redactionLogState([['value' => 'x']]));
		$this->assertSame(DocumentRedactor::LOG_UNGROUNDED, DocumentRedactor::redactionLogState(['not an entry']));
		$this->assertSame(DocumentRedactor::LOG_GROUNDED, DocumentRedactor::redactionLogState([['grounds' => ['5.1.2.e']]]));
	}//end testTheLogStateOfEachShape()

	/**
	 * A document that is not partly public carries no log, so an earlier one is dropped.
	 *
	 * @return void
	 */
	public function testANonPartlyPublicAssessmentDropsTheLog(): void {
		$result = $this->redactor()->forAssessment(['assessment' => 'openbaar', 'redactionLog' => [['value' => 'x']]], null, 'alice');

		$this->assertSame([], $result['redactionLog']);
	}//end testANonPartlyPublicAssessmentDropsTheLog()

	/**
	 * A writer that resolves the original and the redacted file of document c.
	 *
	 * @param string $redactedContent The bytes of the redacted file as it is now.
	 *
	 * @return void
	 */
	private function withRedactedFile(string $redactedContent): void {
		$redacted = $this->file(id: 12, content: $redactedContent);
		$this->writer = $this->createMock(BatchPublicationWriter::class);
		$this->writer->method('resolve')->willReturnCallback(
			fn (string $reference, string $owner): ?File => match ([$reference, $owner]) {
				['doc-c', 'alice'] => $this->original,
				['12', 'alice'] => $redacted,
				default => null,
			}
		);
	}//end withRedactedFile()

	/**
	 * REQ-WDA-004: a mechanically verified redaction nobody checked blocks the
	 * publish and names the document; once a person checked it, it passes.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	/**
	 * A checked, verified listing of a redacted scan, as the publish reads it.
	 *
	 * @param array<string, mixed> $text The listing's `redactionText`.
	 *
	 * @return array<string, mixed>
	 */
	private function scanListing(array $text): array {
		$this->withRedactedFile(redactedContent: 'gelakt');
		return [
			'assessment' => 'deels_openbaar',
			'title' => 'Scanned letter',
			'original' => 'doc-c',
			'document' => '12',
			'redactionStatus' => DocumentRedactor::VERIFIED,
			'redactionHash' => hash('sha256', 'gelakt'),
			'redactionVerdict' => 'clean',
			'redactionVerifiedBy' => 'bob',
			'redactionLogState' => DocumentRedactor::LOG_GROUNDED,
			'redactionText' => $text,
		];
	}//end scanListing()

	/**
	 * The refusal assertPublishable() gives one listing, or null when it passes.
	 *
	 * @param array<string, mixed> $listing The listing.
	 *
	 * @return string|null
	 */
	private function publishRefusal(array $listing): ?string {
		try {
			$this->redactor()->assertPublishable(listings: [$listing], owner: 'alice');
		} catch (\RuntimeException $e) {
			return $e->getMessage();
		}

		return null;
	}//end publishRefusal()

	/**
	 * A redacted file with text on one of three pages is not published, naming the pages.
	 *
	 * @return void
	 */
	public function testARedactedFileWithoutTextIsNotPublishable(): void {
		$text = [
			'searchable' => false,
			'pages' => 3,
			'missingPages' => [2, 3],
			'layerRequired' => true,
			'layerVerdict' => 'clean',
			'layerVerification' => [],
		];

		$this->assertSame(
			expected: 'Publishing is blocked: the redacted file of these partly public documents cannot be released: '
				. 'Scanned letter (no searchable text on pages 2, 3)',
			actual: $this->publishRefusal(listing: $this->scanListing(text: $text))
		);
	}//end testARedactedFileWithoutTextIsNotPublishable()

	/**
	 * A scan without a second clean verdict on its text layer is not published.
	 *
	 * @return void
	 */
	public function testAMissingSecondVerdictBlocks(): void {
		$text = [
			'searchable' => true,
			'pages' => 1,
			'missingPages' => [],
			'layerRequired' => true,
			'layerVerdict' => '',
			'layerVerification' => [],
		];

		$this->assertStringContainsString(
			needle: 'Scanned letter (no clean verdict on the scan with its text layer)',
			haystack: (string)$this->publishRefusal(listing: $this->scanListing(text: $text))
		);

		$text['layerVerdict'] = 'leaking';
		$this->assertNotNull(actual: $this->publishRefusal(listing: $this->scanListing(text: $text)));

		$text['layerVerdict'] = 'clean';
		$this->assertNull(actual: $this->publishRefusal(listing: $this->scanListing(text: $text)));
	}//end testAMissingSecondVerdictBlocks()

	/**
	 * A redaction whose text was never checked, from before this check, must be assessed again.
	 *
	 * @return void
	 */
	public function testAnUncheckedTextBlocks(): void {
		$this->assertStringContainsString(
			needle: 'Scanned letter (its searchable text was not checked; assess it again)',
			haystack: (string)$this->publishRefusal(listing: $this->scanListing(text: []))
		);

		$text = [
			'searchable' => false,
			'pages' => 0,
			'missingPages' => [],
			'layerRequired' => false,
			'layerVerdict' => '',
			'layerVerification' => [],
		];
		$this->assertStringContainsString(
			needle: 'Scanned letter (no searchable text)',
			haystack: (string)$this->publishRefusal(listing: $this->scanListing(text: $text))
		);
	}//end testAnUncheckedTextBlocks()

	public function testAnUncheckedRedactionBlocksThePublish(): void {
		$this->withRedactedFile(redactedContent: 'gelakt');
		$listing = [
			'assessment' => 'deels_openbaar',
			'title' => 'Email thread with residents',
			'original' => 'doc-c',
			'document' => '12',
			'redactionStatus' => DocumentRedactor::VERIFIED,
			'redactionHash' => hash('sha256', 'gelakt'),
			'redactionVerdict' => 'clean',
			'redactionVerifiedBy' => '',
			'redactionLogState' => DocumentRedactor::LOG_GROUNDED,
			'redactionText' => [
				'searchable' => true,
				'pages' => 1,
				'missingPages' => [],
				'layerRequired' => false,
				'layerVerdict' => '',
				'layerVerification' => [],
			],
		];

		$refusal = null;
		try {
			$this->redactor()->assertPublishable(listings: [$listing], owner: 'alice');
		} catch (\RuntimeException $e) {
			$refusal = $e->getMessage();
		}

		$this->assertSame('Publishing is blocked, redaction not checked by a person: Email thread with residents', $refusal);

		$listing['redactionVerifiedBy'] = 'bob';
		$this->redactor()->assertPublishable(listings: [$listing], owner: 'alice');
		$this->addToAssertionCount(1);
	}//end testAnUncheckedRedactionBlocksThePublish()

	/**
	 * REQ-WDA-004: the batch lists an unchecked redaction with its reason, and
	 * drops it once a person checked it.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function testAnUncheckedRedactionIsListedAsUnpublishable(): void {
		$assessment = ['assessment' => 'deels_openbaar', 'fileName' => 'c.pdf', 'redactionStatus' => DocumentRedactor::VERIFIED];

		$this->assertSame(
			[['fileName' => 'c.pdf', 'reason' => 'Redaction not checked by a person.']],
			$this->redactor()->unredacted([$assessment])
		);

		$assessment['redactionVerifiedBy'] = 'bob';
		$this->assertSame([], $this->redactor()->unredacted([$assessment]));
	}//end testAnUncheckedRedactionIsListedAsUnpublishable()

	/**
	 * REQ-WDA-004: only a mechanically verified redaction whose file still
	 * carries its hash can be marked verified by a person.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function testOnlyAnIntactVerifiedRedactionCanBeMarkedVerified(): void {
		$this->withRedactedFile(redactedContent: 'gelakt');
		$assessment = [
			'assessment' => 'deels_openbaar',
			'documentReference' => 'doc-c',
			'anonymizedDocument' => '12',
			'anonymizedDocumentHash' => hash('sha256', 'gelakt'),
			'redactionStatus' => DocumentRedactor::VERIFIED,
			'redactionVerification' => ['verdict' => 'clean', 'mayBePublished' => true, 'outputMode' => 'pdf', 'routesChecked' => [], 'findings' => []],
		];
		$redactor = $this->redactor();

		$this->assertNull($redactor->verificationRefusal($assessment, null, 'alice'));
		$this->assertSame(
			'The redaction status is failed, not verified.',
			$redactor->verificationRefusal(array_merge($assessment, ['redactionStatus' => DocumentRedactor::FAILED]), null, 'alice')
		);
		$this->assertSame(
			'The redaction status is none, not verified.',
			$redactor->verificationRefusal(array_merge($assessment, ['redactionStatus' => '']), null, 'alice')
		);
		$this->assertSame(
			expected: 'Only a partly public document has a redaction to verify.',
			actual: $redactor->verificationRefusal(array_merge($assessment, ['assessment' => 'openbaar']), null, 'alice')
		);
		$this->assertSame(
			expected: 'The redacted file no longer matches the version that was verified.',
			actual: $redactor->verificationRefusal(array_merge($assessment, ['anonymizedDocumentHash' => hash('sha256', 'anders')]), null, 'alice')
		);
	}//end testOnlyAnIntactVerifiedRedactionCanBeMarkedVerified()
	/**
	 * REQ-WRT-002: changed bytes are not enough. An answer whose bytes changed
	 * but whose verdict is unverifiable is not verified, and the publish is blocked.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testAnUnverifiableVerdictIsNotVerifiedEvenWhenTheBytesChanged(): void {
		$this->files->verification = [
			'verdict' => 'unverifiable',
			'outputMode' => 'raster',
			'routesChecked' => [],
			'findings' => [],
			'mayBePublished' => false,
		];

		$result = $this->redact();

		$this->assertFailedClosed(result: $result, reason: 'could not confirm that the redacted values are gone (verdict: unverifiable)');
		$this->assertSame(expected: 'unverifiable', actual: $result['redactionVerification']['verdict']);
		$this->assertSame(expected: [], actual: $this->relations->logAsked, message: 'a refused redaction reads no log');

		// The publish gate refuses it too, even with the recorded hash of the changed file.
		$this->withRedactedFile(redactedContent: 'gelakt');
		$listing = [
			'assessment' => 'deels_openbaar',
			'title' => 'Brief',
			'original' => 'doc-c',
			'document' => '12',
			'redactionStatus' => DocumentRedactor::VERIFIED,
			'redactionHash' => hash('sha256', 'gelakt'),
			'redactionVerdict' => 'unverifiable',
			'redactionVerifiedBy' => 'bob',
			'redactionLogState' => DocumentRedactor::LOG_GROUNDED,
		];
		try {
			$this->redactor()->assertPublishable(listings: [$listing], owner: 'alice');
			$this->fail(message: 'an unverifiable verdict must block the publish');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString(needle: 'no verified redacted version: Brief', haystack: $e->getMessage());
		}

		unset($listing['redactionVerdict']);
		$this->expectException(exception: \RuntimeException::class);
		$this->redactor()->assertPublishable(listings: [$listing], owner: 'alice');
	}//end testAnUnverifiableVerdictIsNotVerifiedEvenWhenTheBytesChanged()

	/**
	 * REQ-WRT-002: a leaking verdict is stored as failed with the routes and
	 * counts, never with a value, whatever else the engine's answer carries.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testALeakingVerdictStoresRoutesNotValues(): void {
		$this->files->verification = [
			'verdict' => 'leaking',
			'outputMode' => 'pdf',
			'routesChecked' => ['text', 'metadata', ['nested' => 'Jan Jansen']],
			'findings' => [
				['route' => 'text', 'description' => 'Extractable text', 'count' => 2, 'value' => 'Jan Jansen'],
				['route' => 'metadata', 'count' => 1, 'sample' => '0612345678'],
				'Jan Jansen',
			],
			'mayBePublished' => false,
			'values' => ['Jan Jansen'],
		];

		$result = $this->redact();

		$this->assertFailedClosed(result: $result, reason: 'still recoverable in the redacted file: text (2), metadata (1)');
		$this->assertSame(
			expected: [
				'verdict' => 'leaking',
				'mayBePublished' => false,
				'outputMode' => 'pdf',
				'routesChecked' => ['text', 'metadata'],
				'findings' => [['route' => 'text', 'count' => 2], ['route' => 'metadata', 'count' => 1]],
			],
			actual: $result['redactionVerification']
		);
		$this->assertStringNotContainsString(needle: 'Jan Jansen', haystack: json_encode($result));
		$this->assertStringNotContainsString(needle: '0612345678', haystack: json_encode($result));
	}//end testALeakingVerdictStoresRoutesNotValues()

	/**
	 * REQ-WRT-002: a clean verdict without the engine's own release flag, and
	 * an OpenRegister that reports no verdict at all, are never verified.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testOnlyACleanReleasableVerdictIsVerified(): void {
		$this->files->verification = ['verdict' => 'clean', 'findings' => []];
		$this->assertFailedClosed(result: $this->redact(), reason: 'verdict: unverifiable');

		$this->files->verification = null;
		$this->assertFailedClosed(result: $this->redact(), reason: 'verdict: unverifiable');

		// An OpenRegister without getLastVerification() reports nothing either.
		$withoutVerdict = new class {

			/**
			 * The redacted file.
			 *
			 * @var mixed
			 */
			public mixed $result = null;

			/**
			 * Mirrors openregister FileService::anonymizeDocument().
			 *
			 * @param Node $node The original.
			 * @param array $entities The entities.
			 *
			 * @return Node
			 */
			public function anonymizeDocument(Node $node, array $entities): Node {
				return $this->result;
			}//end anonymizeDocument()

			/**
			 * Mirrors openregister FileService::getLastResidualEntities().
			 *
			 * @return array
			 */
			public function getLastResidualEntities(): array {
				return [];
			}//end getLastResidualEntities()
		};
		$withoutVerdict->result = $this->file(id: 12, content: '[PERSOON: 1]');
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				'OCA\OpenRegister\Service\FileService' => $withoutVerdict,
				'OCA\OpenRegister\Db\EntityRelationMapper' => $this->relations,
			}
		);
		$redactor = new DocumentRedactor($this->writer, $container, $this->l10n, $this->createMock(originalClassName: LoggerInterface::class));

		$this->assertFailedClosed(result: $redactor->redact(['documentReference' => 'doc-c'], 'alice'), reason: 'verdict: unverifiable');
	}//end testOnlyACleanReleasableVerdictIsVerified()

	/**
	 * REQ-WRT-002: a verified redaction keeps the clean verdict on the assessment.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testAVerifiedRedactionKeepsTheCleanVerdict(): void {
		$result = $this->redact();

		$this->assertSame(expected: DocumentRedactor::VERIFIED, actual: $result['redactionStatus']);
		$this->assertSame(
			expected: ['verdict' => 'clean', 'mayBePublished' => true, 'outputMode' => 'pdf', 'routesChecked' => ['text', 'metadata'], 'findings' => []],
			actual: $result['redactionVerification']
		);
	}//end testAVerifiedRedactionKeepsTheCleanVerdict()

	/**
	 * REQ-WRT-002: OpenRegister's review gate refusal is stored as
	 * awaiting-review with its message; nothing was written and nothing is publishable.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testAReviewGateRefusalIsAwaitingReview(): void {
		$message = 'This document must be checked before it is anonymised: 2 of its detections have no decision yet.';
		$this->files->throw = new \OCA\OpenRegister\Exception\ReviewRequiredException(reason: 'undecided-entities', undecided: 2, message: $message);

		$result = $this->redact();

		$this->assertSame(expected: DocumentRedactor::AWAITING_REVIEW, actual: $result['redactionStatus']);
		$this->assertSame(expected: $message, actual: $result['redactionMessage']);
		$this->assertSame(expected: '', actual: $result['anonymizedDocument']);
		$this->assertSame(expected: '', actual: $result['anonymizedDocumentHash']);
		$this->assertSame(expected: [], actual: $result['redactionVerification']);

		// The batch names it with OpenRegister's message, and a person cannot mark it verified.
		$assessment = array_merge(['assessment' => 'deels_openbaar', 'fileName' => 'c.pdf'], $result);
		$this->assertSame(expected: [['fileName' => 'c.pdf', 'reason' => $message]], actual: $this->redactor()->unredacted([$assessment]));
		$this->assertSame(
			expected: 'The redaction status is awaiting-review, not verified.',
			actual: $this->redactor()->verificationRefusal($assessment, null, 'alice')
		);
	}//end testAReviewGateRefusalIsAwaitingReview()

	/**
	 * REQ-WRT-002: a person cannot mark a redaction verified whose stored
	 * verdict is not clean, such as one verified before the verdict was kept.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testARedactionWithoutACleanVerdictCannotBeMarkedVerified(): void {
		$this->withRedactedFile(redactedContent: 'gelakt');
		$assessment = [
			'assessment' => 'deels_openbaar',
			'documentReference' => 'doc-c',
			'anonymizedDocument' => '12',
			'anonymizedDocumentHash' => hash('sha256', 'gelakt'),
			'redactionStatus' => DocumentRedactor::VERIFIED,
		];

		$this->assertSame(
			expected: 'OpenRegister has not confirmed that the redacted values are gone from the redacted file.',
			actual: $this->redactor()->verificationRefusal($assessment, null, 'alice')
		);
	}//end testARedactionWithoutACleanVerdictCannotBeMarkedVerified()
}//end class
