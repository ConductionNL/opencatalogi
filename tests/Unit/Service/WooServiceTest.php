<?php

/**
 * Unit tests for WooService.
 *
 * Covers the WOO-specific in-app domain logic: the weigeringsgronden catalogue +
 * search filter, batch creation persisting assessment objects, assessment update
 * with the niet_openbaar grounds requirement and the openbaar grounds-clearing
 * rule, the derived per-status document summary / progress, the ready-for-review
 * gate, the inventarislijst rows + CSV (UTF-8 BOM) + archival HTML, and the
 * publish path that excludes niet_openbaar documents and requires the
 * approval-gated ready_for_review state.
 *
 * The consumed OpenRegister ObjectService + deck leaf are faked via duck-typed
 * doubles so the suite stays offline and deterministic (ADR-022).
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Service\RegisterBindings;
use OCA\OpenCatalogi\Service\WooService;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

require_once __DIR__ . '/Disclosure/Support/BatchWriters.php';

/**
 * Duck-typed fake of the consumed OpenRegister ObjectService.
 */
class WooFakeObjectService {

	/** @var array<int, array<string, mixed>> */
	public array $objects = [];

	public int $counter = 0;

	public function find(string $id, mixed ...$rest) {
		$rest = LegacyObjectArgs::flatten(args: $rest);
		foreach ($this->objects as $object) {
			if ((string)($object['id'] ?? '') === $id) {
				return $object;
			}
		}

		throw new \RuntimeException('not found');
	}//end find()

	/** @var array<int, array{register: mixed, schema: mixed}> */
	public array $saveTargets = [];

	/** @var array<int, array<string, mixed>> */
	public array $searches = [];

	/** @var array<string, mixed> Object id => the schema it was saved under. */
	public array $schemaOf = [];

	public function searchObjects(array $query = [], bool $_rbac = true, bool $_multitenancy = true, mixed ...$rest): array {
		$this->searches[] = $query;
		$filters = array_diff_key($query, ['@self' => true]);
		$schema = ($query['@self']['schema'] ?? null);
		return array_values(
			array_filter(
				$this->objects,
				fn (array $object): bool => array_intersect_assoc($filters, $object) === $filters
					&& ($schema === null || ($this->schemaOf[(string)($object['id'] ?? '')] ?? $schema) === $schema)
			)
		);
	}//end searchObjects()

	/** @var (\Closure(array, mixed): ?\Throwable)|null Refuses a save, as a pre-save hook does. */
	public ?\Closure $refuse = null;

	public function saveObject(array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true) {
		$extend = $options->extend ?? [];
		$register = $options->target->register;
		$schema = $options->target->schema;
		$uuid = $options->uuid;
		$refusal = ($this->refuse !== null) ? ($this->refuse)($object, $schema) : null;
		if ($refusal !== null) {
			throw $refusal;
		}

		$this->saveTargets[] = ['register' => $register, 'schema' => $schema];
		if (($uuid === null || $uuid === '') && empty($object['id']) === true) {
			$this->counter++;
			$object['id'] = 'obj-' . $this->counter;
		} elseif (empty($object['id']) === true) {
			$object['id'] = $uuid;
		}

		$this->schemaOf[(string)$object['id']] = $schema;

		// Upsert into the in-memory store.
		foreach ($this->objects as $i => $existing) {
			if ((string)($existing['id'] ?? '') === (string)$object['id']) {
				$this->objects[$i] = $object;
				return $object;
			}
		}

		$this->objects[] = $object;
		return $object;
	}//end saveObject()
}//end class

/**
 * Duck-typed fake of the consumed OpenRegister FileService.
 */
class WooFakeFileService {

	/** @var array<int, array{target: mixed, name: string, content: string}> */
	public array $added = [];

	/** @var array<int, int> */
	public array $published = [];

	public ?string $failOn = null;

	public function addFile(mixed $objectEntity, string $fileName, mixed $content, bool $share = false, array $tags = [], mixed $_schema = null, mixed $_register = null, mixed $registerId = null): object {
		if ($this->failOn === $fileName) {
			throw new \RuntimeException('disk full');
		}

		$this->added[] = ['target' => $objectEntity, 'name' => $fileName, 'content' => (string)stream_get_contents($content)];
		$id = (100 + count($this->added));
		return new class($id) {
			public function __construct(
				private int $id,
			) {
			}
			public function getId(): int {
				return $this->id;
			}
		};
	}//end addFile()

	public function publishFile(mixed $object, string|int $file): object {
		$this->published[] = (int)$file;
		return new \stdClass();
	}//end publishFile()

	/** What the redaction returns; null makes it throw, as a broken pipeline does. */
	public ?\OCP\Files\Node $redacted = null;

	public int $redactions = 0;

	/** Mirrors openregister FileService::anonymizeDocument. */
	public function anonymizeDocument(\OCP\Files\Node $node, array $entities, string $scope = 'document', ?string $fileKey = null, ?bool $preserveStructure = null): \OCP\Files\Node {
		$this->redactions++;
		if ($this->redacted === null) {
			throw new \RuntimeException('Presidio unreachable');
		}

		return $this->redacted;
	}//end anonymizeDocument()

	/** Mirrors openregister FileService::getLastResidualEntities. */
	public function getLastResidualEntities(): array {
		return [];
	}//end getLastResidualEntities()

	/**
	 * Mirrors openregister FileService::getLastVerification (REQ-RRS-001).
	 *
	 * @return array<string, mixed>|null
	 */
	public function getLastVerification(): ?array {
		return ['verdict' => 'clean', 'outputMode' => 'pdf', 'routesChecked' => ['text'], 'findings' => [], 'mayBePublished' => true];
	}//end getLastVerification()
}//end class

/**
 * Duck-typed fake of the consumed OpenRegister EntityRelationMapper.
 */
class WooFakeEntityRelationMapper {

	/** Mirrors openregister EntityRelationMapper::findEntitiesForAnonymization. */
	public function findEntitiesForAnonymization(int $fileId): array {
		return [['entity_value' => 'Jan Jansen', 'entity_type' => 'PERSON']];
	}//end findEntitiesForAnonymization()

	/** Mirrors openregister EntityRelationMapper::findAnonymisedEntitiesWithBasesForFile. */
	public function findAnonymisedEntitiesWithBasesForFile(int $fileId): array {
		return [['relation_id' => 1, 'entity_type' => 'PERSON', 'entity_value' => 'Jan Jansen', 'position_start' => 0, 'position_end' => 10, 'bases' => ['5.1.2.e']]];
	}//end findAnonymisedEntitiesWithBasesForFile()
}//end class

/**
 * Duck-typed fake of the consumed OpenRegister DeckCardService (deck leaf).
 */
class WooFakeDeckService {

	public bool $available = true;

	/** @var array<int, array<string, mixed>> */
	public array $links = [];

	public function isDeckAvailable(): bool {
		return $this->available;
	}//end isDeckAvailable()

	/** @var array<int, array<string, mixed>> Every linkOrCreateCard call, in full. */
	public array $calls = [];

	public ?string $failOnTitle = null;

	public function linkOrCreateCard(string $objectUuid, int $registerId, array $data) {
		$this->calls[] = ['objectUuid' => $objectUuid, 'registerId' => $registerId, 'data' => $data];
		if ($this->failOnTitle !== null && ($data['title'] ?? '') === $this->failOnTitle) {
			throw new \RuntimeException('deck down');
		}

		$link = [
			'objectUuid' => $objectUuid,
			'boardId' => ($data['boardId'] ?? 0),
			'stackId' => ($data['stackId'] ?? 0),
			'title' => ($data['title'] ?? ''),
		];
		$this->links[] = $link;
		return new class($link) {
			/** @param array<string,mixed> $link */
			public function __construct(
				private array $link,
			) {
			}
			/** @return array<string,mixed> */
			public function jsonSerialize(): array {
				return $this->link;
			}
		};

	}//end linkOrCreateCard()

	public function getCardsForObject(string $objectUuid): array {
		return ['results' => [], 'total' => 0];
	}//end getCardsForObject()
}//end class

/**
 * Duck-typed fake of the consumed OpenRegister TaskSequenceMapper. Parameter
 * names mirror the real mapper because the service calls it with named
 * arguments; a fake with different names would silently diverge.
 */
class WooFakeTaskSequenceMapper {

	/** @var string|null Status the newest sequence reports; null = no sequence recorded. */
	public ?string $status = null;

	/** @var array<int, array{anchor: string, template: string}> */
	public array $lookups = [];

	public ?\Throwable $throwOnLookup = null;

	public function findNewestForAnchor(string $anchorObjectUuid, string $templateId): ?object {
		$this->lookups[] = ['anchor' => $anchorObjectUuid, 'template' => $templateId];
		if ($this->throwOnLookup !== null) {
			throw $this->throwOnLookup;
		}

		if ($this->status === null) {
			return null;
		}

		// Shaped like OpenRegister's TaskSequence, a Nextcloud Entity: its getters
		// exist only through __call, so method_exists() does not see them.
		$status = $this->status;
		return new class($status) {
			public function __construct(
				private string $status,
			) {
			}
			public function __call(string $name, array $arguments): mixed {
				if ($name === 'getStatus') {
					return $this->status;
				}

				throw new \BadMethodCallException($name);
			}
		};

	}//end findNewestForAnchor()
}//end class

/**
 * Fake of OpenRegister's TransitionEngine over the fake object store: it
 * moves `status` along the declared wooBatch transitions and refuses any
 * other move, as the real engine does.
 */
class WooFakeTransitionEngine {

	/** @var array<string, array{0: string, 1: string}> */
	public const TRANSITIONS = [
		'submit' => ['in_progress', 'ready_for_review'],
		'approve' => ['ready_for_review', 'approved'],
		'reject' => ['ready_for_review', 'in_progress'],
		'publish' => ['approved', 'published'],
	];

	/** @var array<int, array{id: string, action: string, data: array<string, mixed>}> */
	public array $calls = [];

	public function __construct(
		private WooFakeObjectService $objects,
	) {
	}

