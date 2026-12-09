<?php

/**
 * Unit tests for SuggestPublicationMetadata.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-woo-metadata-suggestions/specs/woo-metadata-suggestions/spec.md#requirement-missing-woo-metadata-is-proposed-from-data-the-instance-holds-req-wms-001
 */

declare(strict_types=1);

namespace Unit\BackgroundJob;

use OCA\OpenCatalogi\BackgroundJob\SuggestPublicationMetadata;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionStore;
use OCA\OpenCatalogi\Service\MetadataSuggestion\MetadataSuggestionService;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The job reads the publication and what surrounds it, and stores each proposal as pending.
 */
#[CoversClass(SuggestPublicationMetadata::class)]
#[UsesClass(MetadataSuggestionStore::class)]
final class SuggestPublicationMetadataTest extends TestCase {

	/**
	 * What reached saveObject.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * What the rules floor was asked.
	 *
	 * @var array<int, array{0: array, 1: array}>
	 */
	private array $asked = [];

	/**
	 * The job over a doubled OpenRegister holding one publication and one catalogue.
	 *
	 * @param array<int, array<string, mixed>> $existing The suggestions already stored.
	 * @param bool $findThrows Whether reading the publication fails.
	 *
	 * @return SuggestPublicationMetadata
	 */
	private function job(array $existing=[], bool $findThrows=false): SuggestPublicationMetadata {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key): string => [
				'publication_register' => '7',
				'metadata_suggestion_schema' => '30',
				'catalog_register' => '7',
				'catalog_schema' => '31',
			][$key] ?? ''
		);

		$objects = new class($existing, $findThrows) {
			/** @var array<int, array<string, mixed>> */
			public array $saved = [];

			/**
			 * @param array<int, array<string, mixed>> $existing
			 * @param bool $findThrows
			 */
			public function __construct(private array $existing, private bool $findThrows) {
			}

			public function find(string $id, string $register, string $schema): array {
				if ($this->findThrows === true) {
					throw new \RuntimeException('gone');
				}

				return ['id' => $id, 'title' => 'Besluit', 'wooCategory' => null];
			}

			public function searchObjectsPaginated(array $query, bool $_rbac, bool $_multitenancy): array {
				if ($query['@self']['schema'] === '31') {
					return ['results' => [
						['schemas' => [99], 'organization' => 'org-other'],
						['schemas' => [12, 13], 'organization' => 'org-1'],
					]];
				}

				return ['results' => $this->existing];
			}

			public function saveObject(array $object, ObjectSaveOptions $options, bool $_rbac, bool $_multitenancy): array {
				$this->saved[] = ['object' => $object, 'register' => $options->target->register, 'schema' => $options->target->schema, 'rbac' => $_rbac];
				return $object;
			}
		};

		$schemaMapper = new class {
			public function find(int $id): object {
				return new class {
					public function getSlug(): string {
						return 'besluit';
					}
				};
			}
		};
		$organisationMapper = new class {
			public function findByUuidFollowingMerge(string $uuid): object {
				return new class($uuid) {
					public function __construct(private string $uuid) {
					}

					public function getName(): string {
						return 'Gemeente ' . $this->uuid;
					}

					public function getTooi(): string {
						return 'gm0363';
					}
				};
			}
		};

		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('isInstalled')->willReturn(true);
		$lookup->method('objectService')->willReturn($objects);
		$lookup->method('installedService')->willReturnCallback(
			static fn (string $id): object => str_ends_with($id, 'SchemaMapper') === true ? $schemaMapper : $organisationMapper
		);

		/** @var MetadataSuggestionService&MockObject $rules */
		$rules = $this->createMock(MetadataSuggestionService::class);
		$rules->method('suggestFromRules')->willReturnCallback(
			function (array $publication, array $context): array {
				$this->asked[] = [$publication, $context];
				return [['field' => 'wooCategory', 'value' => 'c_1', 'valueLabel' => 'Besluiten', 'source' => 'rules', 'reason' => 'The schema is covered by one category.']];
			}
		);

		$this->saved = &$objects->saved;

		return new SuggestPublicationMetadata(
			$this->createMock(ITimeFactory::class),
			$rules,
			new MetadataSuggestionStore($config, $lookup),
			$lookup,
			$config,
			$this->createMock(LoggerInterface::class)
		);
	}//end job()

	/**
	 * Run the job's protected run().
	 *
	 * @param SuggestPublicationMetadata $job The job.
	 * @param mixed $argument Its argument.
	 *
	 * @return void
	 */
	private function runJob(SuggestPublicationMetadata $job, mixed $argument): void {
		(new ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}//end runJob()

	public function testEachProposalIsStoredPendingOnThePublication(): void {
		$existing = [['field' => 'soortHandeling', 'value' => 'ontvangst']];
		$this->runJob($this->job(existing: $existing), ['register' => '7', 'schema' => '12', 'id' => 'pub-1']);

		$this->assertSame(
			[
				['id' => 'pub-1', 'title' => 'Besluit', 'wooCategory' => null],
				[
					'schemaSlug' => 'besluit',
					'catalogOrganization' => ['id' => 'org-1', 'name' => 'Gemeente org-1', 'tooiIdentifier' => 'gm0363'],
					'existing' => $existing,
				],
			],
			$this->asked[0]
		);
		$this->assertSame(
			[[
				'object' => [
					'publication' => 'pub-1',
					'field' => 'wooCategory',
					'value' => 'c_1',
					'valueLabel' => 'Besluiten',
					'source' => 'rules',
					'reason' => 'The schema is covered by one category.',
					'status' => 'pending',
				],
				'register' => '7',
				'schema' => '30',
				'rbac' => false,
			]],
			$this->saved
		);
	}//end testEachProposalIsStoredPendingOnThePublication()

	public function testAnIncompleteArgumentOrAnUnreadablePublicationStoresNothing(): void {
		$this->runJob($this->job(), ['register' => '7', 'schema' => '12']);
		$this->assertSame([], $this->asked);

		$this->runJob($this->job(findThrows: true), ['register' => '7', 'schema' => '12', 'id' => 'pub-1']);
		$this->assertSame([], $this->asked);
		$this->assertSame([], $this->saved);
	}//end testAnIncompleteArgumentOrAnUnreadablePublicationStoresNothing()

	/**
	 * A job over interface doubles, for the lenient readings of its surroundings.
	 *
	 * @param OpenRegisterLookup&MockObject $lookup The OpenRegister lookup.
	 * @param array<string, string> $settings The app settings.
	 * @param MetadataSuggestionService|null $rules The rules floor; a strict double by default.
	 * @param \OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface|null $store The store; a double by default.
	 *
	 * @return SuggestPublicationMetadata
	 */
	private function bareJob(OpenRegisterLookup $lookup, array $settings=[], ?MetadataSuggestionService $rules=null, ?\OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface $store=null): SuggestPublicationMetadata {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key): string => $settings[$key] ?? ''
		);

		return new SuggestPublicationMetadata(
			$this->createMock(ITimeFactory::class),
			$rules ?? $this->createMock(MetadataSuggestionService::class),
			$store ?? $this->createMock(\OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface::class),
			$lookup,
			$config,
			$this->createMock(LoggerInterface::class)
		);
	}//end bareJob()

	/**
	 * Call one of the job's private helpers.
	 *
	 * @param SuggestPublicationMetadata $job The job.
	 * @param string $method The helper.
	 * @param mixed ...$args Its arguments.
	 *
	 * @return mixed
	 */
	private function helper(SuggestPublicationMetadata $job, string $method, mixed ...$args): mixed {
		return (new ReflectionMethod($job, $method))->invoke($job, ...$args);
	}//end helper()

	public function testAnEmptyPublicationIsNotAskedAbout(): void {
		$objects = new class {
			public function find(string $id, string $register, string $schema): array {
				return [];
			}
		};
		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('objectService')->willReturn($objects);
		$rules = $this->createMock(MetadataSuggestionService::class);
		$rules->expects($this->never())->method('suggestFromRules');
		$store = $this->createMock(\OCA\OpenCatalogi\Contract\MetadataSuggestionStoreInterface::class);
		$store->method('isConfigured')->willReturn(true);
		$store->expects($this->never())->method('forPublication');
		$store->expects($this->never())->method('create');

		$this->runJob($this->bareJob(lookup: $lookup, rules: $rules, store: $store), ['register' => '7', 'schema' => '12', 'id' => 'pub-1']);
	}//end testAnEmptyPublicationIsNotAskedAbout()

	public function testAnUnreadableOrBlankSchemaHasNoSlug(): void {
		$throwing = $this->createMock(OpenRegisterLookup::class);
		$throwing->method('installedService')->willThrowException(new \RuntimeException('OpenRegister schemas are not available.'));
		$this->assertNull($this->helper($this->bareJob(lookup: $throwing), 'schemaSlug', '12'));

		$blank = new class {
			public function find(int $id): object {
				return new class {
					public function getSlug(): string {
						return '';
					}
				};
			}
		};
		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('installedService')->willReturn($blank);
		$this->assertNull($this->helper($this->bareJob(lookup: $lookup), 'schemaSlug', '12'));
	}//end testAnUnreadableOrBlankSchemaHasNoSlug()

	public function testNoCatalogueOrganisationWithoutConfigurationOrMatch(): void {
		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->expects($this->never())->method('objectService');
		$this->assertNull($this->helper($this->bareJob(lookup: $lookup), 'catalogOrganisation', '12'));

		$settings = ['catalog_register' => '7', 'catalog_schema' => '31'];
		$throwing = new class {
			public function searchObjectsPaginated(array $query, bool $_rbac, bool $_multitenancy): array {
				throw new \RuntimeException('database gone');
			}
		};
		$failing = $this->createMock(OpenRegisterLookup::class);
		$failing->method('objectService')->willReturn($throwing);
		$this->assertSame([], $this->helper($this->bareJob(lookup: $failing, settings: $settings), 'catalogRows'));

		$unrelated = new class {
			public function searchObjectsPaginated(array $query, bool $_rbac, bool $_multitenancy): array {
				return ['results' => [['schemas' => [12], 'organization' => ''], ['schemas' => [99], 'organization' => 'org-1']]];
			}
		};
		$none = $this->createMock(OpenRegisterLookup::class);
		$none->method('objectService')->willReturn($unrelated);
		$this->assertNull($this->helper($this->bareJob(lookup: $none, settings: $settings), 'catalogOrganisation', '12'));
	}//end testNoCatalogueOrganisationWithoutConfigurationOrMatch()

	public function testAnUnreadableOrganisationIsNone(): void {
		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('installedService')->willThrowException(new \RuntimeException('OpenRegister organisations are not available.'));

		$this->assertNull($this->helper($this->bareJob(lookup: $lookup), 'organisation', 'org-1'));
	}//end testAnUnreadableOrganisationIsNone()
}//end class
