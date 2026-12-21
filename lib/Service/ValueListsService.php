<?php

/**
 * OpenCatalogi Value Lists Service.
 *
 * Every entry of every controlled list OpenCatalogi uses, in one shape, for
 * the integrators' page and its JSON twin: the TOOI and DiWoo lists behind
 * {@see TooiVocabularyService}, the DCAT lists behind {@see DcatVocabularyService}
 * and the Woo refusal grounds behind {@see Woo\RefusalGrounds}. It reads each
 * list through the service that owns it, so a list that moves to OpenRegister's
 * vocabulary register moves here with it.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * @version GIT: <git_id>
 * @link https://www.OpenCatalogi.nl
 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use OCA\OpenCatalogi\Contract\AppIdentity;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds;
use OCA\OpenCatalogi\Service\Disclosure\RefusalGroundsUnavailableException;
use OCP\IAppConfig;
use RuntimeException;

/**
 * Lists every controlled-list entry as `{scheme, schemeUri, code, label, uri, status, lastRefreshAt}`.
 *
 * @spec openspec/specs/woo-compliance/spec.md
 */
class ValueListsService {

	/**
	 * The app config key under which a refresh records its moment per scheme.
	 */
	public const REFRESH_STATE_KEY = 'tooi_scheme_state';

	/**
	 * The schemes this page lists, in the order it lists them.
	 */
	public const SCHEMES = [
		'informatiecategorieen',
		'soortHandeling',
		'documentsoorten',
		'talen',
		'hvdCategories',
		'dataThemes',
		'weigeringsgronden',
	];

	/**
	 * The TOOI set of the Woo information categories.
	 */
	private const INFORMATIECATEGORIEEN_SET = 'https://identifier.overheid.nl/tooi/set/scw_woo_informatiecategorieen';

	/**
	 * The EU data-theme authority table.
	 */
	private const DATA_THEME_SET = 'http://publications.europa.eu/resource/authority/data-theme';

	/**
	 * Constructor.
	 *
	 * @param TooiVocabularyService $tooi      The TOOI and DiWoo lists.
	 * @param DcatVocabularyService $dcat      The DCAT lists.
	 * @param RefusalGrounds        $grounds   The Woo refusal grounds.
	 * @param IAppConfig            $appConfig Where a refresh records its moment per scheme.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly TooiVocabularyService $tooi,
		private readonly DcatVocabularyService $dcat,
		private readonly RefusalGrounds $grounds,
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Every entry, optionally of one scheme.
	 *
	 * An unreadable list is left out rather than answered empty-and-fine; the
	 * schemes that could not be read are named in `unavailable`.
	 *
	 * @param string|null $scheme One of {@see self::SCHEMES}, or null for all.
	 *
	 * @return array{results: array<int, array<string, mixed>>, total: int, schemes: array<int, string>, unavailable: array<int, string>}
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	public function entries(?string $scheme = null): array {
		$schemes = self::schemesFor(scheme: $scheme);
		['results' => $results, 'unavailable' => $unavailable] = $this->readSchemes(schemes: $schemes, refreshed: $this->refreshState());

		return [
			'results' => $results,
			'total' => count($results),
			'schemes' => $schemes,
			'unavailable' => $unavailable,
		];
	}//end entries()

	/**
	 * The lists to read: the one asked for when it is a known list, else all of them.
	 *
	 * @param string|null $scheme One of {@see self::SCHEMES}, or null or empty for all.
	 *
	 * @return array<int, string> The list names; none when the one asked for is unknown.
	 */
	private static function schemesFor(?string $scheme): array {
		if ($scheme === null || $scheme === '') {
			return self::SCHEMES;
		}

		return array_values(array_intersect(self::SCHEMES, [$scheme]));
	}//end schemesFor()

	/**
	 * The stamped rows of each list, and the lists that could not be read.
	 *
	 * @param array<int, string> $schemes   The list names.
	 * @param array<string, mixed> $refreshed The last refresh of each list, by name.
	 *
	 * @return array{results: array<int, array<string, mixed>>, unavailable: array<int, string>}
	 */
	private function readSchemes(array $schemes, array $refreshed): array {
		$results = [];
		$unavailable = [];
		foreach ($schemes as $name) {
			try {
				$rows = $this->rowsOf(scheme: $name);
			} catch (RefusalGroundsUnavailableException | RuntimeException $e) {
				// The refusal grounds, or a list the vocabulary register cannot answer.
				$unavailable[] = $name;
				continue;
			}

			array_push($results, ...self::stamped(rows: $rows, refreshedAt: ($refreshed[$name] ?? null)));
		}

		return ['results' => $results, 'unavailable' => $unavailable];
	}//end readSchemes()