	public function transition(string $objectId, string $action, array $data = []): array {
		$this->calls[] = ['id' => $objectId, 'action' => $action, 'data' => $data];
		foreach ($this->objects->objects as $i => $object) {
			if ((string)($object['id'] ?? '') !== $objectId) {
				continue;
			}

			[$from, $to] = (self::TRANSITIONS[$action] ?? ['', '']);
			if ($from === '' || ($object['status'] ?? '') !== $from) {
				throw new \RuntimeException(sprintf('Transition "%s" is not allowed from "%s"', $action, (string)($object['status'] ?? '')));
			}

			$this->objects->objects[$i] = array_merge($object, $data, ['status' => $to]);
			return $this->objects->objects[$i];
		}

		throw new \RuntimeException('not found');
	}
}//end class

/**
 * @covers \OCA\OpenCatalogi\Service\WooService
 * @covers \OCA\OpenCatalogi\Service\RegisterBindings
 * @covers \OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter
 * @covers \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor
 * @covers \OCA\OpenCatalogi\Service\Disclosure\AssessmentCards
 * @covers \OCA\OpenCatalogi\Service\Disclosure\BatchPublishGate
 * @covers \OCA\OpenCatalogi\Service\Disclosure\BatchRecords
 * @covers \OCA\OpenCatalogi\Service\Disclosure\BatchObjectStore
 * @covers \OCA\OpenCatalogi\Service\Inventarislijst
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactedCopyCheck
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionLogs
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionPublishGate
 * @uses \OCA\OpenCatalogi\Service\ReadsObjectProperties
 * @uses \OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents
 * @uses \OCA\OpenCatalogi\Service\BomCsv
 * @uses \OCA\OpenCatalogi\Service\Publication\EmbeddedTitleWriter
 * @uses \OCA\OpenCatalogi\Service\Publication\TitleNotWritten
 * @uses \OCA\OpenCatalogi\Service\Publication\OfficeTitleUpdate
 * @uses \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds
 * @uses \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry
 * @uses \OCA\OpenCatalogi\Service\Publication\DocumentReferenceResolver
 * @uses \OCA\OpenCatalogi\Service\Publication\EmbeddedTitle
 * @uses \OCA\OpenCatalogi\Service\Publication\FrozenRecord
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationFileAttacher
 * @uses \OCA\OpenCatalogi\Service\Publication\PublishTransition
 * @uses \OCA\OpenCatalogi\Service\Publication\PublisherFileStamp
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactedValues
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactionVerdict
 * @uses \OCA\OpenCatalogi\Service\Publication\SystemPublicationStore
 * @uses \OCA\OpenCatalogi\Service\Redaction\RedactedTextLayer
 * @uses \OCA\OpenCatalogi\Service\Redaction\RedactionSetup
 * @uses \OCA\OpenCatalogi\Service\Redaction\ScanReader
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 * @uses \OCA\OpenCatalogi\Service\FileFacts
 * @uses \OCA\OpenCatalogi\Service\Publication\PdfTitleUpdate
 */
class WooServiceTest extends TestCase {

	private IAppConfig|MockObject $config;

	private ContainerInterface|MockObject $container;

	private IUserSession|MockObject $userSession;

	private LoggerInterface|MockObject $logger;

	private IL10N|MockObject $l10n;

	private WooFakeObjectService $objects;

	private WooFakeDeckService $deck;

	private WooFakeTaskSequenceMapper $sequences;

	private WooFakeFileService $files;

	/** @var array<string, \OCP\Files\File> Documents the root folder knows, by reference. */
	private array $documents = [];

	private WooService $service;

	/** @var array<string, string> */
	private array $store = [];

	/**
	 * The batch publication writer the service resolves documents through.
	 *
	 * @var \OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter
	 */
	private \OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter $writer;

	/**
	 * The root folder the stored documents live in.
	 *
	 * @var \OCP\Files\IRootFolder
	 */
	private \OCP\Files\IRootFolder $rootFolder;

	/**
	 * The fake lifecycle engine.
	 *
	 * @var WooFakeTransitionEngine
	 */
	private WooFakeTransitionEngine $engine;

	/**
	 * Container answers that replace the fakes, by service id; a Throwable is thrown.
	 *
	 * @var array<string, mixed>
	 */
	private array $overrides = [];

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->objects = new WooFakeObjectService();
		$this->deck = new WooFakeDeckService();
		$this->sequences = new WooFakeTaskSequenceMapper();
		$this->engine = new WooFakeTransitionEngine($this->objects);
		$this->files = new WooFakeFileService();
		$id = 0;
		foreach (['doc-a' => 'a.pdf', 'doc-b' => 'b.pdf', 'doc-c' => 'c.pdf', 'doc-c-anon' => 'c-gelakt.pdf'] as $reference => $name) {
			$id++;
			$this->documents['/alice/files/' . $reference] = $this->document($name, $id);
		}

