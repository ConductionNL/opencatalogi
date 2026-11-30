<?php

/**
 * Attaches documents to a publication as its published files.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\AttachmentReadingQueueInterface;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Copies each document onto a publication through OpenRegister, stamps the
 * publisher onto the copy, writes the official title into it, publishes it and
 * queues it to be read. A run that stops part way reports how far it got, so
 * the next attempt continues instead of attaching a file twice.
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */
class PublicationFileAttacher {

	/**
	 * The register and schema of a publication.
	 */
	private const REGISTER = 'publication';

	private const SCHEMA = 'publication';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface       $container  Resolves OpenRegister, the publisher stamp and the reading queue.
	 * @param IL10N                    $l10n       The refusal message.
	 * @param IAppManager|null         $appManager Whether OpenRegister is installed.
	 * @param EmbeddedTitleWriter|null $titles     Writes the official title into each attached copy (REQ-PFF-002).
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
		private readonly ?IAppManager $appManager = null,
		private readonly ?EmbeddedTitleWriter $titles = null,
	) {
	}//end __construct()

	/**
	 * Attach every document not attached yet, in order, and say how far the run got.
	 *
	 * @param array{id: string, entity: mixed, title?: string}                        $publication The publication.
	 * @param array<int, array{file: File, redaction?: mixed}>                        $documents   Each file, with the values
	 *                                                                                             of a redacted one.
	 * @param array{attached: array<int, string>, embeddedTitles: array<string, mixed>} $progress    What an earlier attempt attached.
	 * @param callable                                                                $onFailure   Called with the progress so far
	 *                                                                                             when an attachment fails.
	 *
	 * @return array{attached: array<int, string>, embeddedTitles: array<string, mixed>} The progress after the run.
	 *
	 * @throws RuntimeException Naming the file the run stopped at.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.2b
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function attachAll(array $publication, array $documents, array $progress, callable $onFailure): array {
		foreach ($documents as $document) {
			$file = $document['file'];
			if (in_array($file->getName(), $progress['attached'], true) === true) {
				continue;
			}

			$redaction = ($document['redaction'] ?? null);
			if (($redaction instanceof RedactedValues) === false) {
				$redaction = null;
			}

			try {
				$title = $this->attach(publication: $publication, file: $file, redaction: $redaction);
			} catch (Throwable $e) {
				$onFailure($progress);
				throw new RuntimeException($this->l10n->t('Publishing stopped at %s. Publish again to continue.', [$file->getName()]), 0, $e);
			}

			$progress['attached'][] = $file->getName();
			if ($title !== null) {
				$progress['embeddedTitles'][$file->getName()] = $title;
			}
		}//end foreach

		return $progress;
	}//end attachAll()

	/**
	 * Attach one file to the publication, write the official title into the
	 * attached copy, and publish it.
	 *
	 * The title goes into the copy OpenRegister made for the publication, never
	 * into the officer's own document, so a verified redacted file keeps its
	 * hash and stays the exact prefix of the published PDF.
	 *
	 * @param array{id: string, entity: mixed, title?: string} $publication The publication.
	 * @param File                                             $file        The document.
	 * @param RedactedValues|null                              $redaction   For a redacted document, what the verifier checks the copy with
	 *                                                                      its title against; null otherwise.
	 *
	 * @return array<string, mixed>|null What was written into the copy (`embeddedTitle`), null without a writer.
	 *
	 * @throws RuntimeException When OpenRegister is not installed or the publication is frozen.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 * @SuppressWarnings(PHPMD.StaticAccess) PublisherFileStamp::rsinOf() and ::publisherOf() read labels.
	 */
	public function attach(array $publication, File $file, ?RedactedValues $redaction = null): ?array {
		$this->assertAttachable(publication: $publication);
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
				_register: self::REGISTER,
				_schema: self::SCHEMA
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
			$embedded = $this->titles->write(file: $created, facts: $facts, redaction: $redaction);
		}

		if ($stamp !== null && $labels !== null) {
			$stamp->record(
				objects: $this->container->get('OCA\OpenRegister\Service\ObjectService'),
				publicationId: (string)$publication['id'],
				labels: $labels,
				register: self::REGISTER,
				schema: self::SCHEMA
			);
		}

		$files->publishFile(object: $target, file: $created->getId());
		$this->readingQueue()?->queue(fileId: (int)$created->getId(), publicationId: (string)$publication['id']);

		return $embedded;
	}//end attach()

	/**
	 * Refuse an attachment before anything is written: OpenRegister must be
	 * installed (ADR-083) and the publication must not be frozen.
	 *
	 * @param array{id: string, entity: mixed, title?: string} $publication The publication.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When OpenRegister is not installed or the publication is frozen.
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	private function assertAttachable(array $publication): void {
		if ($this->appManager !== null && $this->appManager->isInstalled('openregister') === false) {
			throw new RuntimeException('OpenRegister is not installed');
		}

		$frozen = (new FrozenRecord())->refusal(record: ($publication['entity'] ?? null));
		if ($frozen !== null) {
			throw new RuntimeException($frozen);
		}
	}//end assertAttachable()

	/**
	 * What stamps the publisher's RSIN onto each attached file, or null when it cannot be resolved.
	 *
	 * Resolved from the container on use, like the reading queue.
	 *
	 * @return PublisherFileStamp|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 */
	private function publisherStamp(): ?PublisherFileStamp {
		try {
			$stamp = $this->container->get(PublisherFileStamp::class);
		} catch (Throwable) {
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
	 * @return AttachmentReadingQueueInterface|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-a-published-scan-is-read-by-ocr-so-search-finds-its-words-req-socr-001
	 */
	private function readingQueue(): ?AttachmentReadingQueueInterface {
		$queue = null;
		try {
			$queue = $this->container->get(AttachmentReadingQueueInterface::class);
		} catch (Throwable) {
			// No queue: the document is published unread, as without OCR.
		}

		if ($queue instanceof AttachmentReadingQueueInterface === false) {
			return null;
		}

		return $queue;
	}//end readingQueue()
}//end class