	/**
	 * The rows of one list, each stamped with the list's last refresh.
	 *
	 * @param iterable<array<string, mixed>> $rows        The list's rows.
	 * @param mixed                          $refreshedAt The list's last refresh, or null.
	 *
	 * @return array<int, array<string, mixed>> The stamped rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-3.2
	 */
	private static function stamped(iterable $rows, $refreshedAt): array {
		$stamped = [];
		foreach ($rows as $row) {
			$row['lastRefreshAt'] = $refreshedAt;
			$stamped[] = $row;
		}

		return $stamped;
	}//end stamped()

	/**
	 * The entries of {@see self::entries()} grouped per scheme, in the order the page lists them.
	 *
	 * A scheme that could not be read is kept, with no entries and `unavailable` true, so the page
	 * says so rather than leaving the list out silently.
	 *
	 * @param string|null $scheme One of {@see self::SCHEMES}, or null for all.
	 *
	 * @return array<int, array<string, mixed>> Per scheme: `scheme`, `schemeUri`, `lastRefreshAt` (string or null),
	 *                                           `unavailable` (bool) and `entries` (the rows of {@see self::entries()}).
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
	 */
	public function grouped(?string $scheme = null): array {
		$answer = $this->entries(scheme: $scheme);
		$entries = array_fill_keys(keys: $answer['schemes'], value: []);
		foreach ($answer['results'] as $row) {
			$entries[$row['scheme']][] = $row;
		}

		$groups = [];
		foreach ($entries as $name => $rows) {
			$groups[] = $this->groupOf(name: $name, rows: $rows, unavailable: $answer['unavailable']);
		}

		return $groups;
	}//end grouped()

	/**
	 * One scheme's group with its entries and refresh state.
	 *
	 * @param int|string $name        The scheme name.
	 * @param array      $rows        The scheme's entries.
	 * @param array      $unavailable The schemes that could not be read.
	 *
	 * @return array The group.
	 */
	private function groupOf(int|string $name, array $rows, array $unavailable): array {
		$first = ($rows[0] ?? []);

		return [
			'scheme' => (string)$name,
			'schemeUri' => (string)($first['schemeUri'] ?? ''),
			'lastRefreshAt' => ($first['lastRefreshAt'] ?? null),
			'unavailable' => in_array(needle: $name, haystack: $unavailable, strict: true),
			'entries' => $rows,
		];
	}//end groupOf()

	/**
	 * The groups of {@see self::grouped()} when nothing could be read: every asked scheme, unavailable.
	 *
	 * @param string|null $scheme One of {@see self::SCHEMES}, or null for all.
	 *
	 * @return array<int, array<string, mixed>> The groups, each without entries.
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-every-list-entry-is-on-one-page-for-integrators-req-wvc-004
	 */
	public function unavailableGroups(?string $scheme = null): array {
		$names = self::SCHEMES;
		if ($scheme !== null) {
			$names = [$scheme];
		}

		$group = static fn (string $name): array => ['scheme' => $name, 'schemeUri' => '', 'lastRefreshAt' => null, 'unavailable' => true, 'entries' => []];

		return array_map(callback: $group, array: $names);
	}//end unavailableGroups()

	/**
	 * The entries of one scheme, without their refresh moment.
	 *
	 * @param string $scheme The scheme.
	 *
	 * @return array<int, array<string, mixed>> The entries.
	 *
	 * @throws RefusalGroundsUnavailableException When the refusal grounds cannot be read.
	 * @throws RuntimeException When the vocabulary register cannot be read.
	 */
	private function rowsOf(string $scheme): array {
		return match ($scheme) {
			'informatiecategorieen' => $this->keyedRows(
				set: ['scheme' => $scheme, 'schemeUri' => self::INFORMATIECATEGORIEEN_SET],
				list: $this->tooi->informatiecategorieList()
			),
			'soortHandeling' => $this->uriRows(
				set: ['scheme' => $scheme, 'schemeUri' => TooiVocabularyService::HANDLING_SCHEME],
				list: $this->tooi->soortHandelingList()
			),
			'documentsoorten' => $this->memberRows(
				set: ['scheme' => $scheme, 'schemeUri' => TooiVocabularyService::DOCUMENT_TYPE_SCHEME],
				list: $this->tooi->documentsoortList()
			),
			'talen' => $this->memberRows(
				set: ['scheme' => $scheme, 'schemeUri' => TooiVocabularyService::LANGUAGE_SCHEME],
				list: $this->tooi->languageList()
			),
			'hvdCategories' => $this->keyedRows(set: ['scheme' => $scheme, 'schemeUri' => ''], list: $this->dcat->hvdCategoryList()),
			'dataThemes' => $this->uriRows(set: ['scheme' => $scheme, 'schemeUri' => self::DATA_THEME_SET], list: $this->dcat->dataThemeList()),
			'weigeringsgronden' => $this->groundRows(scheme: $scheme),
			default => [],
		};
	}//end rowsOf()

