<?php

/**
 * Maps one file of a publication to a DiWoo document.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\DiwooCompletenessInterface;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenCatalogi\Service\Disclosure\PublicationIndexFieldMapper;

/**
 * The DiWoo document of one downloadable file: location, dates, publisher, format
 * and the optional classification and handling axes, with a violation for every
 * axis that does not resolve.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 *
 * @SuppressWarnings(PHPMD.TooManyMethods) Each DiWoo axis is its own short private step.
 */
class SitemapDocumentMapper implements DiwooCompletenessInterface {
	use ReadsNonEmptyStrings;

	/**
	 * The optional DiWoo axes: the element key, the violation axis and the reason it is omitted.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const OPTIONAL_AXES = [
		'diwoo:titelcollectie' => ['officieleTitel', 'publication has no title'],
		'diwoo:classificatiecollectie' => ['informatiecategorie', 'category resolves to no member of the informatiecategorieen waardelijst'],
		'diwoo:documenthandelingen' => ['soortHandeling', 'handling type does not resolve to a DiWoo value-list member'],
	];

	/**
	 * The reported axes whose absence does not hold a document back: the element is optional in the XSD.
	 */
	private const OPTIONAL_GAPS = ['documentsoort', 'verantwoordelijke'];

	/**
	 * The app-config key holding the moment the DiWoo fields were introduced (written by the repair step).
	 */
	public const FIELDS_INTRODUCED_AT = 'diwoo_fields_introduced_at';

	/**
	 * The fields the publication stores for its DiWoo document.
	 *
	 * @var SitemapDocumentFields
	 */
	private readonly SitemapDocumentFields $fields;

	/**
	 * The publisher and responsible-organisation elements.
	 *
	 * @var SitemapOrganisationElements
	 */
	private readonly SitemapOrganisationElements $organisations;

	/**
	 * The type-level category default and the documenthandeling element.
	 *
	 * @var SitemapClassificationElements
	 */
	private readonly SitemapClassificationElements $classification;

	/**
	 * Constructor.
	 *
	 * @param TooiVocabularyService $tooiVocabulary Resolves organisations and handling types to TOOI.
	 * @param WooCategoryRegistry $categories Resolves a publication's category.
	 * @param OpenRegisterLookup $openRegister Reaches OpenRegister for the organisation lookup.
	 * @param FileFacts|null $fileFacts Reads each file's type from its bytes (REQ-PFF-001); without it no format is emitted.
	 * @param InstanceSettings|null $instance Holds the moment the DiWoo fields were introduced; without it every record is legacy.
	 * @param PublicationIndexFieldMapper|null $fieldMapper Reads the four Woo-index fields from integriq's
	 *                                              mapping; without it every field is the built-in read.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function __construct(
		TooiVocabularyService $tooiVocabulary,
		private readonly WooCategoryRegistry $categories,
		OpenRegisterLookup $openRegister,
		private readonly ?FileFacts $fileFacts = null,
		?InstanceSettings $instance = null,
		private readonly ?PublicationIndexFieldMapper $fieldMapper = null,
	) {
		$this->fields = new SitemapDocumentFields(tooiVocabulary: $tooiVocabulary, instance: $instance);
		$this->organisations = new SitemapOrganisationElements(tooiVocabulary: $tooiVocabulary, openRegister: $openRegister);
		$this->classification = new SitemapClassificationElements(tooiVocabulary: $tooiVocabulary, openRegister: $openRegister);
	}//end __construct()

	/**
	 * Maps publication + file metadata into one `url` entry of a DiWoo sitemap.
	 *
	 * The entry holds `loc`, `lastmod` and `diwoo:Document`, in the order the
	 * sitemaps.org `url` type requires.
	 *
	 * The three Woo-index-controlled axes — informatiecategorie, publisher
	 * `@resource`, and soortHandeling — are resolved through the bundled TOOI/DiWoo
	 * value lists ({@see TooiVocabularyService}). An axis that cannot resolve to an
	 * official URI is OMITTED (never emitted as a free-text `@resource`) and a
	 * `{documentLoc, axis, reason}` violation is appended to `$violations`, so the
	 * national Woo-index (KOOP) never rejects the document on ingest (WOO-TOOI-001..004).
	 *
	 * @param array $publication The publication as returned from ObjectService
	 * @param array $file The file metadata belonging to that publication
	 * @param array<int, array<string, string>> $violations Per-document unresolved-axis report (by reference)
	 * @param array<string, array<string, mixed>> $relations The document's `isPartOf` or `hasParts` element, if any ({@see SitemapDocumentRelations}).
	 *
	 * @return array{loc: string, lastmod: string, 'diwoo:Document': array} The url entry, ready for XMLResponse.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md
	 */
	public function map(array $publication, array $file, array &$violations = [], array $relations = []): array {
		$document = $this->document(publication: $publication, file: $file);
		array_push($violations, ...$document['violations']);

		return self::withRelations(entry: $document['entry'], relations: $relations);
	}//end map()

