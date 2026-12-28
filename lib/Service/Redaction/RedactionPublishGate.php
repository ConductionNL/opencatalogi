<?php

/**
 * OpenCatalogi redaction publish gate.
 *
 * The publish of a Woo batch stops while a partly public document has no
 * verified redacted version, was not checked by a person, has a redaction log
 * that does not ground every passage, or has a redacted file whose text cannot
 * be released. The officer sees the same reasons before publishing.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Redaction
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Redaction;

use OCA\OpenCatalogi\Service\Publication\RedactionVerdict;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCA\OpenCatalogi\Service\Disclosure\DocumentRedactor;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Refuses a publish while a partly public document cannot be released.
 *
 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
 */
final class RedactionPublishGate {

	/**
	 * Whether a redacted copy is still the verified one.
	 *
	 * @var RedactedCopyCheck
	 */
	private readonly RedactedCopyCheck $copies;

	/**
	 * Constructor.
	 *
	 * @param BatchPublicationWriter $writer Resolves a document reference to a file.
	 * @param ContainerInterface $container Resolves OpenRegister's ObjectService, for the batch's creator.
	 * @param IL10N $l10n The officer-facing reasons.
	 */
	public function __construct(
		BatchPublicationWriter $writer,
		ContainerInterface $container,
		private readonly IL10N $l10n,
	) {
		$this->copies = new RedactedCopyCheck(writer: $writer, container: $container, l10n: $l10n);
	}//end __construct()

	/**
	 * The check this gate holds a redacted copy to, for the redaction itself and a person's verification.
	 *
	 * @return RedactedCopyCheck The check.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-the-woo-pipeline-trusts-only-the-engines-verdict-and-its-human-gate-req-wrt-002
	 */
	public function copies(): RedactedCopyCheck {
		return $this->copies;
	}//end copies()

	/**
	 * Every partly public document without a verified redacted version, with
	 * the reason, so the officer sees why it cannot be published yet.
	 *
	 * @param array<int, array<string, mixed>> $assessments The batch's assessments.
	 *
	 * @return array<int, array{fileName: string, reason: string}>
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-the-officer-sees-why-a-partly-public-document-cannot-be-published-req-wrp-002
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	public function unredacted(array $assessments): array {
		$out = [];
		foreach (self::partlyPublic(listings: $assessments) as $assessment) {
			$reason = $this->unpublishableReason(assessment: $assessment);
			if ($reason === null) {
				continue;
			}

			$out[] = [
				'fileName' => (string)($assessment['fileName'] ?? ($assessment['documentReference'] ?? '')),
				'reason' => $reason,
			];
		}

		return $out;
	}//end unredacted()

	/**
	 * Why a partly public assessment cannot be published yet, or null when it can.
	 *
	 * A mechanically verified redaction still waits for a person to check it
	 * (woo-document-assessment-screen).
	 *
	 * @param array<string, mixed> $assessment The partly public assessment.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 */
	private function unpublishableReason(array $assessment): ?string {
		if ((string)($assessment['redactionStatus'] ?? '') !== DocumentRedactor::VERIFIED) {
			$reason = (string)($assessment['redactionMessage'] ?? '');
			if ($reason === '') {
				return $this->l10n->t('No verified redacted version exists yet.');
			}

			return $reason;
		}

		if ((string)($assessment['redactionVerifiedBy'] ?? '') === '') {
			return $this->l10n->t('Redaction not checked by a person.');
		}

		return null;
	}//end unpublishableReason()

