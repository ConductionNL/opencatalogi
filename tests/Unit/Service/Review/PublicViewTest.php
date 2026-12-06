<?php

/**
 * Tests for PublicView::document(): one document as the public will see it.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-reviewer-sees-each-document-as-the-public-will-req-wrv-001
 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
 */

declare(strict_types=1);

namespace Unit\Service\Review;

use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Review\PublicView;
use OCP\Files\File;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(PublicView::class)]
final class PublicViewTest extends TestCase {

	/**
	 * The writer whose payload and files the view reads.
	 *
	 * @var BatchPublicationWriter&MockObject
	 */
	private BatchPublicationWriter&MockObject $writer;

	/**
	 * The view under test.
	 *
	 * @var PublicView
	 */
	private PublicView $view;

	/**
	 * A writer whose payload carries the public fields and one internal field, and URLs that name the file id.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->writer = $this->createMock(originalClassName: BatchPublicationWriter::class);
		$this->writer->method('payload')->willReturn(['title' => 'Besluit', 'wooCategory' => 'c_1', 'internalNote' => 'niet publiek']);
		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('linkToRoute')->willReturnCallback(
			static fn (string $route, array $params): string => '/f/' . $params['fileid']
		);
		$this->view = new PublicView(writer: $this->writer, urls: $urls);
	}//end setUp()

	/**
	 * A public document carries its id, the original file and the public metadata with its own title, and nothing internal.
	 *
	 * @return void
	 */
	public function testAPublicDocumentShowsTheOriginalAndThePublicMetadata(): void {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getId')->willReturn(42);
		$this->writer->expects($this->once())->method('resolve')->with('ref-1', 'rita')->willReturn($file);

		$document = $this->view->document(
			documentId: 'doc-1',
			assessment: ['assessment' => 'openbaar', 'fileName' => 'besluit.pdf', 'documentReference' => 'ref-1'],
			batch: ['createdBy' => 'rita']
		);

		$this->assertSame(expected: 'doc-1', actual: $document['documentId']);
		$this->assertSame(expected: 'besluit.pdf', actual: $document['title']);
		$this->assertSame(expected: '/f/42', actual: $document['viewerUrl']);
		$this->assertSame(expected: 'Besluit', actual: $document['publicMetadata']['title']);
		$this->assertSame(expected: 'besluit.pdf', actual: $document['publicMetadata']['documentTitle']);
		$this->assertArrayNotHasKey(key: 'internalNote', array: $document['publicMetadata']);
		$this->assertArrayNotHasKey(key: '@documentId', array: $document);
		$this->assertArrayNotHasKey(key: 'redactionLog', array: $document);
	}//end testAPublicDocumentShowsTheOriginalAndThePublicMetadata()

	/**
	 * A partly public document links the verified redacted file and brings its redaction log for the reviewer.
	 *
	 * @return void
	 */
	public function testAPartlyPublicDocumentShowsTheRedactedFileAndItsLog(): void {
		$this->writer->expects($this->once())->method('resolve')->with('redacted-1', '')->willReturn(null);

		$document = $this->view->document(
			documentId: 'doc-2',
			assessment: [
				'assessment' => 'deels_openbaar',
				'redactionStatus' => 'verified',
				'anonymizedDocument' => 'redacted-1',
				'redactionLog' => [['page' => 4, 'ground' => '5.1.2e']],
				'sentBackReason' => ['reason' => 'Naam op pagina 4'],
			],
			batch: []
		);

		$this->assertSame(expected: 'doc-2', actual: $document['documentId']);
		$this->assertNull(actual: $document['viewerUrl']);
		$this->assertSame(expected: [['page' => 4, 'ground' => '5.1.2e']], actual: $document['redactionLog']);
		$this->assertSame(expected: ['reason' => 'Naam op pagina 4'], actual: $document['sentBackReason']);
		$this->assertNotNull(actual: $document['publicMetadata']);
	}//end testAPartlyPublicDocumentShowsTheRedactedFileAndItsLog()

	/**
	 * A withheld document is not previewed: no public metadata and no redaction log.
	 *
	 * @return void
	 */
	public function testAWithheldDocumentHasNoPublicMetadata(): void {
		$this->writer->method('resolve')->willReturn(null);

		$document = $this->view->document(documentId: 'doc-3', assessment: ['assessment' => 'niet_openbaar', 'redactionLog' => ['x']], batch: []);

		$this->assertSame(expected: 'doc-3', actual: $document['documentId']);
		$this->assertNull(actual: $document['publicMetadata']);
		$this->assertArrayNotHasKey(key: 'redactionLog', array: $document);
		$this->assertArrayNotHasKey(key: 'sentBackReason', array: $document);
	}//end testAWithheldDocumentHasNoPublicMetadata()
}//end class
