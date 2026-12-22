<?php

/**
 * Unit tests for MetadataSuggestionDecisions: overview, accept and reject.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-nothing-is-written-until-a-person-accepts-req-wms-003
 */

declare(strict_types=1);

namespace Unit\Service\MetadataSuggestion;

use DateTimeImmutable;
use JsonSerializable;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Exception\MetadataSuggestionRefusedException;
use OCA\OpenCatalogi\Exception\RequestRefusedException;
use OCA\OpenCatalogi\Service\MetadataSuggestion\HermiqMetadataClient;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionDecisions;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionService;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionStore;
use OCA\OpenCatalogi\Service\MetadataSuggestion\PublicationDocumentText;
use OCA\OpenCatalogi\Service\Publication\PublicationRights;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * OpenRegister refusing the caller, as the decisions recognise it by its class name.
 */
class DecisionsNotAuthorizedException extends RuntimeException {
}

/**
 * A person sees the suggestions, accepts or rejects one, behind the publication's rights.
 */
#[CoversClass(MetadataSuggestionDecisions::class)]
#[UsesClass(RequestRefusedException::class)]
final class MetadataSuggestionDecisionsTest extends TestCase {

	/** @var MetadataSuggestionStore&MockObject */
	private MetadataSuggestionStore $store;

	/** @var PublicationRights&MockObject */
	private PublicationRights $rights;

	/** @var HermiqMetadataClient&MockObject */
	private HermiqMetadataClient $hermiq;

	/** @var OpenRegisterLookupInterface&MockObject */
	private OpenRegisterLookupInterface $lookup;

	/**
	 * The publication OpenRegister answers, or what it throws.
	 *
	 * @var mixed
	 */
	private mixed $found = null;

	/**
	 * What OpenRegister throws on a save, if anything.
	 *
	 * @var Throwable|null
	 */
	private ?Throwable $saveFailure = null;

	/**
	 * The saves made, as [object, uuid, rbac].
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $saved = [];

	/**
	 * Configured suggestions and an installed OpenRegister answering a publication 'p-1'.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = $this->createMock(originalClassName: MetadataSuggestionStore::class);
		$this->rights = $this->createMock(originalClassName: PublicationRights::class);
		$this->hermiq = $this->createMock(originalClassName: HermiqMetadataClient::class);
		$this->lookup = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$this->lookup->method('registerConfiguration')->willReturn(['register' => '1', 'schema' => '2']);
		$this->found = new class implements JsonSerializable {
			/**
			 * The publication's properties, as OpenRegister's entity serialises them.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['id' => 'p-1', '@self' => ['x' => 1], 'title' => 'Besluit'];
			}
		};
		$this->saved = [];
		$this->saveFailure = null;
	}//end setUp()

	/**
	 * The decisions over the doubles.
	 *
	 * @param bool $installed  Whether OpenRegister is installed.
	 * @param bool $configured Whether the suggestion schema is configured.
	 *
	 * @return MetadataSuggestionDecisions
	 */
	private function decisions(bool $installed=true, bool $configured=true): MetadataSuggestionDecisions {
		$this->lookup->method('isInstalled')->willReturn($installed);
		$this->store->method('isConfigured')->willReturn($configured);
		$test = $this;
		$objects = new class ($test) {
			/**
			 * The OpenRegister object service double.
			 *
			 * @param MetadataSuggestionDecisionsTest $test The test holding the answers.
			 */
			public function __construct(private readonly MetadataSuggestionDecisionsTest $test) {
			}

			/**
			 * The publication, or a throw.
			 *
			 * @param string $id      The uuid.
			 * @param mixed  $options The find options.
			 * @param bool   $_rbac   Whether RBAC applies.
			 *
			 * @return mixed
			 */
			public function find(string $id, mixed $options, bool $_rbac): mixed {
				$this->test->reads[] = [$options, $_rbac];

				return $this->test->answerFind();
			}

			/**
			 * Record a save, or throw.
			 *
			 * @param array<string, mixed> $object  The record.
			 * @param mixed                $options The save options.
			 * @param bool                 $_rbac   Whether RBAC applies.
			 *
			 * @return mixed
			 */
			public function saveObject(array $object, mixed $options, bool $_rbac): mixed {
				return $this->test->answerSave(object: $object, uuid: $options->uuid, rbac: $_rbac);
			}
		};
		$this->lookup->method('objectService')->willReturn($objects);
		$time = $this->createMock(originalClassName: ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable('2026-12-08T10:00:00+02:00'));

		return new MetadataSuggestionDecisions(
			$this->store,
			$this->rights,
			$this->lookup,
			$this->createMock(originalClassName: MetadataSuggestionService::class),
			$this->hermiq,
			$this->createMock(originalClassName: PublicationDocumentText::class),
			$time
		);
	}//end decisions()

