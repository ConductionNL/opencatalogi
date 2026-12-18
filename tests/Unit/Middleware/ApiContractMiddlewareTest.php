<?php

/**
 * Unit tests for the API contract middleware.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Middleware
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://www.OpenCatalogi.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Middleware;

use OCA\OpenCatalogi\Http\TombstoneResponse;
use OCA\OpenCatalogi\Middleware\ApiContractMiddleware;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pins the `API-Version` header and the problem details shape of API errors.
 *
 * @covers \OCA\OpenCatalogi\Middleware\ApiContractMiddleware
 * @uses \OCA\OpenCatalogi\Middleware\Support\ApiPathAliases
 * @uses \OCA\OpenCatalogi\Middleware\Support\StandardProtocolPaths
 * @uses \OCA\OpenCatalogi\Http\TombstoneResponse
 */
class ApiContractMiddlewareTest extends TestCase {

	/**
	 * Run the middleware for a request on the given path.
	 *
	 * @param string|false $path     The request path info.
	 * @param Response     $response The controller response.
	 *
	 * @return Response The decorated response.
	 */
	private function decorate(string|false $path, Response $response): Response {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getPathInfo')->willReturn($path);
		$request->method('getRequestUri')->willReturn('/index.php'.(string) $path.'?q=1');
		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.2.3');

		return (new ApiContractMiddleware(request: $request, appManager: $appManager))
			->afterController(controller: null, methodName: 'any', response: $response);
	}//end decorate()

	/**
	 * A successful API response carries the installed version and keeps its body.
	 *
	 * @return void
	 */
	public function testApiResponseCarriesTheVersionHeader(): void {
		$response = $this->decorate(path: '/apps/opencatalogi/api/things', response: new JSONResponse(data: ['id' => 1]));

		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
		$this->assertSame(expected: ['id' => 1], actual: $response->getData());
		$this->assertSame(expected: 'application/json; charset=utf-8', actual: $this->headersOf(response: $response)['Content-Type']);
	}//end testApiResponseCarriesTheVersionHeader()

	/**
	 * A page response outside the API is left alone.
	 *
	 * @return void
	 */
	public function testNonApiResponseIsUntouched(): void {
		$response = $this->decorate(path: '/apps/opencatalogi/', response: new JSONResponse(data: ['error' => 'x'], statusCode: 404));

		$this->assertArrayNotHasKey(key: 'API-Version', array: $this->headersOf(response: $response));
		$this->assertSame(expected: ['error' => 'x'], actual: $response->getData());

		$missing = $this->decorate(path: false, response: new JSONResponse(data: []));
		$this->assertArrayNotHasKey(key: 'API-Version', array: $this->headersOf(response: $missing));
	}//end testNonApiResponseIsUntouched()

	/**
	 * A JSON error becomes problem details and keeps the members it had.
	 *
	 * @return void
	 */
	public function testJsonErrorBecomesProblemDetails(): void {
		$response = $this->decorate(
			path: '/apps/opencatalogi/api/things/7',
			response: new JSONResponse(data: ['error' => 'Thing not found'], statusCode: 404)
		);

		$expected = [
			'type'   => 'about:blank',
			'title'  => 'Not Found',
			'status' => 404,
			'detail' => 'Thing not found',
			'error'  => 'Thing not found',
		];
		$this->assertSame(expected: $expected, actual: $response->getData());
		$this->assertSame(expected: ApiContractMiddleware::PROBLEM_CONTENT_TYPE, actual: $this->headersOf(response: $response)['Content-Type']);
		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
	}//end testJsonErrorBecomesProblemDetails()

	/**
	 * `message` is used as detail when there is no `detail`, and an unknown status still gets a title.
	 *
	 * @return void
	 */
	public function testMessageIsUsedAsDetailAndUnknownStatusHasATitle(): void {
		$response = $this->decorate(
			path: '/apps/opencatalogi/api/things',
			response: new JSONResponse(data: ['message' => 'Teapot', 'error' => 'ignored'], statusCode: 418)
		);

		$data = $response->getData();
		$this->assertSame(expected: 'Error', actual: $data['title']);
		$this->assertSame(expected: 'Teapot', actual: $data['detail']);
		$this->assertSame(expected: 418, actual: $data['status']);
	}//end testMessageIsUsedAsDetailAndUnknownStatusHasATitle()

