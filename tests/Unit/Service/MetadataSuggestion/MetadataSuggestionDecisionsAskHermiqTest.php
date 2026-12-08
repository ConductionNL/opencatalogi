<?php

/**
 * Unit tests for MetadataSuggestionDecisions::askHermiq().
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-hermiq-may-add-suggestions-never-replace-them-req-wms-002
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
 */

declare(strict_types=1);

namespace Unit\Service\MetadataSuggestion;

use OCA\OpenCatalogi\Exception\RequestRefusedException;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Exception\MetadataSuggestionRefusedException;
use OCA\OpenCatalogi\Service\MetadataSuggestion\HermiqMetadataClient;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionDecisions;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionService;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionStore;
use OCA\OpenCatalogi\Service\MetadataSuggestion\PublicationDocumentText;
use OCA\OpenCatalogi\Service\Publication\PublicationRights;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Hermiq is asked about the publication's open fields and each proposal is stored as a new suggestion.
 * @uses \OCA\OpenCatalogi\Exception\RequestRefusedException
 */
#[CoversClass(MetadataSuggestionDecisions::class)]
#[UsesClass(RequestRefusedException::class)]
final class MetadataSuggestionDecisionsAskHermiqTest extends TestCase {

	/** @var MetadataSuggestionStore&MockObject */
	private MetadataSuggestionStore $store;

	/** @var MetadataSuggestionService&MockObject */
	private MetadataSuggestionService $suggestions;

	/** @var HermiqMetadataClient&MockObject */
	private HermiqMetadataClient $hermiq;

	/**
	 * Configured suggestions, a readable and updatable publication, and Hermiq installed.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = $this->createMock(originalClassName: MetadataSuggestionStore::class);
		$this->store->method('isConfigured')->willReturn(true);
		$this->store->method('forPublication')->willReturn([['field' => 'title', 'value' => 'Kept']]);
		$this->suggestions = $this->createMock(originalClassName: MetadataSuggestionService::class);
		$this->hermiq = $this->createMock(originalClassName: HermiqMetadataClient::class);
	}//end setUp()

	/**
	 * The decisions over the doubles, with a publication 'p-1' titled 'Besluit'.
	 *
	 * @return MetadataSuggestionDecisions
	 */
	private function decisions(): MetadataSuggestionDecisions {
		$objects = new class {
			/**
			 * The publication, as OpenRegister's entity.
			 *
			 * @param string $id      The publication's uuid.
			 * @param mixed  $options The find options.
			 * @param bool   $_rbac   Whether RBAC applies.
			 *
			 * @return object The entity.
			 */
			public function find(string $id, mixed $options, bool $_rbac): object {
				return new class ($id) implements \JsonSerializable {
					/**
					 * The entity of one publication.
					 *
					 * @param string $id The publication's uuid.
					 */
					public function __construct(private readonly string $id) {
					}

					/**
					 * The publication's properties.
					 *
					 * @return array<string, string>
					 */
					public function jsonSerialize(): array {
						return ['id' => $this->id, 'title' => 'Besluit'];
					}
				};
			}
		};
		$lookup = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$lookup->method('isInstalled')->willReturn(true);
		$lookup->method('objectService')->willReturn($objects);
		$lookup->method('registerConfiguration')->willReturn(['register' => '1', 'schema' => '2']);
		$rights = $this->createMock(originalClassName: PublicationRights::class);
		$rights->method('mayUpdate')->willReturn(true);
		$documents = $this->createMock(originalClassName: PublicationDocumentText::class);
		$documents->method('forPublication')->willReturn('The documents.');

		return new MetadataSuggestionDecisions(
			$this->store,
			$rights,
			$lookup,
			$this->suggestions,
			$this->hermiq,
			$documents,
			$this->createMock(originalClassName: ITimeFactory::class)
		);
	}//end decisions()

