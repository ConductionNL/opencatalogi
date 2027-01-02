<?php

/**
 * AgentPublishing test: an agent publishes only what a human approved, through the publish button's checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Publication;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Service\Publication\AgentPublishing;
use OCA\OpenCatalogi\Service\Publication\ObjectProperties;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The service over doubles of OpenRegister's object service, the rights, the state service and the transition.
 *
 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
 */
#[CoversClass(AgentPublishing::class)]
#[UsesClass(ObjectProperties::class)]
class AgentPublishingTest extends TestCase {

	/**
	 * The stored publications by id: `status`, and the test's own `_documents`, `_embargo`, `_mayUpdate`.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $stored = [];

	/**
	 * The transitions run: id and the stored state passed.
	 *
	 * @var list<array{id: string, stored: string, date: string}>
	 */
	private array $published = [];

	/**
	 * The callers the embargo check was asked about.
	 *
	 * @var list<mixed>
	 */
	private array $embargoCallers = [];

	/**
	 * The find calls, with their RBAC flag.
	 *
	 * @var list<array{id: string, rbac: bool}>
	 */
	private array $finds = [];

	/**
	 * The service with a caller who may publish or not, and an engine that may fail.
	 *
	 * @param bool   $mayPublish   Whether the caller is a publisher.
	 * @param string $configured   The configured register and schema.
	 * @param bool   $engineFails  Whether the lifecycle engine refuses.
	 * @param string|null $schema  The configured schema when it differs from the register.
	 *
	 * @return AgentPublishing
	 */
	private function service(bool $mayPublish = true, string $configured = 'publication', bool $engineFails = false, ?string $schema = null): AgentPublishing {
		$objects = new class($this) {
			/**
			 * Constructor.
			 *
			 * @param AgentPublishingTest $test The test holding the stored rows.
			 */
			public function __construct(private AgentPublishingTest $test) {
			}

			/**
			 * @param string $id      The id.
			 * @param mixed  $options The register and schema.
			 * @param bool   $_rbac   Whether RBAC applies.
			 *
			 * @return object
			 */
			public function find(string $id, mixed $options, bool $_rbac = false): object {
				return $this->test->found(id: $id, rbac: $_rbac);
			}
		};
		$openRegister = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$openRegister->method('objectService')->willReturn($objects);
		if ($configured === 'throws') {
			$openRegister->method('registerConfiguration')->willThrowException(new RuntimeException('publication_register is not set'));
		} else {
			$openRegister->method('registerConfiguration')->willReturn(['register' => $configured, 'schema' => ($schema ?? $configured)]);
		}

		$rights = $this->createMock(originalClassName: PublicationRightsInterface::class);
		$rights->method('mayPublish')->willReturn($mayPublish);
		$rights->method('mayUpdate')->willReturnCallback(static fn (object $publication): bool => (($publication->_mayUpdate ?? true) === true));

		$states = $this->createMock(originalClassName: PublicationStateServiceInterface::class);
		$states->method('publishedRecord')->willReturnCallback(
			static fn (array $publication): array => array_merge($publication, ['publicationDate' => '2026-11-25T00:00:00+00:00'])
		);

		$publisher = $this->createMock(originalClassName: PublishTransition::class);
		$publisher->method('embargoVeto')->willReturnCallback(
			function (array $stored, array $record, mixed $caller): ?array {
				$this->embargoCallers[] = $caller;
				if (($stored['_embargo'] ?? false) !== true) {
					return null;
				}

				return ['code' => 'embargo-holds', 'property' => 'publicationDate', 'embargoUntil' => null];
			}
		);
		$publisher->method('documentCount')->willReturnCallback(static fn (string $id, ?object $publication): int => (int)($publication->_documents ?? 1));
		$publisher->method('publish')->willReturnCallback(
			function (string $id, string $stored, string $publicationDate) use ($engineFails): object {
				if ($engineFails === true) {
					throw new RuntimeException('the engine refused the move');
				}

				$this->published[] = ['id' => $id, 'stored' => $stored, 'date' => $publicationDate];
				return new \stdClass();
			}
		);

		return new AgentPublishing(openRegister: $openRegister, rights: $rights, states: $states, publisher: $publisher);
	}//end service()

	/**
	 * What the object service answers for an id: the stored row, or not found.
	 *
	 * @param string $id   The id.
	 * @param bool   $rbac Whether RBAC was asked for.
	 *
	 * @return object The publication.
	 *
	 * @throws RuntimeException When it is not stored.
	 */
	public function found(string $id, bool $rbac): object {
		$this->finds[] = ['id' => $id, 'rbac' => $rbac];
		if (isset($this->stored[$id]) === false) {
			throw new RuntimeException('DoesNotExistException');
		}

		return (object)$this->stored[$id];
	}//end found()

	/**
	 * Only an approved publication is published, and with the publish transition as the caller.
	 *
	 * @return void
	 */
	public function testOnlyAnApprovedPublicationIsPublished(): void {
		$this->stored = [
			'approved' => ['status' => 'approved'],
			'draft' => ['status' => 'draft'],
			'empty' => ['status' => ''],
			'review' => ['status' => 'in_review'],
			'public' => ['status' => 'published'],
		];

		$answer = $this->service()->publishApproved(ids: ['approved', 'draft', 'empty', 'review', 'public']);

		$this->assertSame(expected: ['approved'], actual: $answer['published']);
		$this->assertSame(
			expected: [
				['id' => 'draft', 'code' => 'not_approved'],
				['id' => 'empty', 'code' => 'not_approved'],
				['id' => 'review', 'code' => 'not_approved'],
				['id' => 'public', 'code' => 'not_approved'],
			],
			actual: $answer['refused']
		);
		$this->assertSame(expected: [['id' => 'approved', 'stored' => 'approved', 'date' => '2026-11-25T00:00:00+00:00']], actual: $this->published);
		$this->assertSame(expected: [true], actual: array_unique(array_column($this->finds, 'rbac')), message: 'every read is as the caller, with RBAC');
	}//end testOnlyAnApprovedPublicationIsPublished()

