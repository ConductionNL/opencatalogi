<?php

/**
 * Tests for the portal endpoint actions and the shared dossier read.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-dossier-belongs-to-one-resident-and-answers-404-to-everyone-else-req-ccol-001
 */

declare(strict_types=1);

namespace Unit\Controller;

require_once __DIR__ . '/../Service/Portal/FakePortalObjectStore.php';
require_once __DIR__ . '/../Portal/PortalAssertionVerifierTest.php';

use OCA\OpenCatalogi\Controller\PortalCollectionController;
use OCA\OpenCatalogi\Controller\PortalSavedSearchController;
use OCA\OpenCatalogi\Controller\SharedCollectionController;
use OCA\OpenCatalogi\Portal\PortalAssertionVerifier;
use OCA\OpenCatalogi\Service\Portal\CitizenCollectionService;
use OCA\OpenCatalogi\Service\Portal\CollectionShareService;
use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCA\OpenCatalogi\Service\Portal\SavedSearchService;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Unit\Portal\PortalAssertionVerifierTest;
use Unit\Service\Portal\FakePortalObjectStore;

/**
 * Tests for PortalCollectionController and SharedCollectionController.
 */
class PortalCollectionControllerTest extends TestCase {

	private const SECRET = 'a-dedicated-secret-of-enough-length';

	private const PUB = 'aaaaaaaa-0000-4000-8000-000000000001';

	private FakePortalObjectStore $store;

	private CitizenCollectionService $collections;

	private CollectionShareService $shares;

	protected function setUp(): void {
		$this->store = new FakePortalObjectStore();
		$this->store->publication(self::PUB, 'Besluit windpark');
		$linker = $this->createMock(PublicationLinker::class);
		$linker->method('url')->willReturn('https://example.org/p');
		$this->collections = new CitizenCollectionService(store: $this->store, linker: $linker, logger: new NullLogger());
		$this->shares = new CollectionShareService(store: $this->store, linker: $linker);
	}

	/**
	 * A controller for a request with these params and assertion header.
	 *
	 * @param array<string, mixed> $params The params.
	 * @param string|null $header The X-Portal-Subject header.
	 *
	 * @return PortalCollectionController
	 */
	private function controller(array $params, ?string $header): PortalCollectionController {
		return new PortalCollectionController(
			appName: 'opencatalogi',
			request: $this->request(params: $params, header: $header),
			verifier: new PortalAssertionVerifier(secretOverride: self::SECRET),
			collections: $this->collections,
			shares: $this->shares,
			logger: new NullLogger()
		);
	}

	/**
	 * A saved-search controller for a request.
	 *
	 * @param array<string, mixed> $params The params.
	 * @param string|null $header The X-Portal-Subject header.
	 *
	 * @return PortalSavedSearchController
	 */
	private function searches(array $params, ?string $header): PortalSavedSearchController {
		return new PortalSavedSearchController(
			appName: 'opencatalogi',
			request: $this->request(params: $params, header: $header),
			verifier: new PortalAssertionVerifier(secretOverride: self::SECRET),
			searches: new SavedSearchService(store: $this->store, categories: new \Unit\Support\ServedCategories()),
			logger: new NullLogger()
		);
	}

