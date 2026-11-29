<?php

/**
 * Unit tests for the publisher and responsible-organisation elements of a DiWoo document.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Contract\OrganisationActivationInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SitemapDocumentFields;
use OCA\OpenCatalogi\Service\SitemapOrganisationElements;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests for {@see SitemapOrganisationElements}.
 *
 * @covers \OCA\OpenCatalogi\Service\SitemapOrganisationElements
 * @uses \OCA\OpenCatalogi\Service\SitemapDocumentFields
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 */
class SitemapOrganisationElementsTest extends TestCase {

	/**
	 * A TOOI gemeente the recorded value list knows.
	 *
	 * @var string
	 */
	private const UTRECHT = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855';

	/**
	 * A second TOOI gemeente the recorded value list knows.
	 *
	 * @var string
	 */
	private const DORDRECHT = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0505';

	/**
	 * The organisation uuids OpenRegister was asked for, in order.
	 *
	 * @var array<int, string>
	 */
	private array $lookups = [];

	/**
	 * The elements builder over the given OpenRegister organisations.
	 *
	 * @param array<string, array{0: string, 1: string|null}> $organisations Uuid => [name, TOOI identifier].
	 * @param array<int, string>|null                         $activated     The activated organisations; null for no activation.
	 * @param bool                                            $installed     Whether OpenRegister is installed.
	 *
	 * @return SitemapOrganisationElements
	 */
	private function elements(array $organisations, ?array $activated = null, bool $installed = true): SitemapOrganisationElements {
		$mapper = new class($organisations, $this->lookups) {
			/**
			 * @param array<string, array{0: string, 1: string|null}> $organisations The organisations.
			 * @param array<int, string>                              $lookups       Collects the uuids asked for.
			 */
			public function __construct(private array $organisations, private array &$lookups) {
			}

			/**
			 * @param string $uuid The uuid.
			 * @return object
			 */
			public function findByUuidFollowingMerge(string $uuid): object {
				$this->lookups[] = $uuid;
				if (isset($this->organisations[$uuid]) === false) {
					throw new \RuntimeException('not found');
				}

				return new class(...$this->organisations[$uuid]) {
					/**
					 * @param string      $name The name.
					 * @param string|null $tooi The TOOI identifier.
					 */
					public function __construct(private string $name, private ?string $tooi) {
					}

					/** @return string */
					public function getName(): string {
						return $this->name;
					}

					/** @return string|null */
					public function getTooi(): ?string {
						return $this->tooi;
					}
				};
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($mapper);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getInstalledApps')->willReturn($installed === true ? ['openregister'] : []);

		$activation = null;
		if ($activated !== null) {
			$activation = $this->createMock(OrganisationActivationInterface::class);
			$activation->method('activeEntries')->willReturn($activated);
		}

		$tooi = \Unit\Support\RecordedTooiRegister::service(activation: $activation);

		return new SitemapOrganisationElements(
			tooiVocabulary: $tooi,
			openRegister: new OpenRegisterLookup($container, $apps),
			fields: new SitemapDocumentFields(tooiVocabulary: $tooi)
		);
	}

	/**
	 * The publisher is the owning organisation's name with its TOOI uri, read once per organisation.
	 *
	 * @return void
	 */
	public function testThePublisherIsTheOwningOrganisationReadOncePerRequest(): void {
		$elements = $this->elements(['org-1' => ['Gemeente Utrecht', self::UTRECHT]]);
		$publication = ['@self' => ['organisation' => 'org-1']];

		$first = $elements->publisher(publication: $publication);
		$second = $elements->publisher(publication: $publication);

		$this->assertSame(['#text' => 'Gemeente Utrecht', '@resource' => self::UTRECHT], $first);
		$this->assertSame($first, $second);
		$this->assertSame(['org-1'], $this->lookups, 'one lookup for two documents');
	}

	/**
	 * A publication-level identifier and the mapped publisher win over the organisation's own.
	 *
	 * @return void
	 */
	public function testAMappedOrDirectIdentifierReplacesTheOrganisations(): void {
		$elements = $this->elements(['org-1' => ['Gemeente Utrecht', self::UTRECHT]]);
		$publication = ['tooiIdentifier' => self::DORDRECHT, '@self' => ['organisation' => 'org-1']];

		$this->assertSame(self::DORDRECHT, $elements->publisher(publication: $publication)['@resource']);
		$this->assertSame(
			self::UTRECHT,
			$elements->publisher(publication: $publication, mappedPublisher: self::UTRECHT)['@resource']
		);
	}

	/**
	 * An envelope that is already a TOOI uri is the identifier, and no organisation is looked up.
	 *
	 * @return void
	 */
	public function testAnEnvelopeHoldingATooiUriIsNotLookedUp(): void {
		$elements = $this->elements([]);
		$publication = ['@self' => ['organisation' => self::UTRECHT]];

		$this->assertSame([], $elements->row(publication: $publication));
		$this->assertSame(['#text' => '', '@resource' => self::UTRECHT], $elements->publisher(publication: $publication));
		$this->assertSame([], $this->lookups);
	}

	/**
	 * Without OpenRegister, or for an unknown organisation, the publisher has no name and no uri.
	 *
	 * @return void
	 */
	public function testAnUnreadableOrganisationGivesAnEmptyPublisher(): void {
		$publication = ['@self' => ['organisation' => 'org-1']];

		$this->assertSame(['#text' => ''], $this->elements([], installed: false)->publisher(publication: $publication));
		$this->assertSame(['#text' => ''], $this->elements([])->publisher(publication: $publication));
	}

	/**
	 * A responsible organisation named apart from the publisher is emitted; without one the publisher is responsible.
	 *
	 * @return void
	 */
	public function testTheResponsibleOrganisationIsTheNamedOneOrThePublisher(): void {
		$elements = $this->elements([
			'org-1' => ['Gemeente Utrecht', self::UTRECHT],
			'org-2' => ['Gemeente Dordrecht', self::DORDRECHT],
		]);
		$publisher = ['#text' => 'Gemeente Utrecht', '@resource' => self::UTRECHT];

		$this->assertSame($publisher, $elements->responsible(publication: [], publisher: $publisher));
		$this->assertSame(
			['#text' => 'Gemeente Dordrecht', '@resource' => self::DORDRECHT],
			$elements->responsible(publication: ['responsibleOrganization' => 'org-2'], publisher: $publisher)
		);
		$this->assertSame([], $elements->responsibleGaps(publication: [], diwoo: []));
	}

	/**
	 * A named responsible organisation that is not emitted reports why: no TOOI identifier, or no name.
	 *
	 * @return void
	 */
	public function testAMissingResponsibleOrganisationReportsWhy(): void {
		$elements = $this->elements([
			'no-tooi' => ['Gemeente Zonder', null],
			'no-name' => ['', self::DORDRECHT],
		]);
		$publisher = ['#text' => 'Gemeente Utrecht', '@resource' => self::UTRECHT];

		foreach (['no-tooi' => 'responsible organisation has no TOOI identifier', 'no-name' => 'responsible organisation has no name'] as $uuid => $reason) {
			$publication = ['responsibleOrganization' => $uuid];
			$this->assertNull($elements->responsible(publication: $publication, publisher: $publisher));
			$this->assertSame([['verantwoordelijke', $reason]], $elements->responsibleGaps(publication: $publication, diwoo: []));
		}

		$this->assertSame(
			[],
			$elements->responsibleGaps(publication: ['responsibleOrganization' => 'no-tooi'], diwoo: ['diwoo:verantwoordelijke' => $publisher]),
			'an emitted element has no gap'
		);
	}

	/**
	 * An organisation that is not activated is left out, reported as such, and forgotten on reset.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testANotActivatedOrganisationIsReportedUntilReset(): void {
		$elements = $this->elements(
			['org-1' => ['Gemeente Utrecht', self::UTRECHT], 'org-2' => ['Gemeente Dordrecht', self::DORDRECHT]],
			activated: [self::UTRECHT]
		);

		$this->assertArrayNotHasKey('@resource', $elements->publisher(publication: ['@self' => ['organisation' => 'org-2']]));
		$this->assertSame('organisation is not activated', $elements->missingIdentifierReason(role: 'publisher', reason: 'other'));

		$publication = ['responsibleOrganization' => 'org-2'];
		$this->assertNull($elements->responsible(publication: $publication, publisher: ['#text' => 'x']));
		$this->assertSame([['verantwoordelijke', 'responsible organisation is not activated']], $elements->responsibleGaps(publication: $publication, diwoo: []));

		$elements->reset();
		$this->assertSame('other', $elements->missingIdentifierReason(role: 'publisher', reason: 'other'));
		$this->assertSame(self::UTRECHT, $elements->publisher(publication: ['@self' => ['organisation' => 'org-1']])['@resource']);
	}
}
