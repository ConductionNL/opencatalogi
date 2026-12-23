<?php

/**
 * OpenCatalogi PLOOI Delivery Service.
 *
 * Delivers a publication that turned public to PLOOI, the delivery API of
 * open.overheid.nl, when a catalogue that holds it has PLOOI delivery on, and
 * stores the outcome on the publication. A failed delivery is stored as failed
 * with its reason; it never blocks or undoes the publishing itself.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-publication-that-turns-public-is-delivered-to-plooi-when-the-catalogue-asks-for-it-req-wnd-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use OCA\OpenCatalogi\Contract\PlooiDeliveryServiceInterface;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\DryRunRecorder;
use OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use Psr\Log\LoggerInterface;

/**
 * Delivers public publications to PLOOI and records the outcome.
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-publication-that-turns-public-is-delivered-to-plooi-when-the-catalogue-asks-for-it-req-wnd-003
 */
class PlooiDeliveryService implements PlooiDeliveryServiceInterface {
	/**
	 * A delivery of the publication, its first or an update.
	 *
	 * @var string
	 */
	private const ACTION_DELIVERY = 'delivery';

	/**
	 * A withdrawal of the whole record.
	 *
	 * @var string
	 */
	private const ACTION_WITHDRAWAL = 'withdrawal';


	/**
	 * The publication properties this service writes.
	 *
	 * @var array<int, string>
	 */
	public const FIELDS = ['plooiStatus', 'plooiDeliveredAt', 'plooiIdentifier', 'plooiReason', 'plooiDocuments'];

	/**
	 * Constructor.
	 *
	 * @param SettingsService $settingsService Settings, for the catalog register and schema and the object service.
	 * @param NationalIndexService $indexService The national channels.
	 * @param LoggerInterface $logger Logger.
	 * @param DryRunRecorder|null $dryRuns Holds the delivery as a dry run in staging (REQ-STG-002).
	 * @param PipelineIncidents|null $incidents Tells the incident group about a failure (REQ-WNO-004).
	 */
	public function __construct(
		private readonly SettingsService $settingsService,
		private readonly NationalIndexService $indexService,
		private readonly LoggerInterface $logger,
		// Holds the delivery in staging (instance-staging-mode REQ-STG-002).
		// Nullable and last, so every existing construction site keeps working.
		private readonly ?DryRunRecorder $dryRuns = null,
		// Tells the incident group about a failed delivery (REQ-WNO-004). Nullable and last.
		private readonly ?PipelineIncidents $incidents = null,
	) {

	}//end __construct()

	/**
	 * Deliver one publication to PLOOI, deliver its update, or withdraw it.
	 *
	 * A delivery carries the documents PLOOI held from the last delivery that
	 * are no longer public as `withdrawnDocuments`, so a removed annex is
	 * withdrawn by the same call that sends the update (REQ-WNO-001). A
	 * withdrawal of the whole record goes through the PLOOI channel's
	 * withdrawal and leaves `plooiStatus` `withdrawn`.
	 *
	 * @param string $uuid     The publication.
	 * @param string $register Its register id.
	 * @param string $schema   Its schema id.
	 *
	 * @return array<string, mixed>|null The PLOOI fields stored, the dry run in staging (nothing stored), or null when no catalogue asks for PLOOI.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-publication-that-turns-public-is-delivered-to-plooi-when-the-catalogue-asks-for-it-req-wnd-003
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-change-to-a-delivered-publication-is-delivered-again-req-wno-001
	 */
	public function deliver(string $uuid, string $register, string $schema): ?array {
		return $this->send(target: new ObjectFindTarget(register: $register, schema: $schema), job: ['uuid' => $uuid, 'action' => self::ACTION_DELIVERY]);
	}//end deliver()

	/**
	 * Withdraw the whole record of one publication from PLOOI, through the PLOOI
	 * channel's withdrawal; `plooiStatus` is left `withdrawn`.
	 *
	 * @param string $uuid     The publication.
	 * @param string $register Its register id.
	 * @param string $schema   Its schema id.
	 *
	 * @return array<string, mixed>|null The PLOOI fields stored, the dry run in staging (nothing stored), or null when no catalogue asks for PLOOI.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-change-to-a-delivered-publication-is-delivered-again-req-wno-001
	 */
	public function withdraw(string $uuid, string $register, string $schema): ?array {
		return $this->send(target: new ObjectFindTarget(register: $register, schema: $schema), job: ['uuid' => $uuid, 'action' => self::ACTION_WITHDRAWAL]);
	}//end withdraw()

