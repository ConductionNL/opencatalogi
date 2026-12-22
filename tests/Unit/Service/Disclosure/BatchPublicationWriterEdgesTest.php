<?php

/**
 * Unit tests for BatchPublicationWriter's publication lookup and refusals.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCA\OpenCatalogi\Service\Publication\PublishTransition;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use OCA\OpenCatalogi\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

require_once __DIR__ . '/Support/BatchWriters.php';

/**
 * Double of OpenRegister's ObjectService for the publication lookup.
 */
class WriterFakeObjectService {

	public ?\Throwable $findThrows = null;

	public mixed $found = null;

	public mixed $saved = null;

	/** @var array<int, array<string, mixed>> */
	public array $saves = [];

	/** @var array<int, string> */
	public array $finds = [];

	public function find(string $id, mixed ...$rest): mixed {
		$rest = LegacyObjectArgs::flatten(args: $rest);
		$this->finds[] = $id;
		if ($this->findThrows !== null) {
			throw $this->findThrows;
		}

		return $this->found;
	}//end find()

	public function saveObject(array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): mixed {
		$extend = $options->extend ?? [];
		$register = $options->target->register;
		$schema = $options->target->schema;
		$uuid = $options->uuid;
		$this->saves[] = ['object' => $object, 'register' => $register, 'schema' => $schema, 'rbac' => $_rbac, 'multitenancy' => $_multitenancy];
		return $this->saved;
	}//end saveObject()
}//end class

/**
 * Tests for BatchPublicationWriter.
 *
 * @covers \OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter
 * @covers \OCA\OpenCatalogi\Service\Redaction\RedactionLogs
 * @uses   \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor
 * @uses \OCA\OpenCatalogi\Service\Publication\DocumentReferenceResolver
 * @uses \OCA\OpenCatalogi\Service\Publication\PublicationFileAttacher
 * @uses \OCA\OpenCatalogi\Service\Publication\PublishTransition
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactedValues
 * @uses \OCA\OpenCatalogi\Service\Publication\RedactionVerdict
 * @uses \OCA\OpenCatalogi\Service\Publication\SystemPublicationStore
 */
class BatchPublicationWriterEdgesTest extends TestCase {

	private WriterFakeObjectService $objects;

	private bool $installed = true;

	/** @var array<int, array{0: string, 1: string, 2: string, 3: bool}> Every publish the writer ran: id, stored state, date, as system. */
	private array $publishes = [];

	/** A PublishTransition double recording each publish. */
	private PublishTransition $publisher;

	protected function setUp(): void {
		$this->publisher = $this->createMock(PublishTransition::class);
		foreach (['publish' => false, 'publishAsSystem' => true] as $method => $asSystem) {
			$this->publisher->method($method)->willReturnCallback(
				function (string $id, string $stored, string $publicationDate) use ($asSystem): object {
					$this->publishes[] = [$id, $stored, $publicationDate, $asSystem];
					return new \stdClass();
				}
			);
		}
		$this->publisher->method('approveAsSystem')->willReturnCallback(
			static fn (string $id, string $stored): string => in_array($stored, ['', 'draft', 'in_review'], true) ? 'approved' : $stored
		);
		$this->objects = new WriterFakeObjectService();

	}//end setUp()

