<?php

/**
 * Tests for the Notubiz council documents harvest, run over recorded responses.
 *
 * The flow is configuration that OpenRegister and integriq execute, so this
 * test replays it itself over Notubiz's public endpoints as recorded: the
 * events page is read at the synchronization's `resultsPosition`, each
 * meeting goes through the flow's own meeting filter, the source-call step's
 * own endpoint template picks the recorded meeting detail, the set-fields
 * step's own JSON Logic collects the meeting's documents, and each document
 * goes through the flow's own document filter, its own mapping (Twig, as
 * OpenRegister renders it), the upsert on the write node's own `match` and the
 * file step's own id and file paths. A changed step changes what this replay
 * writes, which is what the change's REQ-CDH-003 is about: a second run
 * updates and creates nothing.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-12-07-council-documents-from-notubiz-and-ibabs/tasks.md#2-3
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Flow;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @coversNothing The flow and its mapping are configuration; nothing in lib/ runs here.
 */
class CouncilHarvestFlowTest extends TestCase {

	/**
	 * The public, non-confidential documents of the recorded meeting, by source identifier.
	 */
	private const PUBLIC_DOCUMENTS = [
		'notubiz:17514147',
		'notubiz:17599317',
		'notubiz:17619686',
		'notubiz:17619685',
		'notubiz:17539823',
		'notubiz:90000002',
	];

	/**
	 * The Notubiz flow.
	 *
	 * @var array<string, mixed>
	 */
	private array $flow;

	/**
	 * The mappings of the fragment, by slug.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $mappings;

	/**
	 * The Notubiz synchronization and rule templates.
	 *
	 * @var array<string, mixed>
	 */
	private array $kind;

	/**
	 * The publications written so far, by match key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * How many writes created a publication and how many updated one.
	 *
	 * @var array{created: int, updated: int}
	 */
	private array $counts = ['created' => 0, 'updated' => 0];

	/**
	 * The endpoints the source-call step requested.
	 *
	 * @var array<int, string>
	 */
	private array $calls = [];

	/**
	 * Read the shipped fragment and sources file.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$root     = __DIR__ . '/../../..';
		$fragment = json_decode((string)file_get_contents($root . '/lib/Settings/register.d/council-documents-harvest.json'), true);
		$sources  = json_decode((string)file_get_contents($root . '/lib/Settings/council-documents-sources.json'), true);

		$this->kind     = $sources['kinds']['notubiz'];
		$this->mappings = $fragment['components']['mappings'];
		foreach ($fragment['components']['schemas']['publication']['configuration']['x-openregister-flows'] as $flow) {
			if ($flow['name'] === $this->kind['flow']) {
				$this->flow = $flow;
			}
		}

		$this->assertNotEmpty($this->flow ?? null, 'the Notubiz flow is shipped under the name the sources file names');
	}//end setUp()

	/**
	 * Every public document of a public meeting becomes one concept
	 * publication, and the file step after the write finds its object and its file.
	 *
	 * @return void
	 */
	public function testAPublicDocumentBecomesAConceptPublicationWithItsFile(): void {
		$files = $this->harvest(page: $this->recordedPage(), detail: $this->recordedMeeting());

		$this->assertSame(self::PUBLIC_DOCUMENTS, array_keys($this->store));
		$this->assertSame(
			[
				'title' => 'Agenda raadsvergadering 3 en 5 november 2026',
				'summary' => 'Raadsvergadering, vergadering van 2026-11-03',
				'wooCategory' => 'infocat008',
				'caseReference' => 'notubiz:17514147',
			],
			$this->store['notubiz:17514147']
		);
		$this->assertArrayNotHasKey('publicationDate', $this->store['notubiz:17514147'], 'a concept carries no publication date');
		$this->assertSame('https://api.notubiz.nl/document/17514147/1', $files['notubiz:17514147']);
		$this->assertSame(['created' => 6, 'updated' => 0], $this->counts);
	}//end testAPublicDocumentBecomesAConceptPublicationWithItsFile()

	/**
	 * A confidential document, and every document of a confidential agenda item, is never written.
	 *
	 * @return void
	 */
	public function testADocumentNotMarkedPublicIsNotWritten(): void {
		$this->harvest(page: $this->recordedPage(), detail: $this->recordedMeeting());

		$this->assertArrayNotHasKey('notubiz:90000001', $this->store, 'a confidential document');
		$this->assertArrayNotHasKey('notubiz:90000003', $this->store, 'a document of a confidential agenda item');
	}//end testADocumentNotMarkedPublicIsNotWritten()

