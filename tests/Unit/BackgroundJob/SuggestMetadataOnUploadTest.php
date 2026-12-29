<?php

/**
 * The upload job asks Hermiq once the file has text and waits for the text
 * otherwise (woo-metadata-suggestions REQ-WMS-005).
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
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\SuggestMetadataOnUpload;
use OCA\OpenCatalogi\Contract\HermiqUploadSuggesterInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Tests for SuggestMetadataOnUpload.
 */
#[CoversClass(SuggestMetadataOnUpload::class)]
final class SuggestMetadataOnUploadTest extends TestCase {

	/**
	 * The jobs queued again, as [class, argument].
	 *
	 * @var array<int, array{0: string, 1: mixed}>
	 */
	private array $requeued = [];

	/**
	 * What was asked of the suggester, as [register, schema, id, user].
	 *
	 * @var array<int, array{0: string, 1: string, 2: string, 3: string}>
	 */
	private array $asked = [];

	/**
	 * The job over a doubled suggester.
	 *
	 * @param bool $hasText Whether the file has extracted text.
	 * @param bool $available Whether an upload can lead to suggestions.
	 *
	 * @return SuggestMetadataOnUpload
	 */
	private function job(bool $hasText=true, bool $available=true): SuggestMetadataOnUpload {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(
			function (string $job, mixed $argument=null): void {
				$this->requeued[] = [$job, $argument];
			}
		);

		$uploads = $this->createMock(HermiqUploadSuggesterInterface::class);
		$uploads->method('isAvailable')->willReturn($available);
		$uploads->method('hasText')->willReturn($hasText);
		$uploads->method('suggest')->willReturnCallback(
			function (string $register, string $schema, string $id, string $userId): int {
				$this->asked[] = [$register, $schema, $id, $userId];
				return 2;
			}
		);

		return new SuggestMetadataOnUpload(
			$this->createMock(ITimeFactory::class),
			$jobList,
			$uploads,
			$this->createMock(LoggerInterface::class)
		);
	}//end job()

	/**
	 * Run the job with an argument.
	 *
	 * @param SuggestMetadataOnUpload $job The job.
	 * @param array<string, mixed> $argument The argument.
	 *
	 * @return void
	 */
	private function runJob(SuggestMetadataOnUpload $job, array $argument): void {
		(new ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}//end runJob()

	/**
	 * A file with text: Hermiq is asked about the publication on the editor's behalf, once.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAFileWithTextAsksHermiqOnTheEditorsBehalf(): void {
		$this->runJob($this->job(), SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor']));

		$this->assertSame(expected: [['5', '7', 'pub-1', 'editor']], actual: $this->asked);
		$this->assertSame(expected: [], actual: $this->requeued);
	}//end testAFileWithTextAsksHermiqOnTheEditorsBehalf()

	/**
	 * A file without extracted text yet: Hermiq is not asked; the job comes back,
	 * with its argument in the same key order, until MAX_ATTEMPTS runs have waited.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAFileWithoutTextYetWaitsAndThenGivesUp(): void {
		$job = $this->job(hasText: false);
		$this->runJob($job, SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor']));
		$this->runJob($job, SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor'], attempt: (SuggestMetadataOnUpload::MAX_ATTEMPTS - 1)));

		$this->assertSame(expected: [], actual: $this->asked);
		$this->assertSame(
			expected: [[SuggestMetadataOnUpload::class, SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor'], attempt: 1)]],
			actual: $this->requeued
		);
	}//end testAFileWithoutTextYetWaitsAndThenGivesUp()

	/**
	 * Without Hermiq, or with an incomplete argument, nothing is asked or queued.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testWithoutHermiqOrAFullArgumentNothingHappens(): void {
		$this->runJob($this->job(available: false), SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor']));
		$this->runJob($this->job(), SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 0, 'userId' => 'editor']));
		$this->runJob($this->job(), SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => '']));

		$this->assertSame(expected: [], actual: $this->asked);
		$this->assertSame(expected: [], actual: $this->requeued);
	}//end testWithoutHermiqOrAFullArgumentNothingHappens()

	/**
	 * A Hermiq failure is logged with the publication and not raised, and the job is not queued again.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAHermiqFailureIsLoggedNotRaised(): void {
		$uploads = $this->createMock(HermiqUploadSuggesterInterface::class);
		$uploads->method('isAvailable')->willReturn(true);
		$uploads->method('hasText')->willReturn(true);
		$failure = new \RuntimeException('Hermiq is down');
		$uploads->method('suggest')->willThrowException($failure);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[SuggestMetadataOnUpload] no Hermiq suggestions for pub-1: Hermiq is down',
			['exception' => $failure]
		);

		$job = new SuggestMetadataOnUpload($this->createMock(ITimeFactory::class), $jobList, $uploads, $logger);
		$this->runJob($job, SuggestMetadataOnUpload::argument(file: ['register' => '5', 'schema' => '7', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor']));
	}//end testAHermiqFailureIsLoggedNotRaised()

}//end class