	/**
	 * The url entry of one file, or null when the document misses a mandatory DiWoo
	 * element: the Woo-index would refuse it, so it is held back and the rest of the
	 * page is served (REQ-DWP-004). Violations are appended as {@see map()} does.
	 *
	 * @param array $publication The publication as returned from ObjectService
	 * @param array $file The file metadata belonging to that publication
	 * @param array<int, array<string, string>> $violations Per-document unresolved-axis report (by reference)
	 * @param array<string, array<string, mixed>> $relations The document's `isPartOf` or `hasParts` element, if any.
	 *
	 * @return array{loc: string, lastmod: string, 'diwoo:Document': array}|null The url entry, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication/specs/woo-compliance/spec.md#requirement-the-sitemap-emits-the-stored-diwoo-values-req-dwp-004
	 */
	public function mapComplete(array $publication, array $file, array &$violations = [], array $relations = []): ?array {
		$document = $this->document(publication: $publication, file: $file);
		array_push($violations, ...$document['violations']);
		if ($document['complete'] === false) {
			return null;
		}

		return self::withRelations(entry: $document['entry'], relations: $relations);
	}//end mapComplete()

	/**
	 * A url entry with the document's relations added to its DiWoo element.
	 *
	 * @param array{loc: string, lastmod: string, 'diwoo:Document': array} $entry     The url entry.
	 * @param array<string, array<string, mixed>>                          $relations The document's `isPartOf` or `hasParts` element, if any.
	 *
	 * @return array{loc: string, lastmod: string, 'diwoo:Document': array} The entry.
	 */
	private static function withRelations(array $entry, array $relations): array {
		$entry['diwoo:Document']['diwoo:DiWoo'] = array_merge($entry['diwoo:Document']['diwoo:DiWoo'], $relations);

		return $entry;
	}//end withRelations()

	/**
	 * The url entry of one file without its relations, whether it carries every
	 * mandatory element, and the unresolved axes it reports.
	 *
	 * @param array $publication The publication.
	 * @param array $file The file.
	 *
	 * @return array{entry: array, complete: bool, violations: array<int, array<string, string>>} The entry, its completeness and its violations.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function document(array $publication, array $file): array {
		$this->organisations->reset();
		$loc = ($file['downloadUrl'] ?? '');
		$mapped = $this->mappedFields(publication: $publication);
		$format = $this->formatOf(file: $file);
		$diwoo = $this->diwooCore(publication: $publication, format: $format['element'], mapped: $mapped);

		// Each optional axis is its element, or null with the violation that omits it.
		$parts = ['diwoo' => $diwoo, 'elements' => $this->optionalAxes(publication: $publication, file: $file, mapped: $mapped)];
		$gaps = $this->gapsOf(publication: $publication, parts: $parts);
		$violations = $this->violationsOf(loc: $loc, unresolved: ['format' => $format['reason'], 'gaps' => $gaps]);
		$complete = (array_diff(array_column($gaps, 0), self::OPTIONAL_GAPS) === []);

		$entry = $this->entry(location: ['loc' => $loc, 'lastmod' => $this->lastModified(publication: $publication, file: $file)], parts: $parts);

		return ['entry' => $entry, 'complete' => $complete, 'violations' => $violations];
	}//end document()

	/**
	 * The gaps a document leaves: the optional axes it omits and the
	 * responsible organisation it cannot name.
	 *
	 * @param array $publication The publication.
	 * @param array $parts       The DiWoo core elements (`diwoo`) and the optional elements, null where omitted (`elements`).
	 *
	 * @return array<int, array{0: string, 1: string}> Each gap's axis and reason.
	 */
	private function gapsOf(array $publication, array $parts): array {
		return array_merge(
			$this->axisGaps(diwoo: $parts['diwoo'], elements: $parts['elements']),
			$this->organisations->responsibleGaps(publication: $publication, diwoo: $parts['diwoo'])
		);
	}//end gapsOf()