	/**
	 * Send one publication to PLOOI, as a delivery or a withdrawal, and store the outcome on it.
	 *
	 * @param ObjectFindTarget                    $target Its register and schema.
	 * @param array{uuid: string, action: string} $job    The publication, and ACTION_DELIVERY or ACTION_WITHDRAWAL.
	 *
	 * @return array<string, mixed>|null The PLOOI fields stored, the dry run in staging (nothing stored), or null when no catalogue asks for PLOOI.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) PipelineIncidents::plooiFailure() is a pure message helper and
	 *                                        UnlistedPublications::isUnlisted() a pure predicate.
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function send(ObjectFindTarget $target, array $job): ?array {
		['uuid' => $uuid, 'action' => $action] = $job;
		$publication = $this->deliverable(target: $target, uuid: $uuid);
		if ($publication === null) {
			return null;
		}

		// REQ-PLC-006: an unlisted publication is not delivered; the refusal is recorded as `unlisted`.
		if ($action === self::ACTION_DELIVERY && UnlistedPublications::isUnlisted(row: $publication) === true) {
			return $this->recordUnlisted(publication: $publication, where: ['target' => $target, 'uuid' => $uuid]);
		}

		return $this->sendDocument(publication: $publication, job: $job + ['target' => $target]);
	}//end send()

	/**
	 * The publication to send, or null when no catalogue asks for PLOOI or it is not found.
	 *
	 * @param ObjectFindTarget $target Its register and schema.
	 * @param string           $uuid   The publication.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function deliverable(ObjectFindTarget $target, string $uuid): ?array {
		if ($this->isInPlooiCatalogue(target: $target) === false) {
			return null;
		}

		return $this->findPublication(uuid: $uuid, target: $target);
	}//end deliverable()

	/**
	 * Deliver or withdraw the publication's document and store the outcome on it; in staging
	 * the document is kept as a dry run instead.
	 *
	 * @param array<string, mixed>                                        $publication The publication.
	 * @param array{uuid: string, action: string, target: ObjectFindTarget} $job         The publication id, the action and its register and schema.
	 *
	 * @return array<string, mixed> The PLOOI fields stored, or the dry run.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function sendDocument(array $publication, array $job): array {
		['uuid' => $uuid, 'action' => $action, 'target' => $target] = $job;
		$document = $this->document(publication: $publication, uuid: $uuid);
		// In staging the document is kept as a dry run, and the publication is left as it is:
		// no plooiStatus and no plooiDeliveredAt claim a delivery that never happened.
		$held = $this->dryRuns?->hold(channel: 'plooi', payload: $document);
		if ($held !== null) {
			return $held;
		}

		$fields = $this->attemptDelivery(delivery: ['publication' => $publication, 'document' => $document, 'uuid' => $uuid, 'action' => $action]);
		$this->storeFields(record: array_merge($publication, $fields), where: ['target' => $target, 'uuid' => $uuid]);

		return $fields;
	}//end sendDocument()

	/**
	 * Read a publication without RBAC or multitenancy, as the delivery job sees it.
	 *
	 * @param string           $uuid   The publication.
	 * @param ObjectFindTarget $target Its register and schema.
	 *
	 * @return array<string, mixed>|null The publication, or null when OpenRegister is absent or it cannot be found.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 */
	private function findPublication(string $uuid, ObjectFindTarget $target): ?array {
		$entity = $this->settingsService->getObjectService()?->find(
			id: $uuid,
			options: new ObjectFindOptions(register: $target->register, schema: $target->schema),
			_rbac: false,
			_multitenancy: false
		);
		if ($entity === null) {
			return null;
		}

		return $entity->jsonSerialize();
	}//end findPublication()