	/**
	 * Rows of a list keyed by code, each `{uri, label}`.
	 *
	 * @param array{scheme: string, schemeUri: string}         $set  The scheme and its URI, or empty.
	 * @param array<string, array{uri: string, label: string}> $list The list.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function keyedRows(array $set, array $list): array {
		$rows = [];
		foreach ($list as $code => $entry) {
			$rows[] = $this->row(set: $set, entry: ['code' => (string)$code, 'label' => (string)$entry['label'], 'uri' => (string)$entry['uri']]);
		}

		return $rows;
	}//end keyedRows()

	/**
	 * Rows of a list mapping a code to its URI; the code is the label.
	 *
	 * @param array{scheme: string, schemeUri: string} $set  The scheme and its URI, or empty.
	 * @param array<string, string>                    $list The list.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function uriRows(array $set, array $list): array {
		$rows = [];
		foreach ($list as $code => $uri) {
			$rows[] = $this->row(set: $set, entry: ['code' => (string)$code, 'label' => (string)$code, 'uri' => (string)$uri]);
		}

		return $rows;
	}//end uriRows()

	/**
	 * Rows of a list of `{code, label, uri}` members.
	 *
	 * @param array{scheme: string, schemeUri: string}                     $set  The scheme and its URI, or empty.
	 * @param array<int, array{code: string, label: string, uri: string}> $list The members.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function memberRows(array $set, array $list): array {
		$rows = [];
		foreach ($list as $member) {
			$rows[] = $this->row(set: $set, entry: ['code' => (string)$member['code'], 'label' => (string)$member['label'], 'uri' => (string)$member['uri']]);
		}

		return $rows;
	}//end memberRows()

	/**
	 * The refusal grounds, the statute article as their URI.
	 *
	 * @param string $scheme The scheme.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 *
	 * @throws RefusalGroundsUnavailableException When the grounds cannot be read.
	 */
	private function groundRows(string $scheme): array {
		$rows = [];
		foreach ($this->grounds->list() as $ground) {
			$rows[] = $this->row(
				set: ['scheme' => $scheme, 'schemeUri' => ''],
				entry: [
					'code' => (string)$ground['code'],
					'label' => (string)($ground['label'] ?? ''),
					'uri' => (string)($ground['legalSource'] ?? ''),
					'status' => (string)($ground['status'] ?? 'active'),
				]
			);
		}

		return $rows;
	}//end groundRows()

	/**
	 * One row.
	 *
	 * @param array{scheme: string, schemeUri: string}                            $set   The scheme and its URI, or empty.
	 * @param array{code: string, label: string, uri: string, status?: string} $entry The entry's code, label and resource
	 *                                                                                URI, and its status (active, the default, or deprecated).
	 *
	 * @return array<string, mixed> The row.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#1-unit-interfacing-445---486
	 */
	private function row(array $set, array $entry): array {
		return [
			'scheme' => $set['scheme'],
			'schemeUri' => $set['schemeUri'],
			'code' => $entry['code'],
			'label' => $entry['label'],
			'uri' => $entry['uri'],
			'status' => ($entry['status'] ?? 'active'),
		];
	}//end row()


	/**
	 * The moment of the last refresh per scheme, as a refresh records it.
	 *
	 * @return array<string, string> Scheme to ISO 8601 moment.
	 */
	private function refreshState(): array {
		$state = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::REFRESH_STATE_KEY, '{}'), true);
		if (is_array($state) === false) {
			return [];
		}

		$moments = [];
		foreach ($state as $scheme => $entry) {
			if (is_array($entry) === true && is_string($entry['lastRefreshAt'] ?? null) === true) {
				$moments[(string)$scheme] = $entry['lastRefreshAt'];
			}
		}

		return $moments;
	}//end refreshState()
}//end class