	/**
	 * Refuse the publish while a partly public document has no verified
	 * redacted version (fail closed).
	 *
	 * A `deels_openbaar` document passes only when its redaction was verified,
	 * its redacted file still exists, is not the original, and still has the
	 * bytes that were verified, and a person marked it verified. A verified
	 * one also needs a redaction log that lists what was removed with a ground
	 * for each passage. Anything else names the document and stops the publish
	 * before anything is written.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $owner The batch's creator.
	 *
	 * @return void
	 *
	 * @throws RuntimeException Naming every partly public document without a verified redacted version,
	 *                          or without a redaction log that names a ground for every passage.
	 *
	 * @spec openspec/changes/woo-redaction-pipeline/specs/woo-transparency/spec.md#requirement-a-partly-public-document-is-published-only-as-a-verified-redacted-version-req-wrp-001
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-the-redaction-log-records-what-was-removed-and-on-which-ground-req-wrv-003
	 */
	public function assertPublishable(array $listings, string $owner): void {
		$message = $this->blockedMessage(blocks: $this->publishBlocks(listings: $listings, owner: $owner));
		if ($message !== null) {
			throw new RuntimeException($message);
		}
	}//end assertPublishable()

	/**
	 * Why the publish is blocked, naming the first kind of block there is, or null when nothing blocks it.
	 *
	 * @param array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>} $blocks The names:
	 *     unredacted, unchecked, unlogged, and unsearchable with the reason.
	 *
	 * @return string|null The message.
	 */
	private function blockedMessage(array $blocks): ?string {
		[$unredacted, $unchecked, $unlogged, $unsearchable] = $blocks;

		return ($this->unredactedMessage(names: $unredacted)
			?? $this->uncheckedMessage(names: $unchecked)
			?? $this->unloggedMessage(names: $unlogged)
			?? $this->unsearchableMessage(reasons: $unsearchable));
	}//end blockedMessage()

	/**
	 * The message for partly public documents without a verified redacted version.
	 *
	 * @param array<int, string> $names The documents.
	 *
	 * @return string|null The message, or null when there are none.
	 */
	private function unredactedMessage(array $names): ?string {
		if ($names === []) {
			return null;
		}

		return $this->l10n->t('Publishing is blocked: these partly public documents have no verified redacted version: %s', [implode(', ', $names)]);
	}//end unredactedMessage()

	/**
	 * The message for redactions no person has checked.
	 *
	 * @param array<int, string> $names The documents.
	 *
	 * @return string|null The message, or null when there are none.
	 */
	private function uncheckedMessage(array $names): ?string {
		if ($names === []) {
			return null;
		}

		return $this->l10n->t('Publishing is blocked, redaction not checked by a person: %s', [implode(', ', $names)]);
	}//end uncheckedMessage()

	/**
	 * The message for redaction logs that are missing, empty or leave a passage without a ground.
	 *
	 * @param array<int, string> $names The documents.
	 *
	 * @return string|null The message, or null when there are none.
	 */
	private function unloggedMessage(array $names): ?string {
		if ($names === []) {
			return null;
		}

		return $this->l10n->t(
			'Publishing is blocked: the redaction log of these partly public documents is missing, empty or has a passage without a ground: %s',
			[implode(', ', $names)]
		);
	}//end unloggedMessage()

	/**
	 * The message for redacted files that cannot be released.
	 *
	 * @param array<int, string> $reasons The documents with the reason each cannot be released.
	 *
	 * @return string|null The message, or null when there are none.
	 */
	private function unsearchableMessage(array $reasons): ?string {
		if ($reasons === []) {
			return null;
		}

		return $this->l10n->t(
			'Publishing is blocked: the redacted file of these partly public documents cannot be released: %s',
			[implode('; ', $reasons)]
		);
	}//end unsearchableMessage()