	/**
	 * The options and RBAC flag of each publication read.
	 *
	 * @var list<array{0: mixed, 1: bool}>
	 */
	public array $reads = [];

	/**
	 * What the find double answers.
	 *
	 * @return mixed
	 */
	public function answerFind(): mixed {
		if ($this->found instanceof Throwable) {
			throw $this->found;
		}

		return $this->found;
	}//end answerFind()

	/**
	 * What the save double answers.
	 *
	 * @param array<string, mixed> $object The record.
	 * @param mixed                $uuid   The uuid saved under.
	 * @param bool                 $rbac   Whether RBAC applies.
	 *
	 * @return mixed
	 */
	public function answerSave(array $object, mixed $uuid, bool $rbac): mixed {
		if ($this->saveFailure !== null) {
			throw $this->saveFailure;
		}

		$this->saved[] = [$object, $uuid, $rbac];
		return $object;
	}//end answerSave()

	/**
	 * Assert a call is refused with the given error and status.
	 *
	 * @param callable $call   The call.
	 * @param string   $error  The expected error.
	 * @param int      $status The expected status.
	 *
	 * @return void
	 */
	private function assertRefused(callable $call, string $error, int $status): void {
		try {
			$call();
			$this->fail(message: 'Expected a refusal '.$error);
		} catch (MetadataSuggestionRefusedException $e) {
			$this->assertSame(expected: [$error, $status], actual: [$e->error(), $e->status()]);
		}
	}//end assertRefused()

	/**
	 * The overview lists the suggestions and offers Hermiq to a caller who may decide.
	 *
	 * @return void
	 */
	public function testOverviewOffersHermiqToACallerWhoMayDecide(): void {
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->hermiq->method('isAvailable')->willReturn(true);
		$this->store->expects($this->once())->method('forPublication')->with('p-1')->willReturn([['id' => 's-1']]);

		$this->assertSame(
			expected: ['suggestions' => [['id' => 's-1']], 'hermiq' => true, 'canDecide' => true],
			actual: $this->decisions()->overview(publicationId: 'p-1')
		);
	}//end testOverviewOffersHermiqToACallerWhoMayDecide()

	/**
	 * A reader who may not decide is not offered Hermiq, even when it is installed.
	 *
	 * @return void
	 */
	public function testOverviewHidesHermiqFromAReader(): void {
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->hermiq->method('isAvailable')->willReturn(true);
		$this->store->method('forPublication')->willReturn([]);

		$this->assertSame(
			expected: ['suggestions' => [], 'hermiq' => false, 'canDecide' => false],
			actual: $this->decisions()->overview(publicationId: 'p-1')
		);
	}//end testOverviewHidesHermiqFromAReader()

	/**
	 * Without OpenRegister or without the suggestion schema the overview answers 503.
	 *
	 * @return void
	 */
	public function testOverviewIsRefusedWhenNotConfigured(): void {
		$this->assertRefused(fn () => $this->decisions(installed: true, configured: false)->overview(publicationId: 'p-1'), 'not-configured', 503);
	}//end testOverviewIsRefusedWhenNotConfigured()

	/**
	 * Without OpenRegister the overview answers 503.
	 *
	 * @return void
	 */
	public function testOverviewIsRefusedWithoutOpenRegister(): void {
		$this->assertRefused(fn () => $this->decisions(installed: false)->overview(publicationId: 'p-1'), 'not-configured', 503);
	}//end testOverviewIsRefusedWithoutOpenRegister()