	/**
	 * Call PLOOI and return the PLOOI fields to store: the outcome, or `failed` with the reason and an incident.
	 *
	 * @param array<string, mixed> $delivery `publication`, its DiWoo `document`, its `uuid` and the `action`
	 *                                       (ACTION_DELIVERY or ACTION_WITHDRAWAL).
	 *
	 * @return array<string, mixed> The PLOOI fields to store.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) PipelineIncidents::plooiFailure() is a pure message helper.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function attemptDelivery(array $delivery): array {
		$now = gmdate(DATE_ATOM);
		$fields = ['plooiDeliveredAt' => $now];

		try {
			$fields = array_merge($fields, $this->sendToPlooi(delivery: $delivery));
			$fields['plooiReason'] = '';
		} catch (IndexUnreachableException $e) {
			return $this->failedDelivery(fields: $fields, delivery: $delivery + ['reason' => $e->getMessage()]);
		}

		return $fields;
	}//end attemptDelivery()

	/**
	 * Mark a delivery failed, log it and raise one PLOOI incident for it.
	 *
	 * @param array<string, mixed> $fields   The PLOOI fields so far.
	 * @param array<string, mixed> $delivery The delivery: uuid, action, publication and why it failed (`reason`).
	 *
	 * @return array<string, mixed> The PLOOI fields to store.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) PipelineIncidents::plooiFailure() is a pure message helper.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function failedDelivery(array $fields, array $delivery): array {
		$reason = (string)$delivery['reason'];
		$fields['plooiStatus'] = 'failed';
		$fields['plooiReason'] = $reason;
		$this->logger->warning('[PlooiDeliveryService] PLOOI delivery of ' . $delivery['uuid'] . ' failed: ' . $reason);
		// The same kind, subject and message as deliverToPlooi() raises, so one failure is one incident.
		$title = (string)($delivery['publication']['title'] ?? '');
		$this->incidents?->raise(
			kind: PipelineIncidents::KIND_PLOOI,
			subject: $delivery['uuid'],
			message: PipelineIncidents::plooiFailure(title: $title, reason: $reason, action: $delivery['action'])
		);

		return $fields;
	}//end failedDelivery()

	/**
	 * Store the PLOOI fields on the publication, silently and without RBAC or multitenancy.
	 *
	 * @param array<string, mixed> $record The publication as read, with the PLOOI fields merged in.
	 * @param array{target: ObjectFindTarget, uuid: string} $where  Its register and schema, and its uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function storeFields(array $record, array $where): void {
		unset($record['@self']);
		$this->settingsService->getObjectService()?->saveObject(
			object: $record,
			options: new ObjectSaveOptions(
				target: $where['target'],
				uuid: $where['uuid'],
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end storeFields()

	/**
	 * Call the PLOOI channel: withdraw the record, or deliver the document.
	 *
	 * @param array<string, mixed> $delivery `publication`, its DiWoo `document`, its `uuid` (the reference when PLOOI gave none) and the `action`
	 *                                       (ACTION_DELIVERY or ACTION_WITHDRAWAL).
	 *
	 * @return array<string, mixed> The PLOOI fields the call sets.
	 *
	 * @throws IndexUnreachableException When PLOOI cannot be reached.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function sendToPlooi(array $delivery): array {
		if ($delivery['action'] === self::ACTION_WITHDRAWAL) {
			return $this->withdrawFromPlooi(delivery: $delivery);
		}

		$result = $this->indexService->deliverToPlooi(document: $delivery['document']);
		return [
			'plooiStatus' => 'delivered',
			'plooiIdentifier' => (string)($result['identifier'] ?? ''),
			'plooiDocuments' => array_column($delivery['document']['documents'], 'url'),
		];
	}//end sendToPlooi()

	/**
	 * Withdraw a publication from PLOOI, by its PLOOI identifier or else its own uuid.
	 *
	 * @param array<string, mixed> $delivery The withdrawal delivery.
	 *
	 * @return array{plooiStatus: string, plooiDocuments: array<int, string>} The withdrawn state.
	 */
	private function withdrawFromPlooi(array $delivery): array {
		$reference = (string)($delivery['publication']['plooiIdentifier'] ?? '');
		if ($reference === '') {
			$reference = $delivery['uuid'];
		}

		$this->indexService->withdraw(
			channel: NationalIndexService::CHANNEL_PLOOI,
			publicationId: $reference,
			reason: 'The publication is no longer public.'
		);
		return ['plooiStatus' => 'withdrawn', 'plooiDocuments' => []];
	}//end withdrawFromPlooi()

	/**
	 * Record that an unlisted publication was not delivered, and say so.
	 *
	 * @param array<string, mixed>                          $publication The publication.
	 * @param array{target: ObjectFindTarget, uuid: string} $where       Its register and schema, and its uuid.
	 *
	 * @return array<string, string> The fields written.
	 *
	 * @spec openspec/changes/publication-lifecycle-on-or/specs/publications/spec.md#requirement-a-public-publication-can-be-unlisted-and-put-back-req-plc-006
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function recordUnlisted(array $publication, array $where): array {
		$fields = [
			'plooiStatus' => 'failed',
			'plooiReason' => 'unlisted',
			'plooiDeliveredAt' => gmdate(DATE_ATOM),
		];
		$this->storeFields(record: array_merge($publication, $fields), where: $where);

		return $fields;
	}//end recordUnlisted()

	/**
	 * The DiWoo metadata and document links sent to PLOOI.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param string $uuid Its uuid.
	 *
	 * @return array<string, mixed> The document.
	 */
	private function document(array $publication, string $uuid): array {
		$links = self::linksOf(publication: $publication);
		$document = (self::metadata(publication: $publication, uuid: $uuid) + ['documents' => $links]);
		$withdrawn = self::withdrawnOf(publication: $publication, links: $links);
		if ($withdrawn !== []) {
			$document['withdrawnDocuments'] = $withdrawn;
		}

		return $document;
	}//end document()