		$this->store = [
			'woo_register' => '1',
			'woo_batch_schema' => 'batch-sch',
			'woo_assessment_schema' => 'assess-sch',
			'woo_publish_approval_chain' => 'chain-1',
		];
		$this->config->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = '') => ($this->store[$key] ?? $default)
			);

		$this->container->method('get')->willReturnCallback(
			function (string $id) {
				if (array_key_exists($id, $this->overrides) === true) {
					return ($this->overrides[$id] instanceof \Throwable) ? throw $this->overrides[$id] : $this->overrides[$id];
				}

				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $this->objects;
				}

				if ($id === 'OCA\OpenRegister\Service\DeckCardService') {
					return $this->deck;
				}

				if ($id === \OCA\OpenCatalogi\Contract\InformationCategoryRegistryInterface::class) {
					return new \Unit\Support\ServedCategories();
				}

				if ($id === 'OCA\OpenRegister\Db\TaskSequenceMapper') {
					return $this->sequences;
				}

				if ($id === 'OCA\OpenRegister\Service\Lifecycle\TransitionEngine') {
					return $this->engine;
				}

				if ($id === \OCA\OpenCatalogi\Service\Publication\PublishTransition::class) {
					return $this->publishTransition();
				}

				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $this->files;
				}

				if ($id === 'OCA\OpenRegister\Db\EntityRelationMapper') {
					return new WooFakeEntityRelationMapper();
				}

				throw new \RuntimeException('unknown service ' . $id);
			}
		);

		$this->l10n->method('t')
			->willReturnCallback(
				static function (string $text, mixed $parameters = []) {
					if (is_array($parameters) === false) {
						$parameters = [$parameters];
					}

					return vsprintf($text, $parameters);
				}
			);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(\OCP\Files\Folder::class);
		$userFolder->method('get')->willReturnCallback(
			fn (string $path) => ($this->documents['/alice/files/' . $path] ?? throw new \OCP\Files\NotFoundException($path))
		);
		$root = $this->createMock(\OCP\Files\IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$root->method('get')->willReturnCallback(
			fn (string $path) => ($this->documents[$path] ?? throw new \OCP\Files\NotFoundException($path))
		);
		$root->method('getFirstNodeById')->willReturnCallback(
			fn (int $id) => ($this->documents['id:' . $id] ?? null)
		);
		$linker = $this->createMock(\OCA\OpenCatalogi\Service\Portal\PublicationLinker::class);
		$linker->method('url')->willReturnCallback(static fn (string $id): string => 'https://example.org/p/' . $id);

		$writer = \OCA\OpenCatalogi\Tests\Unit\Service\Disclosure\Support\BatchWriters::make($root, $this->container, $linker, $this->l10n);
		$this->writer = $writer;
		$this->rootFolder = $root;
		$this->service = new WooService(
			new RegisterBindings($this->config, $this->container),
			$this->userSession,
			$this->logger,
			$this->l10n,
			$writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($writer, $this->container, $this->l10n, $this->logger)
		);

	}//end setUp()

	public function testWeigeringsgrondenCatalogueAndSearch(): void {
		$all = $this->service->getWeigeringsgronden();
		$this->assertNotEmpty($all);
		$articles = array_column($all, 'article');
		$this->assertContains('5.1.2.e', $articles);
		$this->assertContains('5.2.1', $articles);

		$filtered = $this->service->getWeigeringsgronden('persoonlijke');
		$fArticles = array_column($filtered, 'article');
		$this->assertContains('5.1.2.e', $fArticles);
		$this->assertContains('5.2.1', $fArticles);
		$this->assertNotContains('5.1.1.a', $fArticles);
		// An article heading is a parent in dossiq's list, not a ground to cite.
		$this->assertNotContains('5.2', $articles);
		$this->assertSame('snapshot', $all[0]['source']);

	}//end testWeigeringsgrondenCatalogueAndSearch()

	public function testAGroundOutsideTheListIsRefused(): void {
		// 5.2.e was a code of OpenCatalogi's own constant; dossiq's list has none.
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unknown weigeringsgrond: 5.2.e');

		$this->service->updateAssessment('a1', 'niet_openbaar', ['5.2.e']);

	}//end testAGroundOutsideTheListIsRefused()

	public function testCreateBatchPersistsAssessmentsAndBatch(): void {
		$batch = $this->service->createBatch(
			'WOO-2026-001',
			[
				['fileName' => 'a.pdf', 'fileType' => 'application/pdf', 'documentReference' => 'doc-a'],
				['fileName' => 'b.pdf', 'fileType' => 'application/pdf', 'documentReference' => 'doc-b'],
			],
			42
		);

		$this->assertSame('in_progress', $batch['status']);
		$this->assertCount(2, $batch['assessments']);
		$this->assertSame('te_beoordelen', $batch['assessments'][0]['assessment']);
		// Deck cards were linked via the leaf.
		$this->assertCount(2, $this->deck->links);

	}//end testCreateBatchPersistsAssessmentsAndBatch()

	/**
	 * REQ-PFF-001: the assessment's `fileType` is the type read from the stored
	 * bytes; a caller's value that differs is kept as `fileTypeClaimed`, and a
	 * document whose bytes cannot be read gets no type from the caller.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-a-files-type-comes-from-its-bytes-req-pff-001
	 */
	public function testTheAssessmentFileTypeIsTheDetectedTypeAndTheClaimIsKept(): void {
		$detector = $this->createMock(\OCP\Files\IMimeTypeDetector::class);
		$detector->method('detectString')->willReturnCallback(
			static fn (string $bytes): string => str_ends_with($bytes, '.pdf') ? 'application/pdf' : 'application/octet-stream'
		);
		$service = new WooService(
			new RegisterBindings($this->config, $this->container),
			$this->userSession,
			$this->logger,
			$this->l10n,
			$this->writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($this->writer, $this->container, $this->l10n, $this->logger),
			new \OCA\OpenCatalogi\Service\FileFacts($detector, $this->rootFolder)
		);

		$batch = $service->createBatch(
			'WOO-2026-010',
			[
				['fileName' => 'a.pdf', 'fileType' => 'text/plain', 'documentReference' => 'doc-a'],
				['fileName' => 'b.pdf', 'fileType' => 'application/pdf', 'documentReference' => 'doc-b'],
				['fileName' => 'c.pdf', 'documentReference' => 'doc-c'],
				['fileName' => 'gone.pdf', 'fileType' => 'application/pdf', 'documentReference' => 'doc-missing'],
			]
		);

		[$claimed, $agreed, $silent, $missing] = $batch['assessments'];
		$this->assertSame('application/pdf', $claimed['fileType']);
		$this->assertSame('text/plain', $claimed['fileTypeClaimed']);
		$this->assertSame('application/pdf', $agreed['fileType']);
		$this->assertArrayNotHasKey('fileTypeClaimed', $agreed);
		$this->assertSame('application/pdf', $silent['fileType']);
		$this->assertArrayNotHasKey('fileTypeClaimed', $silent);
		$this->assertSame('', $missing['fileType'], 'A document that cannot be read gets no type from the caller.');
		$this->assertSame('application/pdf', $missing['fileTypeClaimed']);

	}//end testTheAssessmentFileTypeIsTheDetectedTypeAndTheClaimIsKept()

	public function testCreateBatchLinksOneCardPerAssessmentAndRecordsTheBatch(): void {
		$batch = $this->service->createBatch(
			'WOO-2026-003',
			[
				['fileName' => 'a.pdf', 'fileType' => 'application/pdf', 'documentReference' => 'doc-a'],
				['id' => 'doc-b'],
			],
			42
		);

		$this->assertSame(
			[
				[
					'objectUuid' => 'obj-1',
					'registerId' => 1,
					'data' => ['boardId' => 42, 'stackId' => 0, 'title' => 'a.pdf', 'description' => 'WOO document — WOO-2026-003'],
				],
				[
					'objectUuid' => 'obj-2',
					'registerId' => 1,
					'data' => ['boardId' => 42, 'stackId' => 0, 'title' => 'Document', 'description' => 'WOO document — WOO-2026-003'],
				],
			],
			$this->deck->calls
		);
		$this->assertSame(
			[
				'documentReference' => 'doc-b',
				'fileName' => '',
				'fileType' => '',
				'assessment' => 'te_beoordelen',
				'weigeringsgronden' => [],
				'redactionInstructions' => '',
				'anonymizedDocument' => '',
				'caseReference' => 'WOO-2026-003',
				'assessedBy' => '',
				'assessedAt' => '',
				'id' => 'obj-2',
			],
			$batch['assessments'][1]
		);
		$this->assertSame(
			[['register' => '1', 'schema' => 'assess-sch'], ['register' => '1', 'schema' => 'assess-sch'], ['register' => '1', 'schema' => 'batch-sch']],
			$this->objects->saveTargets
		);
		$this->assertSame('obj-3', $batch['id']);
		$this->assertSame(['obj-1', 'obj-2'], $batch['documents']);
		$this->assertSame(42, $batch['deckBoardId']);
		$this->assertTrue($batch['deckAvailable']);
		$this->assertSame('alice', $batch['createdBy']);
		$this->assertSame($batch['createdAt'], $batch['updatedAt']);
		$this->assertSame('', $batch['decisionLetter']);
		$this->assertSame('', $batch['inventoryList']);
		$this->assertCount(2, $batch['deckLinks']);
		$this->assertSame('obj-2', $batch['deckLinks'][1]['objectUuid']);
		$this->assertArrayNotHasKey('deckWarning', $batch);

	}//end testCreateBatchLinksOneCardPerAssessmentAndRecordsTheBatch()

	public function testCreateBatchLogsAFailedCardAndKeepsTheOthers(): void {
		$this->deck->failOnTitle = 'a.pdf';
		$this->logger->expects($this->once())->method('warning')
			->with('[WooService] deck card link failed for obj-1: deck down');

		$batch = $this->service->createBatch('WOO-2026-004', [['fileName' => 'a.pdf'], ['fileName' => 'b.pdf']], 5);

		$this->assertCount(1, $batch['deckLinks']);
		$this->assertSame('obj-2', $batch['deckLinks'][0]['objectUuid']);
		$this->assertCount(2, $batch['documents']);

	}//end testCreateBatchLogsAFailedCardAndKeepsTheOthers()

	public function testCreateBatchWithoutABoardLinksNoCards(): void {
		$batch = $this->service->createBatch('WOO-2026-005', [['fileName' => 'a.pdf']]);

		$this->assertSame([], $this->deck->calls);
		$this->assertSame([], $batch['deckLinks']);
		$this->assertNull($batch['deckBoardId']);
		$this->assertArrayNotHasKey('deckWarning', $batch);

	}//end testCreateBatchWithoutABoardLinksNoCards()

	public function testCreateBatchNeedsTheRegisterAndSchemas(): void {
		unset($this->store['woo_batch_schema']);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister WOO register/schema unavailable or unconfigured');
		$this->service->createBatch('WOO-2026-006', []);

	}//end testCreateBatchNeedsTheRegisterAndSchemas()

	/**
	 * REQ-CVS-004: a second batch for a Woo request with an open batch is refused, naming that batch.
	 */
	public function testASecondBatchForAnOpenRequestIsRefusedNamingTheOpenBatch(): void {
		$first = $this->service->createBatch('WOO-2026-031', [['fileName' => 'a.pdf']]);
		$stored = count($this->objects->objects);

		try {
			$this->service->createBatch('WOO-2026-031', [['fileName' => 'b.pdf']]);
			$this->fail('A second open batch for the same request must be refused.');
		} catch (\DomainException $e) {
			$this->assertSame(
				'Woo request WOO-2026-031 already has an open batch (' . $first['id'] . '). Continue in that batch instead of adding another.',
				$e->getMessage()
			);
		}

		$this->assertCount($stored, $this->objects->objects, 'nothing is saved for the refused batch');
		$this->assertSame(
			['@self' => ['register' => '1', 'schema' => 'batch-sch'], 'caseReference' => 'WOO-2026-031'],
			end($this->objects->searches)
		);
	}//end testASecondBatchForAnOpenRequestIsRefusedNamingTheOpenBatch()

	/**
	 * A published batch, or an open batch of another request, does not block a new batch.
	 */
	public function testAPublishedOrOtherRequestsBatchDoesNotBlock(): void {
		$this->objects->objects[] = ['id' => 'old', 'caseReference' => 'WOO-2026-032', 'status' => 'published'];
		$this->objects->objects[] = ['id' => 'other', 'caseReference' => 'WOO-2026-033', 'status' => 'in_progress'];

		$this->assertNull($this->service->openBatchFor('WOO-2026-032'));
		$this->assertSame('other', $this->service->openBatchFor('WOO-2026-033')['id']);
		$batch = $this->service->createBatch('WOO-2026-032', [['fileName' => 'a.pdf']]);

		$this->assertSame('in_progress', $batch['status']);
		$this->assertSame('WOO-2026-032', $batch['caseReference']);
	}//end testAPublishedOrOtherRequestsBatchDoesNotBlock()

	public function testCreateBatchDeckUnavailableSurfacesWarning(): void {
		$this->deck->available = false;
		$batch = $this->service->createBatch('WOO-2026-002', [['fileName' => 'a.pdf']], 7);
		$this->assertSame('Deck integration required for the WOO queue', $batch['deckWarning']);
		$this->assertCount(0, $this->deck->links);

	}//end testCreateBatchDeckUnavailableSurfacesWarning()

	public function testUpdateAssessmentRequiresGroundsForNietOpenbaar(): void {
		$this->objects->objects[] = ['id' => 'a1', 'assessment' => 'te_beoordelen', 'weigeringsgronden' => []];

		$this->expectException(\RuntimeException::class);
		$this->service->updateAssessment('a1', 'niet_openbaar', []);

	}//end testUpdateAssessmentRequiresGroundsForNietOpenbaar()

	public function testUpdateAssessmentRejectsUnknownGround(): void {
		$this->objects->objects[] = ['id' => 'a1', 'assessment' => 'te_beoordelen'];

		$this->expectException(\RuntimeException::class);
		$this->service->updateAssessment('a1', 'niet_openbaar', ['9.9.9']);

	}//end testUpdateAssessmentRejectsUnknownGround()

	public function testUpdateAssessmentNietOpenbaarStoresGrounds(): void {
		$this->objects->objects[] = ['id' => 'a1', 'assessment' => 'te_beoordelen'];
		$result = $this->service->updateAssessment('a1', 'niet_openbaar', ['5.1.2.e', '5.2.1']);
		$this->assertSame('niet_openbaar', $result['assessment']);
		$this->assertSame(['5.1.2.e', '5.2.1'], $result['weigeringsgronden']);
		$this->assertSame('alice', $result['assessedBy']);

	}//end testUpdateAssessmentNietOpenbaarStoresGrounds()

	public function testChangingToOpenbaarClearsGrounds(): void {
		$this->objects->objects[] = ['id' => 'a1', 'assessment' => 'niet_openbaar', 'weigeringsgronden' => ['5.1.2.e']];
		$result = $this->service->updateAssessment('a1', 'openbaar', []);
		$this->assertSame('openbaar', $result['assessment']);
		$this->assertSame([], $result['weigeringsgronden']);

	}//end testChangingToOpenbaarClearsGrounds()

	/**
	 * An unknown assessment value is refused before anything is read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function testAnUnknownAssessmentIsRefused(): void {
		$this->expectException(exception: \RuntimeException::class);
		$this->expectExceptionMessage(message: 'Unknown assessment: misschien');
		$this->service->updateAssessment(assessmentId: 'a1', assessment: 'misschien', weigeringsgronden: []);

	}//end testAnUnknownAssessmentIsRefused()

	/**
	 * Assessing needs the register and the assessment schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function testUpdateAssessmentNeedsTheRegisterAndSchema(): void {
		unset($this->store['woo_assessment_schema']);

		$this->expectException(exception: \RuntimeException::class);
		$this->expectExceptionMessage(message: 'OpenRegister WOO register/schema unavailable');
		$this->service->updateAssessment(assessmentId: 'a1', assessment: 'openbaar', weigeringsgronden: []);

	}//end testUpdateAssessmentNeedsTheRegisterAndSchema()

	/**
	 * Repeated grounds are stored once, marked as settled codes, with who assessed it when.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	public function testGroundsAreStoredOnceAsSettledCodes(): void {
		$this->objects->objects[] = ['id' => 'a1', 'assessment' => 'te_beoordelen', 'unmappedGrounds' => ['x']];
		$result = $this->service->updateAssessment(assessmentId: 'a1', assessment: 'niet_openbaar', weigeringsgronden: ['5.1.2.e', '5.1.2.e', '5.2.1']);

		$this->assertSame(expected: ['5.1.2.e', '5.2.1'], actual: $result['weigeringsgronden']);
		$this->assertSame(expected: \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds::SETTLED_LIST_VERSION, actual: $result['groundsListVersion']);
		$this->assertSame(expected: [], actual: $result['unmappedGrounds']);
		$this->assertNotSame(expected: '', actual: (string)$result['assessedAt']);

	}//end testGroundsAreStoredOnceAsSettledCodes()

	/**
	 * Publishing needs the register and the batch schema, and names them when missing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing
	 */
	public function testPublishNeedsTheRegisterAndBatchSchema(): void {
		unset($this->store['woo_batch_schema']);

		$this->expectException(exception: \RuntimeException::class);
		$this->expectExceptionMessage(message: 'OpenRegister WOO register/schema unavailable');
		$this->service->publishBatch(batchId: 'batch-1');

	}//end testPublishNeedsTheRegisterAndBatchSchema()

	public function testGetBatchProducesDocumentSummary(): void {
		$this->seedBatchWithAssessments();
		$batch = $this->service->getBatch('batch-1');
		$summary = $batch['documentSummary'];
		$this->assertSame(4, $summary['total']);
		$this->assertSame(3, $summary['assessed']);
		$this->assertSame('3/4', $summary['progressLabel']);
		$this->assertSame(2, $summary['counts']['openbaar']);
		$this->assertSame(1, $summary['counts']['te_beoordelen']);

	}//end testGetBatchProducesDocumentSummary()

	/**
	 * A document still to be assessed keeps the batch out of review.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/specs/woo-transparency/spec.md#requirement-a-batch-goes-to-review-only-once-every-document-in-it-is-assessed-req-crg-001
	 */
	public function testCanMarkReadyForReviewFalseWhenUnassessed(): void {
		$this->seedBatchWithAssessments();
		$this->assertFalse($this->service->canMarkReadyForReview('batch-1'));
		$this->expectException(\RuntimeException::class);
		$this->service->markReadyForReview('batch-1');

	}//end testCanMarkReadyForReviewFalseWhenUnassessed()

	/**
	 * A batch without documents is refused and stays in progress.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/specs/woo-transparency/spec.md#requirement-a-batch-goes-to-review-only-once-every-document-in-it-is-assessed-req-crg-001
	 */
	public function testAnEmptyBatchIsRefusedForReview(): void {
		$this->objects->objects = [
			['id' => 'batch-1', 'status' => 'in_progress', 'caseReference' => 'WOO-2026-010', 'documents' => [], 'createdBy' => 'alice'],
		];

		$this->assertFalse($this->service->canMarkReadyForReview('batch-1'));

		try {
			$this->service->markReadyForReview('batch-1');
			$this->fail('An empty batch was marked ready for review.');
		} catch (\RuntimeException $e) {
			$this->assertSame('All documents must be assessed before review', $e->getMessage());
		}

		$this->assertSame('in_progress', $this->service->getBatch('batch-1')['status']);

	}//end testAnEmptyBatchIsRefusedForReview()

	/**
	 * Once every document is assessed the batch moves to review.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-capability-rows-close-gaps/specs/woo-transparency/spec.md#requirement-a-batch-goes-to-review-only-once-every-document-in-it-is-assessed-req-crg-001
	 */
	public function testMarkReadyForReviewWhenAllAssessed(): void {
		$this->seedBatchWithAssessments(false);
		$this->assertTrue($this->service->canMarkReadyForReview('batch-1'));
		$batch = $this->service->markReadyForReview('batch-1');
		$this->assertSame('ready_for_review', $batch['status']);

	}//end testMarkReadyForReviewWhenAllAssessed()

	/**
	 * REQ-WRV-002: going to review runs the declared `submit` transition.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function testMarkReadyForReviewRunsSubmit(): void {
		$this->seedBatchWithAssessments(false);

		$batch = $this->service->markReadyForReview('batch-1');

		$this->assertSame([['id' => 'batch-1', 'action' => 'submit', 'data' => []]], $this->engine->calls);
		$this->assertSame('ready_for_review', $batch['status']);

	}//end testMarkReadyForReviewRunsSubmit()

	/**
	 * REQ-WRV-002: a batch in review is not published, even with a completed
	 * chain, and nothing is written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function testAnUnapprovedBatchIsNotPublished(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->sequences->status = 'completed';
		$before = $this->objects->objects;

		try {
			$this->service->publishBatch('batch-1');
			$this->fail('A batch in review was published.');
		} catch (\RuntimeException $e) {
			$this->assertSame('Batch must be approved before publishing', $e->getMessage());
		}

		$this->assertSame($before, $this->objects->objects);
		$this->assertSame([], $this->createdPublications());

	}//end testAnUnapprovedBatchIsNotPublished()

	/**
	 * An approved batch ends published through the `publish` transition; without
	 * the engine nothing is published.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/tasks.md#task-1.2
	 */
	public function testPublishingRunsThePublishTransitionAndNeedsTheEngine(): void {
		$this->approvedBatch();

		$result = $this->service->publishBatch('batch-1');

		$this->assertSame('published', $result['status']);
		$this->assertSame('publish', end($this->engine->calls)['action']);
		$this->assertSame('published', $this->service->getBatch('batch-1')['status']);

		$this->setUp();
		$this->approvedBatch();
		$service = new WooService(
			new RegisterBindings($this->config, $this->containerWithout('OCA\OpenRegister\Service\Lifecycle\TransitionEngine')),
			$this->userSession,
			$this->logger,
			$this->l10n,
			$this->writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($this->writer, $this->container, $this->l10n, $this->logger)
		);
		try {
			$service->publishBatch('batch-1');
			$this->fail('Published without the lifecycle engine.');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('lifecycle engine unavailable', $e->getMessage());
		}

		$this->assertSame([], $this->createdPublications());

	}//end testPublishingRunsThePublishTransitionAndNeedsTheEngine()

	/**
	 * A publish that fails past the gates raises a pipeline incident naming the batch
	 * and the reason; a batch the approval gate refuses raises nothing (REQ-WNO-004).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-national-output-assurance/specs/woo-compliance/spec.md#requirement-a-pipeline-failure-reaches-a-named-group-req-wno-004
	 */
	public function testAFailedPublishRaisesAPipelineIncident(): void {
		$raised = [];
		$incidents = $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents::class);
		$incidents->method('raise')->willReturnCallback(
			static function (string $kind, string $subject, string $message) use (&$raised): void {
				$raised[] = [$kind, $subject, $message];
			}
		);
		$service = fn (ContainerInterface $container): WooService => new WooService(
			new RegisterBindings($this->config, $container),
			$this->userSession,
			$this->logger,
			$this->l10n,
			$this->writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($this->writer, $this->container, $this->l10n, $this->logger),
			incidents: $incidents
		);

		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->sequences->status = 'completed';
		try {
			$service($this->container)->publishBatch('batch-1');
			$this->fail('A batch in review was published.');
		} catch (\RuntimeException $e) {
			$this->assertSame('Batch must be approved before publishing', $e->getMessage());
		}

		$this->assertSame([], $raised);

		$this->setUp();
		$this->approvedBatch();
		$this->objects->refuse = static fn (array $object, mixed $schema): ?\Throwable => ($schema === 'publication')
			? new \OCA\OpenRegister\Exception\HookStoppedException('refused', ['message' => 'refused', 'fields' => ['publisher' => 'missing']])
			: null;
		try {
			$service($this->container)->publishBatch('batch-1');
			$this->fail('Expected the publish to be refused');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('publisher', $e->getMessage());
			$this->assertCount(1, $raised);
			$this->assertSame(['batch-publish', 'batch-1'], array_slice($raised[0], 0, 2));
			$this->assertSame('Publishing Woo batch batch-1 failed: ' . $e->getMessage(), $raised[0][2]);
		}

	}//end testAFailedPublishRaisesAPipelineIncident()

	/**
	 * The test container, minus one service.
	 *
	 * @param string $missing The service id that cannot be resolved.
	 *
	 * @return ContainerInterface
	 */
	private function containerWithout(string $missing): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($missing) {
				if ($id === $missing) {
					throw new \RuntimeException('unknown service ' . $id);
				}

				return $this->container->get($id);
			}
		);

		return $container;
	}//end containerWithout()

	public function testInventarislijstRowsAndCsv(): void {
		$this->seedBatchWithAssessments(false);
		$rows = $this->service->getInventarislijst()->buildInventarislijst('batch-1');
		$this->assertCount(4, $rows);
		$this->assertSame('1', $rows[0]['volgnummer']);

		$csv = $this->service->getInventarislijst()->renderInventarislijstCsv($rows);
		$this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
		$this->assertStringContainsString('Volgnummer', $csv);
		$this->assertStringContainsString('Weigeringsgronden', $csv);

		$html = $this->service->getInventarislijst()->renderInventarislijstHtml('batch-1', $rows);
		$this->assertStringContainsString('Inventarislijst', $html);
		$this->assertStringContainsString('4 documenten', $html);

	}//end testInventarislijstRowsAndCsv()

	/**
	 * The PDF export is a real PDF that declares PDF/A conformance.
	 *
	 * @return void
	 */
	public function testInventarislijstPdfIsAPdfA(): void {
		$this->seedBatchWithAssessments(leaveUnassessed: false);
		$rows = $this->service->getInventarislijst()->buildInventarislijst('batch-1');

		$pdf = $this->service->getInventarislijst()->renderInventarislijstPdf('batch-1', $rows);

		$this->assertStringStartsWith(prefix: '%PDF-', string: $pdf);
		$this->assertStringContainsString(needle: 'pdfaid:part', haystack: $pdf);

	}//end testInventarislijstPdfIsAPdfA()

	/**
	 * A changed assessment regenerates the list as the next version on its batch; the earlier version was saved before.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 *
	 * @return void
	 */
	public function testAChangedAssessmentStoresTheInventarislijstAsTheNextVersion(): void {
		$this->seedBatchWithAssessments(leaveUnassessed: false);
		$batchSaves = [];
		$this->objects->refuse = static function (array $object, mixed $schema) use (&$batchSaves): ?\Throwable {
			if ($schema === 'batch-sch') {
				$batchSaves[] = json_decode((string)$object['inventoryList'], true);
			}

			return null;
		};
		$list = $this->service->getInventarislijst();

		$first = $list->storeInventarislijst(batchId: 'batch-1');
		$this->assertSame(1, $first['version']);
		$this->assertSame('Openbaar', $first['rows'][1]['beoordeling']);

		$this->assertSame(1, $list->storeInventarislijst(batchId: 'batch-1')['version']);
		$this->assertCount(1, $batchSaves, 'Regenerating unchanged rows must not write a new version');

		$this->service->updateAssessment('a2', 'niet_openbaar', ['5.1.2.e'], 'batch-1');
		$second = $list->storeInventarislijst(batchId: 'batch-1');

		$this->assertSame(2, $second['version']);
		$this->assertSame('b.pdf', $second['rows'][1]['document']);
		$this->assertSame('Niet openbaar', $second['rows'][1]['beoordeling']);
		$this->assertSame('5.1.2.e', $second['rows'][1]['weigeringsgronden']);
		$this->assertSame([1, 2], array_column($batchSaves, 'version'));
		$this->assertSame('Openbaar', $batchSaves[0]['rows'][1]['beoordeling']);

	}//end testAChangedAssessmentStoresTheInventarislijstAsTheNextVersion()

	/**
	 * The bestuursorgaan in the list's header is the instance's theming name; without theming defaults it is left out.
	 *
	 * @spec openspec/specs/woo-transparency/spec.md#requirement-inventarislijst-generation
	 *
	 * @return void
	 */
	public function testTheListHeaderNamesTheInstancesThemingName(): void {
		$this->seedBatchWithAssessments(leaveUnassessed: false);
		$defaults = $this->createMock(\OCP\Defaults::class);
		$defaults->method('getName')->willReturn('Gemeente Zuiddrecht');

		$this->overrides = [\OCP\Defaults::class => $defaults];
		$named = $this->service->getInventarislijst()->renderInventarislijstHtml('batch-1', []);
		$this->assertStringContainsString('<p class="bestuursorgaan">Bestuursorgaan: Gemeente Zuiddrecht</p>', $named);
		$this->assertStringContainsString('WOO-verzoek: WOO-2026-009', $named);

		$this->overrides = [\OCP\Defaults::class => new \stdClass()];
		$this->assertStringNotContainsString('Bestuursorgaan:', $this->service->getInventarislijst()->renderInventarislijstHtml('batch-1', []));

		$this->overrides = [];
		$this->assertStringNotContainsString('Bestuursorgaan:', $this->service->getInventarislijst()->renderInventarislijstHtml('batch-1', []));

	}//end testTheListHeaderNamesTheInstancesThemingName()

	public function testPublishRequiresReadyForReview(): void {
		$this->seedBatchWithAssessments(false);
		// Still in_progress → publish must reject.
		$this->expectException(\RuntimeException::class);
		$this->service->publishBatch('batch-1');

	}//end testPublishRequiresReadyForReview()

	public function testPublishRefusesWhenNoApprovalChainConfigured(): void {
		unset($this->store['woo_publish_approval_chain']);
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('no approval chain is configured');
		$this->service->publishBatch('batch-1');

	}//end testPublishRefusesWhenNoApprovalChainConfigured()

	public function testPublishRefusesWhenChainHasNoRecordedApproval(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');

		// No sequence recorded for the anchor at all.
		$this->sequences->status = null;

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('has not recorded a completed approval');
		$this->service->publishBatch('batch-1');

	}//end testPublishRefusesWhenChainHasNoRecordedApproval()

	public function testPublishRefusesWhileChainIsStillRunning(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'running';

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('chain "chain-1" has not recorded a completed approval');
		$this->service->publishBatch('batch-1');

	}//end testPublishRefusesWhileChainIsStillRunning()

	public function testPublishRefusesWhenChainRejected(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'rejected';

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('has not recorded a completed approval');
		$this->service->publishBatch('batch-1');

	}//end testPublishRefusesWhenChainRejected()

	public function testPublishFailsClosedWhenApprovalStoreErrors(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->throwOnLookup = new \RuntimeException('database gone');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('cannot be verified');
		$this->service->publishBatch('batch-1');

	}//end testPublishFailsClosedWhenApprovalStoreErrors()

	public function testPublishEvaluatesTheChainAnchoredOnTheBatch(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'completed';

		$this->service->publishBatch('batch-1');

		$this->assertSame(
			[['anchor' => 'batch-1', 'template' => 'chain-1']],
			$this->sequences->lookups
		);

	}//end testPublishEvaluatesTheChainAnchoredOnTheBatch()

	/**
	 * A completed chain read from an entity whose getStatus() exists only through
	 * __call (as OpenRegister's TaskSequence) releases the publish.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md
	 */
	public function testACompletedChainOnAMagicGetterEntityReleasesThePublish(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'completed';

		$this->service->publishBatch('batch-1');

		$this->assertCount(1, $this->sequences->lookups);

	}//end testACompletedChainOnAMagicGetterEntityReleasesThePublish()

	public function testPublishExcludesNietOpenbaar(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'completed';
		$result = $this->service->publishBatch('batch-1');
		$this->assertSame('published', $result['status']);
		// 2 openbaar + 1 deels_openbaar published; 1 niet_openbaar excluded.
		$this->assertSame(3, $result['wooPublication']['publishedCount']);
		// The batch record itself carries the count and the publication time.
		$this->assertSame(3, $result['publishedCount']);
		$this->assertNotEmpty($result['publishedAt']);
		$this->assertSame(4, $result['wooPublication']['documentCount']);
		$this->assertCount(3, $result['wooPublication']['listings']);
		$this->assertSame('woo_reading_room', $result['wooPublication']['catalogType']);
		$this->assertNotEmpty($result['wooPublication']['readingRoomUrl']);

	}//end testPublishExcludesNietOpenbaar()

	/**
	 * REQ-WPC-004: a batch published from a Woo request is filed under
	 * infocat014 (Woo-verzoeken en -besluiten), read back from the store.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 */
	public function testPublishFilesTheBatchUnderTheWooRequestCategory(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'completed';
		$this->service->publishBatch('batch-1');

		$stored = $this->service->getBatch('batch-1');
		$this->assertSame('infocat014', $stored['wooPublication']['wooCategory']);

	}//end testPublishFilesTheBatchUnderTheWooRequestCategory()

	/**
	 * A Nextcloud file double with a name and content.
	 *
	 * @param string $name The file name.
	 * @param int $id The file id.
	 *
	 * @return \OCP\Files\File
	 */
	private function document(string $name, int $id = 0): \OCP\Files\File {
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn($id);
		$file->method('hash')->willReturnCallback(static fn (string $type): string => hash($type, 'inhoud van ' . $name));
		$file->method('fopen')->willReturnCallback(static function () use ($name) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, 'inhoud van ' . $name);
			rewind($stream);
			return $stream;
		});
		return $file;
	}//end document()

	/**
	 * Get a batch ready and approved for publishing.
	 *
	 * @return void
	 */
	private function approvedBatch(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		$this->sequences->status = 'completed';
	}//end approvedBatch()

	/**
	 * The publications the batch publish created.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function createdPublications(): array {
		return array_values(array_filter($this->objects->objects, static fn (array $o): bool => (($o['publicationKind'] ?? '') === 'actief')));
	}//end createdPublications()

	/**
	 * REQ-WBP-001: a published batch is a public publication with its documents attached.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/specs/woo-transparency/spec.md#a-published-batch-is-found
	 */
	public function testPublishingCreatesAnActivePublicationWithTheDisclosableDocumentsAttached(): void {
		$this->approvedBatch();
		$result = $this->service->publishBatch('batch-1');

		$publications = $this->createdPublications();
		$this->assertCount(1, $publications);
		$publication = $publications[0];
		$this->assertSame('infocat014', $publication['wooCategory']);
		$this->assertSame('WOO-2026-009', $publication['caseReference']);
		$this->assertSame('Woo-publicatie WOO-2026-009', $publication['title']);
		// Created in draft (OpenRegister refuses any other initial state); the batch review is
		// recorded through the lifecycle and the publish transition writes the date (REQ-PLC-003).
		$this->assertArrayNotHasKey('status', $publication);
		$this->assertArrayNotHasKey('publicationDate', $publication);
		$this->assertContains(['register' => 'publication', 'schema' => 'publication'], $this->objects->saveTargets);

		$this->assertSame(['a.pdf', 'b.pdf', 'c-gelakt.pdf'], array_column($this->files->added, 'name'));
		$this->assertSame('inhoud van c-gelakt.pdf', $this->files->added[2]['content']);
		$this->assertSame([101, 102, 103], $this->files->published);

		$this->assertSame($publication['id'], $result['wooPublication']['publication']);
		$this->assertSame('https://example.org/p/' . $publication['id'], $result['wooPublication']['publicationUrl']);
		$this->assertSame('published', $result['status']);

		// The payload passes the real, merged publication schema.
		$root = dirname(__DIR__, 3);
		$base = json_decode((string)file_get_contents($root . '/lib/Settings/publication_register.json'), true)['components']['schemas']['publication'];
		$fields = json_decode((string)file_get_contents($root . '/lib/Settings/register.d/woo-dossier-publication.json'), true)['components']['schemas']['publication']['properties'];
		$schema = ['type' => 'object', 'properties' => array_merge($base['properties'], $fields), 'required' => $base['required']];
		$payload = $publication;
		unset($payload['id']);
		$this->assertTrue((new \Opis\JsonSchema\Validator())->validate(json_decode((string)json_encode($payload)), (string)json_encode($schema))->isValid());
	}//end testPublishingCreatesAnActivePublicationWithTheDisclosableDocumentsAttached()

	/**
	 * REQ-DWP-003: a batch whose publication OpenRegister refuses for missing DiWoo
	 * metadata is not marked published, and the refusal names the fields.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-a-woo-publication-without-the-metadata-the-woo-index-requires-does-not-go-public-req-dwp-003
	 */
	public function testABatchWithAnIncompleteWooPublicationIsNotMarkedPublished(): void {
		$this->approvedBatch();
		$this->objects->refuse = static fn (array $object, mixed $schema): ?\Throwable => ($schema === 'publication')
			? new \OCA\OpenRegister\Exception\HookStoppedException('refused', ['message' => 'refused', 'fields' => ['wooCategory' => 'missing', 'publisher' => 'missing']])
			: null;

		try {
			$this->service->publishBatch('batch-1');
			$this->fail('Expected the publish to be refused');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('wooCategory, publisher', $e->getMessage());
			$this->assertInstanceOf(\OCA\OpenRegister\Exception\HookStoppedException::class, $e->getPrevious());
		}

		$batch = array_values(array_filter($this->objects->objects, static fn (array $o): bool => ($o['id'] ?? '') === 'batch-1'))[0];
		// Still approved, not published: the publish transition did not run.
		$this->assertSame('approved', $batch['status']);
		$this->assertArrayNotHasKey('publishedAt', $batch);
		$this->assertSame([], $this->createdPublications());
		$this->assertSame([], $this->files->added);
	}//end testABatchWithAnIncompleteWooPublicationIsNotMarkedPublished()

	/**
	 * REQ-PFF-002: publishing records, per attached copy, what was written into it.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 */
	public function testThePublishRecordsWhatWasWrittenIntoEachPublishedCopy(): void {
		$this->approvedBatch();
		$files = new class extends WooFakeFileService {
			public ?\Closure $asFile = null;

			public function addFile(mixed $objectEntity, string $fileName, mixed $content, bool $share = false, array $tags = [], mixed $_schema = null, mixed $_register = null, mixed $registerId = null): object {
				$added = parent::addFile($objectEntity, $fileName, $content, $share, $tags, $_schema, $_register, $registerId);
				return ($this->asFile)($added->getId(), $fileName, $this->added[(count($this->added) - 1)]['content']);
			}
		};
		$files->asFile = function (int $id, string $name, string $content): \OCP\Files\File {
			$copy = $this->createMock(\OCP\Files\File::class);
			$copy->method('getId')->willReturn($id);
			$copy->method('getName')->willReturn($name);
			$copy->method('getContent')->willReturn($content);
			$copy->expects($this->never())->method('putContent');
			return $copy;
		};
		$this->files = $files;
		$titles = new \OCA\OpenCatalogi\Service\Publication\EmbeddedTitleWriter(
			new \OCA\OpenCatalogi\Service\Publication\PdfTitleUpdate(),
			new \OCA\OpenCatalogi\Service\Publication\OfficeTitleUpdate(),
			$this->logger
		);
		$writer = \OCA\OpenCatalogi\Tests\Unit\Service\Disclosure\Support\BatchWriters::make(
			$this->rootFolder,
			$this->container,
			$this->createMock(\OCA\OpenCatalogi\Service\Portal\PublicationLinker::class),
			$this->l10n,
			null,
			$titles
		);
		$service = new WooService(
			new RegisterBindings($this->config, $this->container),
			$this->userSession,
			$this->logger,
			$this->l10n,
			$writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($writer, $this->container, $this->l10n, $this->logger)
		);

		$result = $service->publishBatch('batch-1');

		$expected = [];
		foreach (['a.pdf', 'b.pdf', 'c-gelakt.pdf'] as $name) {
			$hash = hash('sha256', 'inhoud van ' . $name);
			$expected[$name] = ['status' => 'skipped', 'hashBefore' => $hash, 'hashAfter' => $hash, 'reason' => 'unsupported-type'];
		}

		$this->assertSame($expected, $result['wooPublication']['embeddedTitles']);
		$this->assertSame($expected, $service->getBatch('batch-1')['wooPublication']['embeddedTitles']);
	}//end testThePublishRecordsWhatWasWrittenIntoEachPublishedCopy()

	/**
	 * REQ-WBP-001: the batch's own category and title win.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 */
	public function testTheBatchsCategoryAndTitleAreUsed(): void {
		$this->approvedBatch();
		foreach ($this->objects->objects as $i => $object) {
			if ($object['id'] === 'batch-1') {
				$this->objects->objects[$i]['wooCategory'] = 'infocat010';
				$this->objects->objects[$i]['title'] = 'Adviezen windpark';
			}
		}

		$result = $this->service->publishBatch('batch-1');
		$this->assertSame('infocat010', $this->createdPublications()[0]['wooCategory']);
		$this->assertSame('Adviezen windpark', $this->createdPublications()[0]['title']);
		$this->assertSame('infocat010', $result['wooPublication']['wooCategory']);
	}//end testTheBatchsCategoryAndTitleAreUsed()

	/**
	 * REQ-WBP-002: a missing document stops the publish before anything is written.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/specs/woo-transparency/spec.md#a-document-is-missing
	 */
	public function testAMissingDocumentStopsThePublishAndCreatesNothing(): void {
		$this->approvedBatch();
		unset($this->documents['/alice/files/doc-b']);

		try {
			$this->service->publishBatch('batch-1');
			$this->fail('Expected the publish to be refused');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('b.pdf', $e->getMessage());
		}

		$this->assertSame([], $this->createdPublications());
		$this->assertSame([], $this->files->added);
		$this->assertSame('approved', $this->service->getBatch('batch-1')['status']);
	}//end testAMissingDocumentStopsThePublishAndCreatesNothing()

	/**
	 * REQ-WBP-002: publishing again after a partial failure reuses the publication.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	public function testPublishingAgainAfterAFailedAttachmentContinuesTheSamePublication(): void {
		$this->approvedBatch();
		$this->files->failOn = 'b.pdf';
		try {
			$this->service->publishBatch('batch-1');
			$this->fail('Expected the publish to stop');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('b.pdf', $e->getMessage());
		}

		$this->assertSame('approved', $this->service->getBatch('batch-1')['status']);
		$this->files->failOn = null;
		$this->service->publishBatch('batch-1');

		$this->assertCount(1, $this->createdPublications());
		$this->assertSame(['a.pdf', 'b.pdf', 'c-gelakt.pdf'], array_column($this->files->added, 'name'));
	}//end testPublishingAgainAfterAFailedAttachmentContinuesTheSamePublication()

	/**
	 * REQ-WBP-002: a reference is a file id, an absolute path or a path in the
	 * creator's files; a folder or nothing is not a document.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	public function testDocumentReferencesResolveByIdPathAndUserPathButNeverToAFolder(): void {
		$this->documents['id:42'] = $this->document('by-id.pdf');
		$this->documents['/alice/files/map'] = $this->createMock(\OCP\Files\Folder::class);
		$root = $this->createMock(\OCP\Files\IRootFolder::class);
		$root->method('getFirstNodeById')->willReturnCallback(fn (int $id) => ($this->documents['id:' . $id] ?? null));
		$root->method('get')->willReturnCallback(fn (string $path) => ($this->documents[$path] ?? throw new \OCP\Files\NotFoundException($path)));
		$userFolder = $this->createMock(\OCP\Files\Folder::class);
		$userFolder->method('get')->willReturnCallback(fn (string $path) => ($this->documents['/alice/files/' . $path] ?? throw new \OCP\Files\NotFoundException($path)));
		$root->method('getUserFolder')->willReturn($userFolder);
		$writer = \OCA\OpenCatalogi\Tests\Unit\Service\Disclosure\Support\BatchWriters::make(
			rootFolder: $root,
			container: $this->container,
			linker: $this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Portal\PublicationLinker::class),
			l10n: $this->l10n
		);

		$this->assertSame('by-id.pdf', $writer->resolve('42', 'alice')?->getName());
		$this->assertSame('a.pdf', $writer->resolve('/alice/files/doc-a', '')?->getName());
		$this->assertSame('b.pdf', $writer->resolve('doc-b', 'alice')?->getName());
		$this->assertNull($writer->resolve('/alice/files/map', 'alice'));
		$this->assertNull($writer->resolve('doc-b', ''));
		$this->assertNull($writer->resolve('7', 'alice'));
		$this->assertNull($writer->resolve('', 'alice'));
	}//end testDocumentReferencesResolveByIdPathAndUserPathButNeverToAFolder()

	/**
	 * REQ-WBP-002: without an approval nothing is created.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	public function testNoApprovalNoPublication(): void {
		$this->seedBatchWithAssessments(false);
		$this->service->markReadyForReview('batch-1');
		$this->engine->transition('batch-1', 'approve');
		try {
			$this->service->publishBatch('batch-1');
		} catch (\RuntimeException) {
			$this->addToAssertionCount(1);
		}

		$this->assertSame([], $this->createdPublications());
	}//end testNoApprovalNoPublication()

	/**
	 * Names of the files the publish attached.
	 *
	 * @return array<int, string>
	 */
	private function attachedNames(): array {
		return array_column($this->files->added, 'name');
	}//end attachedNames()

	/**
	 * REQ-WRP-001, the fail-closed half: when the redaction call breaks, the
	 * original of a partly public document never reaches the publication.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function testABrokenRedactionNeverPublishesTheOriginal(): void {
		$this->approvedBatch();
		$this->files->redacted = null;

		$assessed = $this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'batch-1');
		$this->assertSame(1, $this->files->redactions);
		$this->assertSame('failed', $assessed['redactionStatus']);
		$this->assertSame('', $assessed['anonymizedDocument']);
		$this->assertNotSame('', $assessed['redactionMessage']);

		// No fail() inside the try: PHPUnit's own failure is a RuntimeException too.
		$refusal = null;
		try {
			$this->service->publishBatch('batch-1');
		} catch (\RuntimeException $e) {
			$refusal = $e->getMessage();
		}

		$this->assertNotNull($refusal, 'A partly public document without a redacted version must block the publish');
		$this->assertStringContainsString('no verified redacted version', (string)$refusal);
		$this->assertStringContainsString('c.pdf', (string)$refusal);

		$this->assertNotContains('c.pdf', $this->attachedNames());
		$this->assertSame([], $this->files->added);
		$this->assertSame([], $this->createdPublications());
		$this->assertSame('approved', $this->service->getBatch('batch-1')['status']);
	}//end testABrokenRedactionNeverPublishesTheOriginal()

	/**
	 * REQ-WRP-001: a working redaction publishes the redacted file in place of the original.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function testAVerifiedRedactionIsWhatGetsPublished(): void {
		$this->approvedBatch();
		$redacted = $this->documents['/alice/files/doc-c-anon'];
		$this->documents['id:4'] = $redacted;
		$this->files->redacted = $redacted;

		$assessed = $this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'batch-1');
		$this->assertSame('verified', $assessed['redactionStatus']);
		$this->assertSame('4', $assessed['anonymizedDocument']);

		// A person checks the new redaction before it can go out (REQ-WDA-004).
		$this->service->verifyRedaction('batch-1', 'a3');
		$this->service->publishBatch('batch-1');
		$this->assertSame(['a.pdf', 'b.pdf', 'c-gelakt.pdf'], $this->attachedNames());
	}//end testAVerifiedRedactionIsWhatGetsPublished()

	/**
	 * Task 2.2b: the publish hands each redacted document's values and output
	 * mode to the attach, by the redacted document's reference, so the title
	 * writer can have OpenRegister verify the copy again.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.2b
	 *
	 * @return void
	 */
	public function testThePublishHandsEachRedactedDocumentsValuesToTheAttach(): void {
		$this->approvedBatch();
		$writer = new class (...\OCA\OpenCatalogi\Tests\Unit\Service\Disclosure\Support\BatchWriters::parts(
			$this->rootFolder,
			$this->container,
			$this->createMock(originalClassName: \OCA\OpenCatalogi\Service\Portal\PublicationLinker::class),
			$this->l10n
		)) extends \OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter {

			/**
			 * The redacted values each listing carried into publishDocuments(), by its document.
			 *
			 * @var array<string, mixed>
			 */
			public array $handed = [];

			/**
			 * Records the redacted values, then publishes as usual.
			 *
			 * @param array    $batch        The batch.
			 * @param array    $listings     The listings.
			 * @param string   $now          The moment.
			 * @param callable $keepProgress Stores progress.
			 *
			 * @return array
			 */
			public function publishDocuments(array $batch, array $listings, string $now, callable $keepProgress): array {
				foreach ($listings as $listing) {
					if (isset($listing['redaction']) === true) {
						$this->handed[$listing['document']] = [$listing['redaction']->values(), $listing['redaction']->outputMode()];
					}
				}

				return parent::publishDocuments(batch: $batch, listings: $listings, now: $now, keepProgress: $keepProgress);
			}//end publishDocuments()
		};
		$service = new WooService(
			new RegisterBindings($this->config, $this->container),
			$this->userSession,
			$this->logger,
			$this->l10n,
			$writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($writer, $this->container, $this->l10n, $this->logger)
		);

		$service->publishBatch('batch-1');

		$this->assertSame(expected: ['doc-c-anon' => [['Jan Jansen'], 'pdf']], actual: $writer->handed);
	}//end testThePublishHandsEachRedactedDocumentsValuesToTheAttach()

	/**
	 * REQ-WRP-001: a redacted file whose bytes changed since it was verified blocks the publish.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function testARedactedFileChangedSinceVerificationBlocksThePublish(): void {
		$this->approvedBatch();
		foreach ($this->objects->objects as $i => $object) {
			if ($object['id'] === 'a3') {
				$this->objects->objects[$i]['anonymizedDocumentHash'] = hash('sha256', 'iets anders');
			}
		}

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('no verified redacted version: c.pdf');
		try {
			$this->service->publishBatch('batch-1');
		} finally {
			$this->assertSame([], $this->files->added);
		}
	}//end testARedactedFileChangedSinceVerificationBlocksThePublish()

	/**
	 * REQ-WRP-001: a "redacted version" that is the original itself blocks the publish.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function testARedactedVersionThatIsTheOriginalBlocksThePublish(): void {
		$this->approvedBatch();
		$this->documents['id:3'] = $this->documents['/alice/files/doc-c'];
		foreach ($this->objects->objects as $i => $object) {
			if ($object['id'] === 'a3') {
				// Same file reached two ways: by id and by path.
				$this->objects->objects[$i]['anonymizedDocument'] = '3';
				$this->objects->objects[$i]['anonymizedDocumentHash'] = hash('sha256', 'inhoud van c.pdf');
			}
		}

		$refusal = null;
		try {
			$this->service->publishBatch('batch-1');
		} catch (\RuntimeException $e) {
			$refusal = $e->getMessage();
		}

		$this->assertNotNull($refusal, 'The original must not pass as its own redacted version');
		$this->assertStringContainsString('no verified redacted version: c.pdf', (string)$refusal);

		$this->assertSame([], $this->files->added);
	}//end testARedactedVersionThatIsTheOriginalBlocksThePublish()

	/**
	 * REQ-WRP-002: the batch tells the officer which partly public documents cannot be published, and why.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 */
	public function testTheBatchNamesEveryUnredactedDocumentWithItsReason(): void {
		$this->seedBatchWithAssessments(false);
		$this->assertSame([], $this->service->getBatch('batch-1')['documentSummary']['unredacted']);

		$this->files->redacted = null;
		$this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'batch-1');
		$this->objects->objects[] = ['id' => 'a5', 'assessment' => 'deels_openbaar', 'fileName' => 'e.pdf'];
		foreach ($this->objects->objects as $i => $object) {
			if ($object['id'] === 'batch-1') {
				$this->objects->objects[$i]['documents'][] = 'a5';
			}
		}

		$unredacted = $this->service->getBatch('batch-1')['documentSummary']['unredacted'];
		$this->assertSame(['c.pdf', 'e.pdf'], array_column($unredacted, 'fileName'));
		$this->assertStringContainsString('Redaction failed in OpenRegister', $unredacted[0]['reason']);
		$this->assertSame('No verified redacted version exists yet.', $unredacted[1]['reason']);
	}//end testTheBatchNamesEveryUnredactedDocumentWithItsReason()

	/**
	 * REQ-WRP-001: assessing away from partly public drops the redaction and runs none.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function testAssessingAwayFromPartlyPublicDropsTheRedaction(): void {
		$this->seedBatchWithAssessments(false);
		$result = $this->service->updateAssessment('a3', 'openbaar', []);

		$this->assertSame(0, $this->files->redactions);
		$this->assertSame('', $result['anonymizedDocument']);
		$this->assertSame('', $result['redactionStatus']);
	}//end testAssessingAwayFromPartlyPublicDropsTheRedaction()

	/**
	 * REQ-WDA-004: a new assessment that changes the redaction clears the
	 * person's verification, and the batch cannot go out until it is given again.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function testVerifyRedactionIsClearedByANewAssessment(): void {
		$this->approvedBatch();
		$this->documents['id:4'] = $this->documents['/alice/files/doc-c-anon'];
		$this->files->redacted = $this->documents['/alice/files/doc-c-anon'];

		$assessed = $this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'batch-1');
		$this->assertSame('verified', $assessed['redactionStatus']);
		$this->assertSame('', $assessed['redactionVerifiedBy']);
		$this->assertNull($assessed['redactionVerifiedAt']);

		$refusal = null;
		try {
			$this->service->publishBatch('batch-1');
		} catch (\RuntimeException $e) {
			$refusal = $e->getMessage();
		}

		$this->assertSame('Publishing is blocked, redaction not checked by a person: c.pdf', $refusal);
		$this->assertSame([], $this->files->added);
		$this->assertSame(
			[['fileName' => 'c.pdf', 'reason' => 'Redaction not checked by a person.']],
			$this->service->getBatch('batch-1')['documentSummary']['unredacted']
		);

		$verified = $this->service->verifyRedaction('batch-1', 'a3');
		$this->assertSame('alice', $verified['redactionVerifiedBy']);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', (string)$verified['redactionVerifiedAt']);
		$this->assertSame([], $this->service->getBatch('batch-1')['documentSummary']['unredacted']);
	}//end testVerifyRedactionIsClearedByANewAssessment()

	/**
	 * REQ-WDA-004: an assessment save that leaves the redaction as it was keeps the verification.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function testAnUnchangedRedactionKeepsItsVerification(): void {
		$this->seedBatchWithAssessments(false);
		$this->files->redacted = null;

		// A failing redaction changes the status, so the verification goes.
		$this->assertSame('', $this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'batch-1')['redactionVerifiedBy']);

		$this->seedBatchWithAssessments(false);
		$saved = $this->service->updateAssessment('a1', 'openbaar', [], 'batch-1');
		$this->assertArrayNotHasKey('redactionVerifiedBy', $saved);
	}//end testAnUnchangedRedactionKeepsItsVerification()

	/**
	 * REQ-WDA-004: a failed redaction, or a document of another batch, cannot be marked verified.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function testVerifyRedactionRefusesAFailedRedactionAndAForeignDocument(): void {
		$this->seedBatchWithAssessments(false);
		$this->files->redacted = null;
		$this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'batch-1');
		$saves = count($this->objects->saveTargets);

		$refusal = null;
		try {
			$this->service->verifyRedaction('batch-1', 'a3');
		} catch (\OCA\OpenCatalogi\Service\Disclosure\RedactionNotVerifiableException $e) {
			$refusal = $e->getMessage();
		}

		$this->assertSame('The redaction status is failed, not verified.', $refusal);
		$this->assertSame($saves, count($this->objects->saveTargets));

		$this->objects->objects[] = ['id' => 'batch-2', 'documents' => []];
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Assessment not found: a3');
		$this->service->verifyRedaction('batch-2', 'a3');
	}//end testVerifyRedactionRefusesAFailedRedactionAndAForeignDocument()

	/**
	 * A document named alone is verified through the batch that lists it; a document no batch lists is refused.
	 *
	 * @spec openspec/changes/declarative-pages-own-gap/specs/woo-transparency/spec.md
	 */
	public function testVerifyRedactionOfADocumentFindsItsBatch(): void {
		$this->seedBatchWithAssessments(false);
		$this->objects->objects[] = ['id' => 'batch-2', 'documents' => ['other']];

		$verified = $this->service->verifyRedactionOfDocument('a3');
		$this->assertSame('alice', $verified['redactionVerifiedBy']);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Assessment not found: ghost');
		$this->service->verifyRedactionOfDocument('ghost');
	}//end testVerifyRedactionOfADocumentFindsItsBatch()

	/**
	 * REQ-WRP-001: without a batch the acting officer owns relative references.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 */
	public function testWithoutABatchTheOfficersFilesAreSearched(): void {
		$this->seedBatchWithAssessments(false);
		$this->files->redacted = $this->documents['/alice/files/doc-c-anon'];

		$this->assertSame('verified', $this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'])['redactionStatus']);
		$this->assertSame('verified', $this->service->updateAssessment('a3', 'deels_openbaar', ['5.2.1'], 'no-such-batch')['redactionStatus']);
	}//end testWithoutABatchTheOfficersFilesAreSearched()

	/**
	 * A WooService over the same fakes, with its own session and refusal grounds.
	 *
	 * @param IUserSession|null                                        $session The session.
	 * @param \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds|null $grounds The refusal grounds.
	 *
	 * @return WooService
	 */
	private function serviceWith(?IUserSession $session = null, ?\OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds $grounds = null): WooService {
		return new WooService(
			new RegisterBindings($this->config, $this->container),
			($session ?? $this->userSession),
			$this->logger,
			$this->l10n,
			$this->writer,
			new \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor($this->writer, $this->container, $this->l10n, $this->logger),
			null,
			$grounds
		);
	}//end serviceWith()

	public function testUnavailableOpenRegisterServicesResolveToNullAndAreLogged(): void {
		$this->overrides = [
			'OCA\OpenRegister\Service\ObjectService' => new \RuntimeException('no objects'),
			'OCA\OpenRegister\Service\DeckCardService' => new \RuntimeException('no deck'),
			'OCA\OpenRegister\Db\TaskSequenceMapper' => new \RuntimeException('no sequences'),
		];
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);

		$this->assertNull($this->service->getObjectService());
		$this->assertNull($this->service->getDeckCardService());
		$this->assertNull($this->service->getTaskSequenceMapper());
		$this->assertSame(
			[
				'[WooService] OpenRegister ObjectService unavailable: no objects',
				'[WooService] OpenRegister DeckCardService unavailable: no deck',
				'[WooService] OpenRegister TaskSequenceMapper unavailable: no sequences',
			],
			$warnings
		);

	}//end testUnavailableOpenRegisterServicesResolveToNullAndAreLogged()

	public function testWithoutTheObjectServiceTheBatchReadsAreRefused(): void {
		$this->overrides = ['OCA\OpenRegister\Service\ObjectService' => new \RuntimeException('no objects')];

		foreach ([
			'OpenRegister WOO register/schema unavailable or unconfigured' => fn () => $this->service->openBatchFor('WOO-1'),
			'OpenRegister unavailable' => fn () => $this->service->getBatch('batch-1'),
			'OpenRegister WOO register/schema unavailable' => fn () => $this->service->verifyRedaction('batch-1', 'a3'),
		] as $expected => $call) {
			try {
				$call();
				$this->fail('Expected a refusal: ' . $expected);
			} catch (\RuntimeException $e) {
				$this->assertSame($expected, $e->getMessage());
			}
		}

	}//end testWithoutTheObjectServiceTheBatchReadsAreRefused()

	public function testABatchTransitionNeedsTheLifecycleEngine(): void {
		$this->overrides = ['OCA\OpenRegister\Service\Lifecycle\TransitionEngine' => new \RuntimeException('no engine')];

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister lifecycle engine unavailable: the batch cannot change state');
		$this->service->runBatchTransition('batch-1', 'submit');

	}//end testABatchTransitionNeedsTheLifecycleEngine()

	public function testAnEngineWithoutTransitionIsRefusedToo(): void {
		$this->overrides = ['OCA\OpenRegister\Service\Lifecycle\TransitionEngine' => new \stdClass()];

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister lifecycle engine unavailable');
		$this->service->runBatchTransition('batch-1', 'submit');

	}//end testAnEngineWithoutTransitionIsRefusedToo()

	public function testOpenBatchForAnUnreadableSearchFindsNoBatch(): void {
		$this->overrides = [
			'OCA\OpenRegister\Service\ObjectService' => new class {
				public function searchObjects(array $query = [], bool $_rbac = true, bool $_multitenancy = true): mixed {
					return null;
				}
			},
		];

		$this->assertNull($this->service->openBatchFor('WOO-1'));

	}//end testOpenBatchForAnUnreadableSearchFindsNoBatch()

	public function testAssessingAMissingAssessmentIsRefused(): void {
		$this->seedBatchWithAssessments();

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Assessment not found: ghost');
		$this->service->updateAssessment('ghost', 'openbaar');

	}//end testAssessingAMissingAssessmentIsRefused()

	public function testUnreadableRefusalGroundsRefuseAGroundedAssessment(): void {
		$this->seedBatchWithAssessments();
		$grounds = new \OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds(null, null, '/nonexistent/refusal-grounds.json');
		$saves   = count($this->objects->saveTargets);

		try {
			$this->serviceWith(grounds: $grounds)->updateAssessment('a1', 'niet_openbaar', ['5.1.2e']);
			$this->fail('Expected the unreadable grounds to refuse the assessment');
		} catch (\RuntimeException $e) {
			$this->assertStringStartsWith('The refusal grounds cannot be read: ', $e->getMessage());
			$this->assertInstanceOf(\OCA\OpenCatalogi\Service\Disclosure\RefusalGroundsUnavailableException::class, $e->getPrevious());
		}

		$this->assertSame($saves, count($this->objects->saveTargets));

	}//end testUnreadableRefusalGroundsRefuseAGroundedAssessment()

	public function testVerifyingAMissingAssessmentIsRefused(): void {
		$this->seedBatchWithAssessments(false);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Assessment not found: ghost');
		$this->service->verifyRedaction('batch-1', 'ghost');

	}//end testVerifyingAMissingAssessmentIsRefused()

	public function testVerifyingNeedsASignedInOfficer(): void {
		$this->seedBatchWithAssessments(false);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$saves = count($this->objects->saveTargets);

		try {
			$this->serviceWith(session: $session)->verifyRedaction('batch-1', 'a3');
			$this->fail('Expected an anonymous verification to be refused');
		} catch (\RuntimeException $e) {
			$this->assertSame('Not logged in', $e->getMessage());
		}

		$this->assertSame($saves, count($this->objects->saveTargets));

	}//end testVerifyingNeedsASignedInOfficer()

	public function testGetBatchOfAMissingBatchIsRefused(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Batch not found: ghost');
		$this->service->getBatch('ghost');

	}//end testGetBatchOfAMissingBatchIsRefused()

	public function testGetBatchSkipsUnloadableAndMalformedDocumentLists(): void {
		$this->seedBatchWithAssessments();
		$this->objects->objects[] = ['id' => 'batch-2', 'documents' => ['a1', 'gone']];
		$this->objects->objects[] = ['id' => 'batch-3', 'documents' => 'a1'];
		$this->logger->expects($this->once())->method('info')
			->with('[WooService] assessment gone not loadable: not found');

		$summary = $this->service->getBatch('batch-2')['documentSummary'];
		$this->assertSame(1, $summary['total']);
		$this->assertSame(1, $summary['counts']['openbaar']);

		$this->assertSame(0, $this->service->getBatch('batch-3')['documentSummary']['total']);

	}//end testGetBatchSkipsUnloadableAndMalformedDocumentLists()

	/**
	 * Seed a batch + 4 assessments. By default one stays "te_beoordelen"; when
	 * $leaveUnassessed is false all four are assessed (2 openbaar, 1 deels, 1 niet).
	 *
	 * @param bool $leaveUnassessed Whether to leave one document unassessed.
	 *
	 * @return void
	 */
	private function seedBatchWithAssessments(bool $leaveUnassessed = true): void {
		$fourth = ($leaveUnassessed === true
			? ['id' => 'a4', 'assessment' => 'te_beoordelen', 'fileName' => 'd.pdf']
			: ['id' => 'a4', 'assessment' => 'niet_openbaar', 'fileName' => 'd.pdf', 'weigeringsgronden' => ['5.1.2.e']]);

		$this->objects->objects = [
			['id' => 'a1', 'assessment' => 'openbaar', 'fileName' => 'a.pdf', 'documentReference' => 'doc-a'],
			['id' => 'a2', 'assessment' => 'openbaar', 'fileName' => 'b.pdf', 'documentReference' => 'doc-b'],
			[
				'id' => 'a3',
				'assessment' => 'deels_openbaar',
				'fileName' => 'c.pdf',
				'documentReference' => 'doc-c',
				'anonymizedDocument' => 'doc-c-anon',
				'anonymizedDocumentHash' => hash('sha256', 'inhoud van c-gelakt.pdf'),
				'redactionStatus' => 'verified',
				'redactionVerification' => ['verdict' => 'clean', 'mayBePublished' => true, 'outputMode' => 'pdf', 'routesChecked' => ['text'], 'findings' => []],
				'redactionLog' => [['relationId' => 1, 'entityType' => 'PERSON', 'positionStart' => 0, 'positionEnd' => 10, 'value' => 'Jan Jansen', 'grounds' => ['5.2.e']]],
				'redactionVerifiedBy' => 'bob',
				'redactionVerifiedAt' => '2026-11-01T10:00:00+00:00',
				'redactionText' => [
					'searchable' => true,
					'pages' => 1,
					'missingPages' => [],
					'layerRequired' => false,
					'layerVerdict' => '',
					'layerVerification' => [],
				],
				'weigeringsgronden' => ['5.2.e'],
			],
			$fourth,
			[
				'id' => 'batch-1',
				'status' => 'in_progress',
				'caseReference' => 'WOO-2026-009',
				'documents' => ['a1', 'a2', 'a3', 'a4'],
				'createdBy' => 'alice',
			],
		];

	}//end seedBatchWithAssessments()

	/**
	 * A PublishTransition double: the batch's publication is published by the lifecycle (REQ-PLC-003).
	 *
	 * @return \OCA\OpenCatalogi\Service\Publication\PublishTransition
	 */
	private function publishTransition(): \OCA\OpenCatalogi\Service\Publication\PublishTransition {
		$publisher = $this->createMock(\OCA\OpenCatalogi\Service\Publication\PublishTransition::class);
		$publisher->method('publish')->willReturn(new \stdClass());

		return $publisher;
	}//end publishTransition()
}//end class
