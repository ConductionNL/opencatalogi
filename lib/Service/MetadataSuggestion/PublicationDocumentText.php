<?php

/**
 * OpenCatalogi publication document text
 *
 * The text OpenRegister extracted from a publication's documents, for Hermiq
 * to read when it proposes metadata.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\MetadataSuggestion;

use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the extracted text of a publication's files (design D3).
 *
 * The files come from OpenRegister's object file reader and their text from
 * the chunks its text extraction stored; nothing is extracted here. The caller
 * checks that the user may see the publication before asking.
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-hermiq-may-add-suggestions-never-replace-them-req-wms-002
 */
class PublicationDocumentText {

	/**
	 * OpenRegister's reader of an object's files.
	 *
	 * @var string
	 */
	public const FILE_READER = 'OCA\\OpenRegister\\Contract\\ObjectFileReaderInterface';

	/**
	 * OpenRegister's store of extracted text chunks.
	 *
	 * @var string
	 */
	public const CHUNKS = 'OCA\\OpenRegister\\Kernel\\Contracts\\ChunkMapperInterface';

	/**
	 * The most characters handed on, so one large document cannot fill the request.
	 *
	 * @var int
	 */
	public const MAX_LENGTH = 20000;

	/**
	 * Constructor.
	 *
	 * @param IAppManager $appManager Answers whether OpenRegister is installed.
	 * @param ContainerInterface $container Resolves OpenRegister's file reader and chunk store.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The extracted text of every file of the publication, in file order, cut at MAX_LENGTH.
	 *
	 * @param string $publicationId The publication's uuid.
	 *
	 * @return string The text, empty when there are no files, no extracted text, or it could not be read.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-hermiq-may-add-suggestions-never-replace-them-req-wms-002
	 */
	public function forPublication(string $publicationId): string {
		if ($this->appManager->isInstalled('openregister') === false) {
			return '';
		}

		try {
			$files = $this->container->get(self::FILE_READER)->getObjectFiles(objectUuid: $publicationId);
			$chunks = $this->container->get(self::CHUNKS);
		} catch (Throwable $e) {
			$this->logger->warning('[PublicationDocumentText] The publication\'s files could not be read: ' . $e->getMessage());
			return '';
		}

		$texts = array_map(fn (mixed $file): string => $this->fileText(chunks: $chunks, fileId: (int)$file->getId()), $files);

		return mb_substr(implode("\n\n", array_filter($texts, static fn (string $text): bool => $text !== '')), 0, self::MAX_LENGTH);
	}//end forPublication()

	/**
	 * Whether OpenRegister has extracted text from one file yet.
	 *
	 * Text is extracted after an upload, so a file just added may have none for
	 * a while; asking Hermiq before it does would ask about nothing.
	 *
	 * @param int $fileId The file id.
	 *
	 * @return bool True when the file has extracted text.
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function hasText(int $fileId): bool {
		if ($fileId <= 0 || $this->appManager->isInstalled('openregister') === false) {
			return false;
		}

		try {
			$chunks = $this->container->get(self::CHUNKS);
		} catch (Throwable $e) {
			$this->logger->warning('[PublicationDocumentText] The text store could not be read: ' . $e->getMessage());
			return false;
		}

		return $this->fileText(chunks: $chunks, fileId: $fileId) !== '';
	}//end hasText()

	/**
	 * The extracted text of one file, its chunks joined in order.
	 *
	 * @param object $chunks OpenRegister's chunk store.
	 * @param int $fileId The file id.
	 *
	 * @return string The text, empty when none was extracted or it could not be read.
	 */
	private function fileText(object $chunks, int $fileId): string {
		try {
			$found = $chunks->findBySource(sourceType: 'file', sourceId: $fileId);
		} catch (Throwable $e) {
			$this->logger->warning('[PublicationDocumentText] The text of file ' . $fileId . ' could not be read: ' . $e->getMessage());
			return '';
		}

		return self::chunkText(found: $found);
	}//end fileText()

	/**
	 * The non-empty text of a file's chunks, one per line.
	 *
	 * @param iterable<object> $found The chunks.
	 *
	 * @return string The text.
	 */
	private static function chunkText(iterable $found): string {
		$text = [];
		foreach ($found as $chunk) {
			$content = trim((string)$chunk->getTextContent());
			if ($content !== '') {
				$text[] = $content;
			}
		}

		return implode("\n", $text);
	}//end chunkText()
}//end class
