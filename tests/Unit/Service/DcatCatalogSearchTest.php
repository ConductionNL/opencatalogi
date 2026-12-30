<?php

/**
 * Unit tests for DcatCatalogSearch.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Service\DcatCatalogSearch;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A catalogue's DCAT search stays inside its scope, fails closed on an empty one and never lists an unlisted publication.
 *
 * @covers \OCA\OpenCatalogi\Service\DcatCatalogSearch
 * @uses   \OCA\OpenCatalogi\Service\CallerScope
 * @uses   \OCA\OpenCatalogi\Service\Publication\UnlistedPublications
 */
final class DcatCatalogSearchTest extends TestCase {

	/**
	 * @var OpenRegisterLookup&MockObject
	 */
	private $lookup;

	/**
	 * @var ObjectService&MockObject
	 */
	private $objects;

	/**
	 * Fresh doubles for each test; the lookup hands out the object service and, optionally, a language service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->lookup = $this->createMock(OpenRegisterLookup::class);
		$this->objects = $this->getMockBuilder(ObjectService::class)->disableOriginalConstructor()->getMock();
	}//end setUp()

	/**
	 * Wire the lookup: the object service, and the given language service (null makes that lookup throw).
	 *
	 * @param object|null $languageService The language service, or null when absent.
	 *
	 * @return DcatCatalogSearch
	 */
	private function search(?object $languageService = null): DcatCatalogSearch {
		$this->lookup->method('installedService')->willReturnCallback(
			function (string $serviceId) use ($languageService): mixed {
				if ($serviceId === 'OCA\OpenRegister\Service\ObjectService') {
					return $this->objects;
				}

				if ($languageService === null) {
					throw new RuntimeException('not available');
				}

				return $languageService;
			}
		);

		return new DcatCatalogSearch($this->lookup);
	}//end search()

	/**
	 * A language service that records every switch of the all-translations flag.
	 *
	 * @return object
	 */
	private function recordingLanguageService(): object {
		return new class {
			/**
			 * @var list<bool>
			 */
			public array $calls = [];

			/**
			 * @param bool $value The flag.
			 *
			 * @return void
			 */
			public function setReturnAllTranslations(bool $value): void {
				$this->calls[] = $value;
			}//end setReturnAllTranslations()
		};
	}//end recordingLanguageService()

	/**
	 * An empty scope or uuid finds nothing and never queries.
	 *
	 * @return void
	 */
	public function testFindInScopeFailsClosedOnAnEmptyScopeOrUuid(): void {
		$this->objects->expects($this->never())->method('searchObjectsPaginated');
		$search = $this->search();

		$this->assertNull($search->findInScope(['registers' => [1], 'schemas' => [2]], ''));
		$this->assertNull($search->findInScope(['registers' => [], 'schemas' => [2]], 'u1'));
		$this->assertNull($search->findInScope(['registers' => [1], 'schemas' => []], 'u1'));
	}//end testFindInScopeFailsClosedOnAnEmptyScopeOrUuid()

	/**
	 * The search asks for one object by uuid inside the scope (its register and schema), under RBAC, and returns it.
	 *
	 * @return void
	 */
	public function testFindInScopeReturnsThePublicationCarryingTheUuid(): void {
		$this->objects->expects($this->once())->method('searchObjectsPaginated')
			->with(
				$this->callback(fn (array $query): bool => $query['_ids'] === ['u1'] && $query['_limit'] === 1 && $query['_page'] === 1 && $query['@self'] === ['register' => 1, 'schema' => 2]),
				true,
				false
			)->willReturn(['results' => [
				['@self' => ['uuid' => 'other'], 'title' => 'Other'],
				['@self' => ['uuid' => 'u1'], 'title' => 'Wanted'],
			]]);

		$found = $this->search()->findInScope(['registers' => [1], 'schemas' => [2]], 'u1');

		$this->assertSame('Wanted', $found['title']);
	}//end testFindInScopeReturnsThePublicationCarryingTheUuid()

	/**
	 * A result that is not the asked uuid is never returned; the id field stands in when there is no self block.
	 *
	 * @return void
	 */
	public function testFindInScopeFailsClosedOnAForeignResult(): void {
		$this->objects->method('searchObjectsPaginated')->willReturn(['results' => [['id' => 'different', 'title' => 'x']]]);

		$this->assertNull($this->search()->findInScope(['registers' => [1], 'schemas' => [2]], 'u1'));
	}//end testFindInScopeFailsClosedOnAForeignResult()

