<?php

/**
 * The publication a write is about, or the answer that refuses it.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/open-data-table-query-and-dictionary/specs/open-data-tables/spec.md#requirement-an-editor-publishes-a-csv-attachment-as-a-table-req-odt-001
 */

declare(strict_types=1);

namespace Unit\Controller;

use OCA\OpenCatalogi\Contract\OpenRegisterLookupInterface;
use OCA\OpenCatalogi\Controller\PublicationWriteGuard;
use OCA\OpenCatalogi\Service\Publication\PublicationRights;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Controller\PublicationWriteGuard
 */
class PublicationWriteGuardTest extends TestCase {

	/**
	 * A guard over a user, a publication lookup and an update right.
	 *
	 * @param bool        $signedIn Whether a user is signed in.
	 * @param mixed       $found    What the object service answers, or an exception to throw.
	 * @param bool|null   $mayUpdate The update right, null when it must not be asked.
	 *
	 * @return PublicationWriteGuard
	 */
	private function guardWith(bool $signedIn, mixed $found, ?bool $mayUpdate): PublicationWriteGuard {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $this->createMock(IUser::class) : null);

		$objects = new class ($found) {

			public function __construct(private mixed $found) {
			}//end __construct()

			public function find(mixed ...$args): mixed {
				if ($this->found instanceof \Throwable) {
					throw $this->found;
				}

				return $this->found;
			}//end find()
		};

		$registers = $this->createMock(OpenRegisterLookupInterface::class);
		$registers->method('registerConfiguration')->willReturn(['register' => 'r', 'schema' => 's']);
		$registers->method('objectService')->willReturn($objects);

		$rights = $this->createMock(PublicationRights::class);
		if ($mayUpdate === null) {
			$rights->expects($this->never())->method('mayUpdate');
		} else {
			$rights->method('mayUpdate')->willReturn($mayUpdate);
		}

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new PublicationWriteGuard($registers, $rights, $session, $l10n);
	}//end guardWith()

	/**
	 * Nobody signed in is a 401 and the publication is not even looked up.
	 *
	 * @return void
	 */
	public function testNotSignedInIsUnauthorised(): void {
		[$publication, $refusal] = $this->guardWith(false, new \stdClass(), null)->guard('p-1');

		$this->assertNull($publication);
		$this->assertSame(401, $refusal->getStatus());
		$this->assertSame(['error' => 'not-logged-in'], $refusal->getData());
	}//end testNotSignedInIsUnauthorised()

	/**
	 * A missing publication, a failing lookup and a non-object answer are all the same 404.
	 *
	 * @return void
	 */
	public function testMissingOrUnreadablePublicationIsNotFound(): void {
		foreach ([null, new \RuntimeException('no access'), 'text'] as $found) {
			[$publication, $refusal] = $this->guardWith(true, $found, null)->guard('p-1');

			$this->assertNull($publication);
			$this->assertSame(404, $refusal->getStatus());
			$this->assertSame('not-found', $refusal->getData()['error']);
			$this->assertSame('Publication not found', $refusal->getData()['message']);
		}
	}//end testMissingOrUnreadablePublicationIsNotFound()

	/**
	 * A readable publication the user may not update is a 403.
	 *
	 * @return void
	 */
	public function testReadableWithoutUpdateRightIsForbidden(): void {
		[$publication, $refusal] = $this->guardWith(true, new \stdClass(), false)->guard('p-1');

		$this->assertNull($publication);
		$this->assertSame(403, $refusal->getStatus());
		$this->assertSame(['error' => 'forbidden'], $refusal->getData());
	}//end testReadableWithoutUpdateRightIsForbidden()

	/**
	 * A publication the user may update comes back with no refusal.
	 *
	 * @return void
	 */
	public function testUpdatablePublicationIsReturned(): void {
		$found = new \stdClass();

		[$publication, $refusal] = $this->guardWith(true, $found, true)->guard('p-1');

		$this->assertSame($found, $publication);
		$this->assertNull($refusal);
	}//end testUpdatablePublicationIsReturned()
}//end class