	/**
	 * The download links of a publication's files.
	 *
	 * @param array<string, mixed> $publication The publication.
	 *
	 * @return list<array{title: string, url: string}> The links, in file order.
	 */
	private static function linksOf(array $publication): array {
		$links = [];
		foreach ((array)($publication['@self']['files'] ?? []) as $file) {
			if (is_array($file) === true && (string)($file['downloadUrl'] ?? '') !== '') {
				$links[] = ['title' => (string)($file['title'] ?? $file['name'] ?? ''), 'url' => (string)$file['downloadUrl']];
			}
		}

		return $links;
	}//end linksOf()

	/**
	 * The documents PLOOI holds for a publication that its files no longer link.
	 *
	 * @param array<string, mixed>                      $publication The publication.
	 * @param list<array{title: string, url: string}> $links       The current links.
	 *
	 * @return list<string> The withdrawn document urls.
	 */
	private static function withdrawnOf(array $publication, array $links): array {
		$current = array_column($links, 'url');

		return array_values(array_diff(array_map('strval', (array)($publication['plooiDocuments'] ?? [])), $current));
	}//end withdrawnOf()

	/**
	 * The DiWoo metadata of a publication.
	 *
	 * @param array<string, mixed> $publication The publication.
	 * @param string               $uuid        Its uuid.
	 *
	 * @return array<string, string> The metadata.
	 */
	private static function metadata(array $publication, string $uuid): array {
		return [
			'identifier' => $uuid,
			'title' => (string)($publication['title'] ?? ''),
			'description' => (string)($publication['summary'] ?? ($publication['description'] ?? '')),
			'publicationDate' => (string)($publication['publicationDate'] ?? ''),
			'organisation' => (string)($publication['organization'] ?? ''),
		];
	}//end metadata()

	/**
	 * Whether a catalogue with PLOOI delivery on holds this register and schema.
	 *
	 * @param ObjectFindTarget $target The register and schema.
	 *
	 * @return bool True when one does.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function isInPlooiCatalogue(ObjectFindTarget $target): bool {
		foreach ($this->plooiCatalogues() as $catalog) {
			if ($this->covers(catalog: $catalog, target: $target) === true) {
				return true;
			}
		}

		return false;
	}//end isInPlooiCatalogue()

	/**
	 * The catalogues that have PLOOI delivery on.
	 *
	 * @return array<int, mixed> The catalogues, as entities or arrays; empty when the catalog register is not set.
	 */
	private function plooiCatalogues(): array {
		$configuration = ($this->settingsService->getSettings()['configuration'] ?? []);
		$catalogRegister = (string)($configuration['catalog_register'] ?? '');
		$catalogSchema = (string)($configuration['catalog_schema'] ?? '');
		$objectService = $this->settingsService->getObjectService();
		if ($catalogRegister === '' || $catalogSchema === '' || $objectService === null) {
			return [];
		}

		$query = ['@self' => ['register' => $catalogRegister, 'schema' => $catalogSchema], 'plooiDelivery' => true];
		$result = $objectService->searchObjectsPaginated(query: $query, _rbac: false, _multitenancy: false);

		return ($result['results'] ?? []);
	}//end plooiCatalogues()

	/**
	 * Whether one catalogue has PLOOI on and holds this register and schema.
	 *
	 * @param mixed            $catalog The catalogue, as an entity or an array.
	 * @param ObjectFindTarget $target  The register and schema.
	 *
	 * @return bool True when it does.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	private function covers(mixed $catalog, ObjectFindTarget $target): bool {
		if (is_object($catalog) === true && method_exists($catalog, 'jsonSerialize') === true) {
			$catalog = $catalog->jsonSerialize();
		}

		if (is_array($catalog) === false || ($catalog['plooiDelivery'] ?? false) !== true) {
			return false;
		}

		$registers = array_map('strval', (array)($catalog['registers'] ?? []));
		$schemas = array_map('strval', (array)($catalog['schemas'] ?? []));
		return in_array((string)$target->register, $registers, true) === true && in_array((string)$target->schema, $schemas, true) === true;
	}//end covers()
}//end class
