<?php

/**
 * Tests for the controller traits that answer a refusal and the visitor's language.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Contract\VisitorLanguageInterface;
use OCA\OpenCatalogi\Controller\AnswersInTheVisitorsLanguage;
use OCA\OpenCatalogi\Controller\AnswersRefusals;
use OCA\OpenCatalogi\Exception\RequestRefusedException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Controller\AnswersRefusals
 * @covers \OCA\OpenCatalogi\Controller\AnswersInTheVisitorsLanguage
 * @uses \OCA\OpenCatalogi\Exception\RequestRefusedException
 */
class ControllerAnswerTraitsTest extends TestCase {

	/**
	 * A controller-shaped user of both traits.
	 *
	 * @param IRequest|null $request The request.
	 *
	 * @return object
	 */
	private static function controller(?IRequest $request = null): object {
		return new class($request) {
			use AnswersRefusals;
			use AnswersInTheVisitorsLanguage;

			/**
			 * @param IRequest|null $request The request.
			 */
			public function __construct(public ?IRequest $request) {
			}

			/**
			 * The message for a refusal code.
			 *
			 * @param string $error The code.
			 *
			 * @return string
			 */
			protected function refusalMessage(string $error): string {
				return 'message for ' . $error;
			}

			/**
			 * @param callable $step The step.
			 *
			 * @return JSONResponse
			 */
			public function answer(callable $step): JSONResponse {
				return $this->answerOrRefuse($step);
			}

			/**
			 * @param PublicationQueryServiceInterface|null $service The query service.
			 *
			 * @return void
			 */
			public function negotiate(?PublicationQueryServiceInterface $service): void {
				$this->negotiateVisitorLanguage($service);
			}

			/**
			 * @param Response $response The response.
			 * @param PublicationQueryServiceInterface|null $service The query service.
			 *
			 * @return Response
			 */
			public function headers(Response $response, ?PublicationQueryServiceInterface $service): Response {
				return $this->withVisitorLanguageHeaders($response, $service);
			}
		};
	}//end controller()

	/**
	 * A step that answers is returned as a 200 JSON response with its data.
	 *
	 * @return void
	 */
	public function testAnAnsweringStepIsReturnedAsIs(): void {
		$response = self::controller()->answer(static fn (): array => ['id' => 'p1']);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['id' => 'p1'], $response->getData());
	}//end testAnAnsweringStepIsReturnedAsIs()

	/**
	 * A refused step answers its code, the controller's message for it and its status.
	 *
	 * @return void
	 */
	public function testARefusedStepAnswersItsCodeMessageAndStatus(): void {
		$response = self::controller()->answer(
			static function (): array {
				throw new RequestRefusedException(error: 'not_approved', status: 409);
			}
		);

		$this->assertSame(409, $response->getStatus());
		$this->assertSame(['error' => 'not_approved', 'message' => 'message for not_approved'], $response->getData());
	}//end testARefusedStepAnswersItsCodeMessageAndStatus()

	/**
	 * Any other failure is not swallowed.
	 *
	 * @return void
	 */
	public function testAnotherFailureIsNotSwallowed(): void {
		$this->expectException(\LogicException::class);
		self::controller()->answer(
			static function (): array {
				throw new \LogicException('bug');
			}
		);
	}//end testAnotherFailureIsNotSwallowed()

	/**
	 * The visitor's query and Accept-Language are handed to the language negotiation, and its headers reach the response.
	 *
	 * @return void
	 */
	public function testTheVisitorsLanguageIsNegotiatedAndAnswered(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['_lang' => 'en']);
		$request->server = ['HTTP_ACCEPT_LANGUAGE' => 'nl-NL,nl;q=0.9'];

		$language = $this->createMock(VisitorLanguageInterface::class);
		$language->expects($this->once())->method('applyVisitorLanguage')
			->with(['_lang' => 'en'], 'nl-NL,nl;q=0.9')
			->willReturn('en');
		$language->method('languageHeaders')->willReturn(['Content-Language' => 'en', 'Vary' => 'Accept-Language']);
		$service = $this->createMock(PublicationQueryServiceInterface::class);
		$service->method('getVisitorLanguage')->willReturn($language);

		$controller = self::controller($request);
		$controller->negotiate($service);
		$response = $controller->headers(new Response(), $service);

		$this->assertSame('en', $response->getHeaders()['Content-Language']);
		$this->assertSame('Accept-Language', $response->getHeaders()['Vary']);
	}//end testTheVisitorsLanguageIsNegotiatedAndAnswered()

	/**
	 * Without a query service nothing is negotiated and the response is left as it is.
	 *
	 * @return void
	 */
	public function testWithoutAQueryServiceTheResponseIsUnchanged(): void {
		$request = $this->createMock(IRequest::class);
		$request->server = [];
		$controller = self::controller($request);
		$response = new Response();
		$before = $response->getHeaders();

		$controller->negotiate(null);

		$this->assertSame($response, $controller->headers($response, null));
		$this->assertSame($before, $response->getHeaders());
	}//end testWithoutAQueryServiceTheResponseIsUnchanged()

	/**
	 * A request without an Accept-Language header negotiates with an empty one.
	 *
	 * @return void
	 */
	public function testAMissingAcceptLanguageIsEmpty(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);
		$request->server = [];
		$language = $this->createMock(VisitorLanguageInterface::class);
		$language->expects($this->once())->method('applyVisitorLanguage')->with([], '')->willReturn('nl');
		$service = $this->createMock(PublicationQueryServiceInterface::class);
		$service->method('getVisitorLanguage')->willReturn($language);

		self::controller($request)->negotiate($service);
	}//end testAMissingAcceptLanguageIsEmpty()
}//end class