	/**
	 * The violations of a document: its format first, then each gap.
	 *
	 * @param string $loc        The document location (download URL).
	 * @param array  $unresolved Why the format is unresolved, or null (`format`), and each gap's axis and reason (`gaps`).
	 *
	 * @phpstan-param array{format: ?string, gaps: array<int, array{0: string, 1: string}>} $unresolved
	 *
	 * @return array<int, array<string, string>> The violations.
	 */
	private function violationsOf(string $loc, array $unresolved): array {
		$violations = [];
		if ($unresolved['format'] !== null) {
			$this->addViolation(violations: $violations, loc: $loc, axis: 'format', reason: $unresolved['format']);
		}

		foreach ($unresolved['gaps'] as $gap) {
			$this->addViolation(violations: $violations, loc: $loc, axis: $gap[0], reason: $gap[1]);
		}

		return $violations;
	}//end violationsOf()

	/**
	 * The sitemap url entry: the location, its last change and the DiWoo
	 * document with every optional element it has, an unresolved type left out.
	 *
	 * @param array $location The document location (`loc`) and its last change, DATE_ATOM in UTC (`lastmod`).
	 * @param array $parts    The DiWoo core elements (`diwoo`) and the optional elements, null where omitted (`elements`).
	 *
	 * @return array The entry.
	 */
	private function entry(array $location, array $parts): array {
		$elements = $this->fields->withoutUnresolvedType(elements: $parts['elements']);
		$diwoo = array_merge($parts['diwoo'], array_filter($elements, static fn (?array $element): bool => $element !== null));

		return ['loc' => $location['loc'], 'lastmod' => $location['lastmod'], 'diwoo:Document' => ['diwoo:DiWoo' => $diwoo]];
	}//end entry()

