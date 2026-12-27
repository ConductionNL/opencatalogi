<?php

/**
 * Unit tests for the publisher and responsible-organisation elements of a DiWoo document.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/specs/woo-compliance/spec.md#requirement-a-publication-names-its-responsible-organisation-apart-from-its-publisher-req-pro-001
 */

declare(strict_types=1);

namespace Unit\Service;

use OCA\OpenCatalogi\Contract\OrganisationActivationInterface;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SitemapOrganisationElements;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests for {@see SitemapOrganisationElements}.
 *
 * @covers \OCA\OpenCatalogi\Service\SitemapOrganisationElements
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
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn(value: $mapper);
		$apps = $this->createMock(originalClassName: IAppManager::class);
		$installedApps = [];
		if ($installed === true) {
			$installedApps = ['openregister'];
		}

		$apps->method('getInstalledApps')->willReturn(value: $installedApps);

		$activation = null;
		if ($activated !== null) {
			$activation = $this->createMock(originalClassName: OrganisationActivationInterface::class);
			$activation->method('activeEntries')->willReturn(value: $activated);
		}

		return new SitemapOrganisationElements(
			tooiVocabulary: \Unit\Support\RecordedTooiRegister::service(activation: $activation),
			openRegister: new OpenRegisterLookup(container: $container, appManager: $apps)
		);
	}

	/**
	 * The publisher is the owning organisation's name with its TOOI uri, read once per organisation.
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#scenario-organisation-with-a-tooi-identifier
	 *
	 * @return void
	 */
	public function testThePublisherIsTheOwningOrganisationReadOncePerRequest(): void {
		$elements = $this->elements(organisations: ['org-1' => ['Gemeente Utrecht', self::UTRECHT]]);
		$publication = ['@self' => ['organisation' => 'org-1']];

		$first = $elements->publisher(publication: $publication);
		$second = $elements->publisher(publication: $publication);

		$this->assertSame(expected: ['#text' => 'Gemeente Utrecht', '@resource' => self::UTRECHT], actual: $first);
		$this->assertSame(expected: $first, actual: $second);
		$this->assertSame(expected: ['org-1'], actual: $this->lookups, message: 'one lookup for two documents');
	}

	/**
	 * A publication-level identifier and the mapped publisher win over the organisation's own.
	 *
	 * @return void
	 */
	public function testAMappedOrDirectIdentifierReplacesTheOrganisations(): void {
		$elements = $this->elements(organisations: ['org-1' => ['Gemeente Utrecht', self::UTRECHT]]);
		$publication = ['tooiIdentifier' => self::DORDRECHT, '@self' => ['organisation' => 'org-1']];

		$this->assertSame(expected: self::DORDRECHT, actual: $elements->publisher(publication: $publication)['@resource']);
		$this->assertSame(
			expected: self::UTRECHT,
			actual: $elements->publisher(publication: $publication, mappedPublisher: self::UTRECHT)['@resource']
		);
	}

	/**
	 * An envelope that is already a TOOI uri is the identifier, and no organisation is looked up.
	 *
	 * @return void
	 */
	public function testAnEnvelopeHoldingATooiUriIsNotLookedUp(): void {
		$elements = $this->elements(organisations: []);
		$publication = ['@self' => ['organisation' => self::UTRECHT]];

		$this->assertSame(expected: [], actual: $elements->row(publication: $publication));
		$this->assertSame(expected: ['#text' => '', '@resource' => self::UTRECHT], actual: $elements->publisher(publication: $publication));
		$this->assertSame(expected: [], actual: $this->lookups);
	}

	/**
	 * Without OpenRegister, or for an unknown organisation, the publisher has no name and no uri.
	 *
	 * @return void
	 */
	public function testAnUnreadableOrganisationGivesAnEmptyPublisher(): void {
		$publication = ['@self' => ['organisation' => 'org-1']];

		$this->assertSame(expected: ['#text' => ''], actual: $this->elements(organisations: [], installed: false)->publisher(publication: $publication));
		$this->assertSame(expected: ['#text' => ''], actual: $this->elements(organisations: [])->publisher(publication: $publication));
	}

	/**
	 * A responsible organisation named apart from the publisher is emitted; without one the publisher is responsible.
	 *
	 * @return void
	 */
	public function testTheResponsibleOrganisationIsTheNamedOneOrThePublisher(): void {
		$elements = $this->elements(organisations: [
			'org-1' => ['Gemeente Utrecht', self::UTRECHT],
			'org-2' => ['Gemeente Dordrecht', self::DORDRECHT],
		]);
		$publisher = ['#text' => 'Gemeente Utrecht', '@resource' => self::UTRECHT];

		$this->assertSame(expected: $publisher, actual: $elements->responsible(publication: [], publisher: $publisher));
		$this->assertSame(
			expected: ['#text' => 'Gemeente Dordrecht', '@resource' => self::DORDRECHT],
			actual: $elements->responsible(publication: ['responsibleOrganization' => 'org-2'], publisher: $publisher)
		);
		$this->assertSame(expected: [], actual: $elements->responsibleGaps(publication: [], diwoo: []));
	}

	/**
	 * A named responsible organisation without a TOOI identifier or a name is read as it is, and its gap says why.
	 *
	 * @return void
	 */
	public function testAMissingResponsibleOrganisationReportsWhy(): void {
		$elements = $this->elements(organisations: [
			'no-tooi' => ['Gemeente Zonder', null],
			'no-name' => ['', self::DORDRECHT],
		]);
		$publisher = ['#text' => 'Gemeente Utrecht', '@resource' => self::UTRECHT];

		$this->assertSame(
			expected: ['#text' => 'Gemeente Zonder'],
			actual: $elements->responsible(publication: ['responsibleOrganization' => 'no-tooi'], publisher: $publisher)
		);
		$this->assertSame(
			expected: ['#text' => '', '@resource' => self::DORDRECHT],
			actual: $elements->responsible(publication: ['responsibleOrganization' => 'no-name'], publisher: $publisher)
		);
		$reasons = [
			'no-tooi' => 'responsible organisation has no TOOI identifier',
			'no-name' => 'responsible organisation has no name',
		];
		foreach ($reasons as $uuid => $reason) {
			$this->assertSame(
				expected: [['verantwoordelijke', $reason]],
				actual: $elements->responsibleGaps(publication: ['responsibleOrganization' => $uuid], diwoo: [])
			);
		}

		$this->assertSame(
			expected: [],
			actual: $elements->responsibleGaps(publication: ['responsibleOrganization' => 'no-tooi'], diwoo: ['diwoo:verantwoordelijke' => $publisher]),
			message: 'an emitted element has no gap'
		);
	}

	/**
	 * An organisation that is not activated is left out, reported as such, and forgotten on reset.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-list-curation/specs/woo-compliance/spec.md#requirement-the-administrator-activates-the-organisations-the-installation-publishes-for-req-wvl-005
	 */
	public function testANotActivatedOrganisationIsReportedUntilReset(): void {
		$elements = $this->elements(
			organisations: ['org-1' => ['Gemeente Utrecht', self::UTRECHT], 'org-2' => ['Gemeente Dordrecht', self::DORDRECHT]],
			activated: [self::UTRECHT]
		);

		$this->assertArrayNotHasKey(key: '@resource', array: $elements->publisher(publication: ['@self' => ['organisation' => 'org-2']]));
		$this->assertSame(expected: 'organisation is not activated', actual: $elements->missingIdentifierReason(role: 'publisher', reason: 'other'));

		$publication = ['responsibleOrganization' => 'org-2'];
		$this->assertSame(
			expected: ['#text' => 'Gemeente Dordrecht'],
			actual: $elements->responsible(publication: $publication, publisher: ['#text' => 'x'])
		);
		$this->assertSame(
			expected: [['verantwoordelijke', 'responsible organisation is not activated']],
			actual: $elements->responsibleGaps(publication: $publication, diwoo: [])
		);

		$elements->reset();
		$this->assertSame(expected: 'other', actual: $elements->missingIdentifierReason(role: 'publisher', reason: 'other'));
		$this->assertSame(expected: self::UTRECHT, actual: $elements->publisher(publication: ['@self' => ['organisation' => 'org-1']])['@resource']);
	}
}
