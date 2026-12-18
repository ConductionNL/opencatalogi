<?php

/**
 * Refresh the TOOI value lists from their national sources now.
 *
 * @category Command
 * @package  OCA\OpenCatalogi\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://OpenCatalogi.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Command;

use InvalidArgumentException;
use OCA\OpenCatalogi\Contract\ValueListRefreshInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ opencatalogi:value-lists:refresh`: the daily value-list refresh, run now
 * (REQ-IMC-004). A fresh install has no Woo categories or document actions
 * until the lists are in, so a setup script runs this before it writes Woo
 * publications.
 *
 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
 */
class ValueListRefreshCommand extends MaintenanceCommand {

	/**
	 * Wire the refresh the daily job uses.
	 *
	 * @param ValueListRefreshInterface $refresh Downloads and imports the lists.
	 *
	 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
	 */
	public function __construct(
		private readonly ValueListRefreshInterface $refresh,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Define the name, description and options.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
	 */
	protected function configure(): void {
		$this->setName(name: 'opencatalogi:value-lists:refresh')
			->setDescription('Refresh the TOOI value lists (Woo categories, document actions, organisations, ...) from their sources now.');
		$this->addOutputOption();
	}//end configure()

	/**
	 * Refresh every list and report each.
	 *
	 * @param InputInterface  $input  Console input.
	 * @param OutputInterface $output Console output.
	 *
	 * @return int 0 when every list was refreshed, 1 when one was not, 2 on wrong usage.
	 *
	 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$this->wantsJson(input: $input);
		} catch (InvalidArgumentException $e) {
			return $this->wrongUsage(output: $output, message: $e->getMessage());
		}

		$results = $this->refresh->refreshAll();
		$failed = count(array_filter($results, static fn (array $result): bool => ($result['error'] ?? null) !== null));
		$this->writeResult(input: $input, output: $output, lines: self::refreshLines(results: $results, failed: $failed), data: $results);

		return self::exitCode(failed: ($failed > 0));
	}//end execute()

	/**
	 * One line per list with its counts or its error, then the totals.
	 *
	 * @param array<string, array<string, mixed>> $results The result of each list, keyed by list.
	 * @param int                                 $failed  How many lists were not refreshed.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function refreshLines(array $results, int $failed): array {
		$lines = [];
		foreach ($results as $key => $result) {
			$lines[] = self::listLine(key: (string) $key, result: $result);
		}

		$lines[] = sprintf('Refreshed %d value lists, %d failed.', count($results), $failed);

		return $lines;
	}//end refreshLines()

	/**
	 * The line of one list: its counts, or its error.
	 *
	 * @param string               $key    The list.
	 * @param array<string, mixed> $result The list's result.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-12-03-value-lists-refresh-from-the-command-line/specs/maintenance-commands/spec.md#requirement-the-value-lists-are-refreshed-from-the-command-line-req-imc-004
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function listLine(string $key, array $result): string {
		$error = ($result['error'] ?? null);
		if ($error !== null) {
			return self::outcomePrefix(success: false) . $key . ': ' . $error;
		}

		return self::outcomePrefix(success: true) . sprintf(
			'%s: %d created, %d updated, %d deprecated',
			$key,
			(int) ($result['created'] ?? 0),
			(int) ($result['updated'] ?? 0),
			(int) ($result['deprecated'] ?? 0)
		);
	}//end listLine()

}//end class