	/**
	 * The id field is read when a publication has no self uuid, and no results at all gives null.
	 *
	 * @return void
	 */
	public function testFindInScopeReadsTheIdWhenThereIsNoSelfUuid(): void {
		$this->objects->method('searchObjectsPaginated')->willReturnOnConsecutiveCalls(
			['results' => [['id' => 'u1', 'title' => 'By id']]],
			[]
		);
		$search = $this->search();

		$this->assertSame('By id', $search->findInScope(['registers' => [1], 'schemas' => [2]], 'u1')['title']);
		$this->assertNull($search->findInScope(['registers' => [1], 'schemas' => [2]], 'u1'));
	}//end testFindInScopeReadsTheIdWhenThereIsNoSelfUuid()

	/**
	 * An empty scope gives an empty page and never a register-wide search.
	 *
	 * @return void
	 */
	public function testSearchCatalogPageFailsClosedOnAnEmptyScope(): void {
		$this->objects->expects($this->never())->method('searchObjectsPaginated');
		$search = $this->search();

		$this->assertSame(['results' => [], 'next' => null], $search->searchCatalogPage(['registers' => [], 'schemas' => [2]], 1));
		$this->assertSame(['results' => [], 'next' => null], $search->searchCatalogPage(['registers' => [1], 'schemas' => []], 1));
	}//end testSearchCatalogPageFailsClosedOnAnEmptyScope()

	/**
	 * The page query stays in the scope's register and schema, is newest first, under RBAC, and the page carries no unlisted publication.
	 *
	 * @return void
	 */
	public function testSearchCatalogPageIsNewestFirstAndLeavesOutUnlisted(): void {
		$this->objects->expects($this->once())->method('searchObjectsPaginated')
			->with(
				$this->callback(fn (array $query): bool => $query['_page'] === 3 && $query['_order']['updated'] === 'desc' && $query['@self'] === ['register' => 1, 'schema' => 2]),
				true,
				false
			)->willReturn(['results' => [['id' => 'a'], ['id' => 'b', 'unlisted' => true]], 'total' => 2]);

		$page = $this->search()->searchCatalogPage(['registers' => [1], 'schemas' => [2]], 3);

		$this->assertSame(['a'], array_column($page['results'], 'id'));
		$this->assertSame(1, $page['total']);
	}//end testSearchCatalogPageIsNewestFirstAndLeavesOutUnlisted()

	/**
	 * Every translation is requested for the search and the flag is reset afterwards.
	 *
	 * @return void
	 */
	public function testSearchCatalogPageAsksForAllTranslationsAndResetsTheFlag(): void {
		$language = $this->recordingLanguageService();
		$this->objects->method('searchObjectsPaginated')->willReturn(['results' => []]);

		$this->search($language)->searchCatalogPage(['registers' => [1], 'schemas' => [2]], 1);

		$this->assertSame([true, false], $language->calls);
	}//end testSearchCatalogPageAsksForAllTranslationsAndResetsTheFlag()

	/**
	 * The flag is reset even when the search throws.
	 *
	 * @return void
	 */
	public function testSearchCatalogPageResetsTheFlagWhenTheSearchFails(): void {
		$language = $this->recordingLanguageService();
		$this->objects->method('searchObjectsPaginated')->willThrowException(new RuntimeException('boom'));
		$search = $this->search($language);

		try {
			$search->searchCatalogPage(['registers' => [1], 'schemas' => [2]], 1);
			$this->fail('The search failure should reach the caller');
		} catch (RuntimeException $exception) {
			$this->assertSame('boom', $exception->getMessage());
		}

		$this->assertSame([true, false], $language->calls);
	}//end testSearchCatalogPageResetsTheFlagWhenTheSearchFails()

	/**
	 * Without a language service the feed stays in the source language and still answers.
	 *
	 * @return void
	 */
	public function testSearchCatalogPageWorksWithoutALanguageService(): void {
		$this->objects->method('searchObjectsPaginated')->willReturn(['results' => [['id' => 'a']]]);

		$page = $this->search()->searchCatalogPage(['registers' => [1], 'schemas' => [2]], 1);

		$this->assertSame(['a'], array_column($page['results'], 'id'));
	}//end testSearchCatalogPageWorksWithoutALanguageService()

	/**
	 * A language service that cannot switch translations is ignored.
	 *
	 * @return void
	 */
	public function testSearchCatalogPageIgnoresAServiceThatCannotSwitchTranslations(): void {
		$this->objects->method('searchObjectsPaginated')->willReturn(['results' => [['id' => 'a']]]);

		$page = $this->search(new \stdClass())->searchCatalogPage(['registers' => [1], 'schemas' => [2]], 1);

		$this->assertSame(['a'], array_column($page['results'], 'id'));
	}//end testSearchCatalogPageIgnoresAServiceThatCannotSwitchTranslations()
}//end class
