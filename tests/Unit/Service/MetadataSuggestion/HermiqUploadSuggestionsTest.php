<?php

/**
 * After an upload, Hermiq is asked about the publication's missing fields and
 * each answer is stored pending (woo-metadata-suggestions REQ-WMS-005).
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

namespace Unit\Service\MetadataSuggestion;

use OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterServicesInterface;
use OCA\OpenCatalogi\Service\MetadataSuggestion\HermiqMetadataClient;
use OCA\OpenCatalogi\Service\MetadataSuggestion\HermiqUploadSuggestions;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionService;
use OCA\OpenCatalogi\Service\MetadataSuggestion\PublicationDocumentText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for HermiqUploadSuggestions.
 */
#[CoversClass(HermiqUploadSuggestions::class)]
final class HermiqUploadSuggestionsTest extends TestCase {

	/**
	 * The proposals stored, as [field, publication id].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private array $stored = [];

	/**
	 * What Hermiq was asked, as [text, field keys, user].
	 *
	 * @var array<int, array{0: string, 1: array<int, string>, 2: string}>
	 */
	private array $asked = [];

	/**
	 * The suggester over doubles: one publication without a category or summary.
	 *
	 * @param array<string, mixed>|null $answer What Hermiq answers, null for no answer.
	 * @param bool $configured Whether the suggestions are set up.
	 * @param bool $hermiq Whether Hermiq can be asked.
	 * @param array<int, array<string, mixed>> $fields The fields the publication lacks.
	 *
	 * @return HermiqUploadSuggestions
	 */
	private function suggester(?array $answer=['wooCategory' => 'c_1', 'summary' => 'Kort.'], bool $configured=true, bool $hermiq=true, array $fields=[['key' => 'wooCategory'], ['key' => 'summary']], array $existing=[]): HermiqUploadSuggestions {
		$rules = $this->createMock(MetadataSuggestionService::class);
		$rules->method('hermiqFields')->willReturn($fields);
		$rules->method('fromHermiq')->willReturnCallback(
			static fn (array $publication, array $values, array $existing): array => array_map(
				static fn (string $field): array => ['field' => $field, 'value' => (string)$values[$field], 'valueLabel' => '', 'source' => 'hermiq', 'reason' => 'r'],
				array_values(array_diff(array_keys($values), array_column($existing, 'field')))
			)
		);

		$client = $this->createMock(HermiqMetadataClient::class);
		$client->method('isAvailable')->willReturn($hermiq);
		$client->method('propose')->willReturnCallback(
			function (string $text, array $fields, string $userId) use ($answer): ?array {
				$this->asked[] = [$text, array_column($fields, 'key'), $userId];
				return $answer;
			}
		);

		$documents = $this->createMock(PublicationDocumentText::class);
		$documents->method('forPublication')->willReturn('Besluit over de speeltuin.');
		$documents->method('hasText')->willReturnCallback(static fn (int $fileId): bool => $fileId === 42);

		$store = $this->createMock(MetadataSuggestionStoreInterface::class);
		$store->method('isConfigured')->willReturn($configured);
		$store->method('forPublication')->willReturn($existing);
		$store->method('create')->willReturnCallback(
			function (array $proposal, string $publicationId): array {
				$this->stored[] = [$proposal['field'], $publicationId];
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

		return new HermiqUploadSuggestions($rules, $client, $documents, $store, $openRegister);
	}//end suggester()

	/**
	 * Hermiq is asked on the uploader's behalf about the missing fields, and each checked answer is stored pending.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testHermiqIsAskedAndItsAnswersAreStoredPending(): void {
		$stored = $this->suggester()->suggest(register: '5', schema: '7', id: 'pub-1', userId: 'editor');

		$this->assertSame(expected: 2, actual: $stored);
		$this->assertSame(expected: [['Besluit over de speeltuin.', ['wooCategory', 'summary'], 'editor']], actual: $this->asked);
		$this->assertSame(expected: [['wooCategory', 'pub-1'], ['summary', 'pub-1']], actual: $this->stored);
	}//end testHermiqIsAskedAndItsAnswersAreStoredPending()

	/**
	 * No open field asks nothing; Hermiq without an answer stores nothing.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	/**
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function testAFieldWithAStoredProposalIsNotProposedAgain(): void {
		$stored = $this->suggester(existing: [['field' => 'summary', 'value' => 'Eerder.']])->suggest(register: '5', schema: '7', id: 'pub-1', userId: 'editor');

		$this->assertSame(expected: 1, actual: $stored);
		$this->assertSame(expected: [['wooCategory', 'pub-1']], actual: $this->stored);
	}//end testAFieldWithAStoredProposalIsNotProposedAgain()

	public function testNoOpenFieldOrNoAnswerStoresNothing(): void {
		$this->assertSame(expected: 0, actual: $this->suggester(fields: [])->suggest(register: '5', schema: '7', id: 'pub-1', userId: 'editor'));
		$this->assertSame(expected: [], actual: $this->asked);

		$this->assertSame(expected: 0, actual: $this->suggester(answer: null)->suggest(register: '5', schema: '7', id: 'pub-1', userId: 'editor'));
		$this->assertSame(expected: [], actual: $this->stored);
	}//end testNoOpenFieldOrNoAnswerStoresNothing()

	/**
	 * Available only with the suggestions set up and Hermiq answering; the text check is the file's own.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAvailabilityAndTheFilesText(): void {
		$this->assertTrue($this->suggester()->isAvailable());
		$this->assertFalse($this->suggester(configured: false)->isAvailable());
		$this->assertFalse($this->suggester(hermiq: false)->isAvailable());
		$this->assertTrue($this->suggester()->hasText(fileId: 42));
		$this->assertFalse($this->suggester()->hasText(fileId: 43));
	}//end testAvailabilityAndTheFilesText()
}//end class