	/**
	 * A meeting for members only and an event that is not a meeting are never
	 * read: only the public meeting's detail is requested.
	 *
	 * @return void
	 */
	public function testANonPublicMeetingIsNotRead(): void {
		$this->harvest(page: $this->recordedPage(), detail: $this->recordedMeeting());

		$this->assertSame(['/events/meetings/1396438'], $this->calls);
	}//end testANonPublicMeetingIsNotRead()

	/**
	 * A document on a nested agenda item is written like one on a top-level item.
	 *
	 * @return void
	 */
	public function testADocumentOfANestedAgendaItemIsWritten(): void {
		$this->harvest(page: $this->recordedPage(), detail: $this->recordedMeeting());

		$this->assertSame('Raadsvoorstel vaststellen bestemmingsplan Centrum', $this->store['notubiz:90000002']['title']);
	}//end testADocumentOfANestedAgendaItemIsWritten()

	/**
	 * A second run over the same responses, with one title corrected at the
	 * source, updates the publication it wrote and creates nothing.
	 *
	 * @return void
	 */
	public function testASecondRunUpdatesAndCreatesNothing(): void {
		$detail = $this->recordedMeeting();
		$this->harvest(page: $this->recordedPage(), detail: $detail);

		$detail['meeting']['agenda_items'][1]['documents'][0]['title'] = 'Agenda raadsvergadering 3 en 5 november 2026 (gewijzigd)';
		$this->counts = ['created' => 0, 'updated' => 0];
		$this->harvest(page: $this->recordedPage(), detail: $detail);

		$this->assertSame(['created' => 0, 'updated' => 6], $this->counts);
		$this->assertCount(6, $this->store);
		$this->assertSame('Agenda raadsvergadering 3 en 5 november 2026 (gewijzigd)', $this->store['notubiz:17514147']['title']);
	}//end testASecondRunUpdatesAndCreatesNothing()

	/**
	 * The recorded events page.
	 *
	 * @return array<string, mixed>
	 */
	private function recordedPage(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/notubiz/events-page.json'), true);
	}//end recordedPage()

	/**
	 * The recorded detail of meeting 1396438.
	 *
	 * @return array<string, mixed>
	 */
	private function recordedMeeting(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/notubiz/meeting-1396438.json'), true);
	}//end recordedMeeting()

	/**
	 * Replay the flow over one events page and one meeting detail, following
	 * its edges from the paginate node.
	 *
	 * @param array<string, mixed> $page   The raw events page.
	 * @param array<string, mixed> $detail The raw detail of the public meeting.
	 *
	 * @return array<string, string> The file address the file step reads, by the publication it attaches to.
	 */
	private function harvest(array $page, array $detail): array {
		$nodes = array_column($this->flow['nodes'], null, 'id');
		$order = $this->chainFrom(start: 'meetings');
		$this->assertSame(
			[
				'openregister.explode',
				'openregister.filter',
				'openconnector.source-call',
				'openregister.set-fields',
				'openregister.explode',
				'openregister.filter',
				'openregister.map',
				'openregister.object-write',
				'openconnector.fetch-file',
			],
			array_map(static fn (string $id): string => $nodes[$id]['type'], $order)
		);
		$this->assertSame('opencatalogi-council-documents-notubiz', $nodes['meetings']['config']['synchronization']);
		[$eachMeeting, $meetingFilter, $call, $collect, $eachDocument, $documentFilter, $map, $write, $file] = array_map(
			static fn (string $id): array => $nodes[$id]['config'],
			$order
		);

		// What source-paginate hands on: the page's items at the synchronization's resultsPosition.
		$results = $page[$this->kind['synchronization']['sourceConfig']['resultsPosition']];
		$items   = $this->explode(items: [['page' => ['results' => $results]]], config: $eachMeeting);
		$items = array_filter($items, fn (array $item): bool => $this->logic(rule: $meetingFilter['condition'], data: ['json' => $item]) === true);
		$items = array_map(fn (array $item): array => $this->call(config: $call, item: $item, detail: $detail), $items);
		$items = array_map(fn (array $item): array => $this->compute(config: $collect, item: $item), $items);
		$items = $this->explode(items: $items, config: $eachDocument);
		$items = array_filter($items, fn (array $item): bool => $this->logic(rule: $documentFilter['condition'], data: ['json' => $item]) === true);

		$files = [];
		foreach ($items as $item) {
			$item = $this->mapped(slug: $map['mapping'], input: $item);
			[$key, $item] = $this->upsert(write: $write, item: $item);

			$this->assertSame($this->kind['rule']['slug'], $file['rule']);
			$this->assertNotEmpty($this->at(data: $item, path: $file['objectIdPath']), 'the file step finds the written object');
			$files[$key] = (string)$this->at(data: $item, path: $this->kind['rule']['configuration']['fetch_file']['filePath']);
		}

		return $files;
	}//end harvest()

