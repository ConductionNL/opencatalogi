<?php

/**
 * OpenCatalogi Citizen Collection Service.
 *
 * A resident's dossiers of Woo publications (hydra `woo-citizen-journey`,
 * contract C1). Every method takes the owner as the subject reference from
 * portaliq's verified assertion and compares it with the dossier's `owner`.
 * A mismatch and a missing id give the same PortalNotFoundException, so the
 * answer is 404 either way and nobody can probe which ids exist.
 *
 * What counts as public is decided per read, through PortalObjectStore's
 * anonymous publication read: the owner sees every item marked public or not,
 * the share link shows only the public ones.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Portal
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Portal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\OpenCatalogi\Contract\CitizenCollectionServiceInterface;
use OCA\OpenCatalogi\Exception\PortalInputException;
use OCA\OpenCatalogi\Exception\PortalNotFoundException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads and changes a resident's dossiers.
 *
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
 */
class CitizenCollectionService implements CitizenCollectionServiceInterface {

	/**
	 * The dossier schema.
	 */
	public const SCHEMA = 'collection';

	/**
	 * The saved-search schema, removed with the account too.
	 */
	public const SAVED_SEARCH_SCHEMA = 'savedSearch';

	/**
	 * The most dossiers one resident keeps.
	 */
	public const MAX_DOSSIERS = 50;

	/**
	 * The most items one dossier holds (the schema's maxItems).
	 */
	public const MAX_ITEMS = 500;

	/**
	 * Text limits, the schema's own.
	 */
	private const MAX_TITLE = 200;

	private const MAX_NOTE = 2000;

	/**
	 * Constructor.
	 *
	 * @param PortalObjectStore $store Reads and writes as the system.
	 * @param PublicationLinker $linker The public link to a publication.
	 * @param LoggerInterface $logger The logger.
	 * @param PortalInput $input Checks the resident's input.
	 */
	public function __construct(
		private readonly PortalObjectStore $store,
		private readonly PublicationLinker $linker,
		private readonly LoggerInterface $logger,
		private readonly PortalInput $input = new PortalInput(),
	) {

	}//end __construct()

	/**
	 * Add a public publication, or one of its documents, to a dossier.
	 *
	 * Without `collection` a new dossier with `title` is made. The same
	 * publication and document twice is kept once.
	 *
	 * @param string $owner The subject reference.
	 * @param array<string, mixed> $input collection, title, publication, attachment, note.
	 *
	 * @return array<string, mixed> The owner's view of the dossier.
	 *
	 * @throws PortalNotFoundException When the dossier or publication is not the owner's or not public.
	 * @throws PortalInputException When the input is refused.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-adds-a-public-publication-or-one-of-its-documents-to-a-dossier-req-ccol-002
	 */
	public function addItem(string $owner, array $input): array {
		$clean = $this->itemInput(input: $input);

		$dossier     = $this->targetDossier(owner: $owner, wanted: ['collection' => $clean['collection'], 'title' => ($input['title'] ?? '')]);
		$publication = $this->publicPublication(publicationId: $clean['publication']);

		$entry = ['publication' => $clean['publication'], 'attachment' => $clean['attachment']];
		if ($this->holdsItem(items: (array)($dossier['items'] ?? []), entry: $entry) === true) {
			return $this->ownerView(dossier: $dossier);
		}

		$entry['note'] = $clean['note'];
		$grown         = $this->withItem(dossier: $dossier, entry: $entry, publication: $publication);

		return $this->ownerView(dossier: $this->store->save(schema: self::SCHEMA, data: $grown, id: ($grown['id'] ?? null)));
	}//end addItem()

	/**
	 * The checked ids, attachment and note of an add-item request.
	 *
	 * @param array<string, mixed> $input collection, publication, attachment, note.
	 *
	 * @return array{collection: string, publication: string, attachment: mixed, note: string} The checked input.
	 *
	 * @throws PortalInputException When the input is refused.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-adds-a-public-publication-or-one-of-its-documents-to-a-dossier-req-ccol-002
	 */
	private function itemInput(array $input): array {
		return [
			'collection'  => $this->input->text(value: ($input['collection'] ?? ''), max: 64, field: 'collection'),
			'publication' => $this->input->text(value: ($input['publication'] ?? ''), max: 64, field: 'publication'),
			'attachment'  => $this->input->attachment(value: ($input['attachment'] ?? null)),
			'note'        => $this->input->text(value: ($input['note'] ?? ''), max: self::MAX_NOTE, field: 'note'),
		];
	}//end itemInput()

