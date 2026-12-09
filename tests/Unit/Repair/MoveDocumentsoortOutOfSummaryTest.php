<?php

/**
 * Unit tests for MoveDocumentsoortOutOfSummary: a summary that is exactly a
 * document type moves to `documentsoort`, a real summary stays, a second run
 * moves nothing, and the step is registered post-migration.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 */

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\MoveDocumentsoortOutOfSummary;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\OpenCatalogi\Repair\MoveDocumentsoortOutOfSummary
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 * @uses \OCA\OpenCatalogi\Service\Publication\RequiredToPublish
 */
class MoveDocumentsoortOutOfSummaryTest extends TestCase {

	private const BESLUIT = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_465163c9';

	/**
	 * The stored publications, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * The saves the step made: register, schema and uuid.
	 *
	 * @var array<int, array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private array $saves = [];

	/**
	 * The app config values.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * The info lines the step wrote.
	 *
	 * @var array<int, string>
	 */
	private array $info = [];

	/**
	 * The step the last runStep() ran.
	 *
	 * @var MoveDocumentsoortOutOfSummary|null
	 */
	private ?MoveDocumentsoortOutOfSummary $step = null;

	/**
	 * Builds a double of an OpenRegister class whose methods may be absent from the stub.
	 *
	 * Same helper as SitemapServiceTest::environmentAwareDouble().
	 *
	 * @param class-string $class The class to double.
	 * @param array<int, string> $methods The methods to configure.
	 *
	 * @return MockObject The double.
	 */
	private function environmentAwareDouble(string $class, array $methods): MockObject {
		$existing = [];
		$absent = [];
		foreach ($methods as $method) {
			if (method_exists($class, $method) === true) {
				$existing[] = $method;
			} else {
				$absent[] = $method;
			}
		}

		$builder = $this->getMockBuilder($class)->disableOriginalConstructor();
		if ($existing !== []) {
			$builder->onlyMethods($existing);
		}

		if ($absent !== []) {
			$builder->addMethods($absent);
		}

		return $builder->getMock();
	}//end environmentAwareDouble()

