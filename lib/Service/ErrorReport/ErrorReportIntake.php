<?php

/**
 * Takes a visitor's error report on a publication of a catalogue that accepts them.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\ErrorReport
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
 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-catalogue-may-take-error-reports-from-anyone-throttled-and-moderated-req-pdp-005
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\ErrorReport;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\ErrorReportIntakeInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\Publication\DocumentFacts;
use OCA\OpenCatalogi\Service\RunsAsAnonymous;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Stores an `errorReport` for a publicly readable publication.
 *
 * The publication is looked up inside OpenRegister's anonymous scope, through
 * each catalogue's read-rule guard. Only a catalogue with `acceptErrorReports`
 * true and at least one group in `errorReportModerators` takes a report;
 * everything else answers 404 before the input is even read, so the route
 * tells a visitor nothing about catalogues that did not opt in. The report
 * holds the moderator groups so the notification rule can reach them, and
 * never an IP address.
 *
 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-catalogue-may-take-error-reports-from-anyone-throttled-and-moderated-req-pdp-005
 *
 * @SuppressWarnings(PHPMD.StaticAccess) DocumentFacts::isLive() is a pure function.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Reads catalogues and publications and writes one OpenRegister object.
 */
class ErrorReportIntake implements ErrorReportIntakeInterface {
	use RunsAsAnonymous;

	/**
	 * OpenRegister's per-request grant for `reveal: explicit` properties.
	 *
	 * @var string
	 */
	private const EXPLICIT_REVEAL = 'OCA\\OpenRegister\\Service\\Rbac\\ExplicitRevealInterface';


	/**
	 * The longest message taken, in characters.
	 */
	public const MAX_MESSAGE = 2000;