	/**
	 * A body that uses a problem member for something else, or is a list, keeps its shape.
	 *
	 * @return void
	 */
	public function testConflictingOrListBodiesAreLeftAlone(): void {
		$conflict = $this->decorate(
			path: '/apps/opencatalogi/api/things',
			response: new JSONResponse(data: ['status' => 'error', 'message' => 'No'], statusCode: 400)
		);
		$this->assertSame(expected: ['status' => 'error', 'message' => 'No'], actual: $conflict->getData());
		$this->assertSame(expected: 'application/json; charset=utf-8', actual: $this->headersOf(response: $conflict)['Content-Type']);

		$list = $this->decorate(path: '/apps/opencatalogi/api/things', response: new JSONResponse(data: ['a', 'b'], statusCode: 400));
		$this->assertSame(expected: ['a', 'b'], actual: $list->getData());
	}//end testConflictingOrListBodiesAreLeftAlone()

	/**
	 * A tombstone keeps exactly its body: no problem `title` where the officer showed none (REQ-PWA-002).
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/specs/publications/spec.md#requirement-a-withdrawn-publication-answers-with-a-tombstone-about-the-withdrawal-req-pwa-002
	 *
	 * @return void
	 */
	public function testATombstoneKeepsExactlyItsBody(): void {
		$tombstone = ['id' => 'pub-1', 'withdrawnAt' => '2026-11-24T10:00:00+00:00', 'publicReason' => 'Gepubliceerd in strijd met de AVG'];
		$response = $this->decorate(path: '/apps/opencatalogi/api/publications/pub-1', response: new TombstoneResponse(tombstone: $tombstone));

		$this->assertSame(expected: 410, actual: $response->getStatus());
		$this->assertSame(expected: $tombstone, actual: $response->getData());
		$this->assertSame(expected: 'application/json; charset=utf-8', actual: $this->headersOf(response: $response)['Content-Type']);
		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
	}//end testATombstoneKeepsExactlyItsBody()

