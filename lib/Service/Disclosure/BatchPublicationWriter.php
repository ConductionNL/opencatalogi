<?php

/**
 * OpenCatalogi Woo Batch Publication Writer.
 *
 * Turns a published Woo batch into a real publication (hydra
 * `woo-citizen-journey`, C6): one `publication` with `publicationKind:
 * actief`, and every disclosable document attached to it as a published file
 * (`attachments-are-files`). Before this, publishing a batch only wrote a
 * summary onto the batch object and nothing became public.
 *
 * Every document is resolved to a Nextcloud file before anything is written.
 * A reference is a file id, an absolute Nextcloud path (`/alice/files/x.pdf`)
 * or a path in the files of the batch's creator. One that resolves to nothing,
 * or to a folder, stops the publish with its name.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Disclosure
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Disclosure;

use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCA\OpenCatalogi\Service\Publication\DocumentReferenceResolver;
use OCA\OpenCatalogi\Service\Publication\PublicationFileAttacher;
use OCA\OpenCatalogi\Service\Publication\RedactedValues;
use OCA\OpenCatalogi\Service\Publication\RedactionVerdict;
use OCA\OpenCatalogi\Service\Publication\SystemPublicationStore;
use OCA\OpenCatalogi\Service\Redaction\RedactionLogs;
use OCA\OpenCatalogi\Service\WooCategory;
use OCP\Files\File;
use RuntimeException;
use Throwable;

/**
 * Creates the publication of a Woo batch and attaches its documents.
 *
 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
 */
class BatchPublicationWriter {

	/**
	 * The register and schema of a publication.
	 */
	public const REGISTER = 'publication';

	public const SCHEMA = 'publication';

