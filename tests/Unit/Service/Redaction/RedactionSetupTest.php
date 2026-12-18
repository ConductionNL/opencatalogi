<?php

/**
 * Unit tests for RedactionSetup.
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
 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-scan-is-read-before-it-is-redacted-req-wrt-001
 */

declare(strict_types=1);

namespace Unit\Service\Redaction;

use OCA\OpenCatalogi\Service\Redaction\RedactionSetup;
use OCA\OpenCatalogi\Service\Redaction\ScanReader;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCA\OpenCatalogi\Service\Disclosure\RedactionRun;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for RedactionSetup.
 *
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionSetup
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactedValues
 * @uses \OCA\OpenCatalogi\Service\Redaction\RedactedTextLayer
 * @uses \OCA\OpenCatalogi\Service\Redaction\ScanReader
 */
class RedactionSetupTest extends TestCase {

	/**
	 * The services the container serves, by id.
	 *
	 * @var array<string, object>
	 */
	private array $services = [];

	/**
	 * Set up OpenRegister's two redaction services.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->services = [
			'OCA\OpenRegister\Service\FileService' => new \stdClass(),
			'OCA\OpenRegister\Db\EntityRelationMapper' => new \stdClass(),
		];
	}//end setUp()

	/**
	 * The setup under test.
	 *
	 * @param ScanReader|null $scans The scan reader.
	 * @param bool|null $installed Whether OpenRegister is installed; null for no app manager.
	 *
	 * @return RedactionSetup
	 */
	private function redactionSetup(?ScanReader $scans = null, ?bool $installed = true): RedactionSetup {
		$services = $this->services;
		if ($installed !== null) {
			$apps = $this->createMock(originalClassName: IAppManager::class);
			$apps->method('isInstalled')->willReturn($installed);
			$services[IAppManager::class] = $apps;
		}

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): object {
				if (isset($services[$id]) === false) {
					throw new \RuntimeException(message: 'not registered');
				}

				return $services[$id];
			}
		);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnArgument(argumentIndex: 0);

		return new RedactionSetup(
			container: $container,
			l10n: $l10n,
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			scanReader: $scans
		);
	}//end redactionSetup()

	/**
	 * A scan reader answering one read.
	 *
	 * @param array<string, mixed> $answer The read.
	 *
	 * @return ScanReader
	 */
	private function scans(array $answer): ScanReader {
		$scans = $this->createMock(originalClassName: ScanReader::class);
		$scans->method('read')->willReturn($answer);
		return $scans;
	}//end scans()

	/**
	 * Without OpenRegister nothing can be redacted.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterNoRedactionRuns(): void {
		$this->assertSame(
			expected: 'Redaction is unavailable because OpenRegister is not installed.',
			actual: $this->redactionSetup(installed: false)->unavailable()
		);
		$this->assertNull(actual: $this->redactionSetup()->unavailable());
		$this->assertNull(actual: $this->redactionSetup(installed: null)->unavailable());
	}//end testWithoutOpenRegisterNoRedactionRuns()

	/**
	 * A run carries the original, the two services and what OCR did.
	 *
	 * @return void
	 */
	public function testARunCarriesTheServicesAndTheScanRead(): void {
		$ocr = ['ran' => true, 'confidence' => 90.0, 'words' => 4, 'pages' => [1, 2]];
		$original = $this->createMock(originalClassName: File::class);

		$run = $this->redactionSetup(scans: $this->scans(answer: ['state' => ScanReader::READ, 'reason' => '', 'ocr' => $ocr]))->run(original: $original);

		$this->assertSame(expected: $original, actual: $run->original);
		$this->assertSame(expected: $this->services['OCA\OpenRegister\Service\FileService'], actual: $run->files);
		$this->assertSame(expected: $this->services['OCA\OpenRegister\Db\EntityRelationMapper'], actual: $run->relations);
		$this->assertSame(expected: $ocr, actual: $run->ocr);
		$this->assertSame(expected: '', actual: $run->refusal);
	}//end testARunCarriesTheServicesAndTheScanRead()

	/**
	 * A scan that cannot be read leaves the refusal on the run.
	 *
	 * @return void
	 */
	public function testABlockedScanLeavesTheRefusal(): void {
		$read = ['state' => ScanReader::BLOCKED, 'reason' => 'no OCR', 'ocr' => ScanReader::noOcr()];

		$run = $this->redactionSetup(scans: $this->scans(answer: $read))->run(original: $this->createMock(originalClassName: File::class));

		$this->assertSame(expected: 'no OCR', actual: $run->refusal);
	}//end testABlockedScanLeavesTheRefusal()

	/**
	 * Without OpenRegister's services there is no run.
	 *
	 * @return void
	 */
	public function testWithoutTheServicesThereIsNoRun(): void {
		$this->services = [];
		$scans = $this->createMock(originalClassName: ScanReader::class);
		$scans->expects($this->never())->method('read');

		$this->assertNull(actual: $this->redactionSetup(scans: $scans)->run(original: $this->createMock(originalClassName: File::class)));
	}//end testWithoutTheServicesThereIsNoRun()

	/**
	 * Without a scan reader given, one is built that leaves a typed document as it is.
	 *
	 * @return void
	 */
	public function testTheDefaultScanReaderLeavesATypedDocument(): void {
		$original = $this->createMock(originalClassName: File::class);
		$original->method('getMimeType')->willReturn('text/plain');

		$run = $this->redactionSetup()->run(original: $original);

		$this->assertSame(expected: ScanReader::noOcr(), actual: $run->ocr);
		$this->assertSame(expected: '', actual: $run->refusal);
	}//end testTheDefaultScanReaderLeavesATypedDocument()

	/**
	 * A verified redaction of a typed document, with the run that wrote it.
	 *
	 * @param string $mimeType The redacted file's type.
	 *
	 * @return array{0: RedactionRun, 1: array<string, mixed>}
	 */
	private function verifiedRun(string $mimeType): array {
		$run = new RedactionRun();
		$run->original = $this->createMock(originalClassName: File::class);
		$redacted = $this->createMock(originalClassName: File::class);
		$redacted->method('getMimeType')->willReturn($mimeType);
		$redacted->method('hash')->willReturn('final-hash');
		$run->redacted = $redacted;

		return [
			$run,
			[
				'anonymizedDocument' => '12',
				'anonymizedDocumentHash' => 'verified-hash',
				'redactionStatus' => DocumentRedactor::VERIFIED,
				'redactionMessage' => '',
				'redactionLog' => [],
				'redactionVerification' => [],
			],
		];
	}//end verifiedRun()

	/**
	 * A verified redaction that passes the text check keeps the hash of its final bytes.
	 *
	 * @return void
	 */
	public function testAFinishedRedactionCarriesItsTextAndFinalHash(): void {
		[$run, $result] = $this->verifiedRun(mimeType: 'application/vnd.oasis.opendocument.text');

		$finished = $this->redactionSetup()->finish(run: $run, result: $result);

		$this->assertSame(expected: DocumentRedactor::VERIFIED, actual: $finished['redactionStatus']);
		$this->assertSame(expected: 'final-hash', actual: $finished['anonymizedDocumentHash']);
		$this->assertTrue(condition: $finished['redactionText']['searchable']);
	}//end testAFinishedRedactionCarriesItsTextAndFinalHash()

	/**
	 * A redaction that fails the text check is failed with the reason and nothing to publish.
	 *
	 * @return void
	 */
	public function testARedactionThatFailsTheTextCheckFails(): void {
		[$run, $result] = $this->verifiedRun(mimeType: 'application/pdf');

		$finished = $this->redactionSetup(scans: $this->createMock(originalClassName: ScanReader::class))->finish(run: $run, result: $result);

		$this->assertSame(expected: DocumentRedactor::FAILED, actual: $finished['redactionStatus']);
		$this->assertSame(expected: '', actual: $finished['anonymizedDocument']);
		$this->assertSame(expected: '', actual: $finished['anonymizedDocumentHash']);
		$this->assertSame(expected: 'The text of the redacted file cannot be checked page by page.', actual: $finished['redactionMessage']);
		$this->assertFalse(condition: $finished['redactionText']['searchable']);
	}//end testARedactionThatFailsTheTextCheckFails()

	/**
	 * A redacted file whose final bytes cannot be hashed fails.
	 *
	 * @return void
	 */
	public function testAFinalHashThatCannotBeReadFails(): void {
		[$run, $result] = $this->verifiedRun(mimeType: 'text/plain');
		$redacted = $this->createMock(originalClassName: File::class);
		$redacted->method('getMimeType')->willReturn('text/plain');
		$redacted->method('hash')->willThrowException(new \RuntimeException(message: 'gone'));
		$run->redacted = $redacted;

		$finished = $this->redactionSetup()->finish(run: $run, result: $result);

		$this->assertSame(expected: DocumentRedactor::FAILED, actual: $finished['redactionStatus']);
		$this->assertSame(expected: 'The redacted file cannot be verified.', actual: $finished['redactionMessage']);
	}//end testAFinalHashThatCannotBeReadFails()

	/**
	 * A redaction that is not verified, or has no redacted file, is returned as it is.
	 *
	 * @return void
	 */
	public function testAnUnverifiedRedactionIsLeftAsItIs(): void {
		[$run, $result] = $this->verifiedRun(mimeType: 'application/pdf');
		$result['redactionStatus'] = DocumentRedactor::FAILED;

		$this->assertSame(expected: $result, actual: $this->redactionSetup()->finish(run: $run, result: $result));

		$result['redactionStatus'] = DocumentRedactor::VERIFIED;
		$run->redacted = null;
		$this->assertSame(expected: $result, actual: $this->redactionSetup()->finish(run: $run, result: $result));
	}//end testAnUnverifiedRedactionIsLeftAsItIs()
}//end class