	/**
	 * The dossier with one more item.
	 *
	 * @param array<string, mixed> $dossier     The owned dossier.
	 * @param array<string, mixed> $entry       publication, attachment and note of the new item.
	 * @param array<string, mixed> $publication The public publication the item points at.
	 *
	 * @return array<string, mixed> The dossier to save.
	 *
	 * @throws PortalInputException When the dossier is full.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-adds-a-public-publication-or-one-of-its-documents-to-a-dossier-req-ccol-002
	 */
	private function withItem(array $dossier, array $entry, array $publication): array {
		$items = (array)($dossier['items'] ?? []);
		if (count($items) >= self::MAX_ITEMS) {
			throw new PortalInputException(message: 'This dossier is full');
		}

		$items[]          = $this->newItem(entry: $entry, publication: $publication);
		$dossier['items'] = $items;

		return $dossier;
	}//end withItem()

	/**
	 * The public publication an item points at.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return array<string, mixed> The publication.
	 *
	 * @throws PortalInputException When no publication is given.
	 * @throws PortalNotFoundException When it is not public.
	 */
	private function publicPublication(string $publicationId): array {
		if ($publicationId === '') {
			throw new PortalInputException(message: 'A publication is needed');
		}

		$publication = $this->store->publicPublication(id: $publicationId);
		if ($publication === null) {
			throw new PortalNotFoundException(message: 'Not found');
		}

		return $publication;
	}//end publicPublication()

	/**
	 * Whether a dossier already holds this publication and document.
	 *
	 * @param array<int, array<string, mixed>> $items The dossier's items.
	 * @param array{publication: string, attachment: string|null} $entry The publication and document.
	 *
	 * @return bool
	 */
	private function holdsItem(array $items, array $entry): bool {
		foreach ($items as $item) {
			if (($item['publication'] ?? '') === $entry['publication'] && ($item['attachment'] ?? null) === $entry['attachment']) {
				return true;
			}
		}

		return false;
	}//end holdsItem()

	/**
	 * A new dossier item for a publication, or one of its documents.
	 *
	 * A missing attachment or note is left out rather than written as null:
	 * the schema types them as plain strings.
	 *
	 * @param array{publication: string, attachment: string|null, note: string|null} $entry The publication, document and note.
	 * @param array<string, mixed> $publication The public publication.
	 *
	 * @return array<string, mixed> The item.
	 */
	private function newItem(array $entry, array $publication): array {
		return array_filter(
			[
				'id' => $this->uuid(),
				'publication' => $entry['publication'],
				'attachment' => $entry['attachment'],
				'note' => $entry['note'],
				'addedAt' => $this->now(),
				'addedBy' => 'resident',
				'title' => mb_substr((string)($publication['title'] ?? ''), 0, 500),
			],
			static fn (mixed $value): bool => $value !== null
		);
	}//end newItem()

	/**
	 * The dossier to add to: the owner's own, or a new one with a title.
	 *
	 * @param string                               $owner  The subject reference.
	 * @param array{collection: string, title: mixed} $wanted The dossier, or '' for a new one, and the title of a new dossier.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws PortalNotFoundException When the dossier is not the owner's.
	 * @throws PortalInputException When a new dossier has no title or the owner has too many.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function targetDossier(string $owner, array $wanted): array {
		['collection' => $collectionId, 'title' => $title] = $wanted;
		if ($collectionId !== '') {
			return $this->owned(owner: $owner, collectionId: $collectionId);
		}

		$title = $this->input->text(value: $title, max: self::MAX_TITLE, field: 'title');
		if ($title === '') {
			throw new PortalInputException(message: 'A new dossier needs a title');
		}

		if (count($this->store->findByOwner(schema: self::SCHEMA, owner: $owner)) >= self::MAX_DOSSIERS) {
			throw new PortalInputException(message: 'You have the most dossiers you can have');
		}

		return ['title' => $title, 'description' => '', 'owner' => $owner, 'items' => [], 'share' => null, 'sourceOf' => []];
	}//end targetDossier()

	/**
	 * Remove one item from a dossier.
	 *
	 * @param string $owner The subject reference.
	 * @param string $collectionId The dossier.
	 * @param string $itemId The item.
	 *
	 * @return array<string, mixed> The owner's view.
	 *
	 * @throws PortalNotFoundException When the dossier or item is not found.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
	 */
	public function removeItem(string $owner, string $collectionId, string $itemId): array {
		$dossier = $this->owned(owner: $owner, collectionId: $collectionId);
		$items = (array)($dossier['items'] ?? []);
		$kept = array_values(array_filter($items, static fn (array $item): bool => ($item['id'] ?? '') !== $itemId));
		if ($itemId === '' || count($kept) === count($items)) {
			throw new PortalNotFoundException(message: 'Not found');
		}

		$dossier['items'] = $kept;
		return $this->ownerView(dossier: $this->store->save(schema: self::SCHEMA, data: $dossier, id: $collectionId));
	}//end removeItem()

