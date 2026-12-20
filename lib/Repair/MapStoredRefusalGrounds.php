<?php

/**
 * OpenCatalogi Map Stored Refusal Grounds repair step.
 *
 * Maps the refusal grounds stored on `wooAssessment` objects from
 * OpenCatalogi's earlier list of codes to dossiq's settled codes (REQ-WVC-003).
 * Five of the earlier codes named a different ground than the settled code of
 * the same spelling, because the settled list numbers art. 5.1 lid 2 from the
 * statute as it stands; those are mapped by meaning. A code that does not map
 * unambiguously is left as it is, flagged on the assessment and listed in the
 * output. Nothing is guessed. Each mapped assessment is marked with the
 * settled list's version, so a second run changes nothing.
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-refusal-grounds-come-from-dossiq-with-a-read-only-snapshot-for-redaction-only-req-wvc-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Contract\TransparencyWorkflowServiceInterface;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Maps OpenCatalogi's earlier refusal ground codes to dossiq's settled codes, once.
 *
 * @spec openspec/specs/woo-transparency/spec.md#requirement-weigeringsgronden-refusal-grounds
 */
class MapStoredRefusalGrounds implements IRepairStep {

	/**
	 * The earlier codes whose settled code is spelled differently, by meaning.
	 *
	 * Earlier list (label) to settled list (label):
	 * 5.1.2.f Bescherming van het milieu -> 5.1.2.g Bescherming van het milieu;
	 * 5.1.2.g Beveiliging van personen en bedrijven -> 5.1.2.h the same;
	 * 5.1.2.h Het goed functioneren van de Staat -> 5.1.2.i the same;
	 * 5.1.2.i Geadresseerde neemt eerst kennis -> 5.1.4 the same;
	 * 5.2.a Persoonlijke beleidsopvattingen in documenten voor intern beraad -> 5.2.1 the same.
	 * The other earlier codes (5.1.1.a-d, 5.1.2.a-e) name the same ground as
	 * the settled code of the same spelling and stay.
	 */
	public const EARLIER_TO_SETTLED = [
		'5.1.2.f' => '5.1.2.g',
		'5.1.2.g' => '5.1.2.h',
		'5.1.2.h' => '5.1.2.i',
		'5.1.2.i' => '5.1.4',
		'5.2.a' => '5.2.1',
	];

	/**
	 * Earlier codes that stay as spelled.
	 */
	public const EARLIER_UNCHANGED = [
		'5.1.1.a',
		'5.1.1.b',
		'5.1.1.c',
		'5.1.1.d',
		'5.1.2.a',
		'5.1.2.b',
		'5.1.2.c',
		'5.1.2.d',
		'5.1.2.e',
	];

	/**
	 * Assessments read per page.
	 */
	private const PAGE_SIZE = 200;

	/**
	 * At most this many pages, so a store that never ends a page stops.
	 */
	private const MAX_PAGES = 500;

	/**
	 * Constructor.
	 *
	 * @param TransparencyWorkflowServiceInterface $woo    The Woo register, schema and object service.
	 * @param LoggerInterface                      $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly TransparencyWorkflowServiceInterface $woo,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's name.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-refusal-grounds-come-from-dossiq-with-a-read-only-snapshot-for-redaction-only-req-wvc-003
	 */
	public function getName(): string {
		return 'Map the refusal grounds stored on Woo assessments to the settled list';
	}//end getName()

	/**
	 * Map every unmarked assessment that cites a ground.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-refusal-grounds-come-from-dossiq-with-a-read-only-snapshot-for-redaction-only-req-wvc-003
	 */
	public function run(IOutput $output): void {
		$objects = $this->woo->getObjectService();
		$register = $this->woo->getRegister();
		$schema = $this->woo->getAssessmentSchema();
		if ($objects === null || $register === null || $schema === null) {
			$output->info('MapStoredRefusalGrounds: the Woo assessment schema is not configured; nothing to do.');
			return;
		}

		$tally = $this->mapAllPages(target: new ObjectFindTarget(register: $register, schema: $schema), output: $output);
		self::report(output: $output, tally: $tally);
	}//end run()

