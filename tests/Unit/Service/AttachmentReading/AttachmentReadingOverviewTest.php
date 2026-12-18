<?php

/**
 * Unit tests for AttachmentReadingOverview.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
 */

declare(strict_types=1);

namespace Unit\Service\AttachmentReading;

use OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface;
use OCA\OpenCatalogi\Contract\AttachmentReadingStoreInterface;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Contract\PublicationRightsInterface;
use OCA\OpenCatalogi\Exception\AttachmentReadingRefusedException;
use OCA\OpenCatalogi\Exception\RequestRefusedException;
use OCA\OpenCatalogi\Service\AttachmentReading\AttachmentReadingOverview;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * OpenRegister refusing the caller, as the overview recognises it by its class name.
 */
class OverviewNotAuthorizedException extends RuntimeException {
}

/**
 * The reading states of a publication behind its read and update rights.
 */
#[CoversClass(AttachmentReadingOverview::class)]
#[UsesClass(RequestRefusedException::class)]
final class AttachmentReadingOverviewTest extends TestCase {

	/** @var AttachmentReadingStoreInterface&MockObject */
	private AttachmentReadingStoreInterface $store;

	/** @var AttachmentReadingQueueInterface&MockObject */
	private AttachmentReadingQueueInterface $queue;

	/** @var PublicationRightsInterface&MockObject */
	private PublicationRightsInterface $rights;

	/** @var OpenRegisterLookupInterface&MockObject */
	private OpenRegisterLookupInterface $lookup;

	/**
	 * What OpenRegister's find answers, or throws.
	 *
	 * @var mixed
	 */
	public mixed $found;

