<?php

/**
 * Resolves document references to Nextcloud files.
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
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use RuntimeException;
use Throwable;

/**
 * Finds the file a document reference names: a file id, an absolute Nextcloud
 * path (`/alice/files/x.pdf`) or a path in the files of the document's owner.
 * One that resolves to nothing, or to a folder, is no file.
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
 */
class DocumentReferenceResolver {

	/**
	 * Constructor.
	 *
	 * @param IRootFolder $rootFolder Resolves document references.
	 * @param IL10N       $l10n       The refusal message.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Resolve every document, refusing when one cannot be found.
	 *
	 * @param array<int, array<string, mixed>> $listings The documents ({title, document}).
	 * @param string                           $owner    The owner whose files a relative path names.
	 *
	 * @return array<int, File> The files, in the listings' order.
	 *
	 * @throws RuntimeException Naming every document that cannot be found.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function resolveAll(array $listings, string $owner): array {
		$files = [];
		$missing = [];
		foreach ($listings as $listing) {
			$file = $this->resolve(reference: (string)($listing['document'] ?? ''), owner: $owner);
			if ($file === null) {
				$missing[] = $this->listingName(listing: $listing);
				continue;
			}

			$files[] = $file;
		}

		$this->refuseMissing(missing: $missing);
		return $files;
	}//end resolveAll()

	/**
	 * The name a listing goes by in a refusal: its title, else its document reference.
	 *
	 * @param array $listing The listing.
	 *
	 * @return string
	 */
	private function listingName(array $listing): string {
		$name = (string)($listing['title'] ?? '');
		if ($name === '') {
			return (string)($listing['document'] ?? '');
		}

		return $name;
	}//end listingName()

	/**
	 * Refuse publishing when any listed document cannot be found.
	 *
	 * @param array<int, string> $missing The names of the documents not found.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When a document is missing.
	 */
	private function refuseMissing(array $missing): void {
		if ($missing !== []) {
			throw new RuntimeException($this->l10n->t('Publishing is blocked: these documents cannot be found: %s', [implode(', ', $missing)]));
		}
	}//end refuseMissing()

	/**
	 * One document reference as a file, or null.
	 *
	 * @param string $reference A file id, an absolute path, or a path in the owner's files.
	 * @param string $owner     The owner whose files a relative path names.
	 *
	 * @return File|null
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function resolve(string $reference, string $owner): ?File {
		$reference = trim($reference);
		if ($reference === '') {
			return null;
		}

		$node = $this->storageNode(reference: $reference);
		if (($node instanceof File) === false) {
			$node = $this->ownerPathNode(reference: $reference, owner: $owner);
		}

		if ($node instanceof File) {
			return $node;
		}

		return null;
	}//end resolve()

	/**
	 * The node a path as the owner sees it names, or null for a file id, an empty owner or an unknown path.
	 *
	 * A path such as "/Woo/besluit.pdf", or without the leading slash, names a file in the owner's files, not at the
	 * storage root, where those live under "/<uid>/files/" (live, 25 Nov 2026: no reviewer link).
	 *
	 * @param string $reference The trimmed reference.
	 * @param string $owner     The owner's user id.
	 *
	 * @return mixed The node, or null.
	 */
	private function ownerPathNode(string $reference, string $owner): mixed {
		if ($owner === '' || preg_match('/^\d+$/', $reference) === 1) {
			return null;
		}

		return $this->nodeOrNull(find: fn () => $this->rootFolder->getUserFolder($owner)->get(ltrim($reference, '/')));
	}//end ownerPathNode()

	/**
	 * The node a file id or an absolute storage path names, or null for any other reference.
	 *
	 * @param string $reference The trimmed reference.
	 *
	 * @return mixed The node, or null.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	private function storageNode(string $reference): mixed {
		if (preg_match('/^\d+$/', $reference) === 1) {
			return $this->nodeOrNull(find: fn () => $this->rootFolder->getFirstNodeById((int)$reference));
		}

		if (str_starts_with($reference, '/') === true) {
			return $this->nodeOrNull(find: fn () => $this->rootFolder->get($reference));
		}

		return null;
	}//end storageNode()

	/**
	 * The node a lookup finds, or null when it throws (not found, no access).
	 *
	 * @param callable $find The lookup.
	 *
	 * @return mixed The node, or null.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	private function nodeOrNull(callable $find): mixed {
		try {
			return $find();
		} catch (Throwable) {
			return null;
		}
	}//end nodeOrNull()
}//end class
