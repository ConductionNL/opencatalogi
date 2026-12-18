<?php

/**
 * Unit tests for AgentToolAnswer: how the search and file answers of the agent tools read a controller response.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/opencatalogi-mcp-adoption/specs/mcp-tool-surface/spec.md#requirement-catalog-scoped-search-survives-as-a-curated-service-tool-req-004
 */

declare(strict_types=1);

namespace Unit\Service\Publication;

use OCA\OpenCatalogi\Service\Publication\AgentToolAnswer;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\TestCase;

/**
 * A failed search, a body without a result list and a body without a total.
 *
 * @covers \OCA\OpenCatalogi\Service\Publication\AgentToolAnswer
 */
class AgentToolAnswerTest extends TestCase {

	/**
	 * The search the tests ask.
	 *
	 * @var array{catalog: string, query: string, limit: int}
	 */
	private const SEARCH = ['catalog' => 'woo', 'query' => 'besluit', 'limit' => 2];

	/**
	 * A server error from index() is an internal error, not invalid arguments.
	 *
	 * @return void
	 */
	public function testAServerErrorIsAnInternalError(): void {
		$answer = AgentToolAnswer::searchAnswer(search: self::SEARCH, response: new JSONResponse(['error' => 'boom'], 503));

		$this->assertSame(['error' => ['code' => 'internal_error', 'message' => 'Failed to search publications.']], $answer);
	}//end testAServerErrorIsAnInternalError()

	/**
	 * A client error from index() is an invalid-arguments refusal.
	 *
	 * @return void
	 */
	public function testAClientErrorIsInvalidArguments(): void {
		$answer = AgentToolAnswer::searchAnswer(search: self::SEARCH, response: new JSONResponse([], 400));

		$this->assertSame('invalid_arguments', $answer['error']['code']);
	}//end testAClientErrorIsInvalidArguments()

	/**
	 * A body without a result list answers no publications and a total of zero.
	 *
	 * @return void
	 */
	public function testABodyWithoutResultsAnswersNoRows(): void {
		$answer = AgentToolAnswer::searchAnswer(search: self::SEARCH, response: new JSONResponse(['results' => 'not a list']));

		$this->assertSame(
			['success' => true, 'catalog' => 'woo', 'query' => 'besluit', 'publications' => [], 'total' => 0],
			$answer
		);
	}//end testABodyWithoutResultsAnswersNoRows()

	/**
	 * Without a numeric total the answer counts all rows, while the list is capped at the limit.
	 *
	 * @return void
	 */
	public function testWithoutATotalTheRowsAreCounted(): void {
		$answer = AgentToolAnswer::searchAnswer(
			search: self::SEARCH,
			response: new JSONResponse(['results' => ['x' => ['id' => 'a'], 'y' => ['id' => 'b'], 'z' => ['id' => 'c']], 'total' => '3'])
		);

		$this->assertSame([['id' => 'a'], ['id' => 'b']], $answer['publications']);
		$this->assertSame(3, $answer['total']);
	}//end testWithoutATotalTheRowsAreCounted()

	/**
	 * A stated total wins over the row count.
	 *
	 * @return void
	 */
	public function testAStatedTotalWins(): void {
		$answer = AgentToolAnswer::filesAnswer(publication: 'p1', response: new JSONResponse(['results' => [['id' => 1]], 'total' => 40]));

		$this->assertSame(['success' => true, 'publication' => 'p1', 'files' => [['id' => 1]], 'total' => 40], $answer);
	}//end testAStatedTotalWins()

	/**
	 * A file lookup answers not_found on 404 and an internal error on any other failure.
	 *
	 * @return void
	 */
	public function testFileLookupFailures(): void {
		$this->assertSame('not_found', AgentToolAnswer::filesAnswer(publication: 'p1', response: new JSONResponse([], 404))['error']['code']);
		$this->assertSame(AgentToolAnswer::filesFailed(), AgentToolAnswer::filesAnswer(publication: 'p1', response: new JSONResponse([], 500)));
	}//end testFileLookupFailures()
}//end class