	/**
	 * The mandatory DiWoo elements a publication cannot fill, keyed by the publication
	 * field an editor sets, each with the reason (REQ-DWP-003).
	 *
	 * The mandatory set is the one the DiWoo metadata XSD requires under `diwoo:DiWoo`
	 * (tests/fixtures/diwoo/0.9.8-mandatory-elements.json): the publisher, the official
	 * title, the informatiecategorie and the documenthandeling. `atTime` is always
	 * filled from the publication date. The same resolution as {@see map()} decides,
	 * so a publication this accepts is one the sitemap can emit.
	 *
	 * @param array<string, mixed> $publication The publication, with `@self.organisation`.
	 *
	 * @return array<string, string> The missing fields and why, empty when complete.
	 *
	 * @spec openspec/changes/archive/2026-11-25-diwoo-metadata-on-the-publication
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	public function mandatoryGaps(array $publication): array {
		$this->organisations->reset();
		$gaps = [
			'publisher' => $this->publisherGap(publication: $publication),
			'title' => self::gapWithout(element: $this->titleElement(publication: $publication), axis: 'diwoo:titelcollectie'),
			'wooCategory' => self::gapWithout(element: $this->categoryElement(publication: $publication), axis: 'diwoo:classificatiecollectie'),
			'soortHandeling' => self::gapWithout(
				element: $this->classification->handling(publication: $publication, handlingTime: ''),
				axis: 'diwoo:documenthandelingen'
			),
		];

		return array_filter($gaps, static fn (?string $gap): bool => $gap !== null);
	}//end mandatoryGaps()

	/**
	 * Why the publisher cannot be named: no TOOI identifier, or else no name; null when it can.
	 *
	 * @param array<string, mixed> $publication The publication.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function publisherGap(array $publication): ?string {
		$publisher = $this->organisations->publisher(publication: $publication);
		if (isset($publisher['@resource']) === false) {
			return $this->organisations->missingIdentifierReason(role: 'publisher', reason: 'organisation has no TOOI identifier');
		}

		if ($publisher['#text'] === '') {
			return 'organisation has no name';
		}

		return null;
	}//end publisherGap()

	/**
	 * The axis' gap reason when its element is missing, otherwise null.
	 *
	 * @param mixed  $element The element, or null when it is missing.
	 * @param string $axis    The axis in OPTIONAL_AXES.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private static function gapWithout(mixed $element, string $axis): ?string {
		if ($element !== null) {
			return null;
		}

		return self::OPTIONAL_AXES[$axis][1];
	}//end gapWithout()

	/**
	 * The Woo-index fields integriq's mapping filled for a publication; none
	 * without a mapper. Each is validated below exactly as the built-in read is
	 * (REQ-WIM-003), so a wrong edit on integriq's page becomes a violation.
	 *
	 * @param array $publication The publication.
	 *
	 * @return array<string, string> Field => mapped value.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-index-fields-from-the-mapping/specs/woo-compliance/spec.md#requirement-woo-index-fields-come-from-the-editable-mapping-when-integriq-answers-req-wim-001
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function mappedFields(array $publication): array {
		if ($this->fieldMapper === null) {
			return [];
		}

		return $this->fieldMapper->map(publication: $publication, organisation: $this->organisations->row(publication: $publication))['fields'];
	}//end mappedFields()

	/**
	 * When the document last changed: the latest of the file's modified time,
	 * the file's published time and the publication's last update, so a change
	 * to the publication's metadata alone moves every document's `lastmod`
	 * (REQ-WSD-001). With none of the three, now.
	 *
	 * @param array $publication The publication.
	 * @param array $file The file.
	 *
	 * @return string The moment in DATE_ATOM form, UTC.
	 *
	 * @spec openspec/changes/archive/2026-11-25-woo-sitemap-document-signals/specs/woo-compliance/spec.md#requirement-a-documents-lastmod-follows-its-metadata-as-well-as-its-file-req-wsd-001
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function lastModified(array $publication, array $file): string {
		$moments = [];
		foreach ([($file['modified'] ?? null), ($file['published'] ?? null), ($publication['@self']['updated'] ?? null)] as $value) {
			// A stored value that is not a date still counts, as the epoch (SitemapDocumentFields::utcDateTime()).
			if ($value !== null && $value !== '') {
				$moments[] = $this->fields->utcDateTime(value: $value);
			}
		}

		if ($moments === []) {
			return $this->fields->utcDateTime(value: 'now');
		}

		// DATE_ATOM in UTC sorts as text in time order.
		return max($moments);
	}//end lastModified()

	/**
	 * What the document is missing, as axis and reason pairs: the publisher's
	 * gaps first, then each optional axis that resolved to nothing, in order.
	 *
	 * @param array<string, mixed> $diwoo The core DiWoo element.
	 * @param array<string, array|null> $elements The optional axes' elements, null when omitted.
	 *
	 * @return array<int, array{0: string, 1: string}> The gaps.
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function axisGaps(array $diwoo, array $elements): array {
		$gaps = [];
		if (isset($diwoo['diwoo:publisher']['@resource']) === false) {
			$gaps[] = ['publisher', $this->organisations->missingIdentifierReason(role: 'publisher', reason: 'organisation has no TOOI identifier')];
		}

		if ($diwoo['diwoo:publisher']['#text'] === '') {
			$gaps[] = ['publisher', 'organisation has no name'];
		}

		foreach (array_keys(array_filter($elements, static fn (?array $element): bool => $element === null)) as $key) {
			$gaps[] = self::OPTIONAL_AXES[$key];
		}

		return array_merge($gaps, $this->fields->storedGaps(diwoo: $diwoo, elements: $elements));

	}//end axisGaps()

	/**
	 * The DiWoo creation date, publisher, responsible organisation, format, language
	 * and validity of one file's document, from the fields the publication stores.
	 *
	 * @param array $publication The publication.
	 * @param array{'@resource': string, '#text': string}|null $format The file's format, read from its bytes ({@see formatOf()}); null omits it.
	 * @param array<string, string> $mapped The fields integriq's mapping filled.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function diwooCore(array $publication, ?array $format, array $mapped = []): array {
		$stored = $this->fields->storedElements(publication: $publication);
		$publisher = $this->organisations->publisher(publication: $publication, mappedPublisher: ($mapped['publisher'] ?? null));
		$core = [
			'diwoo:creatiedatum' => $stored['diwoo:creatiedatum'],
			'diwoo:publisher' => $publisher,
			'diwoo:verantwoordelijke' => $this->fields->responsible(
				publisher: $this->organisations->responsible(publication: $publication, publisher: $publisher)
			),
			'diwoo:format' => $format,
			'diwoo:language' => $stored['diwoo:language'],
			'diwoo:geldigheid' => $stored['diwoo:geldigheid'],
		];

		return array_filter($core, static fn (mixed $element): bool => $element !== null);
	}//end diwooCore()

	/**
	 * The DiWoo format of a file, taken from its bytes, never from its name
	 * (REQ-PFF-001), and why it is missing or doubtful.
	 *
	 * Unreadable bytes give no format and the reason `type-unreadable`. A
	 * format that differs from the one the file's extension claims is still
	 * emitted, with the reason `type-mismatch`.
	 *
	 * @param array $file The file metadata, with its Nextcloud `id`.
	 *
	 * @return array{element: array{'@resource': string, '#text': string}|null, reason: string|null}
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) FileFacts::diwooFormat() is a pure lookup.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-a-files-type-comes-from-its-bytes-req-pff-001
	 */
	private function formatOf(array $file): array {
		$mimeType = $this->fileFacts?->mimeTypeOfListedFile(file: $file);
		if ($mimeType === null) {
			return ['element' => null, 'reason' => 'type-unreadable'];
		}

		$code = FileFacts::diwooFormat(mimeType: $mimeType);
		if ($code === null) {
			return ['element' => null, 'reason' => 'type-unlisted'];
		}

		$element = ['@resource' => 'http://publications.europa.eu/resource/authority/file-type/' . $code, '#text' => strtolower($code)];
		if (strtolower(trim((string)($file['extension'] ?? ''))) !== strtolower($code)) {
			return ['element' => $element, 'reason' => 'type-mismatch'];
		}

		return ['element' => $element, 'reason' => null];
	}//end formatOf()

