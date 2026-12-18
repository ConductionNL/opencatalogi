<?php

/**
 * Unit tests for MetadataSuggestionQueue.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\MetadataSuggestionQueue;
use OCA\OpenCatalogi\BackgroundJob\SuggestMetadataOnUpload;
use OCA\OpenCatalogi\BackgroundJob\SuggestPublicationMetadata;
use OCA\OpenCatalogi\Contract\MetadataSuggestionQueueInterface;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The queue adds one SuggestPublicationMetadata job with the publication's register, schema and uuid.
 */
#[CoversClass(MetadataSuggestionQueue::class)]
#[UsesClass(SuggestMetadataOnUpload::class)]
final class MetadataSuggestionQueueTest extends TestCase {

	public function testAPublicationIsQueuedAsOneSuggestionJob(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(
			SuggestPublicationMetadata::class,
			['register' => '7', 'schema' => '12', 'id' => 'pub-1']
		);

		$queue = new MetadataSuggestionQueue($jobList);
		$this->assertInstanceOf(MetadataSuggestionQueueInterface::class, $queue);

		$queue->queue(register: '7', schema: '12', id: 'pub-1');
	}//end testAPublicationIsQueuedAsOneSuggestionJob()

	/**
	 * REQ-WMS-005: a file is queued for Hermiq once; a job already waiting for it is not added again.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 *
	 * @return void
	 */
	public function testAFileIsQueuedForHermiqOnce(): void {
		$argument = ['register' => '7', 'schema' => '12', 'id' => 'pub-1', 'fileId' => 42, 'userId' => 'editor', 'attempt' => 0];
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('has')->willReturnOnConsecutiveCalls(false, true);
		$jobList->expects($this->once())->method('add')->with(SuggestMetadataOnUpload::class, $argument);

		$queue = new MetadataSuggestionQueue($jobList);
		$queue->queueHermiqForFile(register: '7', schema: '12', id: 'pub-1', fileId: 42, userId: 'editor');
		$queue->queueHermiqForFile(register: '7', schema: '12', id: 'pub-1', fileId: 42, userId: 'editor');
	}//end testAFileIsQueuedForHermiqOnce()
}//end class