	/**
	 * The node ids after a node, following the single outgoing edge of each.
	 *
	 * @param string $start The node to start after.
	 *
	 * @return array<int, string>
	 */
	private function chainFrom(string $start): array {
		$next  = array_column($this->flow['edges'], 'to', 'from');
		$chain = [];
		$at    = $start;
		while (isset($next[$at]) === true) {
			$at      = $next[$at];
			$chain[] = $at;
		}

		return $chain;
	}//end chainFrom()

	/**
	 * One item per entry of the list at the explode step's path.
	 *
	 * @param array<int, array<string, mixed>> $items  The items.
	 * @param array<string, mixed>             $config The explode config.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function explode(array $items, array $config): array {
		$out = [];
		foreach ($items as $item) {
			$base = [];
			if ($config['keepRecord'] === true) {
				$base = $item;
			}

			foreach ((array)$this->at(data: $item, path: $config['path']) as $entry) {
				$out[] = $base + [$config['as'] => $entry];
			}
		}

		return $out;
	}//end explode()

	/**
	 * The source-call step: its endpoint rendered from the item, the recorded
	 * response under its output key and its response mapping applied.
	 *
	 * @param array<string, mixed> $config The source-call config.
	 * @param array<string, mixed> $item   The item.
	 * @param array<string, mixed> $detail The recorded meeting detail.
	 *
	 * @return array<string, mixed> The item with the response.
	 */
	private function call(array $config, array $item, array $detail): array {
		$this->assertSame($this->kind['source'], $config['source']);
		$this->assertArrayNotHasKey('query', $config, 'format and version come from the source configuration; repeating them sends each twice');
		$endpoint = (string)preg_replace_callback(
			'/\{\{\s*([\w.]+)\s*\}\}/',
			fn (array $match): string => (string)$this->at(data: $item, path: $match[1]),
			$config['endpoint']
		);
		$this->calls[] = $endpoint;
		$this->assertSame('/events/meetings/' . $detail['meeting']['id'], $endpoint, 'only the recorded meeting is requested');

		$item[$config['output']] = ['body' => $detail];
		foreach ($config['responseMapping'] as $target => $selector) {
			$item[$target] = $this->at(data: $detail, path: $selector);
		}

		return $item;
	}//end call()

	/**
	 * The set-fields step's computed fields, each a JSON Logic expression over the item.
	 *
	 * @param array<string, mixed> $config The set-fields config.
	 * @param array<string, mixed> $item   The item.
	 *
	 * @return array<string, mixed> The item with the computed fields.
	 */
	private function compute(array $config, array $item): array {
		$data = ['json' => $item];
		foreach ($config['compute'] as $field => $logic) {
			$item[$field] = $this->logic(rule: $logic, data: $data);
		}

		return $item;
	}//end compute()

	/**
	 * Render a mapping as OpenRegister does without pass-through: each dotted
	 * key a path in a fresh output, each value a Twig template over the input.
	 * Empty values are left out.
	 *
	 * @param string               $slug  The mapping slug.
	 * @param array<string, mixed> $input The item being mapped.
	 *
	 * @return array<string, mixed> The mapped item.
	 */
	private function mapped(string $slug, array $input): array {
		$this->assertFalse($this->mappings[$slug]['passThrough']);
		$out = [];
		foreach ($this->mappings[$slug]['mapping'] as $target => $template) {
			$value = $this->render(template: $template, data: $input);
			if ($value === '') {
				continue;
			}

			[$head, $tail] = explode('.', $target, 2);
			$out[$head][$tail] = $value;
		}

		return $out;
	}//end mapped()

