<?php

/**
 * Unit tests for DiwooCompletenessListener: a Woo publication is not made public
 * while a mandatory DiWoo field is missing, a document type is stored as its list
 * member's URI, and a validity that ends before it starts is refused.
 *
 * @category Test
 * @package  OCA\OpenCatalogi\Tests\Unit\Listener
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

namespace Unit\Listener;

use OCA\OpenCatalogi\Contract\CatalogiServiceInterface;
use OCA\OpenCatalogi\Listener\DiwooCompletenessListener;
use OCA\OpenCatalogi\Service\OpenRegisterLookup;
use OCA\OpenCatalogi\Service\SettingsService;
use OCA\OpenCatalogi\Service\SitemapDocumentMapper;
use OCA\OpenCatalogi\Service\TooiVocabularyService;
use OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission;
use OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\OpenCatalogi\Listener\DiwooCompletenessListener
 * @covers \OCA\OpenCatalogi\Service\SitemapDocumentMapper::mandatoryGaps
 * @covers \OCA\OpenCatalogi\Listener\PublicationFieldRules
 * @uses \OCA\OpenCatalogi\Service\SitemapDocumentFields
 * @uses \OCA\OpenCatalogi\Service\InstanceSettings
 * @uses \OCA\OpenCatalogi\Service\SitemapDocumentMapper
 * @uses \OCA\OpenCatalogi\Service\TooiVocabularyService
 * @uses \OCA\OpenCatalogi\Service\Disclosure\WooCategoryRegistry
 * @uses \OCA\OpenCatalogi\Service\Disclosure\LocalCategoryAdmission
 * @uses \OCA\OpenCatalogi\Service\OpenRegisterLookup
 * @uses \OCA\OpenCatalogi\Service\SitemapClassificationElements
 * @uses \OCA\OpenCatalogi\Service\SitemapOrganisationElements
 * @uses   \OCA\OpenCatalogi\Service\PublicationDates
 */
class DiwooCompletenessListenerTest extends TestCase {

	private const PUBLICATION_SCHEMA = '12';

	private const OTHER_SCHEMA = '99';

	private const ORGANISATION = 'org-uuid-1';

	private const TOOI = 'https://identifier.overheid.nl/tooi/id/gemeente/gm0855';

	private const BESLUIT = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_465163c9';