	/**
	 * The publication is read as the caller, with RBAC, in the configured register and schema.
	 *
	 * @return void
	 */
	public function testThePublicationIsReadWithRbacInTheConfiguredRegisterAndSchema(): void {
		$this->decisions()->overview(publicationId: 'p-1');

		$this->assertCount(1, $this->reads);
		$this->assertTrue($this->reads[0][1]);
		$this->assertSame(['1', '2'], [$this->reads[0][0]->register, $this->reads[0][0]->schema]);
	}//end testThePublicationIsReadWithRbacInTheConfiguredRegisterAndSchema()

	/**
	 * A publication OpenRegister refuses to show answers 404.
	 *
	 * @return void
	 */
	public function testAnUnreadablePublicationAnswersNotFound(): void {
		$this->found = new DecisionsNotAuthorizedException('no');
		$this->assertRefused(fn () => $this->decisions()->overview(publicationId: 'p-1'), 'not-found', 404);
	}//end testAnUnreadablePublicationAnswersNotFound()

	/**
	 * A publication that does not exist answers 404.
	 *
	 * @return void
	 */
	public function testAMissingPublicationAnswersNotFound(): void {
		$this->found = new DoesNotExistException('gone');
		$this->assertRefused(fn () => $this->decisions()->overview(publicationId: 'p-1'), 'not-found', 404);
	}//end testAMissingPublicationAnswersNotFound()

	/**
	 * Any other failure reading the publication answers 503.
	 *
	 * @return void
	 */
	public function testAnyOtherReadFailureAnswersNotConfigured(): void {
		$this->found = new RuntimeException('boom');
		$this->assertRefused(fn () => $this->decisions()->overview(publicationId: 'p-1'), 'not-configured', 503);
	}//end testAnyOtherReadFailureAnswersNotConfigured()

	/**
	 * A find that answers no object answers 404.
	 *
	 * @return void
	 */
	public function testANonObjectAnswerIsNotFound(): void {
		$this->found = null;
		$this->assertRefused(fn () => $this->decisions()->overview(publicationId: 'p-1'), 'not-found', 404);
	}//end testANonObjectAnswerIsNotFound()