	/**
	 * The optional axes of one file's document, each its element or null.
	 *
	 * Diwoo:atTime is the moment the document was made public: the file's own
	 * published timestamp, then the publication's publicationDate. The object-level
	 * `@self.published` is always empty for magic-mapped publications, so it is not read.
	 *
	 * @param array $publication The publication.
	 * @param array $file The file.
	 * @param array<string, string> $mapped The fields integriq's mapping filled; each replaces its built-in read.
	 *
	 * @return array<string, array|null>
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function optionalAxes(array $publication, array $file, array $mapped = []): array {
		$handlingTime = $this->fields->utcDateTime(value: ($file['published'] ?? $publication['publicationDate'] ?? 'now'));
		$read = self::withMappedReads(publication: $publication, mapped: $mapped);

		$classification = $this->categoryElement(publication: $publication, mappedCategory: ($mapped['informatiecategorie'] ?? null));
		if ($classification !== null) {
			$classification['diwoo:documentsoorten'] = $this->fields->documentTypeElement(publication: $publication, file: $file);
		}

		return [
			'diwoo:titelcollectie' => $this->titleElement(publication: $read),
			'diwoo:classificatiecollectie' => $classification,
			'diwoo:documenthandelingen' => $this->classification->handling(publication: $read, handlingTime: $handlingTime),
		];
	}//end optionalAxes()

	/**
	 * The publication as the title and handling axes read it: integriq's mapped title and handling type replace their own.
	 *
	 * @param array<string, mixed>  $publication The publication.
	 * @param array<string, string> $mapped      The fields integriq's mapping filled.
	 *
	 * @return array<string, mixed> The publication with the mapped reads in place.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function withMappedReads(array $publication, array $mapped): array {
		if (isset($mapped['officieleTitel']) === true) {
			$publication['title'] = $mapped['officieleTitel'];
		}

		if (isset($mapped['soortHandeling']) === true) {
			$publication['soortHandeling'] = $mapped['soortHandeling'];
		}

		return $publication;
	}//end withMappedReads()

	/**
	 * The informatiecategorie element, bound to an official TOOI category URI,
	 * or null when the publication's category resolves to none.
	 *
	 * @param array       $publication    The publication as returned from ObjectService
	 * @param string|null $mappedCategory The category integriq's mapping gave; it replaces the built-in read.
	 *
	 * @return array|null The classificatiecollectie element, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 */
	private function categoryElement(array $publication, ?string $mappedCategory = null): ?array {
		$categoryRaw = ($mappedCategory ?? $publication['wooCategory'] ?? $publication['category'] ?? $publication['tooiCategorieUri']
			?? $publication['tooiCategorieNaam'] ?? null);
		$declared = $this->stringOrNull(value: $categoryRaw);
		$category = $this->declaredOrDefaultCategory(publication: $publication, declared: $declared);

		if ($category === null) {
			return null;
		}

		return ['diwoo:informatiecategorieen' => ['diwoo:informatiecategorie' => ['#text' => $category['label'], '@resource' => $category['uri']]]];
	}//end categoryElement()