	private const BESLISNOTA = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_2977c34f';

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
	 * The listener over the real vocabulary and document mapping.
	 *
	 * @param string|null $tooi The organisation's TOOI identifier, or null for none.
	 * @param WooCategoryRegistry|null $categories The category registry; the bundled one by default.
	 * @param CatalogiServiceInterface|null $catalogi Reaches the schema mapper; none by default.
	 * @param \OCA\OpenCatalogi\Service\TooiVocabularyService|null $vocabulary The listener's value lists; the recorded ones by default.
	 *
	 * @return DiwooCompletenessListener The listener.
	 */
	private function listener(
		?string $tooi = self::TOOI,
		?WooCategoryRegistry $categories = null,
		?CatalogiServiceInterface $catalogi = null,
		?\OCA\OpenCatalogi\Service\TooiVocabularyService $vocabulary = null
	): DiwooCompletenessListener {
		$lists = \Unit\Support\RecordedTooiRegister::service();
		$vocabulary ??= $lists;
		$settings = $this->createMock(SettingsService::class);
		$categories ??= new WooCategoryRegistry(
			$lists,
			$settings,
			$this->createMock(LoggerInterface::class),
			new LocalCategoryAdmission($lists),
		);

		$organisations = $this->environmentAwareDouble(\OCA\OpenRegister\Db\OrganisationMapper::class, ['findByUuidFollowingMerge']);
		$organisations->method('findByUuidFollowingMerge')->willReturn($this->organisation(tooi: $tooi));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): mixed => ($id === 'OCA\OpenRegister\Db\OrganisationMapper' ? $organisations : null)
		);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getInstalledApps')->willReturn(['openregister']);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'publication_schema' ? self::PUBLICATION_SCHEMA : $default)
		);

		return new DiwooCompletenessListener(
			$vocabulary,
			new SitemapDocumentMapper($lists, $categories, new OpenRegisterLookup($container, $appManager)),
			$categories,
			$catalogi ?? $this->createMock(CatalogiServiceInterface::class),
			$config,
			$this->createMock(LoggerInterface::class),
		);
	}//end listener()

	/**
	 * An organisation row with a name and the given TOOI identifier.
	 *
	 * @param string|null $tooi The TOOI identifier.
	 *
	 * @return object The organisation.
	 */
	private function organisation(?string $tooi): object {
		// With OpenRegister beside the app the mapper declares an Organisation return type.
		if (class_exists(\OCA\OpenRegister\Db\Organisation::class) === true) {
			$organisation = new \OCA\OpenRegister\Db\Organisation();
			$organisation->setName('Gemeente Zuiddrecht');
			$organisation->setTooi($tooi);
			return $organisation;
		}

		return new class($tooi) {
			public function __construct(private ?string $tooi) {
			}

			public function getName(): string {
				return 'Gemeente Zuiddrecht';
			}

			public function getTooi(): ?string {
				return $this->tooi;
			}
		};
	}//end organisation()

	/**
	 * A complete Woo publication, with the given fields replaced.
	 *
	 * @param array<string, mixed> $override Fields to set; a null value removes the field.
	 *
	 * @return array<string, mixed> The publication.
	 */
	private static function publication(array $override = []): array {
		$publication = array_merge(
			[
				'title' => 'Besluit parkeerregulering',
				'wooCategory' => 'infocat014',
				'publicationDate' => '2026-11-02T09:00:00+00:00',
			],
			$override
		);

		return array_filter($publication, static fn (mixed $value): bool => $value !== null);
	}//end publication()

	/**
	 * A creating event for an object of a schema.
	 *
	 * @param array<string, mixed> $data The object.
	 * @param string $schema Its schema id.
	 *
	 * @return ObjectCreatingEvent The event.
	 */
	private function creating(array $data, string $schema = self::PUBLICATION_SCHEMA): ObjectCreatingEvent {
		$entity = new ObjectEntity();
		$entity->setRegister('19');
		$entity->setSchema($schema);
		$entity->setOrganisation(self::ORGANISATION);
		$entity->setObject($data);

		return new ObjectCreatingEvent($entity);
	}//end creating()

	/**
	 * REQ-DWP-003: a Woo publication without a category is not made public; the refusal names the field.
	 *
	 * @return void
	 */
	public function testAWooPublicationMissingAMandatoryFieldIsNotMadePublic(): void {
		$categories = $this->createMock(WooCategoryRegistry::class);
		$categories->method('all')->willReturn(['infocat014' => ['code' => 'infocat014']]);
		$categories->method('schemasFor')->willReturn(['publication']);
		$categories->method('mayDeclareAny')->willReturn(true);
		$schema = $this->environmentAwareDouble(\OCA\OpenRegister\Db\Schema::class, ['getSlug']);
		$schema->method('getSlug')->willReturn('publication');
		$schemas = $this->environmentAwareDouble(\OCA\OpenRegister\Db\SchemaMapper::class, ['find']);
		$schemas->method('find')->with(self::OTHER_SCHEMA)->willReturn($schema);
		$catalogi = $this->createMock(CatalogiServiceInterface::class);
		$catalogi->method('getSchemaMapper')->willReturn($schemas);

		$event = $this->creating(data: self::publication(['wooCategory' => null]), schema: self::OTHER_SCHEMA);
		$this->listener(categories: $categories, catalogi: $catalogi)->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['wooCategory'], array_keys($event->getErrors()['fields']));
		$this->assertStringContainsString('wooCategory', $event->getErrors()['message']);
	}//end testAWooPublicationMissingAMandatoryFieldIsNotMadePublic()

	/**
	 * REQ-DWP-003: a publication scheduled for next week is checked now; the publisher is named.
	 *
	 * @return void
	 */
	public function testAScheduledWooPublicationIsCheckedWhenScheduled(): void {
		$next = gmdate('Y-m-d\TH:i:sP', (time() + 7 * 86400));
		$event = $this->creating(data: self::publication(['publicationDate' => $next]));
		$this->listener(tooi: null)->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['publisher' => 'organisation has no TOOI identifier'], $event->getErrors()['fields']);
	}//end testAScheduledWooPublicationIsCheckedWhenScheduled()

	/**
	 * REQ-DWP-003: a draft without a publication date may be incomplete.
	 *
	 * @return void
	 */
	public function testADraftWithoutPublicationDateIsAccepted(): void {
		$event = $this->creating(data: self::publication(['wooCategory' => null, 'title' => null, 'publicationDate' => null]));
		$this->listener(tooi: null)->handle($event);

		$this->assertFalse($event->isPropagationStopped());
		$this->assertSame([], $event->getErrors());
	}//end testADraftWithoutPublicationDateIsAccepted()

	/**
	 * REQ-DWP-003: a complete Woo publication goes public, on an update as on a create.
	 *
	 * @return void
	 */
	public function testACompleteWooPublicationIsAccepted(): void {
		$creating = $this->creating(data: self::publication());
		$this->listener()->handle($creating);
		$this->assertFalse($creating->isPropagationStopped());

		$updating = new ObjectUpdatingEvent($creating->getObject(), $creating->getObject());
		$this->listener()->handle($updating);
		$this->assertFalse($updating->isPropagationStopped());
		$this->assertSame([], $updating->getModifiedData());
	}//end testACompleteWooPublicationIsAccepted()

	/**
	 * REQ-DWP-003: the title is translatable, so OpenRegister hands it over as a language map; that is a title.
	 *
	 * @return void
	 */
	public function testATitleInALanguageMapCountsAsATitle(): void {
		$creating = $this->creating(data: self::publication(['title' => ['nl' => 'Besluit parkeerregulering', 'en' => 'Parking decision']]));
		$this->listener()->handle($creating);

		$this->assertFalse($creating->isPropagationStopped());
		$this->assertSame([], $creating->getErrors());
	}//end testATitleInALanguageMapCountsAsATitle()

	/**
	 * REQ-DWP-003: a language map with no text in it is still no title.
	 *
	 * @return void
	 */
	public function testAnEmptyLanguageMapIsNoTitle(): void {
		$creating = $this->creating(data: self::publication(['title' => ['nl' => '', 'en' => ' ']]));
		$this->listener()->handle($creating);

		$this->assertTrue($creating->isPropagationStopped());
		$this->assertSame(['title'], array_keys($creating->getErrors()['fields']));
	}//end testAnEmptyLanguageMapIsNoTitle()

	/**
	 * REQ-DWP-003: a publication without a category in a schema no category declares is not held to DiWoo.
	 *
	 * @return void
	 */
	public function testAPublicationNoWooCategoryListsIsNotChecked(): void {
		$event = $this->creating(data: self::publication(['wooCategory' => null, 'title' => null]));
		$this->listener(tooi: null)->handle($event);

		$this->assertFalse($event->isPropagationStopped());
	}//end testAPublicationNoWooCategoryListsIsNotChecked()

	/**
	 * REQ-DWP-002: a document type given as its label, or a per-file one as its code, is stored as the URI.
	 *
	 * @return void
	 */
	public function testALabelIsStoredAsItsUri(): void {
		$event = $this->creating(data: self::publication(['documentsoort' => 'besluit', 'fileDocumentsoorten' => ['17' => 'c_2977c34f']]));
		$this->listener()->handle($event);

		$this->assertFalse($event->isPropagationStopped());
		$this->assertSame(
			['documentsoort' => self::BESLUIT, 'fileDocumentsoorten' => ['17' => self::BESLISNOTA]],
			$event->getModifiedData()
		);
	}//end testALabelIsStoredAsItsUri()

	/**
	 * REQ-DWP-002: a document type the list does not hold is refused, also on a draft.
	 *
	 * @return void
	 */
	public function testAnUnknownDocumentsoortIsRefused(): void {
		$event = $this->creating(data: self::publication(['documentsoort' => 'memo van de wethouder', 'publicationDate' => null]));
		$this->listener()->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['documentsoort'], array_keys($event->getErrors()['fields']));
		$this->assertSame([], $event->getModifiedData());

		$perFile = $this->creating(data: self::publication(['fileDocumentsoorten' => ['17' => 'besluit', '18' => 'memo']]));
		$this->listener()->handle($perFile);
		$this->assertSame(['fileDocumentsoorten'], array_keys($perFile->getErrors()['fields']));
	}//end testAnUnknownDocumentsoortIsRefused()

	/**
	 * REQ-WVC-001: while the vocabulary register cannot be read, a document type is refused, never waved through.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-woo-value-lists-on-the-concept-register/specs/woo-compliance/spec.md#requirement-the-tooi-lists-are-read-from-openregisters-vocabulary-register-req-wvc-001
	 */
	public function testADocumentsoortIsRefusedWhileTheRegisterCannotBeRead(): void {
		$event = $this->creating(data: self::publication(override: ['documentsoort' => 'besluit', 'publicationDate' => null]));
		$this->listener(vocabulary: \Unit\Support\RecordedTooiRegister::unreadableService())->handle($event);

		$this->assertTrue(condition: $event->isPropagationStopped());
		$this->assertSame(expected: ['documentsoort'], actual: array_keys($event->getErrors()['fields']));
	}//end testADocumentsoortIsRefusedWhileTheRegisterCannotBeRead()

	/**
	 * The publication filinq hands over, as recorded in tests/fixtures/filinq-handoff-publication.json.
	 *
	 * @return array<string, mixed> The payload, without its comment.
	 */
	private static function filinqHandoff(): array {
		$payload = (array)json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/filinq-handoff-publication.json'), true, 512, JSON_THROW_ON_ERROR);
		unset($payload['$comment']);

		return $payload;
	}//end filinqHandoff()

	/**
	 * REQ-DWP-006: the payload filinq writes is accepted, its document type label is stored as the URI, and it carries no summary.
	 *
	 * @return void
	 */
	public function testTheFilinqHandoffPayloadIsAccepted(): void {
		$payload = self::filinqHandoff();
		$this->assertSame(['title', 'documentsoort', 'wooCategory', 'publicationDate'], array_keys($payload));

		$event = $this->creating(data: $payload);
		$this->listener()->handle($event);

		$this->assertFalse($event->isPropagationStopped());
		$this->assertSame(['documentsoort' => self::BESLUIT], $event->getModifiedData());
	}//end testTheFilinqHandoffPayloadIsAccepted()

	/**
	 * REQ-DWP-006: a filinq handoff with a document type the list does not hold is refused, naming documentsoort.
	 *
	 * @return void
	 */
	public function testAFilinqHandoffWithAnUnknownTypeIsRefused(): void {
		$event = $this->creating(data: array_merge(self::filinqHandoff(), ['documentsoort' => 'raadsvoorstel van de griffie']));
		$this->listener()->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['documentsoort'], array_keys($event->getErrors()['fields']));
		$this->assertSame([], $event->getModifiedData());
	}//end testAFilinqHandoffWithAnUnknownTypeIsRefused()

	/**
	 * REQ-DWP-001: a validity that ends before it starts is refused naming validUntil.
	 *
	 * @return void
	 */
	public function testAValidityThatEndsBeforeItStartsIsRefused(): void {
		$event = $this->creating(data: self::publication(['validFrom' => '2027-01-01', 'validUntil' => '2026-12-31']));
		$this->listener()->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['validUntil' => 'ends before validFrom'], $event->getErrors()['fields']);

		$sameDay = $this->creating(data: self::publication(['validFrom' => '2027-01-01', 'validUntil' => '2027-01-01']));
		$this->listener()->handle($sameDay);
		$this->assertFalse($sameDay->isPropagationStopped());
	}//end testAValidityThatEndsBeforeItStartsIsRefused()

	/**
	 * An object outside the publication schema, in a schema no category declares, is left alone.
	 *
	 * @return void
	 */
	public function testAnObjectOfAnotherSchemaIsLeftAlone(): void {
		$event = $this->creating(data: ['documentsoort' => 'memo', 'wooCategory' => 'infocat014', 'publicationDate' => '2026-11-02'], schema: self::OTHER_SCHEMA);
		$this->listener(tooi: null)->handle($event);

		$this->assertFalse($event->isPropagationStopped());
		$this->assertSame([], $event->getModifiedData());
	}//end testAnObjectOfAnotherSchemaIsLeftAlone()

	/**
	 * When no stored category names any schema, a write builds no category set and
	 * reads no schema: the object of another schema is left alone as before.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-category-names-the-schemas-its-sitemap-lists-req-wic-003
	 */
	public function testNoCategorySetIsBuiltWhenNoCategoryNamesASchema(): void {
		$categories = $this->createMock(WooCategoryRegistry::class);
		$categories->expects($this->atLeastOnce())->method('mayDeclareAny')->willReturn(false);
		$categories->expects($this->never())->method('all');
		$categories->expects($this->never())->method('schemasFor');
		$catalogi = $this->createMock(CatalogiServiceInterface::class);
		$catalogi->expects($this->never())->method('getSchemaMapper');

		$event = $this->creating(data: self::publication(['wooCategory' => null]), schema: self::OTHER_SCHEMA);
		$this->listener(categories: $categories, catalogi: $catalogi)->handle($event);

		$this->assertFalse($event->isPropagationStopped());
		$this->assertSame([], $event->getModifiedData());
	}//end testNoCategorySetIsBuiltWhenNoCategoryNamesASchema()

	/**
	 * The listener over doubles for the completeness check, the categories and the schema mapper.
	 *
	 * @param \OCA\OpenCatalogi\Contract\DiwooCompletenessInterface $documents The completeness check.
	 * @param CatalogiServiceInterface $catalogi Reaches the schema mapper.
	 * @param LoggerInterface $logger The logger.
	 *
	 * @return DiwooCompletenessListener The listener.
	 */
	private function listenerOver(\OCA\OpenCatalogi\Contract\DiwooCompletenessInterface $documents, CatalogiServiceInterface $catalogi, LoggerInterface $logger): DiwooCompletenessListener {
		$categories = $this->createMock(WooCategoryRegistry::class);
		$categories->method('all')->willReturn(['infocat014' => ['code' => 'infocat014']]);
		$categories->method('schemasFor')->willReturn(['publication']);
		$categories->method('mayDeclareAny')->willReturn(true);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === 'publication_schema' ? self::PUBLICATION_SCHEMA : $default)
		);

		return new DiwooCompletenessListener(\Unit\Support\RecordedTooiRegister::service(), $documents, $categories, $catalogi, $config, $logger);
	}//end listenerOver()

	/**
	 * A schema that cannot be read counts as undeclared: the object of another schema is left alone and the failure logged.
	 *
	 * @return void
	 */
	public function testAnUnreadableSchemaIsUndeclaredAndLogged(): void {
		$schemas = $this->environmentAwareDouble(\OCA\OpenRegister\Db\SchemaMapper::class, ['find']);
		$schemas->method('find')->willThrowException(new \RuntimeException('schema table gone'));
		$catalogi = $this->createMock(CatalogiServiceInterface::class);
		$catalogi->method('getSchemaMapper')->willReturn($schemas);
		$documents = $this->createMock(\OCA\OpenCatalogi\Contract\DiwooCompletenessInterface::class);
		$documents->expects($this->never())->method('mandatoryGaps');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('OpenCatalogi: the schema of a saved object could not be read for the DiWoo check: schema table gone');

		$event = $this->creating(data: self::publication(['wooCategory' => null]), schema: self::OTHER_SCHEMA);
		$this->listenerOver(documents: $documents, catalogi: $catalogi, logger: $logger)->handle($event);

		$this->assertFalse($event->isPropagationStopped());
	}//end testAnUnreadableSchemaIsUndeclaredAndLogged()

	/**
	 * A completeness check that cannot run refuses the publication and is logged.
	 *
	 * @return void
	 */
	public function testACheckThatCannotRunRefusesThePublication(): void {
		$documents = $this->createMock(\OCA\OpenCatalogi\Contract\DiwooCompletenessInterface::class);
		$documents->method('mandatoryGaps')->willThrowException(new \RuntimeException('vocabulary offline'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('OpenCatalogi: the DiWoo metadata of a publication could not be checked: vocabulary offline');

		$event = $this->creating(data: self::publication());
		$this->listenerOver(documents: $documents, catalogi: $this->createMock(CatalogiServiceInterface::class), logger: $logger)->handle($event);

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['metadata' => 'could not be checked'], $event->getErrors()['fields']);
	}//end testACheckThatCannotRunRefusesThePublication()

	/**
	 * The field rules over a vocabulary that knows one document type by label and by uri.
	 *
	 * @return \OCA\OpenCatalogi\Listener\PublicationFieldRules
	 */
	private function fieldRules(): \OCA\OpenCatalogi\Listener\PublicationFieldRules {
		$uri = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_465163c9';
		$vocabulary = $this->createMock(\OCA\OpenCatalogi\Contract\DocumentTypeVocabularyInterface::class);
		$vocabulary->method('resolveDocumentsoort')->willReturnCallback(
			static fn (?string $value): ?array => in_array($value, ['besluit', $uri], true) ? ['code' => 'c_465163c9', 'label' => 'besluit', 'uri' => $uri] : null
		);

		return new \OCA\OpenCatalogi\Listener\PublicationFieldRules($vocabulary);
	}//end fieldRules()

	/**
	 * A document type already stored as its uri, per file or on the publication, is left as it is.
	 *
	 * @return void
	 */
	public function testADocumentsoortAlreadyStoredAsItsUriIsLeftAlone(): void {
		$uri = 'https://identifier.overheid.nl/tooi/def/thes/kern/c_465163c9';
		$errors = [];

		$this->assertSame([], $this->fieldRules()->normalised(['documentsoort' => $uri, 'fileDocumentsoorten' => ['12' => $uri]], $errors));
		$this->assertSame([], $errors);
		$this->assertSame(['fileDocumentsoorten' => ['12' => $uri]], $this->fieldRules()->normalised(['fileDocumentsoorten' => ['12' => 'besluit']], $errors));
		$this->assertSame([], $errors);

	}//end testADocumentsoortAlreadyStoredAsItsUriIsLeftAlone()

	/**
	 * Per-file types that are not a map, and a type that is not text, are refused.
	 *
	 * @return void
	 */
	public function testPerFileTypesThatAreNotAMapOrNotTextAreRefused(): void {
		$expected = ['fileDocumentsoorten' => 'names a document type that is not a member of the national list of document types'];

		$errors = [];
		$this->assertSame([], $this->fieldRules()->normalised(['fileDocumentsoorten' => 'besluit'], $errors));
		$this->assertSame($expected, $errors);

		$errors = [];
		$this->assertSame([], $this->fieldRules()->normalised(['fileDocumentsoorten' => ['12' => ['besluit']]], $errors));
		$this->assertSame($expected, $errors);

	}//end testPerFileTypesThatAreNotAMapOrNotTextAreRefused()

	/**
	 * A validity bound that is not a date is no bound.
	 *
	 * @return void
	 */
	public function testAnUnreadableValidityDateIsNoBound(): void {
		$rules = $this->fieldRules();

		$this->assertSame([], $rules->validityErrors(['validFrom' => 'morgen ooit', 'validUntil' => '2020-01-01']));
		$this->assertSame(['validUntil' => 'ends before validFrom'], $rules->validityErrors(['validFrom' => '2026-01-02', 'validUntil' => '2026-01-01']));

	}//end testAnUnreadableValidityDateIsNoBound()
}//end class