	/**
	 * Constructor.
	 *
	 * @param DocumentReferenceResolver $documents Resolves document references to files.
	 * @param SystemPublicationStore    $store     Makes the publication and publishes it.
	 * @param PublicationFileAttacher   $attacher  Attaches each document as a published file.
	 * @param PublicationLinker         $linker    The public link to the publication.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function __construct(
		private readonly DocumentReferenceResolver $documents,
		private readonly SystemPublicationStore $store,
		private readonly PublicationFileAttacher $attacher,
		private readonly PublicationLinker $linker,
	) {
	}//end __construct()

	/**
	 * The documents of a batch that may be published: every `openbaar` one as
	 * it is, every `deels_openbaar` one as its redacted version. `niet_openbaar`
	 * stays out.
	 *
	 * @param array<int, array<string, mixed>> $assessments The batch's assessments.
	 *
	 * @return array<int, array<string, string>>
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.2b
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function listings(array $assessments): array {
		$publishable = array_values(
			array_filter(
				$assessments,
				static fn (array $a): bool => in_array(self::text(row: $a, key: 'assessment'), ['openbaar', 'deels_openbaar'], true)
			)
		);

		return array_map(fn (array $assessment): array => $this->listingOf(assessment: $assessment), $publishable);
	}//end listings()

	/**
	 * The listing of one publishable assessment; a partly public one carries
	 * only its verified redacted document and the redaction's facts.
	 *
	 * @param array<string, mixed> $assessment The assessment.
	 *
	 * @return array<string, mixed> The listing.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function listingOf(array $assessment): array {
		$listing = [
			'title' => self::text(row: $assessment, key: 'fileName'),
			'assessment' => self::text(row: $assessment, key: 'assessment'),
			'document' => self::text(row: $assessment, key: 'documentReference'),
		];
		if ($listing['assessment'] !== 'deels_openbaar') {
			return $listing;
		}

		return $this->withRedaction(listing: $listing, assessment: $assessment);
	}//end listingOf()

	/**
	 * A partly public listing: the verified redacted version replaces the
	 * original, with the redaction's status, hash, verdicts and log state.
	 *
	 * @param array<string, mixed> $listing    The listing with the original document.
	 * @param array<string, mixed> $assessment The assessment.
	 *
	 * @return array<string, mixed> The listing.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function withRedaction(array $listing, array $assessment): array {
		// Only the verified redacted version, never the original.
		$listing['original'] = $listing['document'];
		$listing['document'] = self::text(row: $assessment, key: 'anonymizedDocument');
		$listing['redactionStatus'] = self::text(row: $assessment, key: 'redactionStatus');
		$listing['redactionHash'] = self::text(row: $assessment, key: 'anonymizedDocumentHash');
		// Only the verdict, so the publish gate can require it clean (REQ-WRT-002).
		$listing['redactionVerdict'] = (new RedactionVerdict(verification: ($assessment['redactionVerification'] ?? null)))->verdict();
		// Only whether the log may carry a publish; its values stay on the assessment.
		$listing['redactionLogState'] = (new RedactionLogs())->state(log: ($assessment['redactionLog'] ?? null));
		$listing['redactionVerifiedBy'] = self::text(row: $assessment, key: 'redactionVerifiedBy');
		// Whether the redacted file keeps searchable text, and a scan's second verdict (REQ-WRT-003).
		$listing['redactionText'] = ($assessment['redactionText'] ?? null);
		// In memory only, so the published copy can be verified again; it serialises without its values.
		$listing['redaction'] = new RedactedValues(
			redactionLog: ($assessment['redactionLog'] ?? null),
			verification: ($assessment['redactionVerification'] ?? null)
		);

		return $listing;
	}//end withRedaction()

	/**
	 * Resolve every document, refusing the publish when one cannot be found.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents ({title, document}).
	 * @param string $owner The batch's creator.
	 *
	 * @return array<int, File> The files, in the listings' order.
	 *
	 * @throws RuntimeException Naming every document that cannot be found.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function resolveAll(array $listings, string $owner): array {
		return $this->documents->resolveAll(listings: $listings, owner: $owner);
	}//end resolveAll()

	/**
	 * One document reference as a file, or null.
	 *
	 * @param string $reference A file id, an absolute path, or a path in the owner's files.
	 * @param string $owner The batch's creator.
	 *
	 * @return File|null
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function resolve(string $reference, string $owner): ?File {
		return $this->documents->resolve(reference: $reference, owner: $owner);
	}//end resolve()

	/**
	 * Create the batch's publication and attach its documents.
	 *
	 * Every document is found first, so a missing one stops the publish before
	 * anything is written. On a failure part way, `keepProgress` stores the
	 * batch with the publication and the files attached so far (its status
	 * unchanged), so publishing again continues instead of making a second
	 * publication.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $now The moment of publishing.
	 * @param callable $keepProgress Stores the batch with its progress.
	 *
	 * @return array{id: string, url: string, wooCategory: string, attached: array<int, string>, embeddedTitles: array<string, mixed>}
	 *
	 * @throws RuntimeException When a document is missing or an attachment fails.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-the-approval-gate-stays-and-a-missing-document-stops-the-publish-req-wbp-002
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.2b
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	public function publishDocuments(array $batch, array $listings, string $now, callable $keepProgress): array {
		$files = $this->resolveAll(listings: $listings, owner: self::text(row: $batch, key: 'createdBy'));
		$publication = $this->publication(batch: $batch, now: $now);
		return $this->attachTo(
			publication: $publication,
			run: ['batch' => $batch, 'listings' => $listings, 'files' => $files, 'keepProgress' => $keepProgress]
		);
	}//end publishDocuments()

	/**
	 * Attach every resolved file to the publication, keeping progress on the batch, and answer the summary.
	 *
	 * @param array<string, mixed> $publication The stored publication.
	 * @param array<string, mixed> $run         The batch, its listings, one file per listing and the progress keeper (`keepProgress`).
	 *
	 * @return array<string, mixed> The publication summary: id, url, wooCategory, attached and embeddedTitles.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function attachTo(array $publication, array $run): array {
		$batch = $run['batch'];
		$keepProgress = $run['keepProgress'];

		$progress = $this->attacher->attachAll(
			publication: $publication,
			documents: $this->documentsOf(run: $run),
			progress: self::progressOf(batch: $batch, publicationId: $publication['id']),
			onFailure: static function (array $progress) use ($batch, $keepProgress): void {
				$batch['wooPublication'] = array_merge((array)($batch['wooPublication'] ?? []), $progress);
				unset($batch['documentSummary']);
				$keepProgress($batch);
			}
		);

		return $this->attachedSummary(publication: ['id' => $publication['id'], 'batch' => $batch], progress: $progress);
	}//end attachTo()

	/**
	 * The documents to attach: one file per listing, in order, each with its listing's redaction.
	 *
	 * @param array<string, mixed> $run The batch run: its listings and one file per listing.
	 *
	 * @return array<int, array{file: mixed, redaction: mixed}> The documents, in listing order.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function documentsOf(array $run): array {
		// One file per listing, in order, or resolveAll() threw.
		$listings = array_values($run['listings']);
		$documents = [];
		foreach ($run['files'] as $index => $file) {
			$documents[] = ['file' => $file, 'redaction' => ($listings[$index]['redaction'] ?? null)];
		}

		return $documents;
	}//end documentsOf()

	/**
	 * The publication summary after its documents were attached.
	 *
	 * @param array{id: mixed, batch: array<string, mixed>} $publication The stored publication's id and its batch.
	 * @param array<string, mixed>                          $progress    The attach progress: attached and embeddedTitles.
	 *
	 * @return array<string, mixed> The summary: id, url, wooCategory, attached and embeddedTitles.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function attachedSummary(array $publication, array $progress): array {
		return [
			'id' => $publication['id'],
			'url' => $this->url(id: $publication['id']),
			'wooCategory' => $this->category(batch: $publication['batch']),
			'attached' => $progress['attached'],
			'embeddedTitles' => $progress['embeddedTitles'],
		];
	}//end attachedSummary()

	/**
	 * How far an earlier attempt got: the publication, the files attached and the titles written into them.
	 *
	 * @param array<string, mixed> $batch         The batch.
	 * @param string               $publicationId The publication the documents are attached to.
	 *
	 * @return array{publication: string, attached: array<int, string>, embeddedTitles: array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 */
	private static function progressOf(array $batch, string $publicationId): array {
		return [
			'publication' => $publicationId,
			'attached' => array_values(array_map('strval', (array)($batch['wooPublication']['attached'] ?? []))),
			'embeddedTitles' => (array)($batch['wooPublication']['embeddedTitles'] ?? []),
		];
	}//end progressOf()