	/**
	 * The publication's own category, resolved or not (WOO-CAT-003), or else the default of its type.
	 *
	 * @param array       $publication The publication as returned from ObjectService.
	 * @param string|null $declared    The category the publication or the mapping names.
	 *
	 * @return array|null The category, or null when none resolves.
	 *
	 * @spec openspec/changes/archive/2026-11-20-woo-category-mapping-intake/specs/woo-compliance/spec.md
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
	 */
	private function declaredOrDefaultCategory(array $publication, ?string $declared): ?array {
		if ($declared !== null) {
			return $this->categories->resolveForDocument($declared);
		}

		return $this->classification->typeDefault(publication: $publication);
	}//end declaredOrDefaultCategory()

	/**
	 * The titelcollectie element with the publication's title as officieleTitel, or null without a title.
	 *
	 * The title is translatable, so OpenRegister may hand it over as a language map
	 * (`{nl: ..., en: ...}`); the Dutch title is the official one.
	 *
	 * @param array $publication The publication as returned from ObjectService
	 *
	 * @return array|null The titelcollectie element, or null.
	 *
	 * @spec openspec/changes/diwoo-sitemap-structure/specs/woo-compliance/spec.md
	 */
	private function titleElement(array $publication): ?array {
		$title = $publication['title'] ?? null;
		if (is_array($title) === true) {
			$title = ($this->stringOrNull(value: ($title['nl'] ?? null)) ?? $this->firstString(values: $title));
		}

		$title = $this->stringOrNull(value: $title);
		if ($title === null) {
			return null;
		}

		return ['diwoo:officieleTitel' => trim($title)];
	}//end titleElement()

	/**
	 * The first non-empty string among the values, or null.
	 *
	 * @param array<mixed> $values The candidate values.
	 *
	 * @return string|null The string, or null.
	 *
	 * @spec exclude Type-narrowing plumbing.
	 */
	private function firstString(array $values): ?string {
		foreach ($values as $value) {
			$text = $this->stringOrNull(value: $value);
			if ($text !== null) {
				return $text;
			}
		}

		return null;
	}//end firstString()

	/**
	 * Append a DIWOO value-list violation record.
	 *
	 * @param array<int, array<string, string>> $violations The violation list (by reference).
	 * @param string $loc The document location (download URL).
	 * @param string $axis The unresolved axis.
	 * @param string $reason The human-readable reason.
	 *
	 * @return void
	 *
	 * @spec exclude Violation-record plumbing for the DIWOO validator.
	 */
	private function addViolation(array &$violations, string $loc, string $axis, string $reason): void {
		$violations[] = ['documentLoc' => $loc, 'axis' => $axis, 'reason' => $reason];

	}//end addViolation()
}//end class
