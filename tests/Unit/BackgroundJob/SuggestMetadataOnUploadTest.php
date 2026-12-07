<?php

/**
 * The upload job asks Hermiq about the publication's missing fields once the
 * file has text, stores the answers as pending suggestions, and waits for the
 * text otherwise (woo-metadata-suggestions REQ-WMS-005).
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
use OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterServicesInterface;
use OCA\OpenCatalogi\Service\MetadataSuggestion\HermiqMetadataClient;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionService;
use OCA\OpenCatalogi\Service\MetadataSuggestion\PublicationDocumentText;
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
	 * The proposals stored, as [proposal, publication id].
	 *
	 * @var array<int, array{0: array<string, mixed>, 1: string}>
	 */
	private array $stored = [];

	/**
	 * The jobs queued again, as [class, argument].
	 *
	 * @var array<int, array{0: string, 1: mixed}>
	 */
	private array $requeued = [];

	/**
	 * What Hermiq was asked, as [text, field keys, user].
	 *
	 * @var array<int, array{0: string, 1: array<int, string>, 2: string}>
	 */
	private array $asked = [];

	/**
	 * The job over doubles: one publication without a category or summary.
	 *
	 * @param bool $hasText Whether the file has extracted text.
	 * @param bool $hermiq Whether Hermiq can be asked.
	 *
	 * @return SuggestMetadataOnUpload
	 */
	private function job(bool $hasText=true, bool $hermiq=true): SuggestMetadataOnUpload {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(
			function (string $job, mixed $argument=null): void {
				$this->requeued[] = [$job, $argument];
			}
		);

		$fields = [
			['key' => 'wooCategory', 'label' => 'Woo information category', 'type' => 'select', 'options' => ['Besluiten']],
			['key' => 'summary', 'label' => 'Summary', 'type' => 'text', 'options' => []],
		];
		$rules = $this->createMock(MetadataSuggestionService::class);
		$rules->method('hermiqFields')->willReturn($fields);
		$rules->method('fromHermiq')->willReturnCallback(
			static fn (array $publication, array $values, array $existing): array => array_map(
				static fn (string $field, string $value): array => ['field' => $field, 'value' => $value, 'valueLabel' => $value, 'source' => 'hermiq', 'reason' => 'r'],
				array_keys($values),
				array_values($values)
			)
		);

		$client = $this->createMock(HermiqMetadataClient::class);
		$client->method('isAvailable')->willReturn($hermiq);
		$client->method('propose')->willReturnCallback(
			function (string $text, array $fields, string $userId): array {
				$this->asked[] = [$text, array_column($fields, 'key'), $userId];
				return ['wooCategory' => 'c_1', 'summary' => 'Het college besluit over de nieuwe speeltuin.'];
			}
		);

		$documents = $this->createMock(PublicationDocumentText::class);
		$documents->method('hasText')->willReturn($hasText);
		$documents->method('forPublication')->willReturn('Besluit over de speeltuin.');

		$store = $this->createMock(MetadataSuggestionStoreInterface::class);
		$store->method('isConfigured')->willReturn(true);
		$store->method('forPublication')->willReturn([]);
		$store->method('create')->willReturnCallback(
			function (array $proposal, string $publicationId): array {
				$this->stored[] = [$proposal, $publicationId];
				return $proposal;
			}
		);

		$objects = new class {
			public function find(string $id, string $register, string $schema): array {
				return ['id' => $id, 'title' => 'Besluit speeltuin'];
			}
		};
		$openRegister = $this->createMock(OpenRegisterServicesInterface::class);
		$openRegister->method('objectService')->willReturn($objects);

		return new SuggestMetadataOnUpload(
			$this->createMock(ITimeFactory::class),
			$jobList,
			$rules,
			$client,
			$documents,
			$store,
			$openRegister,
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
	 * A file with text: Hermiq is asked on the editor's behalf about the missing fields, each answer stored pending.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAFileWithTextAsksHermiqAndStoresPendingSuggestions(): void {
		$this->runJob($this->job(), SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 42, userId: 'editor'));

		$this->assertSame(expected: [['Besluit over de speeltuin.', ['wooCategory', 'summary'], 'editor']], actual: $this->asked);
		$this->assertSame(expected: [['wooCategory', 'pub-1'], ['summary', 'pub-1']], actual: array_map(
			static fn (array $row): array => [$row[0]['field'], $row[1]],
			$this->stored
		));
		$this->assertSame(expected: [], actual: $this->requeued);
	}//end testAFileWithTextAsksHermiqAndStoresPendingSuggestions()

	/**
	 * A file without extracted text yet: Hermiq is not asked; the job comes back,
	 * until MAX_ATTEMPTS runs have waited.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAFileWithoutTextYetWaitsAndThenGivesUp(): void {
		$job = $this->job(hasText: false);
		$this->runJob($job, SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 42, userId: 'editor'));
		$this->runJob($job, SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 42, userId: 'editor', attempt: (SuggestMetadataOnUpload::MAX_ATTEMPTS - 1)));

		$this->assertSame(expected: [], actual: $this->asked);
		$this->assertSame(expected: [], actual: $this->stored);
		$this->assertSame(
			expected: [[SuggestMetadataOnUpload::class, SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 42, userId: 'editor', attempt: 1)]],
			actual: $this->requeued
		);
	}//end testAFileWithoutTextYetWaitsAndThenGivesUp()

	/**
	 * Without Hermiq, or with an incomplete argument, nothing is asked, stored or queued.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testWithoutHermiqOrAFullArgumentNothingHappens(): void {
		$this->runJob($this->job(hermiq: false), SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 42, userId: 'editor'));
		$this->runJob($this->job(), SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 0, userId: 'editor'));
		$this->runJob($this->job(), SuggestMetadataOnUpload::argument(register: '5', schema: '7', id: 'pub-1', fileId: 42, userId: ''));

		$this->assertSame(expected: [], actual: $this->asked);
		$this->assertSame(expected: [], actual: $this->stored);
		$this->assertSame(expected: [], actual: $this->requeued);
	}//end testWithoutHermiqOrAFullArgumentNothingHappens()
}//end class
