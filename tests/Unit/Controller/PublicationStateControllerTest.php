<?php

/**
 * Unit tests for PublicationStateController.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Controller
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

namespace Unit\Controller;

use OCA\OpenCatalogi\Controller\PublicationStateController;
use OCA\OpenCatalogi\Controller\PublicationTransitions;
use OCA\OpenCatalogi\Controller\RegisterAccess;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\RetentionHotspotHold;
use OCA\OpenCatalogi\Service\Publication\AgentPublishing;
use OCA\OpenCatalogi\Service\Publication\CompletenessSweepService;
use OCA\OpenCatalogi\Service\Publication\DepublicationService;
use OCA\OpenCatalogi\Service\Publication\EmbargoGuard;
use OCA\OpenCatalogi\Service\Publication\IndexUnreachableException;
use OCA\OpenCatalogi\Service\Publication\NationalIndexService;
use OCA\OpenCatalogi\Service\Publication\PublicationFreezer;
use OCA\OpenCatalogi\Service\Publication\PublicationRights;
use OCA\OpenCatalogi\Service\Publication\PublicationStateService;
use OCA\OpenCatalogi\Service\Publication\PublicationReviewPolicy;
use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Service\Publication\PublicationDocumentCount;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\ServiceCatalogueService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for publish, withdraw, publish again and withdraw one document.
 */
class PublicationStateControllerTest extends TestCase {

	private IRequest&MockObject $request;

	/**
	 * Builds the controller with a freezer, or with none.
	 *
	 * @var \Closure
	 */
	private \Closure $build;

	/**
	 * The container the controller resolves OpenRegister's services from.
	 *
	 * @var ContainerInterface
	 */
	private ContainerInterface $container;

	/** @var array<int, array{identifier: string, reason: ?string}> The freezes OpenRegister's archive handler received. */
	private array $freezes = [];

	private ObjectService&MockObject $objectService;

	private PublicationRights&MockObject $rights;

	private NationalIndexService&MockObject $index;

	private object $fileService;

	/** A FileMapper double recording the publication windows set. */
	private object $fileMapper;

	/** @var array<string, mixed> The publication find() answers. */
	private array $publication = [];

	/**
	 * The subjects find() answers by id, through the hotspot hold the container serves
	 * once this is not null (theme-archive-hotspot 3.2).
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $subjects = null;

	/** @var array<string, mixed>|null The frozen marker the found publication carries, or null. */
	private ?array $frozen = null;

	/** @var array<int, array<string, mixed>> Every saveObject() call, in order. */
	private array $saves = [];

	/** @var string|null The schema whose save throws, null when every save succeeds. */
	private ?string $failingSchema = null;

	/** The completeness re-evaluation, null when the container holds none. */
	private (CompletenessSweepService&MockObject)|null $sweeps = null;

	private const GOLDEN = __DIR__ . '/fixtures/publication-withdraw-depublication-golden.json';

	/** @var array<int, string> Every channel a withdrawal was sent to. */
	private array $sent = [];

	private ?IUser $user = null;

	/** Whether the caller holds the publish right. */
	private bool $mayPublish = true;

	/** The `publication_review_required` setting the config double answers. */
	private string $reviewRequired = 'true';

	/** @var array<int, array{0: string, 1: string, 2: array<string, mixed>}> Every transition the engine double ran. */
	private array $transitions = [];

	/** A TransitionEngine double recording each transition. */
	private object $engine;

	/**
	 * The publish button's transition, the one the agent path runs too.
	 *
	 * @var PublishTransition
	 */
	private PublishTransition $publishTransition;

	/** @var list<string> The caller's groups, as the group manager answers them. */
	private array $userGroups = [];

	/**
	 * The files OpenRegister holds for the publication (REQ-PSG-004).
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $attachedFiles = [['id' => 1, 'name' => 'besluit.pdf']];

	/**
	 * A failure the file mapper throws when the documents are counted, or null.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $filesFailure = null;

	protected function setUp(): void {
		parent::setUp();
		$this->engine = new class ($this) {
			public function __construct(private readonly PublicationStateControllerTest $test) {
			}

			public function transition(string $objectId, string $action, array $data = []): object {
				$this->test->recordTransition(id: $objectId, action: $action, data: $data);
				return new \stdClass();
			}
		};
		$this->request = $this->createMock(IRequest::class);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') {
				if ($key === 'publication_review_required') {
					return $this->reviewRequired;
				}

				return in_array($key, ['publication_register', 'publication_schema', 'depublication_schema'], true) ? $key : $default;
			}
		);

		$this->fileService = new class {
			/** @var array<int, int|string> */
			public array $unpublished = [];

			public function unpublishFile(object $object, string|int $filePath): object {
				$this->unpublished[] = $filePath;
				return new \stdClass();
			}

			public array $published = [];

			public function publishFile(object $object, string|int $file): object {
				$this->published[] = $file;
				return new \stdClass();
			}

			/** @var array<int, object> The metadata changes written. */
			public array $metadata = [];

			public ?\Throwable $metadataFailure = null;

