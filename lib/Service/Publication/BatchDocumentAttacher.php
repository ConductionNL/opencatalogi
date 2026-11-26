<?php

/**
 * OpenCatalogi batch document attacher.
 *
 * Attaches one document of a published batch to its publication: the copy
 * OpenRegister makes carries the official title and the publisher's RSIN, is
 * published, and is queued to be read for search.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface;
use OCA\OpenCatalogi\Service\Publication\EmbeddedTitle;
use OCA\OpenCatalogi\Service\Publication\EmbeddedTitleWriter;
use OCA\OpenCatalogi\Service\Publication\FrozenRecord;
use OCA\OpenCatalogi\Service\Publication\PublisherFileStamp;
use OCA\OpenCatalogi\Service\Woo\BatchPublicationWriter;
use OCP\App\IAppManager;
use OCP\Files\File;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Attaches, stamps and publishes a batch document on its publication.
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */
final class BatchDocumentAttacher {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's file and object services.
	 * @param IAppManager|null $appManager Whether OpenRegister is installed.
	 * @param EmbeddedTitleWriter|null $titles Writes the official title into each attached copy (REQ-PFF-002).
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?IAppManager $appManager = null,
		private readonly ?EmbeddedTitleWriter $titles = null,
	) {
	}//end __construct()

	/**
	 * Attach one file to the publication, write the official title into the
	 * attached copy, and publish it.
	 *
	 * The batch's documents reach this only after the publish gate passed
	 * (`DocumentRedactor::assertPublishable()` in WooService::publishBatch()).
	 * The title goes into the copy OpenRegister made for the publication, never
	 * into the officer's own document, so a verified redacted file keeps its
	 * hash and stays the exact prefix of the published PDF.
	 *
	 * @param array{id: string, entity: mixed, title?: string} $publication The publication.
	 * @param File $file The document.
	 *
	 * @return array<string, mixed>|null What was written into the copy (`embeddedTitle`), null without a writer.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 * @spec openspec/changes/publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 * @spec openspec/changes/publications-name-their-responsible-organisation/tasks.md#task-2.2b
	 * @spec openspec/changes/publications-name-their-responsible-organisation/tasks.md#task-2.2c
	 * @SuppressWarnings(PHPMD.StaticAccess) PublisherFileStamp::rsinOf() and ::publisherOf() read labels.
	 */
	public function attach(array $publication, File $file): ?array {
		$this->requireOpenRegister();
		$frozen = (new FrozenRecord())->refusal(record: ($publication['entity'] ?? null));
		if ($frozen !== null) {
			throw new RuntimeException($frozen);
		}

		$files = $this->container->get('OCA\OpenRegister\Service\FileService');
		$target = $publication['entity'];
		if (is_object($target) === false) {
			$target = $publication['id'];
		}

		$stream = $file->fopen('r');
		try {
			$created = $files->addFile(
				objectEntity: $target,
				fileName: $file->getName(),
				content: $stream,
				share: false,
				_register: BatchPublicationWriter::REGISTER,
				_schema: BatchPublicationWriter::SCHEMA
			);
		} finally {
			if (is_resource($stream) === true) {
				fclose($stream);
			}
		}

		$stamp = $this->publisherStamp();
		$labels = $stamp?->stamp(files: $files, publication: $target, fileId: (int)$created->getId());

		$embedded = null;
		if ($this->titles !== null && $created instanceof File) {
			$facts = new EmbeddedTitle(
				title: (string)($publication['title'] ?? ''),
				identifier: $publication['id'],
				publisher: PublisherFileStamp::publisherOf(labels: ($labels ?? [])),
				rsin: PublisherFileStamp::rsinOf(labels: ($labels ?? []))
			);
			$embedded = $this->titles->write(file: $created, facts: $facts);
		}

		if ($stamp !== null && $labels !== null) {
			$stamp->record(
				objects: $this->container->get('OCA\OpenRegister\Service\ObjectService'),
				publicationId: (string)$publication['id'],
				labels: $labels,
				register: BatchPublicationWriter::REGISTER,
				schema: BatchPublicationWriter::SCHEMA
			);
		}

		$files->publishFile(object: $target, file: $created->getId());
		$this->readingQueue()?->queue(fileId: (int)$created->getId(), publicationId: (string)$publication['id']);

		return $embedded;
	}//end attach()

	/**
	 * What stamps the publisher's RSIN onto each attached file, or null when it cannot be resolved.
	 *
	 * Resolved from the container on use, like the reading queue, so this
	 * writer's constructor keeps its collaborators.
	 *
	 * @return PublisherFileStamp|null
	 *
	 * @spec openspec/changes/publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 */
	private function publisherStamp(): ?PublisherFileStamp {
		try {
			$stamp = $this->container->get(PublisherFileStamp::class);
		} catch (\Throwable) {
			return null;
		}

		if ($stamp instanceof PublisherFileStamp === false) {
			return null;
		}

		return $stamp;
	}//end publisherStamp()

	/**
	 * The queue that reads each attached document, or null when it cannot be resolved.
	 *
	 * Resolved from the container on use rather than injected, so this
	 * writer's constructor keeps its five collaborators.
	 *
	 * @return AttachmentReadingQueueInterface|null
	 *
	 * @spec openspec/changes/scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function readingQueue(): ?AttachmentReadingQueueInterface {
		$queue = null;
		try {
			$queue = $this->container->get(AttachmentReadingQueueInterface::class);
		} catch (\Throwable) {
			// No queue: the document is published unread, as without OCR.
		}

		if ($queue instanceof AttachmentReadingQueueInterface === false) {
			return null;
		}

		return $queue;
	}//end readingQueue()

	/**
	 * ADR-083: establish OpenRegister before any lookup of it.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 */
	private function requireOpenRegister(): void {
		if ($this->appManager !== null && $this->appManager->isInstalled('openregister') === false) {
			throw new RuntimeException('OpenRegister is not installed');
		}

	}//end requireOpenRegister()
}//end class