	/**
	 * The writer under test.
	 *
	 * @param IRootFolder|null $root The root folder, when the test needs one.
	 *
	 * @return BatchPublicationWriter
	 */
	private function writer(?IRootFolder $root = null): BatchPublicationWriter {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($id === 'OCA\OpenRegister\Service\ObjectService') {
					return $this->objects;
				}

				if ($id === PublishTransition::class) {
					return $this->publisher;
				}

				throw new RuntimeException('not registered: ' . $id);
			}
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, mixed $parameters = []): string => vsprintf($text, (array)$parameters)
		);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(fn (string $app): bool => $app === 'openregister' && $this->installed);

		return \OCA\OpenCatalogi\Tests\Unit\Service\Disclosure\Support\BatchWriters::make(
			($root ?? $this->createMock(IRootFolder::class)),
			$container,
			$this->createMock(PublicationLinker::class),
			$l10n,
			$apps
		);
	}//end writer()

	public function testAnUntitledMissingDocumentIsNamedByItsReference(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willThrowException(new NotFoundException('nope'));
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($folder);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Publishing is blocked: these documents cannot be found: Besluit, Woo/bijlage.pdf');

		$this->writer($root)->resolveAll(
			listings: [
				['title' => 'Besluit', 'document' => 'Woo/besluit.pdf'],
				['title' => '', 'document' => 'Woo/bijlage.pdf'],
			],
			owner: 'alice'
		);
	}//end testAnUntitledMissingDocumentIsNamedByItsReference()

	/**
	 * A path with a leading slash as the owner sees it, not at the storage root, is found in the owner's files.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	public function testAnOwnerPathWithALeadingSlashIsFoundInTheOwnersFiles(): void {
		$file = $this->createMock(originalClassName: File::class);
		$folder = $this->createMock(originalClassName: Folder::class);
		$folder->method('get')->with('Woo/besluit.pdf')->willReturn($file);
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('get')->with('/Woo/besluit.pdf')->willThrowException(new NotFoundException(message: 'not at the root'));
		$root->method('getUserFolder')->with('alice')->willReturn($folder);

		self::assertSame(expected: $file, actual: $this->writer(root: $root)->resolve(reference: '/Woo/besluit.pdf', owner: 'alice'));
	}//end testAnOwnerPathWithALeadingSlashIsFoundInTheOwnersFiles()

	/**
	 * A file found at the storage root is taken as it is; the owner's files are not asked.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	public function testAnAbsolutePathAtTheRootIsTakenAsItIs(): void {
		$file = $this->createMock(originalClassName: File::class);
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('get')->with('/alice/files/Woo/besluit.pdf')->willReturn($file);
		$root->expects($this->never())->method('getUserFolder');

		self::assertSame(expected: $file, actual: $this->writer(root: $root)->resolve(reference: '/alice/files/Woo/besluit.pdf', owner: 'alice'));
	}//end testAnAbsolutePathAtTheRootIsTakenAsItIs()

	/**
	 * A file id never falls back to a path in the owner's files.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 */
	public function testAFileIdThatIsGoneIsNotLookedUpAsAPath(): void {
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getFirstNodeById')->willReturn(null);
		$root->expects($this->never())->method('getUserFolder');

		self::assertNull(actual: $this->writer(root: $root)->resolve(reference: '4711', owner: 'alice'));
	}//end testAFileIdThatIsGoneIsNotLookedUpAsAPath()

	public function testWithoutOpenRegisterNoPublicationIsMade(): void {
		$this->installed = false;

		try {
			$this->writer()->publication(batch: ['title' => 'Besluit'], now: '2026-11-13');
			$this->fail('A publication was made without OpenRegister.');
		} catch (RuntimeException $e) {
			$this->assertSame('OpenRegister is not installed', $e->getMessage());
		}

		$this->assertSame([], $this->objects->saves);
	}//end testWithoutOpenRegisterNoPublicationIsMade()

	public function testAnEarlierPublicationThatIsGoneIsReplacedByANewOne(): void {
		$this->objects->findThrows = new RuntimeException('gone');
		$this->objects->saved = new class {
			public function getUuid(): string {
				return 'pub-new';
			}
		};

		$result = $this->writer()->publication(
			batch: ['title' => 'Besluit', 'caseReference' => 'Z-1', 'wooPublication' => ['publication' => 'pub-old']],
			now: '2026-11-13'
		);

		$this->assertSame(['pub-old'], $this->objects->finds);
		$this->assertSame('pub-new', $result['id']);
		$this->assertSame($this->objects->saved, $result['entity']);
		$this->assertCount(1, $this->objects->saves);
		$this->assertSame('Z-1', $this->objects->saves[0]['object']['caseReference']);
		$this->assertSame('publication', $this->objects->saves[0]['register']);
		$this->assertFalse($this->objects->saves[0]['rbac']);
		$this->assertFalse($this->objects->saves[0]['multitenancy']);
	}//end testAnEarlierPublicationThatIsGoneIsReplacedByANewOne()

	public function testAnEarlierPublicationThatStillExistsIsTakenAsItIs(): void {
		$this->objects->found = new class {
			public bool $kept = true;

			public function getObject(): array {
				return ['status' => 'published'];
			}
		};

		$result = $this->writer()->publication(batch: ['wooPublication' => ['publication' => 'pub-old']], now: '2026-11-13');

		$this->assertSame('pub-old', $result['id']);
		$this->assertSame($this->objects->found, $result['entity']);
		$this->assertSame([], $this->objects->saves);
		$this->assertSame([], $this->publishes);
	}//end testAnEarlierPublicationThatStillExistsIsTakenAsItIs()

	/**
	 * An earlier publication that cannot be published any more is replaced by a new one, which is published.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function testAnEarlierPublicationThatCannotBePublishedIsReplacedByANewOne(): void {
		$this->objects->found = ['id' => 'pub-old', 'status' => 'withdrawn'];
		$this->objects->saved = ['@self' => ['id' => 'pub-new'], 'status' => 'draft'];
		$this->publisher = $this->createMock(originalClassName: PublishTransition::class);
		$this->publisher->method('approveAsSystem')->willReturnArgument(1);
		$this->publisher->method('publishAsSystem')->willReturnCallback(
			callback: function (string $id, string $stored, string $publicationDate): object {
				if ($id === 'pub-old') {
					throw new RuntimeException(message: 'transition not allowed');
				}

				$this->publishes[] = [$id, $stored, $publicationDate, true];
				return new \stdClass();
			}
		);

		$result = $this->writer()->publication(batch: ['title' => 'Besluit', 'wooPublication' => ['publication' => 'pub-old']], now: '2026-11-13');

		$this->assertSame(expected: 'pub-new', actual: $result['id']);
		$this->assertCount(expectedCount: 1, haystack: $this->objects->saves);
		$this->assertSame(expected: [['pub-new', 'draft', '2026-11-13', true]], actual: $this->publishes);
	}//end testAnEarlierPublicationThatCannotBePublishedIsReplacedByANewOne()

	/** REQ-PLC-003: an earlier attempt's publication still approved is published now, as the system. */
	public function testAnEarlierApprovedPublicationIsPublishedNow(): void {
		$this->objects->found = ['id' => 'pub-old', 'status' => 'approved'];

		$this->writer()->publication(batch: ['wooPublication' => ['publication' => 'pub-old']], now: '2026-11-13T10:00:00+00:00');

		$this->assertSame([['pub-old', 'approved', '2026-11-13T10:00:00+00:00', true]], $this->publishes);
		$this->assertSame([], $this->objects->saves);
	}//end testAnEarlierApprovedPublicationIsPublishedNow()

	public function testASerialisedEntityGivesItsIdFromSelf(): void {
		$this->objects->saved = new class implements \JsonSerializable {
			public function jsonSerialize(): array {
				return ['@self' => ['id' => 'pub-self'], 'id' => 'other'];
			}
		};

		$this->assertSame('pub-self', $this->writer()->publication(batch: [], now: '2026-11-13')['id']);
	}//end testASerialisedEntityGivesItsIdFromSelf()

	public function testAPlainArrayEntityFallsBackToItsId(): void {
		$this->objects->saved = ['id' => 'pub-plain'];

		$this->assertSame('pub-plain', $this->writer()->publication(batch: [], now: '2026-11-13')['id']);
	}//end testAPlainArrayEntityFallsBackToItsId()

	/**
	 * The listings carry only the log's state, never its values, from the assessment (REQ-WRV-003).
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 *
	 * @return void
	 */
	public function testTheListingCarriesTheLogStateNotItsValues(): void {
		$writer = $this->writer();
		$log = [['relationId' => 7, 'entityType' => 'PERSON', 'positionStart' => 0, 'positionEnd' => 10, 'value' => 'Jan Jansen', 'grounds' => ['5.1.2.e']]];

		$listings = $writer->listings([
			['assessment' => 'deels_openbaar', 'documentReference' => 'a.pdf', 'redactionLog' => $log],
			['assessment' => 'deels_openbaar', 'documentReference' => 'b.pdf'],
			['assessment' => 'openbaar', 'documentReference' => 'c.pdf', 'redactionLog' => $log],
		]);

		$this->assertSame(expected: \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor::LOG_GROUNDED, actual: $listings[0]['redactionLogState']);
		$this->assertSame(expected: \OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor::LOG_UNREADABLE, actual: $listings[1]['redactionLogState']);
		$this->assertArrayNotHasKey('redactionLogState', $listings[2]);
		$this->assertStringNotContainsString('Jan Jansen', json_encode($listings));
	}//end testTheListingCarriesTheLogStateNotItsValues()
	/**
	 * A partly public listing carries the engine's verdict and nothing else of it,
	 * so the publish gate can require it clean (REQ-WRT-002).
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 *
	 * @return void
	 */
	public function testTheListingCarriesTheVerdict(): void {
		$listings = $this->writer()->listings([
			[
				'assessment' => 'deels_openbaar',
				'documentReference' => 'a.pdf',
				'redactionVerification' => ['verdict' => 'clean', 'mayBePublished' => true, 'findings' => []],
			],
			['assessment' => 'deels_openbaar', 'documentReference' => 'b.pdf'],
			['assessment' => 'openbaar', 'documentReference' => 'c.pdf', 'redactionVerification' => ['verdict' => 'clean']],
		]);

		$this->assertSame(expected: 'clean', actual: $listings[0]['redactionVerdict']);
		$this->assertSame(expected: 'unverifiable', actual: $listings[1]['redactionVerdict']);
		$this->assertArrayNotHasKey(key: 'redactionVerdict', array: $listings[2]);
	}//end testTheListingCarriesTheVerdict()
}//end class
