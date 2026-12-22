<?php

/**
 * Unit tests for ErrorReportIntake.
 *
 * Covers the intake of a visitor's error report: a publication no accepting
 * catalogue holds live answers 404, a bad message or contact answers 400, an
 * unconfigured report schema answers 503, and a good report is stored with the
 * catalogue's moderator groups and answers 201 with the stored uuid.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests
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

namespace OCA\OpenCatalogi\Tests\Unit\Service\ErrorReport;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Contract\PublicationQueryServiceInterface;
use OCA\OpenCatalogi\Service\ErrorReport\ErrorReportIntake;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\Publication\DocumentFacts;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for ErrorReportIntake.
 */
#[CoversClass(ErrorReportIntake::class)]
#[UsesClass(DocumentFacts::class)]
class ErrorReportIntakeTest extends TestCase {

	/**
	 * App config values, keyed by config key.
	 *
	 * @var array<string, string>
	 */
	private array $settings = [];

	/**
	 * The catalogues the read-rule guard received.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $guardedCatalogs = [];

	/**
	 * Reset the config to a fully configured catalogue and report schema.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->settings = [
			'catalog_register' => 'cat-reg',
			'catalog_schema' => 'cat-schema',
			'publication_register' => 'pub-reg',
			'error_report_schema' => 'err-schema',
		];
	}

	/**
	 * A live publication record.
	 *
	 * @return array<string, mixed>
	 */
	private static function livePublication(): array {
		return ['id' => 'pub-1', 'status' => 'published', 'publicationDate' => '2020-01-01T00:00:00+00:00'];
	}

	/**
	 * An entity that answers getObject() and jsonSerialize().
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return object
	 */
	private static function entity(array $data): object {
		return new class($data) {
			public function __construct(private array $data) {
			}

			public function getObject(): array {
				return $this->data;
			}

			public function jsonSerialize(): array {
				return $this->data;
			}
		};
	}

	/**
	 * A fake ObjectService that records what it saves.
	 *
	 * @param object|null $stored   What find() answers for the catalogue.
	 * @param mixed       $saved    What saveObject() answers.
	 * @param bool        $anonymous Whether it offers runAsAnonymous().
	 *
	 * @return object
	 */
	private static function objectService(?object $stored, mixed $saved = ['id' => 'r-1'], bool $anonymous = true): object {
		if ($anonymous === true) {
			return new class($stored, $saved) {
				public array $saves = [];
				public array $finds = [];
				public int $anonymousRuns = 0;

				public function __construct(private ?object $stored, private mixed $saved) {
				}

				public function find(mixed $id, mixed $options, bool $_rbac, bool $_multitenancy): ?object {
					$this->finds[] = ['id' => $id, 'options' => $options, 'rbac' => $_rbac, 'multi' => $_multitenancy];
					return $this->stored;
				}

				public function saveObject(array $object, mixed $options, bool $_rbac, bool $_multitenancy): mixed {
					$this->saves[] = ['object' => $object, 'options' => $options, 'rbac' => $_rbac];
					return $this->saved;
				}

				public function runAsAnonymous(callable $read): mixed {
					$this->anonymousRuns++;
					return $read();
				}
			};
		}

		return new class($stored, $saved) {
			public array $saves = [];

			public function __construct(private ?object $stored, private mixed $saved) {
			}

			public function find(mixed $id, mixed $options, bool $_rbac, bool $_multitenancy): ?object {
				return $this->stored;
			}

			public function saveObject(array $object, mixed $options, bool $_rbac, bool $_multitenancy): mixed {
				$this->saves[] = ['object' => $object, 'options' => $options];
				return $this->saved;
			}
		};
	}

	/**
	 * The intake over one catalogue.
	 *
	 * @param object      $objects     The fake ObjectService.
	 * @param object|null $publication What the scoped read finds, or null.
	 * @param array|null  $catalog     The catalogue the slug answers, or null.
	 * @param mixed       $reveal      What the explicit reveal service lookup answers; a Throwable is thrown.
	 *
	 * @return ErrorReportIntake
	 */
	private function intake(object $objects, ?object $publication, ?array $catalog = ['id' => 'cat-1'], mixed $reveal = null): ErrorReportIntake {
		$catalogs = $this->createMock(CatalogiServiceInterface::class);
		$catalogs->method('getCatalogSlugs')->willReturn(['main']);
		$catalogs->method('getCatalogBySlug')->with('main')->willReturn($catalog);

		$query = $this->createMock(PublicationQueryServiceInterface::class);
		$query->method('applyCatalogReadRuleGuard')->willReturnCallback(function (array $catalog): array {
			$this->guardedCatalogs[] = $catalog;

			return $catalog + ['guarded' => true];
		});
		$query->method('findObjectInCatalog')->willReturn($publication);

		$lookup = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('installedObjectService')->willReturn($objects);
		if ($reveal instanceof \Throwable) {
			$lookup->method('installedService')->willThrowException($reveal);
		} else {
			$lookup->method('installedService')->willReturn($reveal);
		}

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->settings[$key] ?? $default
		);