	/**
	 * The partly public documents that block a publish: without a verified
	 * redacted version, verified mechanically but not checked by a person,
	 * and verified with a redaction log that does not ground every passage.
	 *
	 * @param array<int, array<string, mixed>> $listings The publishable documents.
	 * @param string $owner The batch's creator.
	 *
	 * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>} The names,
	 *     unredacted, unchecked, unlogged, and unsearchable with the reason.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-person-marks-a-redaction-verified-before-it-can-be-published-req-wda-004
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function publishBlocks(array $listings, string $owner): array {
		$blocks = ['unredacted' => [], 'unchecked' => [], 'unlogged' => [], 'unsearchable' => []];
		foreach (self::partlyPublic(listings: $listings) as $listing) {
			if ($this->copies->isVerified(listing: $listing, owner: $owner) === false) {
				$blocks['unredacted'][] = self::listingName(listing: $listing);
				continue;
			}

			foreach ($this->verifiedCopyBlocks(listing: $listing) as $kind => $name) {
				$blocks[$kind][] = $name;
			}
		}

		return array_values($blocks);
	}//end publishBlocks()

	/**
	 * What still blocks a verified redacted copy: no person checked it, its log is not grounded, its text cannot be released.
	 *
	 * @param array<string, mixed> $listing The partly public document.
	 *
	 * @return array<string, string> The listing's name by each block that applies.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private function verifiedCopyBlocks(array $listing): array {
		$blocks = [];
		if ((string)($listing['redactionVerifiedBy'] ?? '') === '') {
			$blocks['unchecked'] = self::listingName(listing: $listing);
		}

		if ((string)($listing['redactionLogState'] ?? DocumentRedactor::LOG_UNREADABLE) !== DocumentRedactor::LOG_GROUNDED) {
			$blocks['unlogged'] = self::listingName(listing: $listing);
		}

		$textRefusal = $this->textRefusal(text: ($listing['redactionText'] ?? null));
		if ($textRefusal !== null) {
			$blocks['unsearchable'] = self::listingName(listing: $listing) . ' (' . $textRefusal . ')';
		}

		return $blocks;
	}//end verifiedCopyBlocks()

	/**
	 * Why a verified redacted file may not be released for its text, or null
	 * when it may: its text must have been checked and be searchable on every
	 * page that had text, and a scan needs a clean verdict on the bytes with
	 * its text layer. A redaction from before this check has none, and must
	 * be assessed again.
	 *
	 * @param mixed $text The assessment's `redactionText`.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-redaction-scans-and-text-layer/specs/woo-transparency/spec.md#requirement-a-redacted-file-keeps-a-searchable-text-layer-or-it-is-not-released-req-wrt-003
	 */
	private function textRefusal(mixed $text): ?string {
		if (is_array($text) === false || $text === []) {
			return $this->l10n->t('its searchable text was not checked; assess it again');
		}

		if ($this->layerNotClean(text: $text) === true) {
			return $this->l10n->t('no clean verdict on the scan with its text layer');
		}

		return $this->searchableRefusal(text: $text);
	}//end textRefusal()

	/**
	 * Whether the scan needs a text layer and has no clean verdict on it.
	 *
	 * @param array<string, mixed> $text The assessment's `redactionText`.
	 *
	 * @return bool
	 */
	private function layerNotClean(array $text): bool {
		return ($text['layerRequired'] ?? false) === true && ($text['layerVerdict'] ?? '') !== RedactionVerdict::CLEAN;
	}//end layerNotClean()

	/**
	 * Why a checked redacted text is not searchable, or null when it is.
	 *
	 * @param array<string, mixed> $text The assessment's `redactionText`.
	 *
	 * @return string|null
	 */
	private function searchableRefusal(array $text): ?string {
		if (($text['searchable'] ?? false) === true) {
			return null;
		}

		$missing = array_map('intval', (array)($text['missingPages'] ?? []));
		if ($missing === []) {
			return $this->l10n->t('no searchable text');
		}

		return $this->l10n->t('no searchable text on pages %s', [implode(', ', $missing)]);
	}//end searchableRefusal()

	/**
	 * The assessments of partly public documents, in their order.
	 *
	 * @param array<int, array<string, mixed>> $listings The assessments or listings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function partlyPublic(array $listings): array {
		return array_filter(
			$listings,
			static fn (array $listing): bool => (string)($listing['assessment'] ?? '') === 'deels_openbaar'
		);
	}//end partlyPublic()

	/**
	 * The name a refusal gives a listing: its title, else its original reference.
	 *
	 * @param array<string, mixed> $listing The listing.
	 *
	 * @return string
	 */
	private static function listingName(array $listing): string {
		$name = (string)($listing['title'] ?? '');
		if ($name === '') {
			$name = (string)($listing['original'] ?? '');
		}

		return $name;
	}//end listingName()
}//end class