	/**
	 * Write the mapped publication, matched on the write node's own match key,
	 * and put the written object under the write node's output key.
	 *
	 * @param array<string, mixed> $write The object-write config.
	 * @param array<string, mixed> $item  The item, with its publication.
	 *
	 * @return array{0: string, 1: array<string, mixed>} The match key and the item after the write.
	 */
	private function upsert(array $write, array $item): array {
		$this->assertSame('upsert', $write['operation']);
		$this->assertSame(['caseReference'], array_keys($write['match']));
		$key = $this->render(template: $write['match']['caseReference'], data: $item);
		$this->assertNotSame('', $key, 'a document is always matched on its source identifier');

		if (isset($this->store[$key]) === true) {
			$this->counts['updated']++;
		} else {
			$this->counts['created']++;
		}

		$this->store[$key]       = $item[$write['payloadFrom']];
		$item[$write['output']] = $item[$write['payloadFrom']] + ['uuid' => 'uuid-' . $key];

		return [$key, $item];
	}//end upsert()

	/**
	 * A Twig template rendered over data.
	 *
	 * @param string               $template The template.
	 * @param array<string, mixed> $data     The data.
	 *
	 * @return string
	 */
	private function render(string $template, array $data): string {
		$twig = new Environment(new ArrayLoader(['t' => $template]), ['strict_variables' => false, 'autoescape' => false]);

		return trim($twig->render('t', $data));
	}//end render()

	/**
	 * The value at a dotted path, or null.
	 *
	 * @param mixed  $data The data.
	 * @param string $path The dotted path.
	 *
	 * @return mixed
	 */
	private function at(mixed $data, string $path): mixed {
		foreach (explode('.', $path) as $part) {
			if (is_array($data) === false || array_key_exists($part, $data) === false) {
				return null;
			}

			$data = $data[$part];
		}

		return $data;
	}//end at()

	/**
	 * The JSON Logic operators the shipped steps use, evaluated as jwadhams/json-logic-php does.
	 *
	 * @param mixed                $rule The rule.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return mixed
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) One arm per operator.
	 */
	private function logic(mixed $rule, array $data): mixed {
		if (is_array($rule) === false || array_is_list($rule) === true) {
			return $rule;
		}

		$operator = (string)array_key_first($rule);
		$args     = $rule[$operator];
		if (is_array($args) === false || array_is_list($args) === false) {
			$args = [$args];
		}

		$value = fn (int $index): mixed => $this->logic(rule: ($args[$index] ?? null), data: $data);

		return match ($operator) {
			'var' => $this->at(data: $data, path: (string)$args[0]),
			'!!' => $this->truthy(value: $value(0)),
			'!' => $this->truthy(value: $value(0)) === false,
			'==' => $value(0) == $value(1),
			'!=' => $value(0) != $value(1),
			'and' => array_reduce(array_keys($args), fn (bool $carry, int $index): bool => $carry && $this->truthy(value: $value($index)), true),
			'or' => array_reduce(array_keys($args), fn (bool $carry, int $index): bool => $carry || $this->truthy(value: $value($index)), false),
			'if' => $value(2 - (int)$this->truthy(value: $value(0))),
			'merge' => array_merge(...array_map(static fn (mixed $part): array => (array)$part, array_map($value, array_keys($args)))),
			'substr' => substr((string)$value(0), (int)$value(1), (int)$value(2)),
			'reduce' => $this->reduce(list: $value(0), logic: $args[1], initial: $value(2)),
			default => throw new RuntimeException('Operator not replayed by this test: ' . $operator),
		};
	}//end logic()

	/**
	 * JSON Logic `reduce`: the logic applied to each entry with `current` and `accumulator`.
	 *
	 * @param mixed $list    The list.
	 * @param mixed $logic   The logic per entry.
	 * @param mixed $initial The starting accumulator.
	 *
	 * @return mixed
	 */
	private function reduce(mixed $list, mixed $logic, mixed $initial): mixed {
		if (is_array($list) === false || $list === []) {
			return $initial;
		}

		return array_reduce(
			$list,
			fn (mixed $accumulator, mixed $current): mixed => $this->logic(rule: $logic, data: ['current' => $current, 'accumulator' => $accumulator]),
			$initial
		);
	}//end reduce()

	/**
	 * JSON Logic truthiness: empty arrays, empty strings, 0 and null are false.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private function truthy(mixed $value): bool {
		if (is_array($value) === true) {
			return $value !== [];
		}

		return (bool)$value;
	}//end truthy()
}//end class
