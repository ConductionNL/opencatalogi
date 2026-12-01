<?php

declare(strict_types=1);

namespace Unit\Repair;

use OCA\OpenCatalogi\Repair\WOO536RepairReadRules;
use OCP\App\IAppManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the WOO-536 read-rule backfill repair step.
 *
 * Verifies:
 *   - single-rule shape (pre-fix) is upgraded to two-rule shape
 *   - two-rule shape (already-fixed) is left alone (idempotency)
 *   - admin-customised shapes are left alone
 *   - "authenticated" element is preserved through the upgrade
 *   - graceful skip when OR is not installed or SchemaMapper unavailable
 */
class WOO536RepairReadRulesTest extends TestCase
{
    private IAppManager&MockObject $appManager;
    private ContainerInterface&MockObject $container;
    private LoggerInterface&MockObject $logger;
    private WOO536RepairReadRules $step;

    protected function setUp(): void
    {
        parent::setUp();
        $this->appManager = $this->createMock(IAppManager::class);
        $this->container  = $this->createMock(ContainerInterface::class);
        $this->logger     = $this->createMock(LoggerInterface::class);
        $this->step       = new WOO536RepairReadRules(
            $this->appManager,
            $this->container,
            $this->logger
        );
    }

    public function testGetName(): void
    {
        $this->assertStringContainsString('WOO-536', $this->step->getName());
    }

    public function testSkipsWhenOpenRegisterNotInstalled(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturn(false);

        $output = $this->createMock(IOutput::class);
        $output->expects($this->once())->method('warning')->with(
            $this->stringContains('OpenRegister app is not enabled')
        );

        $this->step->run($output);
    }