	/**
	 * Write the note of one item, or of the dossier when no item is named.
	 *
	 * @param string $owner The subject reference.
	 * @param string $collectionId The dossier.
	 * @param string $itemId The item, or '' for the dossier.
	 * @param string $note The note.
	 *
	 * @return array<string, mixed> The owner's view.
	 *
	 * @throws PortalNotFoundException When the dossier or item is not found.
	 * @throws PortalInputException When the note is too long.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	public function note(string $owner, string $collectionId, string $itemId, string $note): array {
		$note = $this->input->text(value: $note, max: self::MAX_NOTE, field: 'note');
		$dossier = $this->noted(dossier: $this->owned(owner: $owner, collectionId: $collectionId), note: ['itemId' => $itemId, 'text' => $note]);

		return $this->ownerView(dossier: $this->store->save(schema: self::SCHEMA, data: $dossier, id: $collectionId));
	}//end note()

	/**
	 * The dossier with a note written on itself (no item) or on one of its items.
	 *
	 * @param array<string, mixed>                $dossier The owned dossier.
	 * @param array{itemId: string, text: string} $note    The item, or '' for the dossier, and the checked note.
	 *
	 * @return array<string, mixed> The dossier to save.
	 *
	 * @throws PortalNotFoundException When the item is not in the dossier.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function noted(array $dossier, array $note): array {
		if ($note['itemId'] === '') {
			$dossier['description'] = $note['text'];
			return $dossier;
		}

		return $this->itemNoted(dossier: $dossier, note: $note);
	}//end noted()

	/**
	 * The dossier with a note written on one of its items.
	 *
	 * @param array<string, mixed>                $dossier The owned dossier.
	 * @param array{itemId: string, text: string} $note    The item and the checked note.
	 *
	 * @return array<string, mixed> The dossier to save.
	 *
	 * @throws PortalNotFoundException When the item is not in the dossier.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function itemNoted(array $dossier, array $note): array {
		$found = false;
		$items = (array)($dossier['items'] ?? []);
		foreach ($items as $index => $item) {
			if (($item['id'] ?? '') === $note['itemId']) {
				$items[$index]['note'] = $note['text'];
				$found = true;
			}
		}

		if ($found === false) {
			throw new PortalNotFoundException(message: 'Not found');
		}

		$dossier['items'] = $items;
		return $dossier;
	}//end itemNoted()

	/**
	 * Delete a dossier.
	 *
	 * @param string $owner The subject reference.
	 * @param string $collectionId The dossier.
	 *
	 * @return array{deleted: bool}
	 *
	 * @throws PortalNotFoundException When the dossier is not the owner's.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
	 */
	public function delete(string $owner, string $collectionId): array {
		$this->owned(owner: $owner, collectionId: $collectionId);
		return ['deleted' => $this->store->delete(schema: self::SCHEMA, id: $collectionId)];
	}//end delete()

	/**
	 * The owner's view of one dossier.
	 *
	 * @param string $owner The subject reference.
	 * @param string $collectionId The dossier.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws PortalNotFoundException When the dossier is not the owner's.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-the-owner-sees-a-depublished-item-as-no-longer-public-req-ccol-004
	 */
	public function view(string $owner, string $collectionId): array {
		return $this->ownerView(dossier: $this->owned(owner: $owner, collectionId: $collectionId));
	}//end view()

	/**
	 * The items of a dossier for portaliq's `itemList`, without an owner check:
	 * portaliq calls it only after the resident's own scoped read succeeded.
	 *
	 * @param string $collectionId The dossier.
	 *
	 * @return array<int, array{id: string, title: string, url: string, note: string, public: bool, addedAt: string}>
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-opencatalogi-contributes-dossiers-to-the-portal-for-citizen-and-client-req-ccol-006
	 */
	public function itemList(string $collectionId): array {
		$dossier = $this->store->find(schema: self::SCHEMA, id: $collectionId);
		if ($dossier === null) {
			return [];
		}

		return array_map(
			fn (array $item): array => $this->portalItem(item: $item),
			$this->ownerView(dossier: $dossier)['items']
		);
	}//end itemList()

	/**
	 * One item of a dossier in portaliq's `itemList` shape.
	 *
	 * @param array<string, mixed> $item An item of the owner view.
	 *
	 * @return array{id: string, title: string, url: string, note: string, public: bool, addedAt: string}
	 */
	private function portalItem(array $item): array {
		return [
			'id' => $item['id'],
			'title' => $item['title'],
			'url' => $item['url'],
			'note' => $item['note'],
			'public' => $item['public'],
			'addedAt' => $item['addedAt'],
		];
	}//end portalItem()