	/**
	 * Each of Hermiq's proposals is stored on the publication, in the proposals' order.
	 *
	 * @return void
	 */
	public function testEveryProposalIsStoredOnThePublicationInItsOrder(): void {
		$this->hermiq->method('isAvailable')->willReturn(true);
		$this->suggestions->method('hermiqFields')->with(['id' => 'p-1', 'title' => 'Besluit'])->willReturn(['wooCategory', 'summary']);
		$this->hermiq->expects($this->once())->method('propose')
			->with('The documents.', ['wooCategory', 'summary'], 'editor')
			->willReturn(['wooCategory' => 'c_1', 'summary' => 'Kort']);
		$proposals = [
			['field' => 'wooCategory', 'value' => 'c_1', 'valueLabel' => 'Besluiten', 'source' => 'hermiq', 'reason' => 'r'],
			['field' => 'summary', 'value' => 'Kort', 'valueLabel' => 'Kort', 'source' => 'hermiq', 'reason' => 'r'],
		];
		$this->suggestions->method('fromHermiq')
			->with(['id' => 'p-1', 'title' => 'Besluit'], ['wooCategory' => 'c_1', 'summary' => 'Kort'], [['field' => 'title', 'value' => 'Kept']])
			->willReturn($proposals);
		$stored = [];
		$this->store->method('create')->willReturnCallback(
			static function (array $proposal, string $publicationId) use (&$stored): array {
				$stored[] = $publicationId;
				return ['id' => 's-' . count($stored), 'field' => $proposal['field']];
			}
		);

		$created = $this->decisions()->askHermiq(publicationId: 'p-1', userId: 'editor');

		$this->assertSame(
			expected: [['id' => 's-1', 'field' => 'wooCategory'], ['id' => 's-2', 'field' => 'summary']],
			actual: $created
		);
		$this->assertSame(expected: ['p-1', 'p-1'], actual: $stored);
	}//end testEveryProposalIsStoredOnThePublicationInItsOrder()

	/**
	 * Hermiq being away refuses the ask with 409 before anything is asked or stored.
	 *
	 * @return void
	 */
	public function testWithoutHermiqNothingIsAskedOrStored(): void {
		$this->hermiq->method('isAvailable')->willReturn(false);
		$this->hermiq->expects($this->never())->method('propose');
		$this->store->expects($this->never())->method('create');

		try {
			$this->decisions()->askHermiq(publicationId: 'p-1', userId: 'editor');
			$this->fail(message: 'Hermiq being away must refuse the ask.');
		} catch (MetadataSuggestionRefusedException $e) {
			$this->assertSame(expected: ['hermiq-unavailable', 409], actual: [$e->error(), $e->status()]);
		}
	}//end testWithoutHermiqNothingIsAskedOrStored()

	/**
	 * A publication without an open field answers no suggestions and Hermiq is not asked.
	 *
	 * @return void
	 */
	public function testWithNoOpenFieldHermiqIsNotAsked(): void {
		$this->hermiq->method('isAvailable')->willReturn(true);
		$this->suggestions->method('hermiqFields')->willReturn([]);
		$this->hermiq->expects($this->never())->method('propose');

		$this->assertSame(expected: [], actual: $this->decisions()->askHermiq(publicationId: 'p-1', userId: 'editor'));
	}//end testWithNoOpenFieldHermiqIsNotAsked()

	/**
	 * Hermiq without an answer refuses the ask and stores nothing.
	 *
	 * @return void
	 */
	public function testAnAnswerlessHermiqIsRefusedAndNothingIsStored(): void {
		$this->hermiq->method('isAvailable')->willReturn(true);
		$this->suggestions->method('hermiqFields')->willReturn(['summary']);
		$this->hermiq->method('propose')->willReturn(null);
		$this->store->expects($this->never())->method('create');

		$this->expectException(exception: MetadataSuggestionRefusedException::class);
		$this->decisions()->askHermiq(publicationId: 'p-1', userId: 'editor');
	}//end testAnAnswerlessHermiqIsRefusedAndNothingIsStored()
}//end class