    public function testUpgradesSingleRuleShapeToTwoRule(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        // Fake OR schema with the pre-fix single-rule shape.
        $fakeSchema = $this->createMock(FakeSchema::class);
        $fakeSchema->method('getId')->willReturn(42);
        $fakeSchema->method('getAuthorization')->willReturn([
            'read' => [
                ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]],
                'authenticated',
            ],
        ]);

        // Capture the setAuthorization call to verify the upgraded shape.
        $captured = null;
        $fakeSchema->expects($this->once())
            ->method('setAuthorization')
            ->willReturnCallback(function ($auth) use (&$captured) {
                $captured = $auth;
            });

        $fakeSchema->method('getSlug')->willReturn('publication');
        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([$fakeSchema]);
        $fakeMapper->expects($this->atLeastOnce())->method('update')->with($fakeSchema);

        $this->container->method('get')->willReturn($fakeMapper);

        $output = $this->createMock(IOutput::class);
        $this->step->run($output);

        $this->assertIsArray($captured, 'setAuthorization should be called with the upgraded shape');
        $this->assertArrayHasKey('read', $captured);
        $read = $captured['read'];

        $this->assertCount(3, $read, 'Upgraded read should have 3 elements: 2 conditional rules + authenticated');
        $this->assertSame(['$lte' => '$now'], $read[0]['match']['publicationDate']);
        $this->assertSame(['$gte' => '$now'], $read[0]['match']['depublicationDate']);
        $this->assertSame(['$exists' => false], $read[1]['match']['depublicationDate']);
        $this->assertSame('authenticated', $read[2], 'authenticated element must be preserved');
    }

    public function testIsIdempotentOnTwoRuleShape(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        // Already on two-rule shape.
        $fakeSchema = $this->createMock(FakeSchema::class);
        $fakeSchema->method('getId')->willReturn(42);
        $fakeSchema->method('getSlug')->willReturn('publication');
        $fakeSchema->method('getAuthorization')->willReturn([
            'read' => [
                ['group' => 'public', 'match' => [
                    'publicationDate'   => ['$lte' => '$now'],
                    'depublicationDate' => ['$gte' => '$now'],
                ]],
                ['group' => 'public', 'match' => [
                    'publicationDate'   => ['$lte' => '$now'],
                    'depublicationDate' => ['$exists' => false],
                ]],
                'authenticated',
            ],
        ]);

        // MUST NOT call setAuthorization or update.
        $fakeSchema->expects($this->never())->method('setAuthorization');

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([$fakeSchema]);
        $fakeMapper->expects($this->never())->method('update');

        $this->container->method('get')->willReturn($fakeMapper);

        $this->step->run($this->createMock(IOutput::class));
    }

    public function testPreservesAdminCustomisedShape(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        // Admin has added an extra field to the match — leave alone.
        $fakeSchema = $this->createMock(FakeSchema::class);
        $fakeSchema->method('getId')->willReturn(42);
        $fakeSchema->method('getSlug')->willReturn('publication');
        $fakeSchema->method('getAuthorization')->willReturn([
            'read' => [
                ['group' => 'public', 'match' => [
                    'publicationDate' => ['$lte' => '$now'],
                    'status'          => 'approved',
                ]],
                'authenticated',
            ],
        ]);

        $fakeSchema->expects($this->never())->method('setAuthorization');

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([$fakeSchema]);
        $fakeMapper->expects($this->never())->method('update');

        $this->container->method('get')->willReturn($fakeMapper);

        $this->step->run($this->createMock(IOutput::class));
    }

    public function testSkipsSchemaThatDoesNotExist(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([]);
        $fakeMapper->expects($this->never())->method('update');

        $this->container->method('get')->willReturn($fakeMapper);

        $this->step->run($this->createMock(IOutput::class));
    }

    /**
     * WOO-573: the step walks EVERY schema (one unfiltered findAll) so Dutch keys
     * on customer-created schemas are translated too, while the two-rule
     * upgrade stays limited to the bundled publication/document slugs.
     *
     * @return void
     */
    public function testWalksEverySchemaAndTranslatesCustomerSchemaWithoutTwoRuleUpgrade(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        $customer = $this->createMock(FakeSchema::class);
        $customer->method('getId')->willReturn(9);
        $customer->method('getSlug')->willReturn('besluit');
        $customer->method('getAuthorization')->willReturn([
            'read' => [['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now']]], 'authenticated'],
        ]);
        $capturedCustomer = null;
        $customer->expects($this->once())->method('setAuthorization')->willReturnCallback(function ($auth) use (&$capturedCustomer) {
            $capturedCustomer = $auth;
        });

        $english = $this->createMock(FakeSchema::class);
        $english->method('getId')->willReturn(10);
        $english->method('getSlug')->willReturn('organization');
        $english->method('getAuthorization')->willReturn(['read' => ['public']]);
        $english->expects($this->never())->method('setAuthorization');

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->expects($this->once())->method('findAll')->willReturn([$customer, $english]);
        $fakeMapper->expects($this->once())->method('update')->with($customer);
        $this->container->method('get')->willReturn($fakeMapper);

        $this->step->run($this->createMock(IOutput::class));

        $this->assertSame(
            [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]], 'authenticated'],
            $capturedCustomer['read'],
            'customer schema: keys translated, single-rule shape kept (no two-rule template outside publication/document)'
        );
    }

    /**
     * A schema that declares its dates under the Dutch names only keeps its Dutch read rule: translated to English, the rule would match a property its objects do not have (PSA-006).
     *
     * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
     *
     * @return void
     */
    public function testLeavesTheRulesOfASchemaWithOnlyDutchDatesAlone(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        $woo = $this->createMock(FakeSchema::class);
        $woo->method('getId')->willReturn(11);
        $woo->method('getSlug')->willReturn('vergaderstukken_decentrale_overheden');
        $woo->method('getProperties')->willReturn(['titel' => ['type' => 'string'], 'publicatiedatum' => ['type' => 'string', 'format' => 'date']]);
        $woo->method('getAuthorization')->willReturn([
            'read' => [['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now']]], 'authenticated'],
        ]);
        $woo->expects($this->never())->method('setAuthorization');

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([$woo]);
        $fakeMapper->expects($this->never())->method('update');
        $this->container->method('get')->willReturn($fakeMapper);

        $this->step->run($this->createMock(IOutput::class));
    }

    /**
     * On an upgraded install WOO-573 already renamed a Dutch-only schema's date keys to English. The step renames them back, in place, and keeps every other key, condition, rule and action (PSA-006).
     *
     * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-server-reads-the-publication-dates-under-either-name-psa-006
     *
     * @return void
     */
    public function testRestoresTheDutchKeysOfADutchOnlySchemaWooTranslated(): void
    {
        $captured = $this->runStepOnSchema(
            properties: ['titel' => ['type' => 'string'], 'publicatiedatum' => ['type' => 'string'], 'depublicatiedatum' => ['type' => 'string']],
            authorization: self::translatedWooRules()
        );

        $this->assertSame(
            [
                'read'              => [
                    ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'categorie' => 'besluit', 'depublicatiedatum' => ['$gte' => '$now']]],
                    ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'depublicatiedatum' => ['$exists' => false]]],
                    'authenticated',
                ],
                'update'            => [['group' => 'redacteuren', 'match' => ['depublicatiedatum' => ['$exists' => false]]]],
                'inheritFromPublic' => true,
            ],
            $captured
        );

        // A second run finds nothing left to change.
        $this->assertNull(
            $this->runStepOnSchema(
                properties: ['publicatiedatum' => ['type' => 'string'], 'depublicatiedatum' => ['type' => 'string']],
                authorization: $captured
            )
        );
    }

    /**
     * Only the date the schema declares under its Dutch name alone is restored;
     * its other date, declared in English, keeps (or gets) the English key.
     *
     * @return void
     */
    public function testRestoresOnlyTheDateTheSchemaDeclaresInDutchAlone(): void
    {
        $captured = $this->runStepOnSchema(
            properties: ['publicatiedatum' => ['type' => 'string'], 'depublicationDate' => ['type' => 'string']],
            authorization: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicatiedatum' => ['$gte' => '$now']]]]]
        );

        $this->assertSame(
            ['read' => [['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']]]]],
            $captured
        );
    }

    /**
     * The two-rule upgrade writes English keys of its own. On a bundled schema whose depublication date is Dutch-only, those come out Dutch in the same run, so a second run changes nothing.
     *
     * @return void
     */
    public function testRestoresTheKeysTheTwoRuleUpgradeWritesInTheSameRun(): void
    {
        $properties = ['publicationDate' => ['type' => 'string'], 'depublicatiedatum' => ['type' => 'string']];
        $captured   = $this->runStepOnSchema(
            properties: $properties,
            authorization: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now']]], 'authenticated']],
            slug: 'publication'
        );

        $this->assertSame(
            [
                'read' => [
                    ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicatiedatum' => ['$gte' => '$now']]],
                    ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicatiedatum' => ['$exists' => false]]],
                    'authenticated',
                ],
            ],
            $captured
        );
        $this->assertNull($this->runStepOnSchema(properties: $properties, authorization: $captured, slug: 'publication'));
    }

    /**
     * A bundled schema that declares both dates only in Dutch, still on the old single rule keyed on `publicatiedatum`, gets the two-rule upgrade, written with the Dutch names.
     *
     * @return void
     */
    public function testUpgradesTheDutchSingleRuleOfADutchOnlyBundledSchema(): void
    {
        $properties = ['publicatiedatum' => ['type' => 'string'], 'depublicatiedatum' => ['type' => 'string']];
        $captured   = $this->runStepOnSchema(
            properties: $properties,
            authorization: ['read' => [['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now']]], 'authenticated']],
            slug: 'publication',
            title: 'Publicatie'
        );

        $this->assertSame(
            [
                'read' => [
                    ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'depublicatiedatum' => ['$gte' => '$now']]],
                    ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'depublicatiedatum' => ['$exists' => false]]],
                    'authenticated',
                ],
            ],
            $captured
        );
        $this->assertNull($this->runStepOnSchema(properties: $properties, authorization: $captured, slug: 'publication', title: 'Publicatie'));
    }

    /**
     * A schema that declares the English names keeps its English rule.
     *
     * @return void
     */
    public function testLeavesTheEnglishRulesOfAnEnglishSchemaAlone(): void
    {
        $this->assertNull(
            $this->runStepOnSchema(
                properties: ['publicationDate' => ['type' => 'string'], 'depublicationDate' => ['type' => 'string'], 'publicatiedatum' => ['type' => 'string']],
                authorization: self::translatedWooRules()
            )
        );
    }

    /**
     * A legacy 1.x Document schema, no longer shipped and so still declaring the Dutch names, had its data moved to the English columns by RenameDutchPublicationColumns. Its rule must still come out English and two-rule (WOO-573), and a second run must not restore the Dutch keys.
     *
     * @return void
     */
    public function testTranslatesTheRulesOfASchemaWhoseColumnsWereRenamed(): void
    {
        $properties = ['publicatiedatum' => ['type' => 'string'], 'depublicatiedatum' => ['type' => 'string']];
        $captured   = $this->runStepOnSchema(
            properties: $properties,
            authorization: ['read' => [['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now']]], 'authenticated']],
            slug: 'document',
            title: 'Document'
        );

        $this->assertSame(
            [
                'read' => [
                    ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']]],
                    ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]]],
                    'authenticated',
                ],
            ],
            $captured
        );
        $this->assertNull($this->runStepOnSchema(properties: $properties, authorization: $captured, slug: 'document', title: 'Document'));
    }

    /**
     * RenameDutchPublicationColumns matches titles with SQL `IN`, which on MySQL ignores trailing spaces and case; the restore skips the same schemas.
     *
     * @return void
     */
    public function testMatchesARenamedSchemaTitleLikeTheDatabaseDoes(): void
    {
        $this->assertNull(
            $this->runStepOnSchema(
                properties: ['publicatiedatum' => ['type' => 'string']],
                authorization: ['read' => [['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]]]]],
                title: 'woobatch '
            )
        );
    }

    /**
     * The read rules WOO-573 leaves on a customer schema whose rules were keyed on the Dutch names: the keys renamed in place, everything else kept.
     *
     * @return array The authorization block.
     */
    private static function translatedWooRules(): array
    {
        return [
            'read'              => [
                ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'categorie' => 'besluit', 'depublicationDate' => ['$gte' => '$now']]],
                ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]]],
                'authenticated',
            ],
            'update'            => [['group' => 'redacteuren', 'match' => ['depublicationDate' => ['$exists' => false]]]],
            'inheritFromPublic' => true,
        ];
    }

    /**
     * Run the step against one customer schema with these properties and authorization, and return what it saved, or null when it saved nothing.
     *
     * @param array  $properties    The schema's properties.
     * @param array  $authorization The schema's authorization block.
     * @param string $slug          The schema's slug.
     * @param string $title         The schema's title.
     *
     * @return array|null The authorization passed to setAuthorization().
     */
    private function runStepOnSchema(
        array $properties,
        array $authorization,
        string $slug='vergaderstukken_decentrale_overheden',
        string $title='Vergaderstukken decentrale overheden'
    ): ?array {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        $schema = EntitySchema::fromParams(
            ['id' => 12, 'slug' => $slug, 'title' => $title, 'properties' => $properties, 'authorization' => $authorization]
        );
        $schema->resetUpdatedFields();

        $updated = false;
        $mapper  = $this->createMock(FakeSchemaMapper::class);
        $mapper->method('findAll')->willReturn([$schema]);
        $mapper->method('update')->willReturnCallback(function (object $saved) use (&$updated) {
            $updated = true;
            return $saved;
        });

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($mapper);
        $step = new WOO536RepairReadRules($this->appManager, $container, $this->logger);
        $step->run($this->createMock(IOutput::class));

        return $updated === true ? $schema->getAuthorization() : null;
    }

    /**
     * WOO-573: dropping a Dutch duplicate in favour of an existing English key
     * must be visible to the operator.
     */
    /**
     * WOO-573 review (round 2): a bundled schema without any authorization
     * block must still be called out explicitly, not silently roll into the
     * aggregate "skipped" count.
     */
    public function testBundledSchemaWithoutAuthorizationIsReportedAsWarning(): void
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        $fakeSchema = $this->createMock(FakeSchema::class);
        $fakeSchema->method('getId')->willReturn(9);
        $fakeSchema->method('getSlug')->willReturn('document');
        $fakeSchema->method('getAuthorization')->willReturn(null);
        $fakeSchema->expects($this->never())->method('setAuthorization');

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([$fakeSchema]);
        $fakeMapper->expects($this->never())->method('update');
        $this->container->method('get')->willReturn($fakeMapper);

        $output = $this->createMock(IOutput::class);
        $output->expects($this->once())->method('warning')->with(
            $this->stringContains("schema 'document' (id 9) has no authorization block")
        );
        $this->step->run($output);
    }

    public function testDroppedDutchDuplicateIsReportedAsWarning(): void
    {
        $output = $this->createMock(IOutput::class);
        $output->expects($this->once())->method('warning')->with(
            $this->stringContains("Dutch key dropped at read[0].publicatiedatum")
        );
        $this->runStepOnDocumentRead(
            read: [
                ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '2020-01-01'], 'publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]]],
                ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']]],
            ],
            output: $output
        );
    }

    /**
     * WOO-573: a legacy 1.x `document` schema still carries the stock 1.0.9
     * single Dutch rule after RenameDutchPublicationColumns renamed the
     * columns. It must come out English AND two-rule, with "authenticated"
     * preserved — otherwise anonymous /api/search is a 500 on 2.x.
     */
    public function testTranslatesDutchSingleRuleToEnglishTwoRule(): void
    {
        $captured = $this->runStepOnDocumentRead([
            ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now']]],
            'authenticated',
        ]);

        $read = $captured['read'];
        $this->assertCount(3, $read);
        $this->assertSame(['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']], $read[0]['match']);
        $this->assertSame(['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]], $read[1]['match']);
        $this->assertSame('authenticated', $read[2]);
        $this->assertStringNotContainsString('publicatiedatum', json_encode($captured));
    }

    /**
     * WOO-573: the WOO-572 hotfix shape (two Dutch rules) must be translated
     * key-for-key without changing the rule structure.
     */
    public function testTranslatesDutchTwoRuleToEnglishTwoRule(): void
    {
        $captured = $this->runStepOnDocumentRead([
            ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'depublicatiedatum' => ['$gte' => '$now']]],
            ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'depublicatiedatum' => ['$exists' => false]]],
            'authenticated',
        ]);

        $read = $captured['read'];
        $this->assertCount(3, $read);
        $this->assertSame(['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']], $read[0]['match']);
        $this->assertSame(['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]], $read[1]['match']);
        $this->assertSame('authenticated', $read[2]);
    }

    /**
     * WOO-573: an admin-customised Dutch rule set keeps its structure; only the
     * two known keys are renamed, other keys/rules stay exactly as they were.
     */
    public function testTranslatesDutchKeysButKeepsAdminCustomisedStructure(): void
    {
        $captured = $this->runStepOnDocumentRead([
            ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '$now'], 'status' => ['$eq' => 'published']]],
            ['group' => 'redactie', 'match' => ['organisatie' => ['$eq' => '$organisation']]],
        ]);

        $read = $captured['read'];
        $this->assertCount(2, $read, 'admin-customised structure must not be replaced by the two-rule template');
        $this->assertSame(['publicationDate' => ['$lte' => '$now'], 'status' => ['$eq' => 'published']], $read[0]['match']);
        $this->assertSame(['organisatie' => ['$eq' => '$organisation']], $read[1]['match']);
    }

    /**
     * WOO-573: Dutch keys in the other actions are translated too.
     */
    public function testTranslatesDutchKeysInNonReadActions(): void
    {
        $captured = $this->runStepOnDocumentRead(
            read: [
                ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]]],
                ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']]],
            ],
            extra: ['update' => [['group' => 'redactie', 'match' => ['depublicatiedatum' => ['$exists' => false]]]]]
        );

        $this->assertSame(['depublicationDate' => ['$exists' => false]], $captured['update'][0]['match']);
    }

    /**
     * WOO-573: an existing English key wins over its Dutch duplicate.
     */
    public function testEnglishKeyWinsOverDutchDuplicate(): void
    {
        $captured = $this->runStepOnDocumentRead([
            ['group' => 'public', 'match' => ['publicatiedatum' => ['$lte' => '2020-01-01'], 'publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]]],
            ['group' => 'public', 'match' => ['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$gte' => '$now']]],
        ]);

        $this->assertSame(['publicationDate' => ['$lte' => '$now'], 'depublicationDate' => ['$exists' => false]], $captured['read'][0]['match']);
    }

    /**
     * Run the step against a single fake `document` schema carrying the given
     * read block (+ optional other actions) and return what setAuthorization
     * received. Fails the test when the step did not write.
     *
     * @param array $read  The read block to put on the fake schema.
     * @param array $extra Additional authorization actions (e.g. update).
     *
     * @return array The authorization array passed to setAuthorization().
     */
    private function runStepOnDocumentRead(array $read, array $extra = [], ?IOutput $output = null): array
    {
        $this->appManager->method('isEnabledForAnyone')->willReturnCallback(
            fn (string $appId) => $appId === 'openregister'
        );

        $fakeSchema = $this->createMock(FakeSchema::class);
        $fakeSchema->method('getId')->willReturn(7);
        $fakeSchema->method('getSlug')->willReturn('document');
        $fakeSchema->method('getAuthorization')->willReturn(array_merge(['read' => $read], $extra));

        $captured = null;
        $fakeSchema->expects($this->once())
            ->method('setAuthorization')
            ->willReturnCallback(function ($auth) use (&$captured) {
                $captured = $auth;
            });

        $fakeMapper = $this->createMock(FakeSchemaMapper::class);
        $fakeMapper->method('findAll')->willReturn([$fakeSchema]);
        $fakeMapper->expects($this->once())->method('update')->with($fakeSchema);

        $this->container->method('get')->willReturn($fakeMapper);
        $this->step->run($output ?? $this->createMock(IOutput::class));

        $this->assertIsArray($captured, 'setAuthorization should have been called');
        return $captured;
    }
}//end class

/**
 * Fake OR SchemaMapper — a plain class we can mock without importing
 * the actual OpenRegister type into the test file (keeps OC tests
 * dependency-light and PHPUnit-friendly).
 */
abstract class FakeSchemaMapper
{
    abstract public function findAll(): array;
    abstract public function update(object $schema): object;
}

/**
 * Fake OR Schema — same reasoning as FakeSchemaMapper.
 */
abstract class FakeSchema
{
    abstract public function getId(): int;
    abstract public function getSlug(): ?string;
    abstract public function getAuthorization(): ?array;
    abstract public function setAuthorization(?array $authorization): void;
    abstract public function getProperties(): ?array;
}

/**
 * A schema shaped like OpenRegister's: `getProperties()` is a real method, every other getter and setter goes through Entity::__call, so method_exists() does not see them.
 */
class EntitySchema extends \OCP\AppFramework\Db\Entity
{
    protected ?string $slug = null;
    protected ?string $title = null;
    protected ?array $properties = null;
    protected ?array $authorization = null;

    public function getProperties(): array
    {
        return ($this->properties ?? []);
    }
}