	/**
	 * A request with params and the assertion header.
	 *
	 * @param array<string, mixed> $params The params.
	 * @param string|null $header The X-Portal-Subject header.
	 *
	 * @return IRequest
	 */
	private function request(array $params, ?string $header): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null) => ($params[$name] ?? $default));
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => ($name === 'X-Portal-Subject' ? (string)$header : ''));

		return $request;
	}

	public function testWithoutAValidAssertionTheAnswerIs401(): void {
		foreach ([null, 'garbage', PortalAssertionVerifierTest::mint(secret: 'another-secret-long-enough-here')] as $header) {
			$response = $this->controller(['title' => 'x', 'publication' => self::PUB], $header)->addItem();
			$this->assertSame(401, $response->getStatus());
		}

		$this->assertSame([], ($this->store->objects['collection'] ?? []));
	}

	public function testTheAssertedSubjectOwnsTheNewDossier(): void {
		$response = $this->controller(['title' => 'Windpark', 'publication' => self::PUB, 'owner' => 'intruder'], PortalAssertionVerifierTest::mint(['sub' => 'subject-9']))->addItem();

		$this->assertSame(201, $response->getStatus());
		$id = $response->getData()['id'];
		$this->assertSame('subject-9', $this->store->objects['collection'][$id]['owner']);
	}

	public function testAnotherSubjectGets404AndBadInputGets422(): void {
		$made = $this->controller(['title' => 'Windpark', 'publication' => self::PUB], PortalAssertionVerifierTest::mint(['sub' => 'subject-1']))->addItem()->getData();

		$foreign = $this->controller(['collection' => $made['id']], PortalAssertionVerifierTest::mint(['sub' => 'subject-2']));
		$this->assertSame(404, $foreign->view()->getStatus());
		$this->assertSame(404, $foreign->share()->getStatus());
		$this->assertSame(404, $foreign->delete()->getStatus());

		$bad = $this->controller(['publication' => self::PUB], PortalAssertionVerifierTest::mint());
		$this->assertSame(422, $bad->addItem()->getStatus());
	}

	/**
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-shared-dossier-shows-only-what-is-public-now-and-a-revoked-link-answers-404-req-ccol-005
	 */
	public function testTheSharedLinkWorksWithoutSignInAndStopsWhenRevoked(): void {
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$made = $this->controller(['title' => 'Windpark', 'publication' => self::PUB], $owner)->addItem()->getData();
		$share = $this->controller(['collection' => $made['id']], $owner)->share()->getData();
		$this->assertSame('/index.php/apps/portaliq/site?route=/gedeeld-dossier/' . $share['token'], $share['link']);
		$this->assertSame('/index.php/apps/opencatalogi/api/collections/shared/' . $share['token'], $share['url']);

		$removed = $this->controller(['collection' => $made['id'], 'itemId' => $made['items'][0]['id']], PortalAssertionVerifierTest::mint(['sub' => 'subject-2']))->removeItem();
		$this->assertSame(404, $removed->getStatus());

		$shared = new SharedCollectionController(appName: 'opencatalogi', request: $this->createMock(IRequest::class), shares: $this->shares, logger: new NullLogger());
		$response = $shared->show(token: $share['token']);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('no-store', $response->getHeaders()['Cache-Control']);
		$this->assertCount(1, $response->getData()['items']);

		$this->controller(['collection' => $made['id']], $owner)->unshare();
		$this->assertSame(404, $shared->show(token: $share['token'])->getStatus());
	}

	/**
	 * @spec openspec/changes/citizen-collections/specs/citizen-collections/spec.md#requirement-a-resident-removes-items-and-writes-notes-req-ccol-003
	 */
	public function testTheOwnerWritesANoteOnAnItemAndAnotherSubjectGets404(): void {
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$made = $this->controller(['title' => 'Windpark', 'publication' => self::PUB], $owner)->addItem()->getData();
		$itemId = $made['items'][0]['id'];

		$noted = $this->controller(['collection' => $made['id'], 'itemId' => $itemId, 'note' => 'Lees paragraaf 3'], $owner)->note();
		$this->assertSame(200, $noted->getStatus());
		$this->assertSame('Lees paragraaf 3', $this->store->objects['collection'][$made['id']]['items'][0]['note']);

		$foreign = $this->controller(['collection' => $made['id'], 'itemId' => $itemId, 'note' => 'x'], PortalAssertionVerifierTest::mint(['sub' => 'subject-2']))->note();
		$this->assertSame(404, $foreign->getStatus());
		$this->assertSame('Lees paragraaf 3', $this->store->objects['collection'][$made['id']]['items'][0]['note']);
	}

	private const PUB_TWO = 'aaaaaaaa-0000-4000-8000-000000000002';

	/**
	 * Make a dossier "Windpark" holding two public publications, owned by subject-1.
	 *
	 * @return array<string, mixed> The dossier as the owner sees it.
	 */
	private function dossierWithTwoItems(): array {
		$this->store->publication(self::PUB_TWO, 'Vergunning windpark');
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$made = $this->controller(['title' => 'Windpark', 'publication' => self::PUB], $owner)->addItem()->getData();
		return $this->controller(['collection' => $made['id'], 'publication' => self::PUB_TWO], $owner)->addItem()->getData();
	}

	public function testAResidentAddsToANewDossierAndOwnsItsOnlyItem(): void {
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$made = $this->controller(['title' => 'Windpark', 'publication' => self::PUB], $owner)->addItem();

		$this->assertSame(201, $made->getStatus());
		$stored = $this->store->objects['collection'][$made->getData()['id']];
		$this->assertSame('Windpark', $stored['title']);
		$this->assertSame('subject-1', $stored['owner']);
		$this->assertCount(1, $stored['items']);
		$this->assertSame(self::PUB, $stored['items'][0]['publication']);
		$this->assertSame('resident', $stored['items'][0]['addedBy']);
	}

	public function testAPublicationThatIsNotPublicYetIsRefusedAndNothingIsWritten(): void {
		$this->store->publication(self::PUB_TWO, 'Morgen', '+1 day');
		$response = $this->controller(['title' => 'Windpark', 'publication' => self::PUB_TWO], PortalAssertionVerifierTest::mint(['sub' => 'subject-1']))->addItem();

		$this->assertSame(404, $response->getStatus());
		$this->assertSame([], ($this->store->objects['collection'] ?? []));
	}

	public function testTheOwnerOpensADossierWithBothItems(): void {
		$dossier = $this->dossierWithTwoItems();
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$this->controller(['collection' => $dossier['id'], 'itemId' => $dossier['items'][0]['id'], 'note' => 'Lees dit eerst'], $owner)->note();

		$view = $this->controller(['collection' => $dossier['id']], $owner)->view();

		$this->assertSame(200, $view->getStatus());
		$this->assertCount(2, $view->getData()['items']);
		$this->assertSame('Lees dit eerst', $view->getData()['items'][0]['note']);
	}

	public function testRemovingTheFirstItemLeavesOnlyTheSecond(): void {
		$dossier = $this->dossierWithTwoItems();
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$second = $dossier['items'][1]['id'];

		$removed = $this->controller(['collection' => $dossier['id'], 'itemId' => $dossier['items'][0]['id']], $owner)->removeItem();

		$this->assertSame(200, $removed->getStatus());
		$items = $this->store->objects['collection'][$dossier['id']]['items'];
		$this->assertCount(1, $items);
		$this->assertSame($second, $items[0]['id']);
	}

	public function testADepublishedItemStaysInTheOwnersViewAsNotPublic(): void {
		$dossier = $this->dossierWithTwoItems();
		$this->store->objects['publication'][self::PUB_TWO]['depublicationDate'] = gmdate('c', strtotime('-1 day'));

		$view = $this->controller(['collection' => $dossier['id']], PortalAssertionVerifierTest::mint(['sub' => 'subject-1']))->view();

		$items = $view->getData()['items'];
		$this->assertCount(2, $items);
		$this->assertTrue($items[0]['public']);
		$this->assertFalse($items[1]['public']);
		$this->assertSame('Vergunning windpark', $items[1]['title']);
	}

	public function testADepublishedItemDisappearsFromTheSharedViewWhichHasNoOwner(): void {
		$dossier = $this->dossierWithTwoItems();
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$share = $this->controller(['collection' => $dossier['id']], $owner)->share()->getData();
		$this->store->objects['publication'][self::PUB_TWO]['depublicationDate'] = gmdate('c', strtotime('-1 day'));

		$shared = new SharedCollectionController(appName: 'opencatalogi', request: $this->createMock(IRequest::class), shares: $this->shares, logger: new NullLogger());
		$response = $shared->show(token: $share['token']);

		$this->assertSame(200, $response->getStatus());
		$this->assertCount(1, $response->getData()['items']);
		$this->assertSame('Besluit windpark', $response->getData()['items'][0]['title']);
		$this->assertArrayNotHasKey('owner', $response->getData());
	}

	public function testPortaliqListsAllItemsOfADossierWithTheDepublishedOneNotPublic(): void {
		$dossier = $this->dossierWithTwoItems();
		$this->store->objects['publication'][self::PUB_TWO]['depublicationDate'] = gmdate('c', strtotime('-1 day'));

		$items = $this->collections->itemList(collectionId: $dossier['id']);

		$this->assertCount(2, $items);
		$this->assertTrue($items[0]['public']);
		$this->assertFalse($items[1]['public']);
	}

	public function testSaveAndPauseASearch(): void {
		$owner = PortalAssertionVerifierTest::mint(['sub' => 'subject-1']);
		$saved = $this->searches(['title' => 'Windpark', 'query' => ['text' => 'windpark']], $owner)->save();
		$this->assertSame(201, $saved->getStatus());

		$id = $saved->getData()['id'];
		$this->assertSame(404, $this->searches(['savedSearch' => $id], PortalAssertionVerifierTest::mint(['sub' => 'subject-2']))->pause()->getStatus());
		$this->assertSame(200, $this->searches(['savedSearch' => $id], $owner)->pause()->getStatus());
		$this->assertFalse($this->store->objects['savedSearch'][$id]['active']);

		$this->assertSame(404, $this->searches(['savedSearch' => $id], PortalAssertionVerifierTest::mint(['sub' => 'subject-2']))->delete()->getStatus());
		$this->assertSame(200, $this->searches(['savedSearch' => $id], $owner)->delete()->getStatus());
		$this->assertSame([], $this->store->objects['savedSearch']);
	}
	/**
	 * A share store that fails for another reason answers 500 and logs why,
	 * without leaking the reason to the reader.
	 */
	public function testASharedDossierThatFailsToLoadAnswers500AndIsLogged(): void {
		$shares = $this->createMock(\OCA\OpenCatalogi\Contract\CollectionShareServiceInterface::class);
		$shares->method('shared')->with('tok-1')->willThrowException(new \RuntimeException('store down'));
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('OpenCatalogi: shared dossier failed', ['reason' => 'store down']);

		$response = (new SharedCollectionController(appName: 'opencatalogi', request: $this->createMock(IRequest::class), shares: $shares, logger: $logger))
			->show(token: 'tok-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'failed'], $response->getData());
	}

	/**
	 * An action that fails for an unexpected reason answers 500 and logs why;
	 * a non-scalar parameter reaches the service as an empty string.
	 */
	public function testAFailingActionAnswers500AndANonScalarParamIsEmpty(): void {
		$collections = $this->createMock(\OCA\OpenCatalogi\Contract\CitizenCollectionServiceInterface::class);
		$collections->expects($this->once())->method('view')->with('subject-1', '')->willThrowException(new \RuntimeException('store down'));
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('OpenCatalogi: portal action failed', ['reason' => 'store down']);

		$controller = new PortalCollectionController(
			appName: 'opencatalogi',
			request: $this->request(params: ['collection' => ['not', 'a', 'string']], header: PortalAssertionVerifierTest::mint(['sub' => 'subject-1'])),
			verifier: new PortalAssertionVerifier(secretOverride: self::SECRET),
			collections: $collections,
			shares: $this->shares,
			logger: $logger
		);

		$response = $controller->view();
		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'failed'], $response->getData());
	}
}