	/**
	 * Constructor.
	 *
	 * @param CatalogiServiceInterface         $catalogs     The catalogues.
	 * @param PublicationQueryServiceInterface $query        The catalogue read-rule guard and the scoped object read.
	 * @param OpenRegisterLookup               $openRegister Reaches OpenRegister's object service.
	 * @param IAppConfig                       $config       Holds the catalogue and error report registers and schemas.
	 * @param LoggerInterface                  $logger       Logger.
	 */
	public function __construct(
		private readonly CatalogiServiceInterface $catalogs,
		private readonly PublicationQueryServiceInterface $query,
		private readonly OpenRegisterLookup $openRegister,
		private readonly IAppConfig $config,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Store a visitor's error report on a publication.
	 *
	 * @param string $publicationId The publication.
	 * @param mixed  $message       The report text as posted.
	 * @param mixed  $contact       The optional e-mail address as posted.
	 *
	 * @return array{status: int, error?: string, reference?: string} The outcome.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/tasks.md#5.1
	 */
	public function submit(string $publicationId, mixed $message, mixed $contact): array {
		$accepting = $this->accepting(publicationId: $publicationId);
		if ($accepting === null) {
			return ['status' => 404, 'error' => 'unknown-publication'];
		}

		$refusal = self::refusal(message: $message, contact: $contact);
		if ($refusal !== null) {
			return ['status' => 400, 'error' => $refusal];
		}

		$post = ['publication' => $publicationId, 'message' => $message, 'contact' => $contact];
		return $this->receive(accepting: $accepting, post: $post);

	}//end submit()

	/**
	 * Store a validated report where the error report schema is configured, or answer 503.
	 *
	 * @param array{0: object, 1: array{catalog: string, moderators: list<string>}} $accepting The service and the catalogue.
	 * @param array{publication: string, message: mixed, contact: mixed}           $post      The post.
	 *
	 * @return array{status: int, error?: string, reference?: string} The outcome.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function receive(array $accepting, array $post): array {
		$into = $this->reportTarget();
		if ($into === null) {
			return ['status' => 503, 'error' => 'not-configured'];
		}

		$report = self::newReport(target: $accepting[1], post: $post);
		return $this->store(destination: ['objects' => $accepting[0], 'into' => $into], report: $report);

	}//end receive()

	/**
	 * Save a report into the error report schema and answer 201 with its reference.
	 *
	 * @param array{objects: object, into: ObjectFindTarget} $destination OpenRegister's object service and where reports
	 *                                                                    are stored.
	 * @param array<string, mixed>                           $report      The report.
	 *
	 * @return array{status: int, reference: string} The outcome.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function store(array $destination, array $report): array {
		$saved = $destination['objects']->saveObject(
			object: $report,
			options: new ObjectSaveOptions(target: $destination['into']),
			_rbac: false,
			_multitenancy: false
		);

		return ['status' => 201, 'reference' => self::referenceOf(saved: $saved)];
	}//end store()

	/**
	 * The report a visitor's post becomes, with their contact address when they left one.
	 *
	 * @param array{catalog: string, moderators: list<string>}            $target The catalogue taking the report.
	 * @param array{publication: string, message: mixed, contact: mixed} $post   The publication, the report text as posted
	 *                                                                           and the optional e-mail address as posted.
	 *
	 * @return array<string, mixed> The report.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private static function newReport(array $target, array $post): array {
		return self::withContact(
			report: [
				'publication' => $post['publication'],
				'catalog' => $target['catalog'],
				'message' => trim((string) $post['message']),
				'status' => 'new',
				'createdAt' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
				'moderators' => $target['moderators'],
			],
			contact: $post['contact']
		);
	}//end newReport()

	/**
	 * OpenRegister's object service and the catalogue that takes reports on this publication, or null.
	 *
	 * Fails closed: a publication that cannot be read takes no report.
	 *
	 * @param string $publicationId The publication.
	 *
	 * @return array{0: object, 1: array{catalog: string, moderators: list<string>}}|null The service and the catalogue, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function accepting(string $publicationId): ?array {
		try {
			$objects = $this->openRegister->installedObjectService();
			$target  = $this->acceptingCatalog(objects: $objects, publicationId: $publicationId);
		} catch (Throwable $e) {
			$this->logger->warning('OpenCatalogi: no error report taken', ['publication' => $publicationId, 'error' => $e->getMessage()]);
			return null;
		}

		if ($target === null) {
			return null;
		}

		return [$objects, $target];
	}//end accepting()

	/**
	 * Where reports are stored: the publication register and the error report schema, or null when either is unset.
	 *
	 * @return ObjectFindTarget|null The target, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private function reportTarget(): ?ObjectFindTarget {
		$register = trim($this->config->getValueString('opencatalogi', 'publication_register', ''));
		$schema   = trim($this->config->getValueString('opencatalogi', 'error_report_schema', ''));
		if (in_array('', [$register, $schema], true) === true) {
			return null;
		}

		return new ObjectFindTarget(register: $register, schema: $schema);
	}//end reportTarget()

	/**
	 * A report with the reader's contact address, when they left one.
	 *
	 * The refusal() check has already turned away any contact that is neither empty nor an address.
	 *
	 * @param array<string, mixed> $report  The report.
	 * @param mixed                $contact The contact the request carried.
	 *
	 * @return array<string, mixed> The report.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#3-unit-size-450---468
	 */
	private static function withContact(array $report, mixed $contact): array {
		if (in_array($contact, [null, ''], true) === false) {
			$report['contact'] = trim((string) $contact);
		}

		return $report;
	}//end withContact()

	/**
	 * Why a posted report is refused, or null when it is taken.
	 *
	 * @param mixed $message The report text.
	 * @param mixed $contact The optional e-mail address.
	 *
	 * @return string|null The error code.
	 */
	private static function refusal(mixed $message, mixed $contact): ?string {
		return self::messageRefusal(message: $message) ?? self::contactRefusal(contact: $contact);

	}//end refusal()

	/**
	 * Why the report text is refused, or null when it is taken.
	 *
	 * @param mixed $message The report text.
	 *
	 * @return string|null The error code.
	 */
	private static function messageRefusal(mixed $message): ?string {
		if (is_string($message) === false || trim($message) === '') {
			return 'message-required';
		}

		if (mb_strlen(trim($message)) > self::MAX_MESSAGE) {
			return 'message-too-long';
		}

		return null;

	}//end messageRefusal()

	/**
	 * Why the optional e-mail address is refused, or null when it is absent or valid.
	 *
	 * @param mixed $contact The optional e-mail address.
	 *
	 * @return string|null The error code.
	 */
	private static function contactRefusal(mixed $contact): ?string {
		if (in_array($contact, [null, ''], true) === true) {
			return null;
		}

		if (is_string($contact) === false || filter_var(trim($contact), FILTER_VALIDATE_EMAIL) === false) {
			return 'invalid-contact';
		}

		return null;

	}//end contactRefusal()

	/**
	 * The catalogue as stored when it takes error reports and has moderators, else null.
	 *
	 * Whether the catalogue takes reports, and who moderates them, is read on
	 * the server's own read of the catalogue: the visitor's read need not carry
	 * either (live, 25 Nov 2026: an anonymous read of an organisation's
	 * catalogue came back without acceptErrorReports).
	 *
	 * @param object               $objects OpenRegister's ObjectService.
	 * @param array<string, mixed> $catalog The catalogue as the catalogue service read it.
	 *
	 * @return array{id: string, catalog: array<string, mixed>, moderators: array}|null The catalogue, or null.
	 */
	private function moderatedCatalog(object $objects, array $catalog): ?array {
		$catalogId = (string) ($catalog['id'] ?? $catalog['@self']['id'] ?? '');
		$stored = $this->storedCatalog(objects: $objects, catalogId: $catalogId);
		if (($stored['acceptErrorReports'] ?? false) !== true) {
			return null;
		}

		$moderators = self::moderatorsIn(catalog: $stored);
		if ($moderators === []) {
			return null;
		}

		return ['id' => $catalogId, 'catalog' => array_replace($catalog, $stored), 'moderators' => $moderators];
	}//end moderatedCatalog()

	/**
	 * The moderated catalogue with this slug, or null when there is none or nobody moderates it.
	 *
	 * @param object $objects OpenRegister's ObjectService.
	 * @param string $slug    The catalogue slug.
	 *
	 * @return array{id: string, catalog: array<string, mixed>, moderators: list<string>}|null The catalogue and its moderators, or null.
	 */
	private function moderatedCatalogBySlug(object $objects, string $slug): ?array {
		$catalog = $this->catalogs->getCatalogBySlug($slug);
		if ($catalog === null) {
			return null;
		}

		return $this->moderatedCatalog(objects: $objects, catalog: $catalog);

	}//end moderatedCatalogBySlug()

	/**
	 * The first catalogue that holds the live publication and takes reports on it.
	 *
	 * @param object $objects       OpenRegister's ObjectService.
	 * @param string $publicationId The publication.
	 *
	 * @return array{catalog: string, moderators: list<string>}|null The catalogue id and its moderator groups, or null.
	 */
	private function acceptingCatalog(object $objects, string $publicationId): ?array {
		foreach ($this->catalogs->getCatalogSlugs() as $slug) {
			$moderated = $this->moderatedCatalogBySlug(objects: $objects, slug: (string) $slug);
			if ($moderated === null) {
				continue;
			}

			if ($this->isPublicIn(objects: $objects, where: ['catalog' => $moderated['catalog'], 'publicationId' => $publicationId]) === true) {
				return ['catalog' => $moderated['id'], 'moderators' => $moderated['moderators']];
			}
		}

		return null;

	}//end acceptingCatalog()

	/**
	 * Whether an anonymous reader reads the publication, published, through the catalogue.
	 *
	 * @param object                                                     $objects OpenRegister's ObjectService.
	 * @param array{catalog: array<string, mixed>, publicationId: string} $where   The catalogue and the publication.
	 *
	 * @return bool True when it does.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function isPublicIn(object $objects, array $where): bool {
		['catalog' => $catalog, 'publicationId' => $publicationId] = $where;
		$read = fn (): ?object => $this->query->findObjectInCatalog(
			catalog: $this->query->applyCatalogReadRuleGuard(catalog: $catalog),
			id: $publicationId,
			objectService: $objects
		);
		$entity = self::asAnonymous(objects: $objects, read: $read);
		if (is_object($entity) === false || method_exists($entity, 'jsonSerialize') === false) {
			return false;
		}

		$publication = $entity->jsonSerialize();

		return is_array($publication) === true && DocumentFacts::isLive(publication: $publication, now: new DateTimeImmutable());

	}//end isPublicIn()

	/**
	 * The catalogue as stored, read past the read rules of its properties.
	 *
	 * The moderator groups are hidden from anonymous readers of the catalogue, so the
	 * catalogue is read here with its register and schema, without RBAC and as trusted
	 * server code (the groups are `reveal: explicit`).
	 *
	 * @param object $objects   OpenRegister's ObjectService.
	 * @param string $catalogId The catalogue.
	 *
	 * @return array<string, mixed> The stored catalogue; empty when unconfigured or unreadable.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-catalogue-may-take-error-reports-from-anyone-throttled-and-moderated-req-pdp-005
	 */
	private function storedCatalog(object $objects, string $catalogId): array {
		$options = $this->catalogFindOptions(catalogId: $catalogId);
		if ($options === null) {
			return [];
		}

		$entity = $this->trusted(read: fn (): ?object => $objects->find(id: $catalogId, options: $options, _rbac: false, _multitenancy: false));
		if (is_object($entity) === true && method_exists($entity, 'getObject') === true) {
			return (array) $entity->getObject();
		}

		return [];

	}//end storedCatalog()

	/**
	 * The find options for the configured catalogue register and schema, or null when unconfigured.
	 *
	 * @param string $catalogId The catalogue.
	 *
	 * @return ObjectFindOptions|null The options; null when the id, register or schema is empty.
	 */
	private function catalogFindOptions(string $catalogId): ?ObjectFindOptions {
		$register = trim($this->config->getValueString('opencatalogi', 'catalog_register', ''));
		$schema = trim($this->config->getValueString('opencatalogi', 'catalog_schema', ''));
		if ($catalogId === '' || $register === '' || $schema === '') {
			return null;
		}

		return new ObjectFindOptions(register: $register, schema: $schema);

	}//end catalogFindOptions()

	/**
	 * The moderator groups a stored catalogue names.
	 *
	 * @param array<string, mixed> $catalog The stored catalogue.
	 *
	 * @return list<string> The group ids; empty when none is named.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-catalogue-may-take-error-reports-from-anyone-throttled-and-moderated-req-pdp-005
	 */
	private static function moderatorsIn(array $catalog): array {
		$groups = [];
		foreach ((array) ($catalog['errorReportModerators'] ?? []) as $group) {
			if (is_string($group) === true) {
				$groups[] = trim($group);
			}
		}

		return array_values(array_unique(array_filter($groups, static fn (string $group): bool => $group !== '')));

	}//end moderatorsIn()

	/**
	 * Run a read as trusted server code, so OpenRegister does not mask the catalog's
	 * moderators.
	 *
	 * `errorReportModerators` is readable by signed-in users only and `reveal: explicit`:
	 * OpenRegister masks it on a read that is not trusted, `_rbac: false` included, and
	 * a report comes from an anonymous visitor. Without this the catalog read back no
	 * moderators and every report was refused 404 (live, 25 Nov 2026). The moderators
	 * never leave the server: they are stored on the report only. An OpenRegister
	 * without explicit reveal masks nothing, and the read runs as it is.
	 *
	 * @param callable $read The read.
	 *
	 * @return object|null What the read returns.
	 *
	 * @spec openspec/changes/archive/2026-11-24-publication-detail-for-the-portal/specs/publications/spec.md#requirement-a-catalogue-may-take-error-reports-from-anyone-throttled-and-moderated-req-pdp-005
	 */
	private function trusted(callable $read): ?object {
		try {
			$reveal = $this->openRegister->installedService(self::EXPLICIT_REVEAL, 'OpenRegister explicit reveal is not available.');
		} catch (Throwable $e) {
			return $read();
		}

		if (is_object($reveal) === false || method_exists($reveal, 'trustedDuring') === false) {
			return $read();
		}

		return $reveal->trustedDuring($read);

	}//end trusted()

	/**
	 * The reference of a stored report: its uuid.
	 *
	 * @param mixed $saved What OpenRegister answered.
	 *
	 * @return string The reference.
	 */
	private static function referenceOf(mixed $saved): string {
		$data = [];
		if (is_array($saved) === true) {
			$data = $saved;
		}

		if (is_object($saved) === true && method_exists($saved, 'jsonSerialize') === true) {
			$data = $saved->jsonSerialize();
		}

		return (string) ($data['@self']['id'] ?? $data['id'] ?? $data['uuid'] ?? '');

	}//end referenceOf()
}//end class