		return new ErrorReportIntake($catalogs, $query, $lookup, $config, $this->createMock(LoggerInterface::class));
	}

	/**
	 * An accepting catalogue as stored.
	 *
	 * @return object
	 */
	private static function acceptingCatalog(): object {
		return self::entity(['acceptErrorReports' => true, 'errorReportModerators' => [' mods ', 'mods', '', 7, 'editors']]);
	}

	public function testTheCatalogueIsNamedByItsSelfIdAndGuardedWithItsStoredFields(): void {
		$objects = self::objectService(self::acceptingCatalog(), ['@self' => ['id' => 'uuid-9']]);
		$result  = $this->intake($objects, self::entity(self::livePublication()), catalog: ['@self' => ['id' => 'cat-7']], reveal: new RuntimeException('no reveal'))
			->submit('pub-1', 'Typo', '');

		$this->assertSame(201, $result['status']);
		$this->assertSame('cat-7', $objects->finds[0]['id']);
		$this->assertSame('cat-7', $objects->saves[0]['object']['catalog']);
		$this->assertTrue($this->guardedCatalogs[0]['acceptErrorReports']);
		$this->assertSame(['@self' => ['id' => 'cat-7']], array_intersect_key($this->guardedCatalogs[0], ['@self' => true]));
	}

	public function testGoodReportIsStoredWithModeratorsAndAnswers201(): void {
		$objects = self::objectService(self::acceptingCatalog(), ['@self' => ['id' => 'uuid-9']]);
		$result  = $this->intake($objects, self::entity(self::livePublication()), reveal: new RuntimeException('no reveal'))
			->submit('pub-1', '  Typo in title  ', ' a@example.com ');

		$this->assertSame(['status' => 201, 'reference' => 'uuid-9'], $result);
		$this->assertCount(1, $objects->saves);
		$saved = $objects->saves[0]['object'];
		$this->assertSame('pub-1', $saved['publication']);
		$this->assertSame('cat-1', $saved['catalog']);
		$this->assertSame('Typo in title', $saved['message']);
		$this->assertSame('new', $saved['status']);
		$this->assertSame(['mods', 'editors'], $saved['moderators']);
		$this->assertSame('a@example.com', $saved['contact']);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $saved['createdAt']);
		$this->assertSame('pub-reg', $objects->saves[0]['options']->target->register);
		$this->assertSame('err-schema', $objects->saves[0]['options']->target->schema);
		$this->assertFalse($objects->saves[0]['rbac']);
		$this->assertSame(1, $objects->anonymousRuns);
		$this->assertSame('cat-1', $objects->finds[0]['id']);
		$this->assertSame('cat-reg', $objects->finds[0]['options']->register);
		$this->assertSame('cat-schema', $objects->finds[0]['options']->schema);
		$this->assertFalse($objects->finds[0]['rbac']);
	}

	public function testReportWithoutContactStoresNoContact(): void {
		$objects = self::objectService(self::acceptingCatalog(), ['id' => 'plain-id']);
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'Broken link', '');

		$this->assertSame(['status' => 201, 'reference' => 'plain-id'], $result);
		$this->assertArrayNotHasKey('contact', $objects->saves[0]['object']);
	}

	public function testReferenceIsReadFromAJsonSerializableAnswer(): void {
		$objects = self::objectService(self::acceptingCatalog(), self::entity(['uuid' => 'from-uuid']));
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(['status' => 201, 'reference' => 'from-uuid'], $result);
	}

	public function testReferenceIsEmptyForAnUnreadableAnswer(): void {
		$objects = self::objectService(self::acceptingCatalog(), 'nonsense');
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(['status' => 201, 'reference' => ''], $result);
	}

	public function testObjectServiceWithoutAnonymousScopeReadsDirectly(): void {
		$objects = self::objectService(self::acceptingCatalog(), ['id' => 'r-2'], false);
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(['status' => 201, 'reference' => 'r-2'], $result);
	}

	public function testTrustedRevealServiceWrapsTheCatalogueRead(): void {
		$reveal = new class {
			public int $calls = 0;

			public function trustedDuring(callable $read): mixed {
				$this->calls++;
				return $read();
			}
		};
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(self::livePublication()), reveal: $reveal)->submit('pub-1', 'x', null);

		$this->assertSame(201, $result['status']);
		$this->assertSame(1, $reveal->calls);
	}

	public function testRevealServiceWithoutTrustedDuringReadsAsIs(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(self::livePublication()), reveal: new \stdClass())->submit('pub-1', 'x', null);

		$this->assertSame(201, $result['status']);
	}

	public function testUnavailableOpenRegisterAnswers404AndLogs(): void {
		$catalogs = $this->createMock(CatalogiServiceInterface::class);
		$lookup   = $this->createMock(OpenRegisterLookup::class);
		$lookup->method('installedObjectService')->willThrowException(new RuntimeException('gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('OpenCatalogi: no error report taken', ['publication' => 'pub-1', 'error' => 'gone']);

		$intake = new ErrorReportIntake(
			$catalogs,
			$this->createMock(PublicationQueryServiceInterface::class),
			$lookup,
			$this->createMock(IAppConfig::class),
			$logger
		);

		$this->assertSame(['status' => 404, 'error' => 'unknown-publication'], $intake->submit('pub-1', 'x', null));
	}

	public function testMissingCatalogueAnswers404(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(self::livePublication()), null)->submit('pub-1', 'x', null);

		$this->assertSame(['status' => 404, 'error' => 'unknown-publication'], $result);
		$this->assertSame([], $objects->saves);
	}

	public function testCatalogueNotAcceptingReportsAnswers404(): void {
		$objects = self::objectService(self::entity(['acceptErrorReports' => false, 'errorReportModerators' => ['mods']]));
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
	}

	public function testCatalogueWithoutModeratorsAnswers404(): void {
		$objects = self::objectService(self::entity(['acceptErrorReports' => true, 'errorReportModerators' => ['  ', 3]]));
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
	}

	public function testUnreadableStoredCatalogueAnswers404(): void {
		$objects = self::objectService(null);
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
	}

	public function testUnconfiguredCatalogueSchemaAnswers404WithoutReading(): void {
		$this->settings['catalog_schema'] = '  ';
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
		$this->assertSame([], $objects->finds);
	}

	public function testCatalogueWithoutIdAnswers404WithoutReading(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(self::livePublication()), ['title' => 'no id'])->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
		$this->assertSame([], $objects->finds);
	}

	public function testUnpublishedPublicationAnswers404(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(['status' => 'draft']))->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
	}

	public function testUnreadablePublicationAnswers404(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, null)->submit('pub-1', 'x', null);

		$this->assertSame(404, $result['status']);
	}

	public function testEmptyMessageIsRefused(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$intake  = $this->intake($objects, self::entity(self::livePublication()));

		$this->assertSame(['status' => 400, 'error' => 'message-required'], $intake->submit('pub-1', '   ', null));
		$this->assertSame(['status' => 400, 'error' => 'message-required'], $intake->submit('pub-1', ['x'], null));
		$this->assertSame([], $objects->saves);
	}

	public function testOverlongMessageIsRefused(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$intake  = $this->intake($objects, self::entity(self::livePublication()));

		$this->assertSame(
			['status' => 400, 'error' => 'message-too-long'],
			$intake->submit('pub-1', str_repeat('é', ErrorReportIntake::MAX_MESSAGE + 1), null)
		);
		$this->assertSame(201, $intake->submit('pub-1', str_repeat('é', ErrorReportIntake::MAX_MESSAGE), null)['status']);
	}

	public function testInvalidContactIsRefused(): void {
		$objects = self::objectService(self::acceptingCatalog());
		$intake  = $this->intake($objects, self::entity(self::livePublication()));

		$this->assertSame(['status' => 400, 'error' => 'invalid-contact'], $intake->submit('pub-1', 'x', 'not-an-address'));
		$this->assertSame(['status' => 400, 'error' => 'invalid-contact'], $intake->submit('pub-1', 'x', 42));
	}

	public function testUnconfiguredReportSchemaAnswers503(): void {
		$this->settings['error_report_schema'] = '';
		$objects = self::objectService(self::acceptingCatalog());
		$result  = $this->intake($objects, self::entity(self::livePublication()))->submit('pub-1', 'x', null);

		$this->assertSame(['status' => 503, 'error' => 'not-configured'], $result);
		$this->assertSame([], $objects->saves);
	}
}
