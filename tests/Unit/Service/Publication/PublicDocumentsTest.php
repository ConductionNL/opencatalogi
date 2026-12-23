<?php

/**
 * The document id, metadata and links on a publication's attachment lists.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-document-has-a-stable-id-and-its-own-metadata-req-pdp-002
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use DateTimeImmutable;
use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\Publication\DocumentFacts;
use OCA\OpenCatalogi\Service\Publication\PublicDocuments;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\Node;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\OpenCatalogi\Service\Publication\PublicDocuments
 * @covers \OCA\OpenCatalogi\Service\Publication\DocumentFacts
 * @uses \OCA\OpenCatalogi\Service\Publication\AttachmentOrder
 */
class PublicDocumentsTest extends TestCase {

	private const PUBLICATION = [
		'id' => 'pub-1',
		'documentsoort' => 'besluit',
		'fileDocumentsoorten' => ['7' => 'bijlage'],
		'creationDate' => '2026-10-01',
	];

	/** @var CatalogiServiceInterface&MockObject */
	private CatalogiServiceInterface $catalogs;

	/** @var PublicationQueryServiceInterface&MockObject */
	private PublicationQueryServiceInterface $query;

	private PublicDocuments $documents;

	/**
	 * The service over doubled catalogue, query, OpenRegister and URL boundaries.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->catalogs = $this->createMock(CatalogiServiceInterface::class);
		$this->query = $this->createMock(PublicationQueryServiceInterface::class);
		$this->query->method('applyCatalogReadRuleGuard')->willReturnArgument(0);
		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('installedObjectService')->willReturn(new \stdClass());
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => $route . ':' . implode('/', $parameters)
		);

		$this->documents = new PublicDocuments(
			catalogs: $this->catalogs,
			query: $this->query,
			openRegister: $lookup,
			urls: $urls,
			mapper: $this->createMock(SitemapDocumentMapper::class),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * Catalogue `woo` holds publication pub-1.
	 *
	 * @return void
	 */
	private function wooHoldsThePublication(): void {
		$entity = new class(self::PUBLICATION) {
			/**
			 * @param array<string, mixed> $data The serialisation.
			 */
			public function __construct(private array $data) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->data;
			}
		};
		$this->catalogs->method('getCatalogBySlug')->willReturnCallback(
			static fn (string $slug): ?array => ['slug' => $slug]
		);
		$this->query->method('findObjectInCatalog')->willReturnCallback(
			static fn (array $catalog): ?object => ($catalog['slug'] === 'woo' ? $entity : null)
		);
	}//end wooHoldsThePublication()

	/**
	 * A two-file list as the publication service answers it.
	 *
	 * @return JSONResponse
	 */
	private function list(): JSONResponse {
		return new JSONResponse(
			[
				'results' => [
					['id' => 42, 'title' => 'besluit.pdf', 'extension' => 'PDF', 'position' => 1],
					['id' => 7, 'title' => 'bijlage', 'type' => 'text/plain', 'position' => 2],
				],
				'total' => 2,
			]
		);
	}//end list()

	/**
	 * Each document on the catalogue list carries its id, format, type, creation date and links.
	 *
	 * @return void
	 */
	public function testTheCatalogueListCarriesTheDocumentFacts(): void {
		$this->wooHoldsThePublication();

		$results = $this->documents->describe(response: $this->list(), catalogSlug: 'woo', publicationId: 'pub-1')->getData()['results'];

		$this->assertSame('42', $results[0]['documentId']);
		$this->assertSame('pdf', $results[0]['format']);
		$this->assertSame('besluit', $results[0]['documentsoort']);
		$this->assertSame('2026-10-01', $results[0]['creationDate']);
		$this->assertSame('opencatalogi.publicDocument.show:woo/pub-1/42', $results[0]['metadataUrl']);
		$this->assertSame('opencatalogi.publicDocument.diwoo:woo/pub-1/42', $results[0]['diwooUrl']);
		$this->assertSame('7', $results[1]['documentId']);
		$this->assertSame('text/plain', $results[1]['format']);
		$this->assertSame('bijlage', $results[1]['documentsoort']);
		$this->assertSame(2, $results[1]['position']);
	}//end testTheCatalogueListCarriesTheDocumentFacts()

	/**
	 * Without a slug the first catalogue that holds the publication gives the links.
	 *
	 * @return void
	 */
	public function testTheFederationListFindsTheCatalogue(): void {
		$this->catalogs->method('getCatalogSlugs')->willReturn(['other', 'woo']);
		$this->wooHoldsThePublication();

		$results = $this->documents->describe(response: $this->list(), catalogSlug: null, publicationId: 'pub-1')->getData()['results'];

		$this->assertSame('opencatalogi.publicDocument.show:woo/pub-1/42', $results[0]['metadataUrl']);
	}//end testTheFederationListFindsTheCatalogue()

	/**
	 * A publication no catalogue resolves still gets its document ids, without links or stored metadata.
	 *
	 * @return void
	 */
	public function testAnUnresolvedCatalogueGivesIdsWithoutLinks(): void {
		$this->catalogs->method('getCatalogSlugs')->willReturn([]);

		$results = $this->documents->describe(response: $this->list(), catalogSlug: null, publicationId: 'pub-1')->getData()['results'];

		$this->assertSame('42', $results[0]['documentId']);
		$this->assertArrayNotHasKey('metadataUrl', $results[0]);
		$this->assertArrayNotHasKey('documentsoort', $results[0]);
	}//end testAnUnresolvedCatalogueGivesIdsWithoutLinks()

	/**
	 * A remote answer and a refusal are passed through untouched.
	 *
	 * @return void
	 */
	public function testARemoteListOrARefusalIsUnchanged(): void {
		$this->catalogs->expects($this->never())->method('getCatalogSlugs');
		$remote = new JSONResponse(['results' => [['id' => 1]], 'sources' => ['https://elders.nl']]);
		$refused = new JSONResponse(['error' => 'Not Found'], 404);

		$this->assertSame([['id' => 1]], $this->documents->describe(response: $remote, catalogSlug: null, publicationId: 'x')->getData()['results']);
		$this->assertSame(['error' => 'Not Found'], $this->documents->describe(response: $refused, catalogSlug: 'woo', publicationId: 'x')->getData());
		$stale = new JSONResponse(['results' => [['id' => 2]]], 404);
		$this->assertSame([['id' => 2]], $this->documents->describe(response: $stale, catalogSlug: 'woo', publicationId: 'x')->getData()['results']);
	}//end testARemoteListOrARefusalIsUnchanged()

	/**
	 * A publication is live only between its publication moment and the end of its window.
	 *
	 * @return void
	 */
	public function testOnlyAPublishedPublicationIsLive(): void {
		$now = new DateTimeImmutable('2026-11-16T12:00:00Z');

		$this->assertTrue(DocumentFacts::isLive(publication: ['@self' => ['published' => '2026-11-01']], now: $now));
		$this->assertFalse(DocumentFacts::isLive(publication: ['@self' => ['published' => null]], now: $now));
		$this->assertFalse(DocumentFacts::isLive(publication: ['@self' => ['published' => '2026-12-01']], now: $now));
		$this->assertFalse(DocumentFacts::isLive(publication: ['@self' => ['published' => '2026-11-01', 'depublished' => '2026-11-10']], now: $now));
		$this->assertFalse(DocumentFacts::isLive(publication: ['@self' => ['published' => 'not a date']], now: $now));

		// On the lifecycle (REQ-PLC-002): the published state and its dates decide, not @self.
		$live = static fn (array $publication): bool => DocumentFacts::isLive(publication: $publication, now: $now);
		$this->assertTrue(condition: $live(['status' => 'published', 'publicationDate' => '2026-11-01', '@self' => ['published' => null]]));
		$this->assertFalse(condition: $live(['status' => 'approved', 'publicationDate' => '2026-11-01', '@self' => ['published' => '2026-11-01']]));
		$this->assertFalse(condition: $live(['status' => 'published', 'publicationDate' => '2026-12-01']));
		$this->assertFalse(condition: $live(['status' => 'published', 'publicationDate' => '2026-11-01', 'depublicationDate' => '2026-11-10']));
		$this->assertFalse(condition: $live(['status' => 'published']));
		$this->assertFalse(DocumentFacts::isLive(publication: [], now: $now));
	}//end testOnlyAPublishedPublicationIsLive()

	/**
	 * One document is found by its file id with its position in the stored order;
	 * an id the publication does not carry, or a withdrawn file, is not found.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function testOneDocumentIsFoundWithItsPositionInTheStoredOrder(): void {
		$publication = [
			'id' => 'pub-1',
			'status' => 'published',
			'publicationDate' => '2026-01-01',
			'attachmentOrder' => ['7', '42'],
		];
		$entity = new class($publication) {
			/**
			 * @param array<string, mixed> $data The serialisation.
			 */
			public function __construct(private array $data) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return $this->data;
			}
		};
		$this->catalogs->method('getCatalogBySlug')->willReturn(['slug' => 'woo']);
		$this->query->method('findObjectInCatalog')->willReturn($entity);

		$node = function (int $id): Node {
			$node = $this->createMock(originalClassName: Node::class);
			$node->method('getId')->willReturn($id);
			return $node;
		};
		$files = new class([$node(42), $node(7), $node(9)]) {
			/**
			 * @param array<int, Node> $nodes The publication's files.
			 */
			public function __construct(private array $nodes) {
			}

			/**
			 * @param string $object          The publication.
			 * @param bool   $sharedFilesOnly Only the shared files.
			 *
			 * @return array<int, Node>
			 */
			public function getFiles(string $object, bool $sharedFilesOnly): array {
				// Only shared files are public: a read of every file would leak unshared ones.
				if ($sharedFilesOnly === false) {
					throw new \LogicException('a public document read must ask for the shared files only');
				}

				return $this->nodes;
			}

			/**
			 * @param Node $node The file; file 9 was withdrawn.
			 *
			 * @return array<string, mixed>
			 */
			public function formatFile(Node $node): array {
				$id = $node->getId();
				$depublished = null;
				if ($id === 9) {
					$depublished = '2026-01-02';
				}

				return ['id' => $id, 'title' => 'file-' . $id, 'depublished' => $depublished];
			}
		};
		$lookup = $this->createMock(originalClassName: OpenRegisterLookup::class);
		$lookup->method('installedObjectService')->willReturn(new \stdClass());
		$lookup->method('installedService')->willReturn($files);
		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('url');
		$documents = new PublicDocuments(
			catalogs: $this->catalogs,
			query: $this->query,
			openRegister: $lookup,
			urls: $urls,
			mapper: $this->createMock(originalClassName: SitemapDocumentMapper::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		$found = $documents->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '42');
		$this->assertNotNull(actual: $found);
		$this->assertSame(expected: 'woo', actual: $found['slug']);
		$this->assertSame(expected: '42', actual: $found['document']['documentId']);
		$this->assertSame(expected: 2, actual: $found['document']['position']);
		$first = $documents->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '7');
		$this->assertSame(expected: 1, actual: $first['document']['position']);
		$this->assertNull(actual: $documents->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '99'));
		$this->assertNull(actual: $documents->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '9'));
	}//end testOneDocumentIsFoundWithItsPositionInTheStoredOrder()
	/**
	 * The service over a lookup answering `$objects`, with a logger and a mapper to inspect.
	 *
	 * @param object               $objects The ObjectService double.
	 * @param LoggerInterface|null $logger  The logger.
	 * @param SitemapDocumentMapper|null $mapper The DiWoo mapper.
	 *
	 * @return PublicDocuments
	 */
	private function over(object $objects, ?LoggerInterface $logger = null, ?SitemapDocumentMapper $mapper = null): PublicDocuments {
		$lookup = $this->createMock(originalClassName: OpenRegisterLookup::class);
		$lookup->method('installedObjectService')->willReturn($objects);
		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => $route . ':' . implode('/', $parameters)
		);

		return new PublicDocuments(
			catalogs: $this->catalogs,
			query: $this->query,
			openRegister: $lookup,
			urls: $urls,
			mapper: ($mapper ?? $this->createMock(originalClassName: SitemapDocumentMapper::class)),
			logger: ($logger ?? $this->createMock(originalClassName: LoggerInterface::class))
		);
	}//end over()

	/**
	 * The read runs as anonymous when the ObjectService offers it.
	 *
	 * @return void
	 */
	public function testTheReadRunsAsAnonymousWhenOffered(): void {
		$objects = new class {
			public int $calls = 0;

			/**
			 * @param callable $read The read.
			 *
			 * @return mixed
			 */
			public function runAsAnonymous(callable $read): mixed {
				$this->calls++;
				return $read();
			}
		};
		$this->catalogs->method('getCatalogBySlug')->willReturn(null);

		$this->assertNull(actual: $this->over(objects: $objects)->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '42'));
		$this->assertSame(expected: 1, actual: $objects->calls);
	}//end testTheReadRunsAsAnonymousWhenOffered()

	/**
	 * A read that throws is logged and answered as not found.
	 *
	 * @return void
	 */
	public function testAFailingReadIsLoggedAndNotFound(): void {
		$this->catalogs->method('getCatalogBySlug')->willThrowException(new \RuntimeException('register down'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'OpenCatalogi: a public document could not be read',
			['publication' => 'pub-1', 'document' => '42', 'error' => 'register down']
		);

		$this->assertNull(actual: $this->over(objects: new \stdClass(), logger: $logger)->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '42'));
	}//end testAFailingReadIsLoggedAndNotFound()

	/**
	 * A publication that is absent, or not live, has no public document.
	 *
	 * @return void
	 */
	public function testAnAbsentOrDraftPublicationHasNoDocument(): void {
		$this->catalogs->method('getCatalogBySlug')->willReturn(['slug' => 'woo']);
		$this->query->method('findObjectInCatalog')->willReturnOnConsecutiveCalls(null, new \stdClass());
		$documents = $this->over(objects: new \stdClass());

		$this->assertNull(actual: $documents->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '42'));
		// An entity without jsonSerialize reads as an empty, unpublished publication.
		$this->assertNull(actual: $documents->find(catalogSlug: 'woo', publicationId: 'pub-1', documentId: '42'));
	}//end testAnAbsentOrDraftPublicationHasNoDocument()

	/**
	 * A catalogue that cannot be resolved leaves the list without links, logged.
	 *
	 * @return void
	 */
	public function testAFailingCatalogueLookupLeavesTheListWithoutLinks(): void {
		$this->catalogs->method('getCatalogSlugs')->willThrowException(new \RuntimeException('no catalogues'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with(
			'OpenCatalogi: no catalogue resolved for the document links',
			['error' => 'no catalogues']
		);

		$results = $this->over(objects: new \stdClass(), logger: $logger)
			->describe(response: $this->list(), catalogSlug: null, publicationId: 'pub-1')->getData()['results'];

		$this->assertSame(expected: '42', actual: $results[0]['documentId']);
		$this->assertArrayNotHasKey(key: 'metadataUrl', array: $results[0]);
	}//end testAFailingCatalogueLookupLeavesTheListWithoutLinks()

	/**
	 * An entity whose serialisation is not an array gives no publication facts.
	 *
	 * @return void
	 */
	public function testANonArraySerialisationGivesNoPublicationFacts(): void {
		$entity = new class {
			/**
			 * @return string
			 */
			public function jsonSerialize(): string {
				return 'not an array';
			}
		};
		$this->catalogs->method('getCatalogBySlug')->willReturn(['slug' => 'woo']);
		$this->query->method('findObjectInCatalog')->willReturn($entity);

		$results = $this->over(objects: new \stdClass())
			->describe(response: $this->list(), catalogSlug: 'woo', publicationId: 'pub-1')->getData()['results'];

		$this->assertSame(expected: 'opencatalogi.publicDocument.show:woo/pub-1/42', actual: $results[0]['metadataUrl']);
		$this->assertArrayNotHasKey(key: 'documentsoort', array: $results[0]);
	}//end testANonArraySerialisationGivesNoPublicationFacts()

	/**
	 * The metadata view keeps the public keys and names the publication with its URL.
	 *
	 * @return void
	 */
	public function testTheMetadataNamesThePublication(): void {
		$found = [
			'publication' => ['@self' => ['id' => 'pub-1', 'name' => 'Besluit'], 'title' => 'ignored'],
			'document' => ['documentId' => '42', 'title' => 'besluit.pdf', 'secret' => 'internal'],
			'slug' => 'woo',
		];

		$metadata = $this->over(objects: new \stdClass())->metadata(found: $found);

		$this->assertSame(expected: '42', actual: $metadata['documentId']);
		$this->assertArrayNotHasKey(key: 'secret', array: $metadata);
		$this->assertSame(
			expected: ['id' => 'pub-1', 'title' => 'Besluit', 'url' => 'opencatalogi.publications.show:woo/pub-1'],
			actual: $metadata['publication']
		);

		$plain = $this->over(objects: new \stdClass())->metadata(
			found: ['publication' => ['id' => 'pub-2', 'title' => 'Plain'], 'document' => [], 'slug' => 'woo']
		);
		$this->assertSame(expected: ['id' => 'pub-2', 'title' => 'Plain', 'url' => 'opencatalogi.publications.show:woo/pub-2'], actual: $plain['publication']);
	}//end testTheMetadataNamesThePublication()

	/**
	 * The DiWoo view is the mapper's document, rooted and namespaced.
	 *
	 * @return void
	 */
	public function testTheDiwooViewIsRootedAtTheDocument(): void {
		$found = ['publication' => ['id' => 'pub-1'], 'document' => ['documentId' => '42'], 'slug' => 'woo'];
		$mapper = $this->createMock(originalClassName: SitemapDocumentMapper::class);
		$mapper->expects($this->once())->method('map')->with(['id' => 'pub-1'], ['documentId' => '42'])
			->willReturn(['diwoo:Document' => ['diwoo:DiWoo' => ['x' => 'y']]]);

		$xml = $this->over(objects: new \stdClass(), mapper: $mapper)->diwoo(found: $found);

		$this->assertSame(expected: 'diwoo:Document', actual: $xml['@root']);
		$this->assertSame(expected: ['xmlns:diwoo' => \OCA\OpenCatalogi\Service\StandardsVersionService::DIWOO_NAMESPACE], actual: $xml['@attributes']);
		$this->assertSame(expected: ['x' => 'y'], actual: $xml['diwoo:DiWoo']);
	}//end testTheDiwooViewIsRootedAtTheDocument()

	/**
	 * A file without an id gains no facts, a page without results or with a row that is
	 * no file is passed on, and a record whose own markers are no list is not live.
	 *
	 * @return void
	 */
	public function testOddFilesPagesAndMarkersArePassedOn(): void {
		$this->assertSame(['title' => 'zonder-id.pdf'], DocumentFacts::forFile(file: ['title' => 'zonder-id.pdf'], publication: ['documentsoort' => 'besluit']));
		$this->assertSame(['total' => 0], DocumentFacts::onPage(page: ['total' => 0], publication: [], links: null));
		$this->assertSame(['results' => ['not-a-file']], DocumentFacts::onPage(page: ['results' => ['not-a-file']], publication: [], links: null));
		$this->assertFalse(DocumentFacts::isLive(publication: ['@self' => 'published'], now: new DateTimeImmutable('2026-12-01T00:00:00+00:00')));
	}
}//end class