	/**
	 * Create the batch's publication, or take the one an earlier attempt made.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param string $now The moment of publishing.
	 *
	 * @return array{id: string, entity: mixed, title: string}
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function publication(array $batch, string $now): array {
		$earlier = $this->store->find(id: (string)($batch['wooPublication']['publication'] ?? ''));
		if ($earlier !== null) {
			try {
				return $this->store->publish(record: $earlier, now: $now);
			} catch (Throwable) {
				// It cannot be published any more: make a new one below.
			}
		}

		return $this->store->publish(record: $this->store->create(properties: $this->payload(batch: $batch)), now: $now);
	}//end publication()

	/**
	 * The publication a batch becomes.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/tasks.md#task-1.1
	 */
	public function payload(array $batch): array {
		$caseReference = self::text(row: $batch, key: 'caseReference');
		$title = self::titleOf(batch: $batch, caseReference: $caseReference);

		$payload = [
			'title' => $title,
			'summary' => self::summaryOf(batch: $batch, title: $title),
			'description' => self::descriptionOf(batch: $batch, title: $title, caseReference: $caseReference),
			'wooCategory' => $this->category(batch: $batch),
			'publicationKind' => 'actief',
		];

		return ($payload + self::optionalFields(batch: $batch, caseReference: $caseReference));
	}//end payload()

	/**
	 * The publication's title: the batch's own, else a generated one from the case reference.
	 *
	 * @param array<string, mixed> $batch         The batch.
	 * @param string               $caseReference The batch's case reference.
	 *
	 * @return string
	 */
	private static function titleOf(array $batch, string $caseReference): string {
		$title = trim(self::text(row: $batch, key: 'title'));
		if ($title === '') {
			$title = trim('Woo-publicatie ' . $caseReference);
		}

		return $title;
	}//end titleOf()

	/**
	 * The fields a publication only carries when the batch has them.
	 *
	 * @param array<string, mixed> $batch         The batch.
	 * @param string               $caseReference The batch's case reference.
	 *
	 * @return array<string, string>
	 */
	private static function optionalFields(array $batch, string $caseReference): array {
		$fields = [];
		if ($caseReference !== '') {
			$fields['caseReference'] = $caseReference;
		}

		$organisation = self::organisationOf(batch: $batch);
		if ($organisation !== '') {
			$fields['organization'] = $organisation;
		}

		return $fields;
	}//end optionalFields()

