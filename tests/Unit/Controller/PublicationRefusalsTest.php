<?php

/**
 * PublicationRefusalsTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Controller;

use OCA\OpenCatalogi\Contract\PublicationStateServiceInterface;
use OCA\OpenCatalogi\Controller\PublicationRefusals;
use OCA\OpenCatalogi\Service\Publication\PublishRight;
use OCP\AppFramework\Http;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A caller who may not do something with a publication.
 */
class RefusalsNotAuthorizedException extends RuntimeException {

}//end class

/**
 * The refusals a publication endpoint answers with: their status, error code and message.
 */
#[CoversClass(PublicationRefusals::class)]
final class PublicationRefusalsTest extends TestCase {

	/**
	 * The refusals over a translator that fills in its parameters.
	 *
	 * @return PublicationRefusals
	 */
	private function refusals(): PublicationRefusals {
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			callback: static fn (string $text, array $parameters=[]): string => vsprintf(format: $text, values: $parameters)
		);

		return new PublicationRefusals(l10n: $l10n);
	}//end refusals()

	/**
	 * Forbidden is a 403 saying the publication may not be changed.
	 *
	 * @return void
	 */
	public function testForbidden(): void {
		$response = $this->refusals()->forbidden();

		$this->assertSame(expected: Http::STATUS_FORBIDDEN, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'forbidden', 'message' => 'You may not change this publication.'], actual: $response->getData());
	}//end testForbidden()

	/**
	 * A caller outside the publishers group gets a 403 that names the group.
	 *
	 * @return void
	 */
	public function testNotAPublisherNamesTheGroup(): void {
		$response = $this->refusals()->notAPublisher();

		$this->assertSame(expected: Http::STATUS_FORBIDDEN, actual: $response->getStatus());
		$this->assertSame(expected: 'not-a-publisher', actual: $response->getData()['error']);
		$this->assertSame(expected: PublishRight::GROUP, actual: $response->getData()['group']);
		$this->assertSame(
			expected: 'Only members of the group '.PublishRight::GROUP.' may publish or withdraw a publication.',
			actual: $response->getData()['message']
		);
	}//end testNotAPublisherNamesTheGroup()

	/**
	 * A missing publication is a 404 and a publication in the wrong state a 409 that names the state.
	 *
	 * @return void
	 */
	public function testNotFoundAndConflict(): void {
		$notFound = $this->refusals()->notFound();
		$conflict = $this->refusals()->conflict(state: 'draft');

		$this->assertSame(expected: Http::STATUS_NOT_FOUND, actual: $notFound->getStatus());
		$this->assertSame(expected: ['error' => 'not-found'], actual: $notFound->getData());
		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $conflict->getStatus());
		$this->assertSame(expected: ['error' => 'wrong-state', 'state' => 'draft'], actual: $conflict->getData());
	}//end testNotFoundAndConflict()

	/**
	 * A withdrawal without a reason is a 400 asking for it.
	 *
	 * @return void
	 */
	public function testReasonMissing(): void {
		$response = $this->refusals()->reasonMissing();

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'reason-missing', 'message' => 'Say why it is being withdrawn.'], actual: $response->getData());
	}//end testReasonMissing()

	/**
	 * A refusal by authorisation (any exception named NotAuthorizedException) is the forbidden answer.
	 *
	 * @return void
	 */
	public function testRefusedByAuthorisationIsForbidden(): void {
		$response = $this->refusals()->refused(e: new RefusalsNotAuthorizedException('internal detail'));

		$this->assertSame(expected: Http::STATUS_FORBIDDEN, actual: $response->getStatus());
		$this->assertSame(expected: 'forbidden', actual: $response->getData()['error']);
		$this->assertStringNotContainsString(needle: 'internal detail', haystack: (string) json_encode($response->getData()));
	}//end testRefusedByAuthorisationIsForbidden()

	/**
	 * Any other refusal is a 400 'not-saved' carrying the exception's message.
	 *
	 * @return void
	 */
	public function testAnyOtherRefusalIsNotSaved(): void {
		$response = $this->refusals()->refused(e: new RuntimeException('Title is required.'));

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'not-saved', 'message' => 'Title is required.'], actual: $response->getData());
	}//end testAnyOtherRefusalIsNotSaved()

	/**
	 * When the record of a withdrawal could not be stored the answer is a 503 that still says it was taken down.
	 *
	 * @return void
	 */
	public function testUnstoredSaysItWasTakenDown(): void {
		$response = $this->refusals()->unstored();

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(
			expected: [
				'state'   => PublicationStateServiceInterface::STATE_WITHDRAWN,
				'error'   => 'depublication-unstored',
				'message' => 'It was taken down, but the record of why could not be stored.',
			],
			actual: $response->getData()
		);
	}//end testUnstoredSaysItWasTakenDown()
}//end class
