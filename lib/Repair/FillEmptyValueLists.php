<?php

/**
 * OpenCatalogi repair step: fill the value lists a new instance does not hold yet.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Repair
 * @package  OCA\OpenCatalogi\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Repair;

use OCA\OpenCatalogi\Contract\VocabularyRegisterInterface;
use OCA\OpenCatalogi\Service\Vocabulary\ValueListRefresh;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the daily value-list refresh once at install when a scheme is still empty.
 *
 * The lists live only in OpenRegister's vocabulary register (no bundled copy), and
 * `TooiSchemeRefresh` fills them on its first cron tick. Until then every Woo
 * publication is refused as incomplete, because neither its `wooCategory` nor its
 * `soortHandeling` resolves: an example set installed right after `occ app:enable`
 * had all its publications refused that way. This step does the first fill on the
 * install itself, through the same guarded refresh.
 *
 * Idempotent: when every scheme holds an active concept nothing is downloaded. Never
 * raises: a register that cannot be read or a failed download is reported, and the
 * daily job tries again.
 *
 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
 */
class FillEmptyValueLists implements IRepairStep {

	/**
	 * Constructor.
	 *
	 * @param ValueListRefresh            $refresh    The guarded refresh the daily job runs, and its sources.
	 * @param VocabularyRegisterInterface $vocabulary OpenRegister's vocabulary register.
	 * @param LoggerInterface             $logger     The logger.
	 */
	public function __construct(
		private readonly ValueListRefresh $refresh,
		private readonly VocabularyRegisterInterface $vocabulary,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's name, as shown by `occ upgrade`.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
	 */
	public function getName(): string {
		return 'Fill the OpenCatalogi value lists the vocabulary register does not hold yet';
	}//end getName()

	/**
	 * Refresh every list when one of them is empty.
	 *
	 * @param IOutput $output The install or upgrade output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
	 */
	public function run(IOutput $output): void {
		$empty = $this->readEmptySchemes(output: $output);
		if ($empty === null) {
			return;
		}

		if ($empty === []) {
			$output->info('Every value list is in the vocabulary register.');
			return;
		}

		$output->info('Filling the value lists the vocabulary register does not hold yet: ' . implode(', ', $empty) . '.');
		foreach ($this->refresh->refreshAll() as $key => $result) {
			$this->report(key: (string)$key, result: $result, output: $output);
		}
	}//end run()

	/**
	 * The keys of the empty schemes; null, logged and reported, when the vocabulary register cannot be read.
	 *
	 * @param IOutput $output The install or upgrade output.
	 *
	 * @return array<int, string>|null The keys, or null.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
	 */
	private function readEmptySchemes(IOutput $output): ?array {
		try {
			return $this->emptySchemes();
		} catch (Throwable $e) {
			$this->logger->warning(
				'[FillEmptyValueLists] The vocabulary register cannot be read: ' . $e->getMessage(),
				['app' => 'opencatalogi', 'exception' => $e]
			);
			$output->warning('The value lists were not filled, the vocabulary register cannot be read: ' . $e->getMessage());
			return null;
		}
	}//end readEmptySchemes()

	/**
	 * The keys of the sources whose scheme holds no active concept.
	 *
	 * @return array<int, string> The keys, in source order.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
	 */
	private function emptySchemes(): array {
		$empty = [];
		foreach ($this->refresh->sources() as $source) {
			if ($this->vocabulary->activeConceptUris(schemeUri: $source['scheme']) === []) {
				$empty[] = $source['key'];
			}
		}

		return $empty;
	}//end emptySchemes()

	/**
	 * Report one list's refresh.
	 *
	 * @param string               $key    The source's key.
	 * @param array<string, mixed> $result Its result: counts, or the error.
	 * @param IOutput              $output The install or upgrade output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-each-scheme-is-refreshed-from-its-national-source-daily-req-wvc-002
	 */
	private function report(string $key, array $result, IOutput $output): void {
		if (is_string($result['error'] ?? null) === true) {
			$output->warning('The value list ' . $key . ' was not filled: ' . $result['error']);
			return;
		}

		$output->info('The value list ' . $key . ': ' . (int)($result['created'] ?? 0) . ' created, ' . (int)($result['updated'] ?? 0) . ' updated.');
	}//end report()
}//end class