	/**
	 * Twelve drafts, eight of them approved by a reviewer: the eight are published and the four others are refused.
	 *
	 * @spec openspec/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009
	 *
	 * @return void
	 */
	public function testAChatBatchOfTwelvePublishesTheEightApprovedAndRefusesTheFour(): void {
		$ids = [];
		for ($number = 1; $number <= 12; $number++) {
			$id = 'dataset-' . $number;
			$ids[] = $id;
			$this->stored[$id] = ['status' => ($number <= 8 ? 'approved' : 'draft')];
		}

		$answer = $this->service()->publishApproved(ids: $ids);

		$this->assertSame(expected: array_slice($ids, 0, 8), actual: $answer['published']);
		$this->assertSame(
			expected: [
				['id' => 'dataset-9', 'code' => 'not_approved'],
				['id' => 'dataset-10', 'code' => 'not_approved'],
				['id' => 'dataset-11', 'code' => 'not_approved'],
				['id' => 'dataset-12', 'code' => 'not_approved'],
			],
			actual: $answer['refused']
		);
		$this->assertSame(expected: array_slice($ids, 0, 8), actual: array_column($this->published, 'id'), message: 'nothing is written for a refused draft');
	}//end testAChatBatchOfTwelvePublishesTheEightApprovedAndRefusesTheFour()

	/**
	 * Each id is answered in its own place: the published one is named even when it is not the first, and a missing schema is not configured.
	 *
	 * @return void
	 */
	public function testEachIdKeepsItsOwnAnswerAndAnEmptySchemaIsNotConfigured(): void {
		$this->stored = ['draft' => ['status' => 'draft'], 'approved' => ['status' => 'approved']];

		$answer = $this->service()->publishApproved(ids: ['draft', 'approved']);

		$this->assertSame(expected: ['approved'], actual: $answer['published']);
		$this->assertSame(expected: [['id' => 'draft', 'code' => 'not_approved']], actual: $answer['refused']);
		$this->assertSame(expected: ['error' => 'not_configured'], actual: $this->service(schema: '')->publishApproved(ids: ['approved']));
	}//end testEachIdKeepsItsOwnAnswerAndAnEmptySchemaIsNotConfigured()

	/**
	 * The publish button's checks refuse an item each, and nothing is written for it.
	 *
	 * @return void
	 */
	public function testThePublishButtonsChecksRefuseItemByItem(): void {
		$this->stored = [
			'unreadable-elsewhere' => ['status' => 'approved', '_mayUpdate' => false],
			'embargoed' => ['status' => 'approved', '_embargo' => true],
			'empty' => ['status' => 'approved', '_documents' => 0],
		];

		$answer = $this->service()->publishApproved(ids: ['unreadable-elsewhere', 'embargoed', 'empty', 'missing']);

		$this->assertSame(expected: [], actual: $answer['published']);
		$this->assertSame(
			expected: [
				['id' => 'unreadable-elsewhere', 'code' => 'forbidden'],
				['id' => 'embargoed', 'code' => 'embargo_holds'],
				['id' => 'empty', 'code' => 'no_documents'],
				['id' => 'missing', 'code' => 'not_found'],
			],
			actual: $answer['refused']
		);
		$this->assertSame(expected: [], actual: $this->published);
		$this->assertSame(expected: [null], actual: array_unique($this->embargoCallers), message: 'nobody lifts an embargo through an agent');
	}//end testThePublishButtonsChecksRefuseItemByItem()

	/**
	 * A caller who may not publish is refused per item in the button's order; an unconfigured register as a whole.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008
	 */
	public function testACallerWhoMayNotPublishIsRefusedPerItem(): void {
		$this->stored = [
			'approved' => ['status' => 'approved'],
			'not-editable' => ['status' => 'approved', '_mayUpdate' => false],
		];

		$this->assertSame(
			expected: [
				'published' => [],
				'refused' => [
					['id' => 'approved', 'code' => 'not_a_publisher'],
					['id' => 'not-editable', 'code' => 'forbidden'],
					['id' => 'missing', 'code' => 'not_found'],
				],
			],
			actual: $this->service(mayPublish: false)->publishApproved(ids: ['approved', 'not-editable', 'missing'])
		);
		$this->assertSame(expected: [], actual: $this->published);

		$this->finds = [];
		$this->assertSame(expected: ['error' => 'not_configured'], actual: $this->service(configured: '')->publishApproved(ids: ['approved']));
		$this->assertSame(expected: ['error' => 'not_configured'], actual: $this->service(configured: 'throws')->publishApproved(ids: ['approved']));
		$this->assertSame(expected: [], actual: $this->finds);
		$this->assertSame(expected: [], actual: $this->published);
	}//end testACallerWhoMayNotPublishIsRefusedPerItem()

	/**
	 * A move the lifecycle engine refuses is answered for that item; the next item still goes.
	 *
	 * @return void
	 */
	public function testAnEngineRefusalIsAnsweredPerItem(): void {
		$this->stored = ['a' => ['status' => 'approved'], 'b' => ['status' => 'approved']];

		$answer = $this->service(engineFails: true)->publishApproved(ids: ['a', 'b']);

		$this->assertSame(expected: [], actual: $answer['published']);
		$this->assertSame(expected: [['id' => 'a', 'code' => 'not_published'], ['id' => 'b', 'code' => 'not_published']], actual: $answer['refused']);
	}//end testAnEngineRefusalIsAnsweredPerItem()
}//end class