	/**
	 * Accepting writes the value with RBAC on, without id and @self, then records the decision in UTC.
	 *
	 * @return void
	 */
	public function testAcceptWritesTheValueAndRecordsTheDecision(): void {
		$suggestion = ['id' => 's-1', 'publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING, 'field' => 'summary', 'value' => 'Kort'];
		$this->store->method('find')->with('s-1')->willReturn($suggestion);
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->store->expects($this->once())->method('decide')
			->with($suggestion, MetadataSuggestionStore::STATUS_ACCEPTED, 'editor', '2026-12-08T08:00:00+00:00')
			->willReturn(['id' => 's-1', 'status' => 'accepted']);

		$result = $this->decisions()->accept(id: 's-1', userId: 'editor');

		$this->assertSame(expected: ['id' => 's-1', 'status' => 'accepted'], actual: $result);
		$this->assertSame(expected: [[['title' => 'Besluit', 'summary' => 'Kort'], 'p-1', true]], actual: $this->saved);
	}//end testAcceptWritesTheValueAndRecordsTheDecision()

	/**
	 * A suggestion for a field outside the list is refused before anything is written.
	 *
	 * @return void
	 */
	public function testAcceptRefusesAnUnknownField(): void {
		$this->store->method('find')->willReturn(['publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING, 'field' => 'secret']);
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->store->expects($this->never())->method('decide');

		$this->assertRefused(fn () => $this->decisions()->accept(id: 's-1', userId: 'editor'), 'unknown-field', 409);
		$this->assertSame(expected: [], actual: $this->saved);
	}//end testAcceptRefusesAnUnknownField()

	/**
	 * A reader who may not update the publication cannot accept: refused, nothing written, nothing decided.
	 *
	 * @return void
	 */
	public function testAReaderWithoutTheUpdateRightCannotAccept(): void {
		$this->store->method('find')->willReturn(['id' => 's-1', 'publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING, 'field' => 'summary', 'value' => 'Kort']);
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->store->expects($this->never())->method('decide');

		$this->assertRefused(fn () => $this->decisions()->accept(id: 's-1', userId: 'reader'), 'forbidden', 403);
		$this->assertSame(expected: [], actual: $this->saved);
	}//end testAReaderWithoutTheUpdateRightCannotAccept()

	/**
	 * OpenRegister refusing the write answers 403 and nothing is decided.
	 *
	 * @return void
	 */
	public function testARefusedWriteIsForbiddenAndNotDecided(): void {
		$this->store->method('find')->willReturn(['publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING, 'field' => 'title', 'value' => 'X']);
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->saveFailure = new DecisionsNotAuthorizedException('no');
		$this->store->expects($this->never())->method('decide');

		$this->assertRefused(fn () => $this->decisions()->accept(id: 's-1', userId: 'editor'), 'forbidden', 403);
	}//end testARefusedWriteIsForbiddenAndNotDecided()

	/**
	 * OpenRegister rejecting the value answers 400.
	 *
	 * @return void
	 */
	public function testARejectedWriteIsNotSaved(): void {
		$this->store->method('find')->willReturn(['publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING, 'field' => 'title', 'value' => 'X']);
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->saveFailure = new RuntimeException('invalid');

		$this->assertRefused(fn () => $this->decisions()->accept(id: 's-1', userId: 'editor'), 'not-saved', 400);
	}//end testARejectedWriteIsNotSaved()

	/**
	 * Rejecting records the decision and writes nothing to the publication.
	 *
	 * @return void
	 */
	public function testRejectRecordsTheDecisionOnly(): void {
		$suggestion = ['id' => 's-1', 'publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING, 'field' => 'title'];
		$this->store->method('find')->willReturn($suggestion);
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->store->expects($this->once())->method('decide')
			->with($suggestion, MetadataSuggestionStore::STATUS_REJECTED, 'editor', '2026-12-08T08:00:00+00:00')
			->willReturn(['status' => 'rejected']);

		$this->assertSame(expected: ['status' => 'rejected'], actual: $this->decisions()->reject(id: 's-1', userId: 'editor'));
		$this->assertSame(expected: [], actual: $this->saved);
	}//end testRejectRecordsTheDecisionOnly()

	/**
	 * An unknown suggestion, or one without a publication, answers 404.
	 *
	 * @return void
	 */
	public function testAnUnknownSuggestionIsNotFound(): void {
		$this->store->method('find')->willReturnOnConsecutiveCalls(null, ['publication' => '']);
		$decisions = $this->decisions();

		$this->assertRefused(fn () => $decisions->reject(id: 's-1', userId: 'editor'), 'not-found', 404);
		$this->assertRefused(fn () => $decisions->reject(id: 's-2', userId: 'editor'), 'not-found', 404);
	}//end testAnUnknownSuggestionIsNotFound()

	/**
	 * A caller without the update right is refused with 403.
	 *
	 * @return void
	 */
	public function testWithoutTheUpdateRightTheDecisionIsForbidden(): void {
		$this->store->method('find')->willReturn(['publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_PENDING]);
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->store->expects($this->never())->method('decide');

		$this->assertRefused(fn () => $this->decisions()->reject(id: 's-1', userId: 'editor'), 'forbidden', 403);
	}//end testWithoutTheUpdateRightTheDecisionIsForbidden()

	/**
	 * A suggestion already decided is refused with 409.
	 *
	 * @return void
	 */
	public function testADecidedSuggestionIsRefused(): void {
		$this->store->method('find')->willReturn(['publication' => 'p-1', 'status' => MetadataSuggestionStore::STATUS_ACCEPTED]);
		$this->rights->method('mayUpdate')->willReturn(true);

		$this->assertRefused(fn () => $this->decisions()->reject(id: 's-1', userId: 'editor'), 'already-decided', 409);
	}//end testADecidedSuggestionIsRefused()
}//end class