	/**
	 * Map the assessments page by page, up to the page cap; a failed read stops the run with a warning.
	 *
	 * @param ObjectFindTarget $target The Woo register and assessment schema.
	 * @param IOutput          $output The repair output.
	 *
	 * @return array{mapped: int, failed: int, unmapped: array<string, array<int, string>>} The tally.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function mapAllPages(ObjectFindTarget $target, IOutput $output): array {
		$tally = ['mapped' => 0, 'failed' => 0, 'unmapped' => []];
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$rows = $this->assessmentPage(target: $target, page: $page);
			if ($rows === null) {
				$output->warning('MapStoredRefusalGrounds: reading assessments failed; nothing more was mapped.');
				break;
			}

			$tally = $this->mapRows(job: ['rows' => $rows, 'target' => $target], tally: $tally);
			if (count($rows) < self::PAGE_SIZE) {
				break;
			}
		}

		return $tally;
	}//end mapAllPages()

	/**
	 * Map every row of one page and add the outcomes to the tally.
	 *
	 * @param array{rows: array<int, mixed>, target: ObjectFindTarget}                      $job   The page's rows and the Woo target.
	 * @param array{mapped: int, failed: int, unmapped: array<string, array<int, string>>} $tally The tally so far.
	 *
	 * @return array{mapped: int, failed: int, unmapped: array<string, array<int, string>>} The tally.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function mapRows(array $job, array $tally): array {
		$objects = $this->woo->getObjectService();
		foreach ($job['rows'] as $row) {
			$tally = $this->mapOne(objects: $objects, target: $job['target'], assessment: self::asArray(row: $row), tally: $tally);
		}

		return $tally;
	}//end mapRows()

	/**
	 * One page of assessments, read as the system; null when the read failed (logged).
	 *
	 * @param ObjectFindTarget $target The Woo register and assessment schema.
	 * @param int              $page   The page, from 1.
	 *
	 * @return array<int, mixed>|null The rows, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private function assessmentPage(ObjectFindTarget $target, int $page): ?array {
		try {
			return (array)($this->woo->getObjectService()?->searchObjectsPaginated(
				query: ['@self' => ['register' => $target->register, 'schema' => $target->schema], '_limit' => self::PAGE_SIZE, '_page' => $page],
				_rbac: false,
				_multitenancy: false
			)['results'] ?? []);
		} catch (Throwable $e) {
			$this->logger->error('MapStoredRefusalGrounds: reading assessments failed', ['exception' => $e->getMessage()]);
			return null;
		}
	}//end assessmentPage()

	/**
	 * Say what was mapped, and name each assessment that keeps a code that could not be mapped.
	 *
	 * @param IOutput                                                                       $output The repair output.
	 * @param array{mapped: int, failed: int, unmapped: array<string, array<int, string>>} $tally  The tally.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#2-unit-complexity
	 */
	private static function report(IOutput $output, array $tally): void {
		$output->info(
			'MapStoredRefusalGrounds: ' . $tally['mapped'] . ' assessment(s) mapped, '
			. count($tally['unmapped']) . ' with a code that could not be mapped, '
			. $tally['failed'] . ' could not be saved.'
		);
		foreach ($tally['unmapped'] as $uuid => $codes) {
			$output->warning('MapStoredRefusalGrounds: assessment ' . $uuid . ' keeps unmapped code(s) ' . implode(', ', $codes));
		}
	}//end report()

	/**
	 * The settled codes for a list of earlier codes, and the codes that do not map.
	 *
	 * @param array<int, string> $codes The stored codes.
	 *
	 * @return array{mapped: array<int, string>, unmapped: array<int, string>} The result.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-refusal-grounds-come-from-dossiq-with-a-read-only-snapshot-for-redaction-only-req-wvc-003
	 */
	public static function map(array $codes): array {
		$mapped = [];
		$unmapped = [];
		foreach ($codes as $code) {
			$code = trim((string)$code);
			$mapped[] = (self::EARLIER_TO_SETTLED[$code] ?? $code);
			if (self::hasNoOneMeaning(code: $code) === true) {
				// Kept as stored: a code without one meaning is never guessed.
				$unmapped[] = $code;
			}
		}

		return ['mapped' => array_values(array_unique($mapped)), 'unmapped' => $unmapped];
	}//end map()

