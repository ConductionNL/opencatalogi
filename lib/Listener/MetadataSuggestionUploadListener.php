<?php

/**
 * OpenCatalogi Woo metadata suggestions: an upload asks Hermiq.
 *
 * @category Listener
 * @package  OCA\OpenCatalogi\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Listener;

use OCA\OpenCatalogi\Contract\HermiqUploadSuggesterInterface;
use OCA\OpenCatalogi\Contract\MetadataSuggestionQueueInterface;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Queues Hermiq's suggestions when a file is added to a publication
 * (OpenRegister's `FileAddedEvent`), when Hermiq can be asked, so pending
 * suggestions appear without the editor pressing Ask Hermiq. Files added to
 * suggestions, catalogues or objects outside the publication register are
 * left alone, and so is a file added without a signed-in editor: Hermiq is
 * asked on someone's behalf.
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
 *
 * @template-implements IEventListener<Event>
 */
class MetadataSuggestionUploadListener implements IEventListener {

	/**
	 * OpenRegister's event for a file added to an object, named as a string so
	 * this app loads with an OpenRegister that does not dispatch it yet.
	 *
	 * @var string
	 */
	public const FILE_ADDED_EVENT = PublisherStampListener::FILE_ADDED_EVENT;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config Holds the publication register and the schemas to skip.
	 * @param IUserSession $userSession The editor who added the file.
	 * @param HermiqUploadSuggesterInterface $uploads Answers whether an upload can lead to suggestions.
	 * @param MetadataSuggestionQueueInterface $queue Where the job is queued.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @spec exclude pure framework plumbing: constructor dependency injection.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly IUserSession $userSession,
		private readonly HermiqUploadSuggesterInterface $uploads,
		private readonly MetadataSuggestionQueueInterface $queue,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Queue Hermiq's suggestions for a file added to a publication.
	 *
	 * @param Event $event OpenRegister's FileAddedEvent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	public function handle(Event $event): void {
		// OpenRegister may be absent, so its event is named, not imported; asking for the methods
		// keeps a renamed or reshaped event from being read as one.
		$payload = $this->fileAddedPayload(event: $event);
		if ($payload === null) {
			return;
		}

		try {
			$this->queueFor(data: $payload['data'], uuid: $payload['uuid'], fileId: $payload['fileId']);
		} catch (\Throwable $e) {
			// The upload goes on whatever happens here.
			$this->logger->error(
				message: '[MetadataSuggestionUploadListener] could not queue Hermiq suggestions: ' . $e->getMessage(),
				context: ['exception' => $e]
			);
		}

	}//end handle()

	/**
	 * What OpenRegister's file-added event carries, or null when the event is not one or lacks the methods this listener reads.
	 *
	 * @param Event $event The event.
	 *
	 * @return array{data: array<string, mixed>, uuid: string, fileId: int}|null The payload.
	 */
	private function fileAddedPayload(Event $event): ?array {
		if ($this->isFileAddedEvent(event: $event) === false) {
			return null;
		}

		return [
			'data'   => (array)$this->read(event: $event, method: 'getData'),
			'uuid'   => (string)$this->read(event: $event, method: 'getObjectUuid'),
			'fileId' => (int)$this->read(event: $event, method: 'getFileId'),
		];
	}//end fileAddedPayload()

	/**
	 * Whether the event is OpenRegister's file-added event, with the methods this listener reads.
	 *
	 * @param Event $event The event.
	 *
	 * @return bool True when it can be read as one.
	 */
	private function isFileAddedEvent(Event $event): bool {
		return is_a($event, self::FILE_ADDED_EVENT) === true
			&& method_exists($event, 'getData') === true
			&& method_exists($event, 'getObjectUuid') === true
			&& method_exists($event, 'getFileId') === true;
	}//end isFileAddedEvent()

	/**
	 * Call a getter that OpenRegister's event has and Nextcloud's base event does not.
	 *
	 * @param Event  $event  The event, checked by isFileAddedEvent().
	 * @param string $method The getter.
	 *
	 * @return mixed What the getter returns.
	 */
	private function read(Event $event, string $method): mixed {
		return $event->$method();
	}//end read()

	/**
	 * Queue the job when the file went to a publication, an editor added it and Hermiq can be asked.
	 *
	 * @param array<string, mixed> $data The event data: the object's `register` and `schema`.
	 * @param string $uuid The object's uuid.
	 * @param int $fileId The file added.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	private function queueFor(array $data, string $uuid, int $fileId): void {
		$register = (string)($data['register'] ?? '');
		$schema = (string)($data['schema'] ?? '');
		if ($this->isPublication(register: $register, schema: $schema) === false || $uuid === '' || $fileId <= 0) {
			return;
		}

		$userId = (string)($this->userSession->getUser()?->getUID() ?? '');
		if ($this->canAsk(userId: $userId) === false) {
			return;
		}

		$this->queue->queueHermiqForFile(register: $register, schema: $schema, id: $uuid, fileId: $fileId, userId: $userId);
	}//end queueFor()

	/**
	 * Whether an editor is signed in and Hermiq can be asked.
	 *
	 * @param string $userId The signed-in user, '' for none.
	 *
	 * @return bool True when suggestions can be queued.
	 */
	private function canAsk(string $userId): bool {
		return $userId !== '' && $this->uploads->isAvailable() === true;
	}//end canAsk()

	/**
	 * Whether the object is in the publication register and is no suggestion or catalogue.
	 *
	 * @param string $register The object's register id.
	 * @param string $schema   The object's schema id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-suggestions-are-made-when-a-document-is-uploaded-req-wms-005
	 */
	private function isPublication(string $register, string $schema): bool {
		if ($register === '' || $schema === '' || $register !== $this->setting(key: 'publication_register')) {
			return false;
		}

		$skip = [$this->setting(key: 'metadata_suggestion_schema'), $this->setting(key: 'catalog_schema')];

		return in_array($schema, $skip, true) === false;
	}//end isPublication()

	/**
	 * One trimmed app setting.
	 *
	 * @param string $key The setting.
	 *
	 * @return string Its value, empty when unset.
	 */
	private function setting(string $key): string {
		return trim($this->config->getValueString('opencatalogi', $key, ''));
	}//end setting()
}//end class