	/**
	 * Delete every dossier and saved search of one resident.
	 *
	 * @param string $owner The subject reference of the removed account.
	 *
	 * @return int How many objects were deleted.
	 *
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-removing-a-portal-account-deletes-that-residents-dossiers-req-ccol-007
	 */
	public function removeEverythingOf(string $owner): int {
		if ($owner === '') {
			return 0;
		}

		$deleted = 0;
		foreach ([self::SCHEMA, self::SAVED_SEARCH_SCHEMA] as $schema) {
			$deleted += $this->removeOwnedIn(schema: $schema, owner: $owner);
		}

		return $deleted;
	}//end removeEverythingOf()

	/**
	 * Delete a removed resident's own objects of one schema.
	 *
	 * @param string $schema The schema.
	 * @param string $owner The subject reference of the removed account.
	 *
	 * @return int How many objects were deleted.
	 */
	private function removeOwnedIn(string $schema, string $owner): int {
		$deleted = 0;
		foreach ($this->store->findByOwner(schema: $schema, owner: $owner) as $row) {
			if ($this->isOwnedRow(row: $row, owner: $owner) === true && $this->deleteRow(schema: $schema, id: (string)$row['id']) === true) {
				$deleted++;
			}
		}

		return $deleted;
	}//end removeOwnedIn()

	/**
	 * Whether a row the owner lookup returned has an id and is this owner's.
	 *
	 * @param array<string, mixed> $row The row.
	 * @param string $owner The subject reference.
	 *
	 * @return bool
	 */
	private function isOwnedRow(array $row, string $owner): bool {
		return (string)($row['id'] ?? '') !== '' && ($row['owner'] ?? null) === $owner;
	}//end isOwnedRow()

	/**
	 * Delete one object of a removed resident; a failure is logged, not thrown.
	 *
	 * @param string $schema The schema.
	 * @param string $id The object.
	 *
	 * @return bool True when the object was deleted.
	 */
	private function deleteRow(string $schema, string $id): bool {
		try {
			return $this->store->delete(schema: $schema, id: $id);
		} catch (Throwable $e) {
			$this->logger->warning('OpenCatalogi: could not delete a removed resident\'s object', ['schema' => $schema, 'reason' => $e->getMessage()]);
			return false;
		}
	}//end deleteRow()

	/**
	 * The dossier when this owner owns it.
	 *
	 * @param string $owner The subject reference.
	 * @param string $collectionId The dossier.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws PortalNotFoundException Otherwise.
	 */
	private function owned(string $owner, string $collectionId): array {
		$dossier = $this->store->find(schema: self::SCHEMA, id: $collectionId);
		if ($owner === '' || $dossier === null || ($dossier['owner'] ?? null) !== $owner) {
			throw new PortalNotFoundException(message: 'Not found');
		}

		$dossier['id'] = $collectionId;
		return $dossier;
	}//end owned()

	/**
	 * The owner's view: every item, each marked public or not right now.
	 *
	 * @param array<string, mixed> $dossier The stored dossier.
	 *
	 * @return array<string, mixed>
	 */
	private function ownerView(array $dossier): array {
		$items = [];
		foreach ((array)($dossier['items'] ?? []) as $item) {
			$items[] = $this->ownerItem(item: $item);
		}

		return [
			'id' => (string)($dossier['id'] ?? ''),
			'title' => (string)($dossier['title'] ?? ''),
			'description' => (string)($dossier['description'] ?? ''),
			'share' => ($dossier['share'] ?? null),
			'sourceOf' => array_values((array)($dossier['sourceOf'] ?? [])),
			'items' => $items,
		];

	}//end ownerView()

	/**
	 * One item of a dossier as its owner sees it, with the publication's title, link and whether it is still public.
	 *
	 * @param array<string, mixed> $item The stored item.
	 *
	 * @return array<string, mixed> The item.
	 */
	private function ownerItem(array $item): array {
		$publicationId = (string)($item['publication'] ?? '');
		$publication   = $this->store->publicPublication(id: $publicationId);
		return [
			'id' => (string)($item['id'] ?? ''),
			'publication' => $publicationId,
			'attachment' => ($item['attachment'] ?? null),
			'note' => (string)($item['note'] ?? ''),
			'addedAt' => (string)($item['addedAt'] ?? ''),
			'addedBy' => (string)($item['addedBy'] ?? ''),
			'title' => (string)($item['title'] ?? ($publication['title'] ?? '')),
			'url' => $this->linker->url(id: $publicationId),
			'public' => $publication !== null,
		];
	}//end ownerItem()

	/**
	 * The current moment, ISO 8601 in UTC.
	 *
	 * @return string
	 */
	private function now(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);
	}//end now()

	/**
	 * A random version 4 uuid.
	 *
	 * @return string
	 */
	private function uuid(): string {
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}//end uuid()
}//end class