	/**
	 * Whether a stored code is neither settled nor known to be unchanged.
	 *
	 * @param string $code The stored code.
	 *
	 * @return bool True when the code is kept as stored and reported.
	 */
	private static function hasNoOneMeaning(string $code): bool {
		return isset(self::EARLIER_TO_SETTLED[$code]) === false && in_array($code, self::EARLIER_UNCHANGED, true) === false;
	}//end hasNoOneMeaning()

	/**
	 * Map one assessment when it is unmarked and cites a ground.
	 *
	 * @param object                                                         $objects    OpenRegister's object service.
	 * @param ObjectFindTarget                                               $target     The register and schema.
	 * @param array<string, mixed>                                           $assessment The assessment.
	 * @param array{mapped: int, failed: int, unmapped: array<string, array>} $tally     The running tally.
	 *
	 * @return array{mapped: int, failed: int, unmapped: array<string, array>} The tally.
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function mapOne(object $objects, ObjectFindTarget $target, array $assessment, array $tally): array {
		$grounds = $assessment['weigeringsgronden'] ?? [];
		if (is_array($grounds) === false || $grounds === []
			|| (string)($assessment['groundsListVersion'] ?? '') !== ''
		) {
			return $tally;
		}

		return $this->saveMapped(
			store: ['objects' => $objects, 'target' => $target],
			mapping: ['assessment' => $assessment, 'result' => self::map(codes: $grounds), 'tally' => $tally]
		);
	}//end mapOne()

	/**
	 * Save an assessment with its mapped grounds on the settled list and count the outcome.
	 *
	 * @param array{objects: object, target: ObjectFindTarget} $store   OpenRegister's object service and the register and schema.
	 * @param array<string, mixed>                             $mapping The assessment, its mapped grounds (`result`) and the running tally.
	 *
	 * @return array{mapped: int, failed: int, unmapped: array<string, array>} The tally.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function saveMapped(array $store, array $mapping): array {
		['assessment' => $assessment, 'result' => $result, 'tally' => $tally] = $mapping;
		$uuid = (string)($assessment['id'] ?? ($assessment['@self']['id'] ?? ''));
		try {
			$mapped = self::withMappedGrounds(assessment: $assessment, result: $result);
			$store['objects']->saveObject(object: $mapped, options: new ObjectSaveOptions(target: $store['target']), _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->error('MapStoredRefusalGrounds: saving an assessment failed', ['uuid' => $uuid, 'exception' => $e->getMessage()]);
			$tally['failed']++;
			return $tally;
		}

		$tally['mapped']++;
		$tally['unmapped'] = array_replace($tally['unmapped'], self::unmappedOf(uuid: $uuid, unmapped: $result['unmapped']));

		return $tally;
	}//end saveMapped()

	/**
	 * The tally entry for an assessment's unmapped grounds: none when every ground mapped.
	 *
	 * @param string             $uuid     The assessment.
	 * @param array<int, string> $unmapped Its grounds that did not map.
	 *
	 * @return array<string, array<int, string>>
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function unmappedOf(string $uuid, array $unmapped): array {
		if ($unmapped === []) {
			return [];
		}

		return [$uuid => $unmapped];
	}//end unmappedOf()

	/**
	 * The assessment as it is saved: without `@self`, with its mapped grounds on the settled list.
	 *
	 * @param array<string, mixed> $assessment The assessment as read.
	 * @param array<string, mixed> $result     Its `mapped` and `unmapped` grounds.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private static function withMappedGrounds(array $assessment, array $result): array {
		unset($assessment['@self']);
		$assessment['weigeringsgronden']  = $result['mapped'];
		$assessment['unmappedGrounds']    = $result['unmapped'];
		$assessment['groundsListVersion'] = RefusalGrounds::SETTLED_LIST_VERSION;

		return $assessment;
	}//end withMappedGrounds()

	/**
	 * A search row as a plain array.
	 *
	 * @param mixed $row The row: an array, or an entity with jsonSerialize().
	 *
	 * @return array<string, mixed> The row.
	 */
	private static function asArray(mixed $row): array {
		if (is_array($row) === true) {
			return $row;
		}

		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			return (array)$row->jsonSerialize();
		}

		return [];
	}//end asArray()
}//end class
