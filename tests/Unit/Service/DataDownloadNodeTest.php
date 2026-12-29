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
	 * An attachment with a download url, media type, title and size gets all four fields.
	 *
	 * @return void
	 */
	public function testAFullAttachmentGetsEveryField(): void {
		$node = (new DataDownloadNode())->forFile(
			file: ['downloadUrl' => 'https://x.nl/f.pdf', 'mimetype' => 'application/pdf', 'title' => 'Report', 'size' => '2048']
		);

		$this->assertSame(
			['@type' => 'DataDownload', 'contentUrl' => 'https://x.nl/f.pdf', 'encodingFormat' => 'application/pdf', 'name' => 'Report', 'contentSize' => '2048'],
			$node
		);
	}//end testAFullAttachmentGetsEveryField()

	/**
	 * The access url, the camel-case media type and the name stand in when the first choices are missing.
	 *
	 * @return void
	 */
	public function testFallbackKeysAreRead(): void {
		$node = (new DataDownloadNode())->forFile(
			file: ['accessUrl' => 'https://x.nl/a', 'mimeType' => 'text/csv', 'name' => 'a.csv', 'size' => 12.9]
		);

		$this->assertSame(
			['@type' => 'DataDownload', 'contentUrl' => 'https://x.nl/a', 'encodingFormat' => 'text/csv', 'name' => 'a.csv', 'contentSize' => '12'],
			$node
		);
	}//end testFallbackKeysAreRead()

	/**
	 * Empty or non-text media type and name, and a non-numeric size, are left out.
	 *
	 * @return void
	 */
	public function testUnusableDetailsAreLeftOut(): void {
		$node = (new DataDownloadNode())->forFile(
			file: ['downloadUrl' => 'https://x.nl/f', 'mimetype' => '', 'title' => ['x'], 'size' => 'large']
		);

		$this->assertSame(['@type' => 'DataDownload', 'contentUrl' => 'https://x.nl/f'], $node);
	}//end testUnusableDetailsAreLeftOut()

	/**
	 * An attachment without a usable download url has no node.
	 *
	 * @return void
	 */
	public function testNoDownloadUrlGivesNoNode(): void {
		$nodes = new DataDownloadNode();

		$this->assertNull($nodes->forFile(file: ['title' => 'No link']));
		$this->assertNull($nodes->forFile(file: ['downloadUrl' => '', 'accessUrl' => 'https://x.nl/ignored']));
		$this->assertNull($nodes->forFile(file: ['downloadUrl' => 123]));
	}//end testNoDownloadUrlGivesNoNode()
}//end class