	/**
	 * Run the step once over the store.
	 *
	 * @param \OCA\OpenCatalogi\Service\TooiVocabularyService|null $vocabulary The value lists; the recorded ones by default.
	 *
	 * @return void
	 */
	private function runStep(?\OCA\OpenCatalogi\Service\TooiVocabularyService $vocabulary = null, bool $withOpenRegister = true, bool $saveFails = false, bool $entityRows = false): void {
		$objects = $this->environmentAwareDouble(\OCA\OpenRegister\Service\ObjectService::class, ['searchObjectsPaginated', 'saveObject']);
		$objects->method('searchObjectsPaginated')->willReturnCallback(
			fn (array $query = []): array => ($query['@self'] === ['register' => '7', 'schema' => '12'] && $query['_page'] === 1)
				? ['results' => ($entityRows === true ? array_map(static function (array $row): \OCA\OpenRegister\Db\ObjectEntity {
					$entity = new \OCA\OpenRegister\Db\ObjectEntity();
					$entity->setObject($row);
					return $entity;
				}, array_values($this->store)) : array_values($this->store))]
				: ['results' => []]
		);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, \OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions $options) use ($saveFails): \OCA\OpenRegister\Db\ObjectEntity {
				if ($saveFails === true) {
					throw new \RuntimeException('validation failed');
				}

				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->saves[] = [$register, $schema, $uuid];
				$this->store[(string)$uuid] = $object;
				$entity = new \OCA\OpenRegister\Db\ObjectEntity();
				$entity->setObject($object);
				return $entity;
			}
		);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getObjectService')->willReturn($withOpenRegister === true ? $objects : null);
		$settings->method('getSettings')->willReturn([
			'availableRegisters' => [
				['id' => '7', 'schemas' => [['id' => '12', 'slug' => 'publication'], ['id' => '13', 'slug' => 'catalog']]],
			],
		]);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default)
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(
			function (string $line): void {
				$this->info[] = $line;
			}
		);

		$this->step = (
			new MoveDocumentsoortOutOfSummary(
				settings: $settings,
				vocabulary: ($vocabulary ?? \Unit\Support\RecordedTooiRegister::service()),
				appConfig: $config,
				logger: $this->createMock(originalClassName: LoggerInterface::class)
			)
		);
		$this->step->run($output);
	}//end runStep()

	/**
	 * REQ-WVC-001: without a readable vocabulary register nothing is moved; the summary stays for a later run.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testAnUnreadableRegisterMovesNothing(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'title' => 'Besluit', 'summary' => ' besluit ', '@self' => ['id' => 'pub-1']]];
		$this->runStep(vocabulary: \Unit\Support\RecordedTooiRegister::unreadableService());

		$this->assertSame(expected: ' besluit ', actual: $this->store['pub-1']['summary']);
		$this->assertArrayNotHasKey(key: 'documentsoort', array: $this->store['pub-1']);
		$this->assertSame(expected: [], actual: $this->saves);
		$this->assertStringContainsString(needle: '0 publication(s) moved, 1 summary(ies) left', haystack: $this->info[0]);
	}//end testAnUnreadableRegisterMovesNothing()

	/**
	 * REQ-DWP-005: a summary that is a document type moves to its field and the summary is emptied.
	 *
	 * @return void
	 */
	public function testASummaryThatIsADocumentTypeIsMoved(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'title' => 'Besluit', 'summary' => ' besluit ', '@self' => ['id' => 'pub-1']]];
		$this->runStep();

		$this->assertSame(self::BESLUIT, $this->store['pub-1']['documentsoort']);
		$this->assertSame('', $this->store['pub-1']['summary']);
		$this->assertSame('Besluit', $this->store['pub-1']['title']);
		$this->assertArrayNotHasKey('@self', $this->store['pub-1']);
		$this->assertSame([['7', '12', 'pub-1']], $this->saves);
		$this->assertStringContainsString('1 publication(s) moved, 0 summary(ies) left', $this->info[0]);
	}//end testASummaryThatIsADocumentTypeIsMoved()

	/**
	 * A published publication whose summary moves keeps no summary, so the save records it as not supplied:
	 * the required-to-publish rule would otherwise refuse the system save.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-publication-required-at-publish/design.md#d2-existing-publications
	 */
	public function testThePublishedSummaryThatMovesIsRecordedAsNotSupplied(): void {
		$this->store = [
			'pub-1' => [
				'id'           => 'pub-1',
				'title'        => 'Besluit',
				'status'       => 'published',
				'summary'      => 'besluit',
				'description'  => 'Lang',
				'organization' => 'org-1',
			],
		];

		$this->runStep();

		$this->assertNull(actual: $this->store['pub-1']['summary']);
		$this->assertSame(expected: ['summary' => 'published-before-required'], actual: $this->store['pub-1']['@notSupplied']);
		$this->assertSame(expected: 'org-1', actual: $this->store['pub-1']['organization']);
	}//end testThePublishedSummaryThatMovesIsRecordedAsNotSupplied()

	/**
	 * REQ-DWP-005: a real summary, and a publication that already has a type, stay as they are.
	 *
	 * @return void
	 */
	public function testARealSummaryIsLeftAlone(): void {
		$this->store = [
			'pub-2' => ['id' => 'pub-2', 'summary' => 'Het college besluit over parkeren in de binnenstad'],
			'pub-3' => ['id' => 'pub-3', 'summary' => 'besluit', 'documentsoort' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_2977c34f'],
		];
		$before = $this->store;
		$this->runStep();

		$this->assertSame($before, $this->store);
		$this->assertSame([], $this->saves);
		$this->assertStringContainsString('0 publication(s) moved, 2 summary(ies) left', $this->info[0]);
	}//end testARealSummaryIsLeftAlone()

	/**
	 * REQ-DWP-005: a second run moves nothing and keeps the moment the fields were introduced.
	 *
	 * @return void
	 */
	public function testASecondRunMovesNothing(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'summary' => 'besluit']];
		$this->runStep();
		$introduced = $this->config['diwoo_fields_introduced_at'];
		$this->assertNotFalse(strtotime($introduced));

		$this->config['diwoo_fields_introduced_at'] = '2026-10-01T00:00:00+00:00';
		$this->saves = [];
		$this->runStep();

		$this->assertSame([], $this->saves);
		$this->assertSame('2026-10-01T00:00:00+00:00', $this->config['diwoo_fields_introduced_at']);
		$this->assertStringContainsString('0 publication(s) moved', $this->info[1]);
	}//end testASecondRunMovesNothing()

	/**
	 * REQ-DWP-005: the step is a post-migration repair step after InitializeSettings.
	 *
	 * @return void
	 */
	public function testTheStepIsRegisteredPostMigration(): void {
		$info = simplexml_load_string(data: (string)file_get_contents(filename: __DIR__ . '/../../../appinfo/info.xml'));
		$steps = array_map('strval', iterator_to_array($info->{'repair-steps'}->{'post-migration'}->step, false));

		$position = array_search('OCA\OpenCatalogi\Repair\MoveDocumentsoortOutOfSummary', $steps, true);
		$this->assertIsInt($position);
		$this->assertGreaterThan(array_search('OCA\OpenCatalogi\Repair\InitializeSettings', $steps, true), $position);
	}//end testTheStepIsRegisteredPostMigration()

	/**
	 * Without OpenRegister the step records the introduction and moves nothing.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterNothingIsMoved(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'summary' => 'besluit']];
		$this->runStep(withOpenRegister: false);

		$this->assertSame(['MoveDocumentsoortOutOfSummary: OpenRegister is not available; nothing to do.'], $this->info);
		$this->assertSame([], $this->saves);
		$this->assertSame('besluit', $this->store['pub-1']['summary']);
		$this->assertCount(1, $this->config);
		$this->assertSame('Move a document type written into the summary of a publication to its own field', $this->step->getName());
	}//end testWithoutOpenRegisterNothingIsMoved()

	/**
	 * A save that fails is counted as failed, and the summary stays.
	 *
	 * @return void
	 */
	public function testAFailedSaveIsCountedAndLeavesTheSummary(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'title' => 'Besluit', 'summary' => 'besluit']];
		$this->runStep(saveFails: true);

		$this->assertSame('besluit', $this->store['pub-1']['summary']);
		$this->assertStringContainsString('0 publication(s) moved, 0 summary(ies) left, 1 could not be saved.', $this->info[0]);
	}//end testAFailedSaveIsCountedAndLeavesTheSummary()

	/**
	 * A search that returns entities is read through their serialisation.
	 *
	 * @return void
	 */
	public function testEntityRowsAreReadAsArrays(): void {
		$this->store = ['pub-1' => ['id' => 'pub-1', 'title' => 'Besluit', 'summary' => 'besluit']];
		$this->runStep(entityRows: true);

		$this->assertSame(self::BESLUIT, $this->store['pub-1']['documentsoort']);
		$this->assertStringContainsString('1 publication(s) moved', $this->info[0]);
	}//end testEntityRowsAreReadAsArrays()
}//end class