			public function changeFileMetadata(object $change): object {
				if ($this->metadataFailure !== null) {
					throw $this->metadataFailure;
				}

				$this->metadata[] = $change;
				return new \stdClass();
			}
		};

		$this->fileMapper = new class {
			/** @var array<int, array{0: int, 1: object}> */
			public array $windows = [];

			/** @var array<int, object> */
			public array $records = [];

			public ?\Throwable $failure = null;

			public function findByFileIds(array $fileIds): array {
				return array_intersect_key($this->records, array_flip($fileIds));
			}

			public function setPublicationWindowForFile(int $fileId, object $window): object {
				if ($this->failure !== null) {
					throw $this->failure;
				}

				$this->windows[] = [$fileId, $window];
				return new \stdClass();
			}
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(
			fn (string $id): bool => $id === CompletenessSweepService::class && $this->sweeps !== null
		);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($config) {
				if ($id === CompletenessSweepService::class && $this->sweeps !== null) {
					return $this->sweeps;
				}

				if ($id === IAppConfig::class) {
					return $config;
				}

				if ($id === RetentionHotspotHold::class && $this->subjects !== null) {
					return new RetentionHotspotHold(config: $config);
				}

				if ($id === PublishTransition::ENGINE) {
					return $this->engine;
				}

				if ($id === 'OCA\OpenRegister\Service\FileService') {
					return $this->fileService;
				}

				if ($id === 'OCA\OpenRegister\Files\Db\FileMapper') {
					return $this->fileMapper;
				}

				if ($id === PublicationFreezer::ARCHIVE_HANDLER) {
					return new class($this->freezes) {
						/**
						 * Constructor.
						 *
						 * @param array<int, array<string, mixed>> $freezes The freezes, by reference.
						 */
						public function __construct(private array &$freezes) {
						}

						/**
						 * Records the freeze, as ArchiveHandler::freeze() answers it.
						 *
						 * @param string $identifier The object.
						 * @param string|null $reason Why.
						 *
						 * @return array<string, mixed> The uuid and the marker.
						 */
						/**
						 * OpenRegister's ArchiveHandlerInterface::freeze() signature.
						 *
						 * @param \OCA\OpenRegister\Service\Object\ObjectStateRequest $request The object and why.
						 * @param string|null                                         $state   The declaring state.
						 *
						 * @return array{uuid: string, frozen: array} The marker.
						 */
						public function freeze(\OCA\OpenRegister\Service\Object\ObjectStateRequest $request, ?string $state = null): array {
							$this->freezes[] = ['identifier' => $request->identifier, 'reason' => $request->reason];
							return ['uuid' => $request->identifier, 'frozen' => ['by' => 'redacteur', 'reason' => $request->reason]];
						}

						/**
						 * OpenRegister's ArchiveHandlerInterface::unfreezeWith() signature; records the unfreeze.
						 *
						 * @param \OCA\OpenRegister\Service\Object\ObjectStateRequest $request The object and why.
						 *
						 * @return array{uuid: string, frozen: null} The cleared marker.
						 */
						public function unfreezeWith(\OCA\OpenRegister\Service\Object\ObjectStateRequest $request): array {
							$this->freezes[] = ['unfreeze' => $request->identifier, 'reason' => $request->reason];
							return ['uuid' => $request->identifier, 'frozen' => null];
						}
					};
				}

				throw new \RuntimeException('not available: ' . $id);
			}
		);

		$this->objectService = $this->getMockBuilder(ObjectService::class)
			->disableOriginalConstructor()
			->onlyMethods(['find', 'saveObject'])
			->getMock();
		$this->objectService->method('find')->willReturnCallback(
			function (string|int $id = '') {
				if ($this->subjects !== null && array_key_exists((string)$id, $this->subjects) === true) {
					return $this->entity(properties: $this->subjects[(string)$id]);
				}

				if ($this->subjects !== null && str_starts_with((string)$id, 'theme-') === true) {
					throw new \RuntimeException('The subject cannot be read.');
				}

				if ($this->publication === []) {
					return null;
				}

				return $this->entity($this->publication);
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) {
				$extend = $options->extend ?? [];
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->saves[] = ['object' => $object, 'schema' => $schema, 'uuid' => $uuid, 'rbac' => $_rbac];
				if ($schema === $this->failingSchema) {
					throw new \RuntimeException('The save was refused.');
				}

				return $this->entity($object);
			}
		);

		$objects = $this->getMockBuilder(ServiceCatalogueService::class)
			->disableOriginalConstructor()
			->onlyMethods(['getObjectService'])
			->getMock();
		$objects->method('getObjectService')->willReturn($this->objectService);

		$this->rights = $this->getMockBuilder(PublicationRights::class)
			->disableOriginalConstructor()
			->onlyMethods(['mayUpdate', 'mayPublish'])
			->getMock();
		$this->rights->method('mayPublish')->willReturnCallback(fn (): bool => $this->mayPublish);

		$this->index = $this->getMockBuilder(NationalIndexService::class)
			->disableOriginalConstructor()
			->onlyMethods(['withdraw'])
			->getMock();
		$this->index->method('withdraw')->willReturnCallback(
			function (string $channel) {
				$this->sent[] = $channel;
				if ($channel === 'plooi') {
					throw new IndexUnreachableException('No integriq source is set for the channel.');
				}

				return ['channel' => $channel, 'acknowledgedAt' => '2026-09-30T12:00:01+00:00', 'answer' => 'ok'];
			}
		);

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('redacteur');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn () => $this->user);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('getUserGroupIds')->willReturnCallback(fn (): array => $this->userGroups);

		// The publish button's transition, shared with the agent path in the gate-parity test (REQ-008).
		$this->publishTransition = new PublishTransition(
			container: $container,
			review: new PublicationReviewPolicy(appConfig: $config),
			embargo: new EmbargoGuard(config: $config, groups: $groups, logger: $this->createMock(originalClassName: LoggerInterface::class)),
			documents: new PublicationDocumentCount(
				container: $this->documentContainer(),
				openRegister: $this->createMock(originalClassName: OpenRegisterLookupInterface::class),
				config: $config,
				logger: $this->createMock(originalClassName: LoggerInterface::class)
			)
		);

		// The controller with a freezer, or none as the recordings were made (REQ-PWA-003).
		$this->build = fn (?PublicationFreezer $freezer): PublicationStateController => new PublicationStateController(
			'opencatalogi',
			$this->request,
			$l10n,
			$session,
			$this->rights,
			new PublicationTransitions(
				new PublicationStateService(),
				new DepublicationService(
					indexService: $this->index,
					logger: $this->createMock(originalClassName: LoggerInterface::class),
					freezer: $freezer
				),
				$container,
				new RegisterAccess(new OpenRegisterLookup($container, $this->createMock(originalClassName: IAppManager::class)), $objects)
			),
			$this->publishTransition
		);
		$this->controller = ($this->build)(null);
		$this->container = $container;
	}

	/**
	 * A container whose OpenRegister file mapper answers the attached files, or throws the files failure.
	 *
	 * @return ContainerInterface The container.
	 */
	private function documentContainer(): ContainerInterface {
		$mapper = new class ($this) {
			/**
			 * Constructor.
			 *
			 * @param PublicationStateControllerTest $test The test that holds the files.
			 */
			public function __construct(private readonly PublicationStateControllerTest $test) {
			}//end __construct()

			/**
			 * The files of the object.
			 *
			 * @param object $object The object.
			 *
			 * @return array<int, mixed> The files.
			 */
			public function getFilesForObject(object $object): array {
				return $this->test->filesFor();
			}//end getFilesForObject()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => $id === PublicationDocumentCount::FILE_MAPPER);
		$container->method('get')->willReturn($mapper);

		return $container;
	}

	/**
	 * The files the file mapper double answers.
	 *
	 * @return list<array<string, mixed>> The files.
	 */
	public function filesFor(): array {
		if ($this->filesFailure !== null) {
			throw $this->filesFailure;
		}

		return $this->attachedFiles;
	}

	private PublicationStateController $controller;

	/**
	 * An ObjectEntity double whose jsonSerialize answers the given properties.
	 *
	 * @param array<string, mixed> $properties The properties.
	 */
	private function entity(array $properties): ObjectEntity {
		$entity = $this->getMockBuilder(ObjectEntity::class)
			->disableOriginalConstructor()
			->onlyMethods(['jsonSerialize'])
			->getMock();
		$entity->method('jsonSerialize')->willReturn($properties);
		if ($this->frozen !== null) {
			$entity->setFrozen($this->frozen);
		}

		return $entity;
	}

	/**
	 * @param array<string, mixed> $params The request parameters.
	 */
	private function withParams(array $params): void {
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($params[$key] ?? $default)
		);
	}

	/** REQ-PPW-001: the page asks, the server answers public. */
	public function testVisibilityAnswersPublic(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$response = $this->controller->visibility('p1');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(
			expected: [
				'state'            => 'public',
				'canPublish'       => true,
				'unlisted'         => false,
				'canUpdate'        => true,
				'canLiftEmbargo'   => false,
				'audience'         => 'public',
				'minimumAssurance' => 'substantial',
			],
			actual: $response->getData()
		);
	}

	/** REQ-PLC-006: unlist stores the flag only, with the caller's rights; list again clears it; no depublication is sent. */
	public function testUnlistAndListAgainStoreTheFlagOnly(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$this->assertSame(['unlisted' => true], $this->controller->unlist('p1')->getData());
		$this->assertSame(['unlisted' => false], $this->controller->relist('p1')->getData());

		$this->assertCount(2, $this->saves);
		$this->assertTrue($this->saves[0]['object']['unlisted']);
		$this->assertFalse($this->saves[1]['object']['unlisted']);
		$this->assertSame('2026-09-01T09:00:00+00:00', $this->saves[0]['object']['publicationDate']);
		$this->assertArrayNotHasKey('depublicationDate', $this->saves[0]['object']);
		$this->assertTrue($this->saves[0]['rbac']);
		$this->assertSame([], $this->sent);
		$this->assertSame([], $this->transitions);
	}

	/** REQ-PLC-006: an unlist OpenRegister refuses to store answers 400 with the reason, and the flag is not reported as set. */
	public function testAnUnlistThatCannotBeSavedIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->failingSchema = 'publication_schema';

		$response = $this->controller->unlist('p1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'not-saved', 'message' => 'The save was refused.'], $response->getData());
		$this->assertCount(1, $this->saves);
		$this->assertTrue($this->saves[0]['object']['unlisted']);
	}

	/** REQ-PLC-006: a caller without the update right cannot unlist. */
	public function testUnlistWithoutTheUpdateRightIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published'];
		$this->rights->method('mayUpdate')->willReturn(false);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->unlist('p1')->getStatus());
		$this->assertSame([], $this->saves);
	}

	/** REQ-PSR-001: the page is told who can read the publication. */
	public function testVisibilityTellsWhoCanReadIt(): void {
		$this->publication = ['id' => 'p1', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'audience' => 'signedIn', 'minimumAssurance' => 'high'];
		$data = $this->controller->visibility('p1')->getData();
		$this->assertSame('signedIn', $data['audience']);
		$this->assertSame('high', $data['minimumAssurance']);

		$this->publication = ['id' => 'p1', 'audience' => 'staff', 'minimumAssurance' => 'low'];
		$data = $this->controller->visibility('p1')->getData();
		$this->assertSame('public', $data['audience']);
		$this->assertSame('substantial', $data['minimumAssurance']);
	}

	/** capability-rows-close-gaps 2.8: a publication its source no longer carries is flagged for the editor. */
	public function testVisibilityFlagsAPublicationItsSourceDropped(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'absentAtSource' => true, 'sourceAbsentSince' => '2026-11-14T03:00:00+00:00'];
		$response = $this->controller->visibility('p1');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(
			['state' => 'public', 'canPublish' => true, 'sourceAbsence' => ['since' => '2026-11-14T03:00:00+00:00', 'endedAt' => null]],
			array_intersect_key($response->getData(), ['state' => 1, 'canPublish' => 1, 'sourceAbsence' => 1])
		);
	}

	/**
	 * theme-archive-hotspot 3.2 (REQ-THA-003): a publication under an archive-hotspot subject
	 * tells the page which subject keeps it permanently.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.2
	 */
	public function testVisibilityNamesTheHotspotThatKeepsThePublication(): void {
		$this->subjects = [
			'theme-1' => ['id' => 'theme-1', 'title' => 'Verkeer', 'archiveHotspot' => false],
			'theme-2' => ['id' => 'theme-2', 'title' => 'Herindeling gemeente', 'archiveHotspot' => true],
		];
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'themes' => ['theme-1', 'theme-2']];

		$data = $this->controller->visibility(id: 'p1')->getData();

		$this->assertSame(expected: 'Herindeling gemeente', actual: $data['archiveHotspot']);
	}

	/**
	 * theme-archive-hotspot 3.2: no hotspot among the subjects, or a subject that cannot be read,
	 * says nothing on the page (the retention run holds an unresolved one; the page does not guess).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.2
	 */
	public function testVisibilityNamesNoHotspotWithoutOne(): void {
		$this->subjects = ['theme-1' => ['id' => 'theme-1', 'title' => 'Verkeer', 'archiveHotspot' => false]];
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'themes' => ['theme-1']];
		$this->assertArrayNotHasKey(key: 'archiveHotspot', array: $this->controller->visibility(id: 'p1')->getData());

		$this->publication['themes'] = ['theme-gone'];
		$this->assertArrayNotHasKey(key: 'archiveHotspot', array: $this->controller->visibility(id: 'p1')->getData());
	}

	/**
	 * theme-archive-hotspot 3.2: without the hotspot hold in the container the answer keeps its shape.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-theme-archive-hotspot/tasks.md#task-3.2
	 */
	public function testVisibilityWithoutTheHoldNamesNoHotspot(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'themes' => ['theme-2']];
		$this->assertArrayNotHasKey(key: 'archiveHotspot', array: $this->controller->visibility(id: 'p1')->getData());
	}

	/**
	 * REQ-PSG-004: a publisher sees how many documents a publish would carry, files plus
	 * references, before publishing; zero when there are none.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.2
	 */
	public function testVisibilityCountsTheDocumentsBeforePublishing(): void {
		$this->publication = ['id' => 'p1', 'status' => 'concept'];
		$this->attachedFiles = [['id' => 1, 'name' => 'besluit.pdf'], ['id' => 2, 'name' => 'bijlage.pdf']];
		$this->assertSame(expected: 2, actual: $this->controller->visibility(id: 'p1')->getData()['documents']);

		$this->attachedFiles = [];
		$this->assertSame(expected: 0, actual: $this->controller->visibility(id: 'p1')->getData()['documents']);

		$this->filesFailure = new \RuntimeException('The files cannot be read.');
		$this->assertSame(expected: 0, actual: $this->controller->visibility(id: 'p1')->getData()['documents']);
	}

	/**
	 * REQ-PSG-004: no count for a public publication or for a caller who cannot publish.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.2
	 */
	public function testVisibilityCountsNoDocumentsWhenNothingIsToBePublished(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->assertArrayNotHasKey(key: 'documents', array: $this->controller->visibility(id: 'p1')->getData());

		$this->publication = ['id' => 'p1', 'status' => 'concept'];
		$this->mayPublish = false;
		$this->assertArrayNotHasKey(key: 'documents', array: $this->controller->visibility(id: 'p1')->getData());
	}

	/** REQ-OPR-002: an editor outside the publishers group is told it cannot publish. */
	public function testVisibilityTellsAnEditorItCannotPublish(): void {
		$this->publication = ['id' => 'p1'];
		$this->mayPublish = false;
		$response = $this->controller->visibility('p1');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['state' => 'draft', 'canPublish' => false], array_intersect_key($response->getData(), ['state' => 1, 'canPublish' => 1]));
	}

	/**
	 * REQ-PSG-002: a caller in a lift group with the update right is told it may lift the embargo.
	 *
	 * @return void
	 */
	public function testVisibilityTellsALiftGroupMemberItMayLift(): void {
		$this->userGroups  = ['admin'];
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => (new \DateTimeImmutable('tomorrow 09:00'))->format(DATE_ATOM)];
		$this->rights->method('mayUpdate')->willReturn(true);

		$data = $this->controller->visibility(id: 'p1')->getData();

		$this->assertSame(expected: 'scheduled', actual: $data['state']);
		$this->assertTrue(condition: $data['canLiftEmbargo']);
	}

	/**
	 * REQ-PSG-002: outside the lift groups, or without the update right, the page is told it may not lift.
	 *
	 * @return void
	 */
	public function testVisibilityTellsWhoMayNotLift(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => (new \DateTimeImmutable('tomorrow 09:00'))->format(DATE_ATOM)];
		$this->rights->method('mayUpdate')->willReturnCallback(fn (): bool => $this->userGroups !== ['admin', 'readonly']);

		$this->userGroups = ['editors'];
		$this->assertFalse(condition: $this->controller->visibility(id: 'p1')->getData()['canLiftEmbargo']);

		$this->userGroups = ['admin', 'readonly'];
		$this->assertFalse(condition: $this->controller->visibility(id: 'p1')->getData()['canLiftEmbargo']);
	}

	/** REQ-OPR-003: an editor who may edit but not publish gets 403 naming the group, and nothing is saved. */
	public function testAnEditorOutsideThePublishersGroupCannotPublish(): void {
		$this->publication = ['id' => 'p1'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->mayPublish = false;

		$response = $this->controller->publish('p1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame('not-a-publisher', $response->getData()['error']);
		$this->assertSame('opencatalogi-publishers', $response->getData()['group']);
		$this->assertSame('Only members of the group %s may publish or withdraw a publication.', $response->getData()['message']);
		$this->assertSame([], $this->saves);
	}

	/** REQ-OPR-003 "A direct call by an editor": withdraw answers 403 naming the group; nothing is saved or sent. */
	public function testAnEditorOutsideThePublishersGroupCannotWithdraw(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'plooiStatus' => 'delivered'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->mayPublish = false;
		$this->withParams(['reason' => 'Wrong annex attached']);

		$response = $this->controller->withdraw('p1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame('opencatalogi-publishers', $response->getData()['group']);
		$this->assertSame([], $this->saves);
		$this->assertSame([], $this->sent);
	}

	/** REQ-OPR-003: the update right is still asked first, so a reader without it gets the old 403, not the group message. */
	public function testTheUpdateRightIsCheckedBeforeThePublishRight(): void {
		$this->publication = ['id' => 'p1'];
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->mayPublish = false;

		$this->assertSame('forbidden', $this->controller->publish('p1')->getData()['error']);
	}

	/** REQ-OPR-003: an unreadable publication stays 404 for a non-publisher, so its existence is not confirmed. */
	public function testAnUnreadablePublicationStays404ForANonPublisher(): void {
		$this->publication = [];
		$this->mayPublish = false;

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->withdraw('p1')->getStatus());
	}

	/**
	 * A document of a frozen publication is not withdrawn again: 409 with the frozen sentence, nothing unshared or saved (REQ-PWA-003).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 */
	public function testAFileWithdrawalOnAFrozenPublicationIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->frozen = ['by' => 'redacteur', 'at' => '2026-11-20T10:00:00+00:00', 'reason' => 'Verkeerde bijlage'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['reason' => 'Contains a home address']);

		$response = $this->controller->withdrawFile(id: 'p1', fileId: '4711');

		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $response->getStatus());
		$this->assertSame(
			expected: [
				'error' => 'frozen',
				'message' => 'Cannot write to this object: it was frozen by redacteur on 2026-11-20T10:00:00+00:00. Unfreeze it before changing it.',
			],
			actual: $response->getData()
		);
		$this->assertSame(expected: [], actual: $this->fileService->unpublished);
		$this->assertSame(expected: [], actual: $this->saves);
	}//end testAFileWithdrawalOnAFrozenPublicationIsRefused()

	/** The single-document withdrawal is not one of the two gated endpoints. */
	public function testAFileWithdrawalDoesNotAskThePublishRight(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->mayPublish = false;
		$this->withParams(['reason' => 'Contains a home address']);

		$this->assertSame(Http::STATUS_OK, $this->controller->withdrawFile('p1', '4711')->getStatus());
		$this->assertSame([4711], $this->fileService->unpublished);
	}

	/** REQ-PPW-001: a publication the caller cannot read answers 404. */
	public function testVisibilityOfAnUnreadablePublicationIs404(): void {
		$this->publication = [];
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->visibility('p1')->getStatus());
	}

	/**
	 * REQ-PPW-002: an editor withdraws a publication published by mistake.
	 *
	 * The publication is saved withdrawn FIRST, with RBAC on; then a
	 * depublication naming the editor, the reason and a withdrawal per channel
	 * is stored; the answer names the channel that did not confirm.
	 *
	 * @spec openspec/specs/publications/spec.md#scenario-an-editor-withdraws-a-publication-published-by-mistake
	 */
	public function testAnEditorWithdrawsAPublicationPublishedByMistake(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'title' => 'Besluit', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'plooiStatus' => 'delivered'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Wrong annex attached']);

		$response = $this->controller->withdraw('p1');
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($data));
		$this->assertSame('withdrawn', $data['state']);
		$this->assertSame(['plooi'], $data['outstandingChannels']);
		$this->assertCount(2, $this->saves);
		$this->assertSame('p1', $this->saves[0]['uuid']);
		$this->assertTrue($this->saves[0]['rbac']);
		$this->assertArrayHasKey('depublicationDate', $this->saves[0]['object']);
		$this->assertSame('withdrawn', (new PublicationStateService())->stateOf($this->saves[0]['object']));
		$depublication = $this->saves[1]['object'];
		$this->assertSame('depublication_schema', $this->saves[1]['schema']);
		$this->assertSame('redacteur', $depublication['depublishedBy']);
		$this->assertSame('Wrong annex attached', $depublication['reason']);
		$this->assertSame(['national-woo-index', 'plooi'], array_column($depublication['withdrawals'], 'channel'));
		$this->assertArrayNotHasKey('acknowledgedAt', $depublication['withdrawals'][1]);
	}

	/**
	 * REQ-PWA-003: POST /api/publications/{id}/withdraw freezes the publication with the internal reason, after it is saved withdrawn.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.2
	 */
	public function testTheWithdrawRouteFreezesThePublication(): void {
		$controller = ($this->build)(
			new PublicationFreezer(container: $this->container, logger: $this->createMock(originalClassName: LoggerInterface::class))
		);
		$this->publication = ['id' => 'p1', 'status' => 'published', 'title' => 'Besluit', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['reason' => 'Verkeerde bijlage']);

		$response = $controller->withdraw(id: 'p1');
		$data = $response->getData();

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus(), message: json_encode($data));
		$this->assertSame(expected: [['identifier' => 'p1', 'reason' => 'Verkeerde bijlage']], actual: $this->freezes);
		$this->assertTrue(condition: $this->saves[1]['object']['frozen']);
		$this->assertTrue(condition: $data['depublication']['frozen']);
	}

	/**
	 * REQ-PWA-003: one document coming down does not freeze the publication.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.2
	 */
	public function testAFileWithdrawalDoesNotFreezeThePublication(): void {
		$controller = ($this->build)(
			new PublicationFreezer(container: $this->container, logger: $this->createMock(originalClassName: LoggerInterface::class))
		);
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['reason' => 'Contains a home address']);

		$response = $controller->withdrawFile(id: 'p1', fileId: '4711');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus(), message: json_encode($response->getData()));
		$this->assertSame(expected: [], actual: $this->freezes);
		$this->assertArrayNotHasKey(key: 'frozen', array: $this->saves[0]['object']);
	}

	/** REQ-PPW-002: a reader without update rights is refused and nothing is sent or saved. */
	public function testAReaderWithoutUpdateRightsIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->withParams(['reason' => 'Wrong annex attached']);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->withdraw('p1')->getStatus());
		$this->assertSame([], $this->saves);
		$this->assertSame([], $this->sent);
	}

	/**
	 * The withdrawals the golden replays: action, publication, update right, parameters, session, failing schema.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: bool, 3: array<string, mixed>, 4: bool, 5: string|null}>
	 */
	public static function withdrawWorlds(): array {
		$public = ['id' => 'p1', 'status' => 'published', 'title' => 'Besluit', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'plooiStatus' => 'delivered'];
		$scheduled = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2099-09-01T09:00:00+00:00'];
		$withdrawn = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'depublicationDate' => '2026-09-29T09:00:00+00:00'];
		$reason = ['reason' => 'Wrong annex attached'];
		$forged = ['reason' => 'Wrong annex attached', 'depublishedBy' => 'someone-else', 'userId' => 'someone-else', 'actor' => 'someone-else'];

		return [
			'withdraw public' => ['withdraw', $public, true, $reason, true, null],
			'withdraw scheduled' => ['withdraw', $scheduled, true, $reason, true, null],
			'withdraw draft' => ['withdraw', ['id' => 'p1'], true, $reason, true, null],
			'withdraw withdrawn' => ['withdraw', $withdrawn, true, $reason, true, null],
			'withdraw without the update right' => ['withdraw', $public, false, $reason, true, null],
			'withdraw unreadable' => ['withdraw', [], true, $reason, true, null],
			'withdraw anonymous' => ['withdraw', $public, true, $reason, false, null],
			'withdraw without a reason' => ['withdraw', $public, true, [], true, null],
			'withdraw with a forged actor' => ['withdraw', $public, true, $forged, true, null],
			'withdraw, publication save refused' => ['withdraw', $public, true, $reason, true, 'publication_schema'],
			'withdraw, depublication save refused' => ['withdraw', $public, true, $reason, true, 'depublication_schema'],
			'withdraw file' => ['withdrawFile', $public, true, $reason, true, null],
			'withdraw file without the update right' => ['withdrawFile', $public, false, $reason, true, null],
			'withdraw file unreadable' => ['withdrawFile', [], true, $reason, true, null],
			'withdraw file anonymous' => ['withdrawFile', $public, true, $reason, false, null],
			'withdraw file without a reason' => ['withdrawFile', $public, true, [], true, null],
			'withdraw file with a forged actor' => ['withdrawFile', $public, true, $forged, true, null],
			'withdraw file, depublication save refused' => ['withdrawFile', $public, true, $reason, true, 'depublication_schema'],
		];

	}//end withdrawWorlds()

	/**
	 * What a withdrawal answers, saves and sends matches the recording.
	 *
	 * @param string $action withdraw or withdrawFile.
	 * @param array<string, mixed> $publication The publication find() answers.
	 * @param bool $mayUpdate Whether the caller may update it.
	 * @param array<string, mixed> $params The request parameters.
	 * @param bool $signedIn Whether there is a session.
	 * @param string|null $failingSchema The schema whose save throws.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('withdrawWorlds')]
	public function testWithdrawMatchesTheRecording(string $action, array $publication, bool $mayUpdate, array $params, bool $signedIn, ?string $failingSchema): void {
		$this->publication = $publication;
		$this->rights->method('mayUpdate')->willReturn($mayUpdate);
		$this->withParams($params);
		$this->failingSchema = $failingSchema;
		if ($signedIn === false) {
			$this->user = null;
		}

		$response = $action === 'withdraw' ? $this->controller->withdraw('p1') : $this->controller->withdrawFile('p1', '4711');
		$actual = $this->withoutMoments(
			value: [
				'status' => $response->getStatus(),
				'data' => $response->getData(),
				'saves' => array_map(static fn (array $save): array => array_diff_key($save, ['rbac' => true]), $this->saves),
				'sent' => $this->sent,
				'unpublished' => $this->fileService->unpublished,
			]
		);

		$recorded = [];
		if (file_exists(self::GOLDEN) === true) {
			$recorded = json_decode((string)file_get_contents(self::GOLDEN), true);
		}

		$name = (string)$this->dataName();
		if (getenv('GOLDEN_RECORD') === '1') {
			$recorded[$name] = $actual;
			file_put_contents(self::GOLDEN, json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}

		$this->assertArrayHasKey($name, $recorded, 'No recording for ' . $name);
		$this->assertSame($recorded[$name], json_decode((string)json_encode($actual), true));

	}//end testWithdrawMatchesTheRecording()

	/**
	 * Replace every moment within ten minutes of now with a marker, so a recording does not age.
	 *
	 * @param mixed $value The value to normalise.
	 *
	 * @return mixed The value with its current moments replaced.
	 */
	private function withoutMoments(mixed $value): mixed {
		if (is_array($value) === true) {
			return array_map(fn (mixed $item): mixed => $this->withoutMoments(value: $item), $value);
		}

		if (is_string($value) === true && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $value) === 1
			&& abs(strtotime($value) - time()) < 600
		) {
			return '<now>';
		}

		return $value;
	}//end withoutMoments()

	/**
	 * The depublication is stored without RBAC once the guard passed, the publication with RBAC.
	 *
	 * The depublication schema is writable by administrators only, so an editor's
	 * withdrawal stores its record through the app after the update check.
	 */
	public function testTheDepublicationIsStoredWithoutRbacAfterTheGuard(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Wrong annex attached', 'depublishedBy' => 'someone-else']);

		$this->assertSame(Http::STATUS_OK, $this->controller->withdraw('p1')->getStatus());
		$this->assertSame(['publication_schema', 'depublication_schema'], array_column($this->saves, 'schema'));
		$this->assertTrue($this->saves[0]['rbac']);
		$this->assertFalse($this->saves[1]['rbac']);
		$this->assertSame('redacteur', $this->saves[1]['object']['depublishedBy']);

		$this->saves = [];
		$this->assertSame(Http::STATUS_OK, $this->controller->withdrawFile('p1', '4711')->getStatus());
		$this->assertSame(['depublication_schema'], array_column($this->saves, 'schema'));
		$this->assertFalse($this->saves[0]['rbac']);
		$this->assertSame('redacteur', $this->saves[0]['object']['depublishedBy']);
	}

	/**
	 * The officer's public reason and title choice are stored on the depublication (REQ-PWA-002).
	 *
	 * @return void
	 */
	public function testTheTombstoneChoiceIsStoredOnTheDepublication(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(
			params: ['reason' => 'AVG-melding 12', 'publicReason' => '  Gepubliceerd in strijd met de AVG ', 'tombstoneShowsTitle' => 'true']
		);

		$this->assertSame(expected: Http::STATUS_OK, actual: $this->controller->withdraw(id: 'p1')->getStatus());
		$depublication = $this->saves[1]['object'];
		$this->assertSame(expected: 'AVG-melding 12', actual: $depublication['reason']);
		$this->assertSame(expected: 'Gepubliceerd in strijd met de AVG', actual: $depublication['publicReason']);
		$this->assertTrue(condition: $depublication['tombstoneShowsTitle']);
	}//end testTheTombstoneChoiceIsStoredOnTheDepublication()

	/**
	 * An empty public reason and an unticked title choice are not stored; the schema's default says no title.
	 *
	 * @return void
	 */
	public function testAnEmptyPublicReasonIsNotStored(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['reason' => 'AVG-melding 12', 'publicReason' => ' ', 'tombstoneShowsTitle' => false]);

		$this->controller->withdraw(id: 'p1');
		$depublication = $this->saves[1]['object'];
		$this->assertArrayNotHasKey(key: 'publicReason', array: $depublication);
		$this->assertArrayNotHasKey(key: 'tombstoneShowsTitle', array: $depublication);
	}//end testAnEmptyPublicReasonIsNotStored()

	/** A caller the guard refuses stores no depublication, for either withdrawal. */
	public function testARefusedCallerStoresNoDepublication(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->withParams(['reason' => 'Wrong annex attached', 'depublishedBy' => 'redacteur']);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->withdraw('p1')->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->withdrawFile('p1', '4711')->getStatus());
		$this->assertSame([], $this->saves);

		$this->publication = [];
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->withdraw('p1')->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->withdrawFile('p1', '4711')->getStatus());
		$this->assertSame([], $this->saves);
	}

	/** REQ-PPW-002: a withdrawal without a reason is refused. */
	public function testAWithdrawalWithoutAReasonIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => '  ']);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->withdraw('p1')->getStatus());
		$this->assertSame([], $this->saves);
	}

	/** Design risk: a second withdraw finds it withdrawn and answers 409 without a second depublication. */
	public function testASecondWithdrawAnswers409(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'depublicationDate' => '2026-09-29T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Wrong annex attached']);

		$this->assertSame(Http::STATUS_CONFLICT, $this->controller->withdraw('p1')->getStatus());
		$this->assertSame([], $this->saves);
		$this->assertSame([], $this->sent);
	}

	/**
	 * REQ-PPW-003: publish again makes a withdrawn publication public and stores no new depublication.
	 *
	 * @spec openspec/specs/publications/spec.md#scenario-an-editor-restores-a-publication-after-fixing-it
	 */
	public function testAnEditorPublishesAgain(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'depublicationDate' => '2026-09-29T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['state' => 'public'], $response->getData());
		$this->assertCount(1, $this->saves);
		$this->assertArrayNotHasKey('depublicationDate', $this->saves[0]['object']);
		$this->assertTrue($this->saves[0]['rbac']);
	}

	/** REQ-PPW-003: publish again that OpenRegister refuses to save answers 400 not-saved with its message. */
	public function testPublishAgainThatCannotBeSavedIsNotSaved(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00', 'depublicationDate' => '2026-09-29T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->failingSchema = 'publication_schema';

		$response = $this->controller->publish('p1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'not-saved', 'message' => 'The save was refused.'], $response->getData());
		$this->assertCount(1, $this->saves);
	}

	/**
	 * REQ-PPW-003 with the 25 Nov 2026 decision: publishing a withdrawn, frozen publication again first lifts the
	 * withdrawal's freeze in OpenRegister with the editor's reason, then publishes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
	 */
	public function testPublishAgainLiftsTheWithdrawalFreeze(): void {
		$controller = ($this->build)(
			new PublicationFreezer(container: $this->container, logger: $this->createMock(originalClassName: LoggerInterface::class))
		);
		$this->publication = [
			'id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00',
			'depublicationDate' => '2026-09-29T09:00:00+00:00',
			'@self' => ['id' => 'p1', 'frozen' => ['by' => 'redacteur', 'at' => '2026-09-29T09:00:02+00:00', 'reason' => 'Wrong annex']],
		];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['reason' => 'Annex corrected', 'confirmNoDocuments' => true]);

		$response = $controller->publish(id: 'p1');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus(), message: json_encode($response->getData()));
		$this->assertSame(expected: [['unfreeze' => 'p1', 'reason' => 'Annex corrected']], actual: $this->freezes);
		$this->assertCount(expectedCount: 1, haystack: $this->saves);
	}

	/**
	 * A freeze set long after the withdrawal (a legal hold) is not lifted by publishing again: 409, nothing saved.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publications/spec.md#requirement-a-withdrawn-publication-can-be-published-again-req-ppw-003
	 */
	public function testPublishAgainKeepsAFreezeThatIsNotTheWithdrawals(): void {
		$controller = ($this->build)(
			new PublicationFreezer(container: $this->container, logger: $this->createMock(originalClassName: LoggerInterface::class))
		);
		$this->publication = [
			'id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00',
			'depublicationDate' => '2026-09-29T09:00:00+00:00',
			'@self' => ['id' => 'p1', 'frozen' => ['by' => 'archivaris', 'at' => '2026-10-15T12:00:00+00:00', 'reason' => 'Legal hold']],
		];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['confirmNoDocuments' => true]);

		$response = $controller->publish(id: 'p1');

		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $response->getStatus());
		$this->assertSame(expected: 'frozen', actual: $response->getData()['error']);
		$this->assertSame(expected: [], actual: $this->freezes);
		$this->assertSame(expected: [], actual: $this->saves);
	}

	/**
	 * REQ-PSG-001: publish now on a scheduled publication is refused with 423 while its date lies ahead.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.2
	 */
	public function testPublishNowIsRefusedUnderEmbargo(): void {
		$until = (new \DateTimeImmutable('tomorrow 09:00'))->format(DATE_ATOM);
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => $until];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(expected: Http::STATUS_LOCKED, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'embargo-holds', 'property' => 'publicationDate', 'embargoUntil' => $until], actual: $response->getData());
		$this->assertSame(expected: [], actual: $this->saves);
		$this->assertSame(expected: [], actual: $this->transitions);
	}

	/**
	 * REQ-PSG-001: a draft dated ahead does not run the publish transition either.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.2
	 */
	public function testTheEmbargoIsCheckedBeforeThePublishTransition(): void {
		$this->publication = ['id' => 'p1', 'status' => 'approved', 'publicationDate' => (new \DateTimeImmutable('+3 days'))->format(DATE_ATOM)];
		$this->rights->method('mayUpdate')->willReturn(true);

		$this->assertSame(expected: Http::STATUS_LOCKED, actual: $this->controller->publish('p1')->getStatus());
		$this->assertSame(expected: [], actual: $this->transitions);
		$this->assertSame(expected: [], actual: $this->saves);
	}

	/**
	 * REQ-PSG-001: a caller in a lift group may still publish a scheduled publication now.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-1.2
	 */
	public function testALiftGroupMemberPublishesUnderEmbargo(): void {
		$this->userGroups = ['admin'];
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => (new \DateTimeImmutable('tomorrow 09:00'))->format(DATE_ATOM)];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertCount(expectedCount: 1, haystack: $this->saves);
	}

	/**
	 * REQ-PSG-004: an approved publication with no files and no references is not published without the confirmation.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.1
	 */
	public function testPublishWithNoDocumentsIsRefusedWithoutConfirmation(): void {
		$this->attachedFiles = [];
		$this->publication = ['id' => 'p1', 'status' => 'approved', 'title' => 'Besluit'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'no-documents', 'documents' => 0], actual: $response->getData());
		$this->assertSame(expected: [], actual: $this->transitions);
		$this->assertSame(expected: [], actual: $this->saves);
	}

	/**
	 * REQ-PSG-004: with `confirmNoDocuments: true` the same publication is published.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.1
	 */
	public function testAConfirmedPublishWithNoDocumentsGoesAhead(): void {
		$this->attachedFiles = [];
		$this->withParams(params: ['confirmNoDocuments' => true]);
		$this->publication = ['id' => 'p1', 'status' => 'approved', 'title' => 'Besluit'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertCount(expectedCount: 1, haystack: $this->transitions);
	}

	/**
	 * REQ-PSG-004: a document count that cannot be read counts as zero, so the publish asks for the confirmation.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-4.1
	 */
	public function testAnUnreadableDocumentCountCountsAsZero(): void {
		$this->filesFailure = new \RuntimeException('The file table could not be read.');
		$this->publication = ['id' => 'p1', 'status' => 'approved', 'title' => 'Besluit'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $response->getStatus());
		$this->assertSame(expected: 'no-documents', actual: $response->getData()['error']);
		$this->assertSame(expected: [], actual: $this->transitions);
	}

	/** REQ-PPW-002: publish now on a public publication answers 409; without rights 403. */
	public function testPublishRefusals(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturnOnConsecutiveCalls(true, false);

		$this->assertSame(Http::STATUS_CONFLICT, $this->controller->publish('p1')->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->publish('p1')->getStatus());
		$this->assertSame([], $this->saves);
	}

	/** REQ-PPW-004: one annex comes down, the publication stays, and the depublication names the annex. */
	public function testAnAnnexWithPersonalDataIsWithdrawnAlone(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Contains a home address']);

		$response = $this->controller->withdrawFile('p1', '4711');

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($response->getData()));
		$this->assertSame([4711], $this->fileService->unpublished);
		$this->assertCount(1, $this->saves, 'Only the depublication is saved; the publication stays as it is.');
		$this->assertSame('4711', $this->saves[0]['object']['file']);
		$this->assertSame('Contains a home address', $this->saves[0]['object']['reason']);
		$this->assertSame('redacteur', $this->saves[0]['object']['depublishedBy']);
	}

	/** REQ-ATT-103: the withdrawal ends the file's own window now and keeps when it became public. */
	public function testWithdrawFileSetsTheFilesDepublicationAndReason(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$start = new \DateTime('2026-09-01T09:00:00+00:00');
		$this->fileMapper->records[4711] = new class($start) {
			public function __construct(private \DateTime $start) {
			}

			public function getPublished(): \DateTime {
				return $this->start;
			}
		};

		$before = new \DateTime();
		$response = $this->controller->withdrawFile('p1', '4711');
		$after = new \DateTime();

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($response->getData()));
		$this->assertCount(1, $this->fileMapper->windows);
		[$fileId, $window] = $this->fileMapper->windows[0];
		$this->assertSame(4711, $fileId);
		$this->assertSame($start, $window->published);
		$this->assertGreaterThanOrEqual($before, $window->depublished);
		$this->assertLessThanOrEqual($after, $window->depublished);
		$this->assertSame('Bevat een woonadres', $this->saves[0]['object']['reason']);
		$this->assertSame('redacteur', $this->saves[0]['object']['depublishedBy']);
		$this->assertCount(1, $this->fileService->metadata);
		$this->assertSame(4711, $this->fileService->metadata[0]->fileId);
		$this->assertSame(['withdrawn-reason:Bevat een woonadres', 'withdrawn-by:redacteur'], $this->fileService->metadata[0]->labels);
		$this->assertNull($this->fileService->metadata[0]->description);
		$this->assertNull($this->fileService->metadata[0]->category);
	}

	/** REQ-ATT-103: the publisher's own labels stay, and an earlier withdrawal's pair is replaced. */
	public function testAWithdrawalKeepsThePublishersLabelsAndReplacesAnEarlierOne(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een BSN']);
		$this->fileMapper->records[4711] = $this->labelledFile(['bijlage', 'withdrawn-reason:Oud', 'withdrawn-by:iemand', 'besluit']);

		$response = $this->controller->withdrawFile('p1', '4711');

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($response->getData()));
		$this->assertSame(
			['bijlage', 'besluit', 'withdrawn-reason:Bevat een BSN', 'withdrawn-by:redacteur'],
			$this->fileService->metadata[0]->labels
		);
	}

	/** REQ-ATT-103: when the reason cannot be kept on the file the withdrawal is reported as failed and not recorded. */
	public function testAWithdrawalThatCannotBeKeptOnTheFileIsReported(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$this->fileService->metadataFailure = new \RuntimeException('metadata store down');

		$response = $this->controller->withdrawFile('p1', '4711');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'file-withdrawal-not-recorded', 'message' => 'metadata store down'], $response->getData());
		$this->assertCount(1, $this->fileMapper->windows);
		$this->assertSame([], $this->saves);
	}

	/** REQ-PTS-002: withdrawing a file re-evaluates the publication's completeness, after the share is gone. */
	public function testWithdrawingAFileReevaluatesTheCompleteness(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$this->sweeps = $this->createMock(CompletenessSweepService::class);
		$this->sweeps->expects($this->once())->method('reevaluate')->willReturnCallback(
			function (string $id): string {
				$this->assertSame('p1', $id);
				$this->assertSame([4711], $this->fileService->unpublished);
				$this->assertCount(1, $this->fileMapper->windows);
				return 'changed';
			}
		);

		$this->assertSame(Http::STATUS_OK, $this->controller->withdrawFile('p1', '4711')->getStatus());
	}

	/** REQ-PTS-002: a refused file withdrawal re-evaluates nothing. */
	public function testARefusedFileWithdrawalReevaluatesNothing(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$this->sweeps = $this->createMock(CompletenessSweepService::class);
		$this->sweeps->expects($this->never())->method('reevaluate');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->withdrawFile('p1', '4711')->getStatus());
	}

	/** REQ-ATT-103: a file that never had a window gets one that only ends. */
	public function testWithdrawingAFileWithoutAWindowEndsANewOne(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);

		$this->assertSame(Http::STATUS_OK, $this->controller->withdrawFile('p1', '4711')->getStatus());
		$this->assertNull($this->fileMapper->windows[0][1]->published);
		$this->assertNotNull($this->fileMapper->windows[0][1]->depublished);
	}

	/** REQ-ATT-103: an OpenRegister without file publication windows withdraws the file and leaves the window as it was. */
	public function testAFileMapperWithoutWindowsWithdrawsTheFileOnly(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$this->fileMapper = new class {
			public function findByFileIds(array $fileIds): array {
				return [];
			}
		};

		$response = $this->controller->withdrawFile('p1', '4711');

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($response->getData()));
		$this->assertSame([4711], $this->fileService->unpublished);
		$this->assertSame('Bevat een woonadres', $this->saves[0]['object']['reason']);
	}

	/** REQ-ATT-103: a file the share removal cannot find on this publication keeps its window. */
	public function testAFileNotOnThePublicationKeepsItsWindow(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$this->fileService = new class {
			public function unpublishFile(object $object, string|int $filePath): object {
				throw new \RuntimeException('File not found on this object');
			}
		};

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->withdrawFile('p1', '9999')->getStatus());
		$this->assertSame([], $this->fileMapper->windows);
		$this->assertSame([], $this->saves);
	}

	/** REQ-ATT-103: when the window cannot be ended the withdrawal is reported as failed and not recorded. */
	public function testAWindowThatCannotEndIsReported(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Bevat een woonadres']);
		$this->fileMapper->failure = new \RuntimeException('database is down');

		$response = $this->controller->withdrawFile('p1', '4711');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'file-window-not-ended', 'message' => 'database is down'], $response->getData());
		$this->assertSame([4711], $this->fileService->unpublished);
		$this->assertSame([], $this->saves);
	}

	/** REQ-PPW-004: without the update right the file keeps its share. */
	public function testAFileWithdrawalWithoutRightsIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->withParams(['reason' => 'Contains a home address']);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->withdrawFile('p1', '4711')->getStatus());
		$this->assertSame([], $this->fileService->unpublished);
	}

	/** REQ-ATT-104: republishing needs a reason, shares the file again, reopens its window and records why. */
	public function testRepublishFileNeedsAReasonAndReopensTheWindow(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$start = new \DateTime('2026-09-01T09:00:00+00:00');
		$this->fileMapper->records[4711] = new class($start) {
			public function __construct(private \DateTime $start) {
			}

			public function getPublished(): \DateTime {
				return $this->start;
			}
		};

		$this->withParams(['reason' => 'Woonadres is weggelakt']);
		$response = $this->controller->republishFile('p1', '4711');

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($response->getData()));
		$this->assertSame([4711], $this->fileService->published);
		[$fileId, $window] = $this->fileMapper->windows[0];
		$this->assertSame(4711, $fileId);
		$this->assertSame($start, $window->published);
		$this->assertNull($window->depublished);
		$this->assertCount(1, $this->saves);
		$this->assertSame('depublication_schema', $this->saves[0]['schema']);
		$this->assertFalse($this->saves[0]['rbac']);
		$this->assertTrue($this->saves[0]['object']['republished']);
		$this->assertSame('4711', $this->saves[0]['object']['file']);
		$this->assertSame('Woonadres is weggelakt', $this->saves[0]['object']['reason']);
		$this->assertSame('redacteur', $this->saves[0]['object']['depublishedBy']);
		$this->assertSame('p1', $this->saves[0]['object']['publication'], 'the depublication schema holds the uuid as a string');
		$this->assertSame([], $this->fileService->metadata, 'a file without withdrawal labels is not written');
	}

	/** REQ-ATT-104: putting a file back removes its withdrawal labels and keeps the others. */
	public function testRepublishClearsTheWithdrawalLabelsOnly(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->fileMapper->records[4711] = $this->labelledFile(['bijlage', 'withdrawn-reason:Bevat een woonadres', 'withdrawn-by:redacteur']);
		$this->withParams(['reason' => 'Woonadres is weggelakt']);

		$response = $this->controller->republishFile('p1', '4711');

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), json_encode($response->getData()));
		$this->assertCount(1, $this->fileService->metadata);
		$this->assertSame(['bijlage'], $this->fileService->metadata[0]->labels);
	}

	/** REQ-ATT-104: when the labels cannot be cleared the put-back is reported and not recorded. */
	public function testARepublishThatCannotClearTheLabelsIsReported(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->fileMapper->records[4711] = $this->labelledFile(['withdrawn-reason:Bevat een woonadres']);
		$this->fileService->metadataFailure = new \RuntimeException('metadata store down');
		$this->withParams(['reason' => 'Woonadres is weggelakt']);

		$response = $this->controller->republishFile('p1', '4711');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('file-withdrawal-not-cleared', $response->getData()['error']);
		$this->assertSame([], $this->saves);
	}

	/**
	 * A file metadata row with a window start and these labels.
	 *
	 * @param array<string> $labels The labels.
	 *
	 * @return object The row.
	 */
	private function labelledFile(array $labels): object {
		return new class($labels) {
			public function __construct(private array $labels) {
			}

			public function getPublished(): ?\DateTime {
				return null;
			}

			public function getLabels(): ?array {
				return $this->labels;
			}
		};
	}

	/** REQ-ATT-104: without a reason nothing is shared or reopened. */
	public function testRepublishFileWithoutAReasonChangesNothing(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => '  ']);

		$response = $this->controller->republishFile('p1', '4711');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('reason-missing', $response->getData()['error']);
		$this->assertSame([], $this->fileService->published);
		$this->assertSame([], $this->fileMapper->windows);
		$this->assertSame([], $this->saves);
	}

	/** REQ-ATT-104: only a user who may update the publication puts a file back. */
	public function testRepublishFileWithoutRightsIsRefused(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(false);
		$this->withParams(['reason' => 'Woonadres is weggelakt']);

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->republishFile('p1', '4711')->getStatus());
		$this->assertSame([], $this->fileService->published);
		$this->assertSame([], $this->fileMapper->windows);
		$this->user = null;
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->republishFile('p1', '4711')->getStatus());
	}

	/** REQ-ATT-104: a file the file service cannot find on this publication keeps its window, and nothing is recorded. */
	public function testRepublishingAFileNotOnThePublicationChangesNothing(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Woonadres is weggelakt']);
		$this->fileService = new class {
			public function publishFile(object $object, string|int $file): object {
				throw new \RuntimeException('File not found on this object');
			}
		};

		$response = $this->controller->republishFile('p1', '9999');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('file-not-republished', $response->getData()['error']);
		$this->assertSame([], $this->fileMapper->windows);
		$this->assertSame([], $this->saves);
	}

	/** REQ-ATT-104: a window that cannot be reopened is reported and not recorded. */
	public function testAWindowThatCannotReopenIsReported(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(['reason' => 'Woonadres is weggelakt']);
		$this->fileMapper->failure = new \RuntimeException('database is down');

		$response = $this->controller->republishFile('p1', '4711');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'file-window-not-reopened', 'message' => 'database is down'], $response->getData());
		$this->assertSame([], $this->saves);
	}

	/**
	 * REQ-ATT-104: a put-back whose record cannot be stored says so with 503,
	 * after the file is already shared again.
	 *
	 * @return void
	 */
	public function testARepublicationThatCannotBeStoredAnswers503(): void {
		$this->publication = ['id' => 'p1', 'status' => 'published', 'publicationDate' => '2026-09-01T09:00:00+00:00'];
		$this->rights->method('mayUpdate')->willReturn(true);
		$this->withParams(params: ['reason' => 'Woonadres is weggelakt']);
		$this->failingSchema = 'depublication_schema';

		$response = $this->controller->republishFile(id: 'p1', fileId: '4711');

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(expected: 'republication-unstored', actual: $response->getData()['error']);
		$this->assertSame(expected: [4711], actual: $this->fileService->published);
	}

	/** REQ-ATT-104: the republish route is a POST beside the withdraw route, with a numeric file id. */
	public function testTheRepublishRouteIsAPost(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$found = array_values(array_filter(
			$routes['routes'],
			static fn (array $route): bool => $route['name'] === 'publicationState#republishFile' && str_starts_with($route['url'], '/api/v1/') === false
		));

		$this->assertCount(1, $found);
		$this->assertSame('/api/publications/{id}/files/{fileId}/republish', $found[0]['url']);
		$this->assertSame('POST', $found[0]['verb']);
		$this->assertSame(['fileId' => '\d+'], $found[0]['requirements']);
	}

	/** Every write refuses a caller without a session. */
	public function testAnonymousCallersAreRefused(): void {
		$this->user = null;
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->publish('p1')->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->withdraw('p1')->getStatus());
	}
	/**
	 * Record one transition the engine double ran.
	 *
	 * @param string               $id     The object id.
	 * @param string               $action The transition.
	 * @param array<string, mixed> $data   The data.
	 *
	 * @return void
	 */
	public function recordTransition(string $id, string $action, array $data): void {
		$this->transitions[] = [$id, $action, $data];
	}

	/** REQ-PLC-003: publish now on an approved publication runs `publish` with the publication date, and saves nothing itself. */
	public function testPublishRunsTheTransition(): void {
		$this->publication = ['id' => 'p1', 'status' => 'approved'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertCount(1, $this->transitions);
		[$id, $action, $data] = $this->transitions[0];
		$this->assertSame(['p1', 'publish'], [$id, $action]);
		$this->assertSame(['publicationDate', 'depublicationDate'], array_keys($data));
		$this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $data['publicationDate']));
		$this->assertNull($data['depublicationDate']);
		$this->assertSame([], $this->saves);
	}

	/** REQ-PLC-003: an unreviewed draft is refused with 422 naming publish and draft while review is required; no date is written. */
	public function testPublishRefusesAnUnreviewedDraftWhenReviewIsRequired(): void {
		$this->publication = ['id' => 'p1', 'status' => 'draft', 'publicationDate' => null];
		$this->rights->method('mayUpdate')->willReturn(true);

		$response = $this->controller->publish('p1');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['error' => 'transition-not-allowed', 'action' => 'publish', 'state' => 'draft'], $response->getData());
		$this->assertSame([], $this->transitions);
		$this->assertSame([], $this->saves);
	}

	/** REQ-PLC-003: while review is off a draft is published through `publishWithoutReview`. */
	public function testPublishWithoutReviewRunsWhileReviewIsOff(): void {
		$this->reviewRequired = 'false';
		$this->publication = ['id' => 'p1'];
		$this->rights->method('mayUpdate')->willReturn(true);

		$this->assertSame(Http::STATUS_OK, $this->controller->publish('p1')->getStatus());
		$this->assertSame('publishWithoutReview', $this->transitions[0][1]);
		$this->assertSame([], $this->saves);
	}

	/**
	 * Gate parity (REQ-008): the agent's publish and the publish button refuse the same user with the same
	 * domain error, write nothing then, and write the same transition when both may publish.
	 *
	 * Both paths run over the same OpenRegister object double, the same rights and the same PublishTransition;
	 * the agent spells its codes with an underscore where the screen uses a hyphen.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-hermiq-ai-tooling/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008
	 */
	public function testTheAgentAndThePublishButtonRefuseTheSameUserAlike(): void {
		$mayUpdate = true;
		$this->rights->method('mayUpdate')->willReturnCallback(static function () use (&$mayUpdate): bool {
			return $mayUpdate;
		});

		$lookup = $this->createMock(originalClassName: OpenRegisterLookupInterface::class);
		$lookup->method('objectService')->willReturn($this->objectService);
		$lookup->method('registerConfiguration')->willReturn(['register' => 'publication_register', 'schema' => 'publication_schema']);
		$agent = new AgentPublishing(
			openRegister: $lookup,
			rights: $this->rights,
			states: new PublicationStateService(),
			publisher: $this->publishTransition
		);

		$users = [
			'a publication the user cannot read' => [[], true, true, 'not-found'],
			'a publisher without the update right' => [['id' => 'p1', 'status' => 'approved'], false, true, 'forbidden'],
			'a non-publisher without the update right' => [['id' => 'p1', 'status' => 'approved'], false, false, 'forbidden'],
			'an editor outside the publishers group' => [['id' => 'p1', 'status' => 'approved'], true, false, 'not-a-publisher'],
		];
		foreach ($users as $user => [$publication, $update, $publish, $error]) {
			$this->publication = $publication;
			$mayUpdate = $update;
			$this->mayPublish = $publish;

			$screen = $this->controller->publish('p1')->getData()['error'] ?? null;
			$tool = $agent->publishApproved(ids: ['p1']);

			$this->assertSame(expected: $error, actual: $screen, message: $user . ': the publish button');
			$this->assertSame(
				expected: [['id' => 'p1', 'code' => str_replace('-', '_', $error)]],
				actual: $tool['refused'],
				message: $user . ': the agent'
			);
			$this->assertSame(expected: [], actual: $this->transitions, message: $user . ': nothing is written');
			$this->assertSame(expected: [], actual: $this->saves, message: $user . ': nothing is saved');
		}

		$this->publication = ['id' => 'p1', 'status' => 'approved'];
		$mayUpdate = true;
		$this->mayPublish = true;
		$this->assertSame(expected: Http::STATUS_OK, actual: $this->controller->publish('p1')->getStatus());
		$this->assertSame(expected: ['p1'], actual: $agent->publishApproved(ids: ['p1'])['published']);
		$this->assertCount(expectedCount: 2, haystack: $this->transitions);
		[$screenWrite, $toolWrite] = $this->transitions;
		$this->assertSame(expected: ['p1', 'publish'], actual: [$toolWrite[0], $toolWrite[1]]);
		$this->assertSame(expected: [$screenWrite[0], $screenWrite[1]], actual: [$toolWrite[0], $toolWrite[1]]);
		$this->assertSame(
			expected: ['publicationDate', 'depublicationDate'],
			actual: array_keys($toolWrite[2]),
			message: 'the write is the publication date, and the withdrawal date cleared'
		);
		$this->assertNull(actual: $toolWrite[2]['depublicationDate']);
		$this->assertSame(expected: [], actual: $this->saves, message: 'neither path saves the publication itself');
	}//end testTheAgentAndThePublishButtonRefuseTheSameUserAlike()
}
