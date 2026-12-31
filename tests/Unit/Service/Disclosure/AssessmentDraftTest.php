<?php

/**
 * A new assessment is waiting, with the file type taken from the document's bytes.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-woo-document-queue-consumes-the-openregister-deck-leaf
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure;

use OCA\OpenCatalogi\Service\Disclosure\AssessmentDraft;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\FileFacts;
use OCP\Files\File;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AssessmentDraft::class)]
final class AssessmentDraftTest extends TestCase {

	/**
	 * A draft whose signed-in user is "anna" and whose reference resolves to the given file.
	 *
	 * @param File|null      $file  What the reference resolves to.
	 * @param FileFacts|null $facts The file facts, or null for none.
	 *
	 * @return AssessmentDraft
	 */
	private function draft(?File $file, ?FileFacts $facts): AssessmentDraft {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('anna');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$publications = $this->createMock(BatchPublicationWriter::class);
		$publications->method('resolve')->with('ref-1', 'anna')->willReturn($file);

		return new AssessmentDraft(publications: $publications, userSession: $session, fileFacts: $facts);
	}//end draft()

	public function testADocumentStartsWaitingToBeAssessedWithTheCallersTypeWhenNoFactsAreAvailable(): void {
		$draft = $this->draft(file: null, facts: null)->forDocument(
			document: ['documentReference' => 'ref-1', 'fileName' => 'a.pdf', 'fileType' => 'application/pdf'],
			caseReference: 'case-9'
		);

		self::assertSame('ref-1', $draft['documentReference']);
		self::assertSame('a.pdf', $draft['fileName']);
		self::assertSame('application/pdf', $draft['fileType']);
		self::assertArrayNotHasKey('fileTypeClaimed', $draft);
		self::assertSame('te_beoordelen', $draft['assessment']);
		self::assertSame('case-9', $draft['caseReference']);
		self::assertSame([], $draft['weigeringsgronden']);
	}//end testADocumentStartsWaitingToBeAssessedWithTheCallersTypeWhenNoFactsAreAvailable()

	public function testTheDocumentIdStandsInForAMissingReference(): void {
		$draft = $this->draft(file: null, facts: null)->forDocument(document: ['id' => 'ref-1'], caseReference: 'c');

		self::assertSame('ref-1', $draft['documentReference']);
		self::assertSame('', $draft['fileName']);
		self::assertSame('', $draft['fileType']);
	}//end testTheDocumentIdStandsInForAMissingReference()

	public function testTheTypeComesFromTheBytesAndADifferentClaimIsKeptAsTheClaim(): void {
		$file  = $this->createMock(File::class);
		$facts = $this->createMock(FileFacts::class);
		$facts->method('mimeTypeOf')->with($file)->willReturn('application/pdf');
		$draft = $this->draft(file: $file, facts: $facts);

		$claimedOther = $draft->forDocument(document: ['documentReference' => 'ref-1', 'fileType' => 'text/plain'], caseReference: 'c');
		self::assertSame('application/pdf', $claimedOther['fileType']);
		self::assertSame('text/plain', $claimedOther['fileTypeClaimed']);

		$claimedSame = $draft->forDocument(document: ['documentReference' => 'ref-1', 'fileType' => 'application/pdf'], caseReference: 'c');
		self::assertSame('application/pdf', $claimedSame['fileType']);
		self::assertArrayNotHasKey('fileTypeClaimed', $claimedSame);
	}//end testTheTypeComesFromTheBytesAndADifferentClaimIsKeptAsTheClaim()

	public function testAFileThatCannotBeFoundGivesNoTypeAndKeepsTheClaim(): void {
		$facts = $this->createMock(FileFacts::class);
		$facts->expects(self::never())->method('mimeTypeOf');

		$draft = $this->draft(file: null, facts: $facts)->forDocument(
			document: ['documentReference' => 'ref-1', 'fileType' => 'text/plain'],
			caseReference: 'c'
		);

		self::assertSame('', $draft['fileType']);
		self::assertSame('text/plain', $draft['fileTypeClaimed']);
	}//end testAFileThatCannotBeFoundGivesNoTypeAndKeepsTheClaim()
}//end class