	/**
	 * The summary the publication gets: the batch's own, else its title, cut to the schema's 255 characters.
	 *
	 * The publication schema requires a summary from `in_review` on (REQ-PRP-001), and a batch publication is
	 * created `approved`, so it always carries one.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param string $title The publication's title.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/tasks.md#task-1.1
	 */
	private static function summaryOf(array $batch, string $title): string {
		$summary = trim(self::text(row: $batch, key: 'summary'));
		if ($summary === '') {
			$summary = $title;
		}

		return mb_substr($summary, 0, 255);
	}//end summaryOf()

	/**
	 * The description the publication gets: the batch's own, else one naming the decision and its case.
	 *
	 * Written in Dutch like the title fallback above: it is the public record's text, not the officer's interface.
	 *
	 * @param array<string, mixed> $batch The batch.
	 * @param string $title The publication's title.
	 * @param string $caseReference The batch's case reference, empty when it has none.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/tasks.md#task-1.1
	 */
	private static function descriptionOf(array $batch, string $title, string $caseReference): string {
		$description = trim(self::text(row: $batch, key: 'description'));
		if ($description !== '') {
			return mb_substr($description, 0, 2555);
		}

		$description = 'Besluit en openbaar gemaakte documenten: ' . rtrim($title, '.') . '.';
		if ($caseReference !== '') {
			$description .= ' Zaak ' . $caseReference . '.';
		}

		return mb_substr($description, 0, 2555);
	}//end descriptionOf()

	/**
	 * The organisation the publication names: the batch's own property, else the organisation OpenRegister
	 * recorded on the batch. Empty when neither is known, so OpenRegister's refusal names the missing field.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/tasks.md#task-1.1
	 */
	private static function organisationOf(array $batch): string {
		foreach ([($batch['organization'] ?? null), ($batch['@self']['organisation'] ?? null)] as $candidate) {
			if (is_string($candidate) === true && trim($candidate) !== '') {
				return trim($candidate);
			}
		}

		return '';
	}//end organisationOf()

	/**
	 * The batch's information category when the category registry serves it, else the Woo request category.
	 *
	 * The registry holds the value-list members the vocabulary register answers
	 * and the categories an operator added, so a batch filed under an
	 * operator-added category keeps it. Without a readable registry the batch is
	 * filed under the Woo request category, as for an unknown one.
	 *
	 * @param array<string, mixed> $batch The batch.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/tasks.md#task-2.3
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function category(array $batch): string {
		return $this->store->servedCategory(code: self::text(row: $batch, key: 'wooCategory'), fallback: WooCategory::WOO_REQUEST);
	}//end category()

	/**
	 * Attach one file to the publication, write the official title into the
	 * attached copy, and publish it.
	 *
	 * The batch's documents reach this only after the publish gate passed
	 * (`DocumentRedactor::assertPublishable()` in WooService::publishBatch()).
	 * The title goes into the copy OpenRegister made for the publication, never
	 * into the officer's own document, so a verified redacted file keeps its
	 * hash and stays the exact prefix of the published PDF.
	 *
	 * @param array{id: string, entity: mixed, title?: string} $publication The publication.
	 * @param File $file The document.
	 * @param RedactedValues|null $redaction For a redacted document, what the verifier checks the copy with
	 *                                      its title against; null otherwise.
	 *
	 * @return array<string, mixed>|null What was written into the copy (`embeddedTitle`), null without a writer.
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 * @spec openspec/changes/archive/2026-11-25-publication-withdrawal-aftercare/tasks.md#task-3.3
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-the-publishers-rsin-travels-with-every-stored-document-req-pro-002
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2b
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.2b
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	public function attach(array $publication, File $file, ?RedactedValues $redaction = null): ?array {
		return $this->attacher->attach(publication: $publication, file: $file, redaction: $redaction);
	}//end attach()

	/**
	 * The public link to the publication.
	 *
	 * @param string $id The publication uuid.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/woo-batch-creates-publications/specs/woo-transparency/spec.md#requirement-publishing-a-woo-batch-creates-a-public-publication-with-its-documents-attached-req-wbp-001
	 */
	public function url(string $id): string {
		return $this->linker->url(id: $id);
	}//end url()

	/**
	 * A field of a row as text, empty when it is missing.
	 *
	 * @param array<string, mixed> $row The batch or assessment.
	 * @param string               $key The field.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
	 */
	private static function text(array $row, string $key): string {
		return (string)($row[$key] ?? '');
	}//end text()

}//end class