	/**
	 * A body that already is problem details is kept, and an empty body gets the members.
	 *
	 * @return void
	 */
	public function testExistingProblemAndEmptyBodies(): void {
		$problem = ['type' => 'about:blank', 'title' => 'Forbidden', 'status' => 403, 'detail' => 'No access'];
		$kept    = $this->decorate(path: '/apps/opencatalogi/api/things', response: new JSONResponse(data: $problem, statusCode: 403));
		$this->assertSame(expected: $problem, actual: $kept->getData());

		$empty = $this->decorate(path: '/apps/opencatalogi/api/things', response: new JSONResponse(data: [], statusCode: 500));
		$this->assertSame(expected: ['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500], actual: $empty->getData());
	}//end testExistingProblemAndEmptyBodies()

	/**
	 * A non-JSON error response gets the header but no body rewrite.
	 *
	 * @return void
	 */
	public function testNonJsonErrorOnlyGetsTheHeader(): void {
		$response = $this->decorate(path: '/apps/opencatalogi/api/files', response: new DataDisplayResponse(data: 'gone', statusCode: 410));

		$this->assertSame(expected: '1.2.3', actual: $this->headersOf(response: $response)['API-Version']);
		$this->assertSame(expected: 'gone', actual: $response->getData());
	}//end testNonJsonErrorOnlyGetsTheHeader()

	/**
	 * An unversioned API path keeps answering and names its `/api/v1/` successor.
	 *
	 * @return void
	 */
	public function testUnversionedPathAnnouncesItsSuccessor(): void {
		$response = $this->decorate(path: '/apps/opencatalogi/api/things/7/parts', response: new JSONResponse(data: ['id' => 7]));
		$headers  = $this->headersOf(response: $response);

		$this->assertSame(expected: ['id' => 7], actual: $response->getData());
		$this->assertSame(expected: '@1794441600', actual: $headers['Deprecation']);
		$this->assertSame(expected: '</index.php/apps/opencatalogi/api/v1/things/7/parts>; rel="successor-version"', actual: $headers['Link']);
	}//end testUnversionedPathAnnouncesItsSuccessor()

	/**
	 * When the request URI does not contain the path info, the successor link
	 * carries no front-controller prefix.
	 *
	 * @return void
	 */
	public function testSuccessorLinkWithoutPathInTheUriHasNoPrefix(): void {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getPathInfo')->willReturn('/apps/opencatalogi/api/things/7');
		$request->method('getRequestUri')->willReturn('/rewritten/elsewhere');
		$appManager = $this->createMock(originalClassName: IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.2.3');

		$response = (new ApiContractMiddleware(request: $request, appManager: $appManager))
			->afterController(controller: null, methodName: 'any', response: new JSONResponse(data: []));
		$headers  = $this->headersOf(response: $response);

		$this->assertSame(expected: '</apps/opencatalogi/api/v1/things/7>; rel="successor-version"', actual: $headers['Link']);
	}//end testSuccessorLinkWithoutPathInTheUriHasNoPrefix()

	/**
	 * A versioned API path is not deprecated, and still carries the version.
	 *
	 * @return void
	 */
	public function testVersionedPathIsNotDeprecated(): void {
		$headers = $this->headersOf(response: $this->decorate(path: '/apps/opencatalogi/api/v1/things/7', response: new JSONResponse(data: [])));

		$this->assertSame(expected: '1.2.3', actual: $headers['API-Version']);
		$this->assertArrayNotHasKey(key: 'Deprecation', array: $headers);
		$this->assertArrayNotHasKey(key: 'Link', array: $headers);
	}//end testVersionedPathIsNotDeprecated()

	/**
	 * A path that speaks a protocol defined elsewhere keeps the version header and
	 * problem details it already had, and is not marked deprecated.
	 *
	 * @param string $path A standard protocol path.
	 *
	 * @return void
	 */
	#[DataProvider('standardProtocolPaths')]
	public function testStandardProtocolPathKeepsItsBehaviour(string $path): void {
		$response = $this->decorate(path: $path, response: new JSONResponse(data: ['error' => 'x'], statusCode: 400));
		$headers  = $this->headersOf(response: $response);
		$data     = $response->getData();

		$this->assertSame(expected: '1.2.3', actual: $headers['API-Version']);
		$this->assertSame(expected: ApiContractMiddleware::PROBLEM_CONTENT_TYPE, actual: $headers['Content-Type']);
		$this->assertSame(expected: 400, actual: $data['status']);
		$this->assertSame(expected: 'x', actual: $data['error']);
		$this->assertArrayNotHasKey(key: 'Deprecation', array: $headers);
		$this->assertArrayNotHasKey(key: 'Link', array: $headers);
	}//end testStandardProtocolPathKeepsItsBehaviour()

	/**
	 * Standard protocol paths: sitemaps, robots.txt, DCAT, feeds and federation.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function standardProtocolPaths(): array {
		return [
			'sitemap'    => ['/apps/opencatalogi/api/woo/sitemaps/1'],
			'robots.txt' => ['/apps/opencatalogi/api/robots.txt'],
			'dcat'       => ['/apps/opencatalogi/api/catalogs/woo/dcat'],
			'feed'       => ['/apps/opencatalogi/api/feeds/publications'],
			'federation' => ['/apps/opencatalogi/api/federation/publications'],
		];
	}//end standardProtocolPaths()

	/**
	 * The headers a response set, read without the server container that
	 * Response::getHeaders() needs.
	 *
	 * @param Response $response The response.
	 *
	 * @return array<string,string> The headers by name.
	 */
	private function headersOf(Response $response): array {
		$property = new ReflectionProperty(Response::class, 'headers');

		return $property->getValue($response);
	}//end headersOf()
}//end class