	/**
	 * The doubles, with a readable publication.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = $this->createMock(originalClassName: AttachmentReadingStoreInterface::class);
		$this->queue = $this->createMock(originalClassName: AttachmentReadingQueueInterface::class);
		$this->rights = $this->createMock(originalClassName: PublicationRightsInterface::class);
		$this->lookup = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$this->lookup->method('registerConfiguration')->willReturn(['register' => '1', 'schema' => '2']);
		$this->found = (object)['id' => 'p-1'];
	}//end setUp()

	/**
	 * The overview over the doubles.
	 *
	 * @param bool $installed  Whether OpenRegister is installed.
	 * @param bool $configured Whether the reading store is configured.
	 *
	 * @return AttachmentReadingOverview
	 */
	private function overview(bool $installed=true, bool $configured=true): AttachmentReadingOverview {
		$this->lookup->method('isInstalled')->willReturn($installed);
		$this->store->method('isConfigured')->willReturn($configured);
		$objects = new class ($this) {
			/**
			 * The object service double.
			 *
			 * @param AttachmentReadingOverviewTest $test The test holding the answer.
			 */
			public function __construct(private readonly AttachmentReadingOverviewTest $test) {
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
				if ($this->test->found instanceof \Throwable) {
					throw $this->test->found;
				}

				return $this->test->found;
			}
		};
		$this->lookup->method('objectService')->willReturn($objects);

		return new AttachmentReadingOverview($this->store, $this->queue, $this->rights, $this->lookup);
	}//end overview()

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
		} catch (AttachmentReadingRefusedException $e) {
			$this->assertSame(expected: [$error, $status], actual: [$e->error(), $e->status()]);
		}
	}//end assertRefused()

	/**
	 * A readable publication is answered as OpenRegister found it.
	 *
	 * @return void
	 */
	public function testAReadablePublicationIsAnswered(): void {
		$this->assertSame(expected: $this->found, actual: $this->overview()->requireReadable(publicationId: 'p-1'));
	}//end testAReadablePublicationIsAnswered()

	/**
	 * Without OpenRegister, or without the store, reading states answer 503.
	 *
	 * @return void
	 */
	public function testNotConfiguredAnswers503(): void {
		$this->assertRefused(fn () => $this->overview(configured: false)->requireReadable(publicationId: 'p-1'), 'not-configured', 503);
	}//end testNotConfiguredAnswers503()

	/**
	 * Without OpenRegister reading states answer 503.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterAnswers503(): void {
		$this->assertRefused(fn () => $this->overview(installed: false)->requireReadable(publicationId: 'p-1'), 'not-configured', 503);
	}//end testWithoutOpenRegisterAnswers503()

	/**
	 * A refused, a missing and a non-object publication all answer 404.
	 *
	 * @return void
	 */
	public function testUnreadablePublicationsAnswerNotFound(): void {
		$overview = $this->overview();
		foreach ([new OverviewNotAuthorizedException('no'), new DoesNotExistException('gone'), null] as $found) {
			$this->found = $found;
			$this->assertRefused(fn () => $overview->requireReadable(publicationId: 'p-1'), 'not-found', 404);
		}
	}//end testUnreadablePublicationsAnswerNotFound()

	/**
	 * Any other failure reading the publication answers 503.
	 *
	 * @return void
	 */
	public function testAnyOtherFailureAnswers503(): void {
		$this->found = new RuntimeException('down');
		$this->assertRefused(fn () => $this->overview()->requireReadable(publicationId: 'p-1'), 'not-configured', 503);
	}//end testAnyOtherFailureAnswers503()

	/**
	 * A caller who may update gets the publication; one who may not is refused with 403.
	 *
	 * @return void
	 */
	public function testRequireUpdatableFollowsTheUpdateRight(): void {
		$this->rights->method('mayUpdate')->willReturnOnConsecutiveCalls(true, false);
		$overview = $this->overview();

		$this->assertSame(expected: $this->found, actual: $overview->requireUpdatable(publicationId: 'p-1'));
		$this->assertRefused(fn () => $overview->requireUpdatable(publicationId: 'p-1'), 'forbidden', 403);
	}//end testRequireUpdatableFollowsTheUpdateRight()

	/**
	 * The readings are the stored states, with whether the caller may read again.
	 *
	 * @return void
	 */
	public function testReadingsListTheStatesAndTheRight(): void {
		$states = [['fileId' => 7, 'state' => 'read', 'reason' => '', 'updatedAt' => 'now']];
		$this->store->expects($this->once())->method('forPublication')->with('p-1')->willReturn($states);
		$this->rights->method('mayUpdate')->willReturn(true);

		$this->assertSame(
			expected: ['readings' => $states, 'canReadAgain' => true],
			actual: $this->overview()->readings(publication: $this->found, publicationId: 'p-1')
		);
	}//end testReadingsListTheStatesAndTheRight()

	/**
	 * A store that cannot be read answers 503.
	 *
	 * @return void
	 */
	public function testAnUnreadableStoreAnswers503(): void {
		$this->store->method('forPublication')->willThrowException(new RuntimeException('db'));

		$this->assertRefused(fn () => $this->overview()->readings(publication: $this->found, publicationId: 'p-1'), 'not-configured', 503);
	}//end testAnUnreadableStoreAnswers503()

	/**
	 * A file read before is queued again.
	 *
	 * @return void
	 */
	public function testAKnownFileIsQueuedAgain(): void {
		$this->store->method('forPublication')->willReturn([['fileId' => 7], ['fileId' => 9]]);
		$this->queue->expects($this->once())->method('queueAgain')->with(9, 'p-1')->willReturn(true);

		$this->assertSame(
			expected: ['fileId' => 9, 'queued' => true],
			actual: $this->overview()->readAgain(publication: $this->found, publicationId: 'p-1', fileId: 9)
		);
	}//end testAKnownFileIsQueuedAgain()

	/**
	 * A file without a reading on this publication answers 404 and is not queued.
	 *
	 * @return void
	 */
	public function testAnUnknownFileIsNotQueued(): void {
		$this->store->method('forPublication')->willReturn([['fileId' => 7]]);
		$this->queue->expects($this->never())->method('queueAgain');

		$this->assertRefused(fn () => $this->overview()->readAgain(publication: $this->found, publicationId: 'p-1', fileId: 9), 'not-found', 404);
	}//end testAnUnknownFileIsNotQueued()

	/**
	 * A queue that refuses the job answers 503.
	 *
	 * @return void
	 */
	public function testARefusedQueueAnswers503(): void {
		$this->store->method('forPublication')->willReturn([['fileId' => 7]]);
		$this->queue->method('queueAgain')->willReturn(false);

		$this->assertRefused(fn () => $this->overview()->readAgain(publication: $this->found, publicationId: 'p-1', fileId: 7), 'not-queued', 503);
	}//end testARefusedQueueAnswers503()
}//end class
