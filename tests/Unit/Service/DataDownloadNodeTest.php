<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\DataDownloadNode;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the schema.org DataDownload node of one attachment.
 *
 * @covers \OCA\OpenCatalogi\Service\DataDownloadNode
 */
class DataDownloadNodeTest extends TestCase {

	/**
	 * A download url with media type, title and size gives the full node.
	 *
	 * @return void
	 */
	public function testAFullAttachmentGivesTheFullNode(): void {
		$file = ['downloadUrl' => 'https://x.nl/a.pdf', 'mimetype' => 'application/pdf', 'title' => 'Report', 'size' => '2048'];
		$node = (new DataDownloadNode())->forFile(file: $file);

		$this->assertSame(
			expected: [
				'@type' => 'DataDownload',
				'contentUrl' => 'https://x.nl/a.pdf',
				'encodingFormat' => 'application/pdf',
				'name' => 'Report',
				'contentSize' => '2048',
			],
			actual: $node
		);
	}//end testAFullAttachmentGivesTheFullNode()

	/**
	 * The access url and the alternative field names are read when the first choice is absent.
	 *
	 * @return void
	 */
	public function testFallbackFieldNamesAreRead(): void {
		$node = (new DataDownloadNode())->forFile(file: ['accessUrl' => 'https://x.nl/b', 'mimeType' => 'text/csv', 'name' => 'b.csv', 'size' => 7.9]);

		$this->assertSame(expected: 'https://x.nl/b', actual: $node['contentUrl']);
		$this->assertSame(expected: 'text/csv', actual: $node['encodingFormat']);
		$this->assertSame(expected: 'b.csv', actual: $node['name']);
		$this->assertSame(expected: '7', actual: $node['contentSize']);
	}//end testFallbackFieldNamesAreRead()

	/**
	 * Empty or non-text details and a non-numeric size are left out of the node.
	 *
	 * @return void
	 */
	public function testUnusableDetailsAreLeftOut(): void {
		$node = (new DataDownloadNode())->forFile(file: ['downloadUrl' => 'https://x.nl/c', 'mimetype' => '', 'title' => 12, 'size' => 'big']);

		$this->assertSame(expected: ['@type' => 'DataDownload', 'contentUrl' => 'https://x.nl/c'], actual: $node);
	}//end testUnusableDetailsAreLeftOut()

	/**
	 * An attachment without a usable download url gives no node.
	 *
	 * @return void
	 */
	public function testNoDownloadUrlGivesNoNode(): void {
		$nodes = new DataDownloadNode();

		$this->assertNull(actual: $nodes->forFile(file: ['title' => 'No url']));
		$this->assertNull(actual: $nodes->forFile(file: ['downloadUrl' => '', 'accessUrl' => 'https://x.nl/ignored']));
		$this->assertNull(actual: $nodes->forFile(file: ['downloadUrl' => ['not', 'text']]));
	}//end testNoDownloadUrlGivesNoNode()
}//end class
