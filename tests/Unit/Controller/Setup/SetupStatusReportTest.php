<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-setup-server-contract-endpoints-onb-005
 */

declare(strict_types=1);

namespace Unit\Controller\Setup;

use OCA\OpenCatalogi\Contract\DemoDataServiceInterface;
use OCA\OpenCatalogi\Contract\DirectoryServiceInterface;
use OCA\OpenCatalogi\Controller\Setup\SetupCatalogSteps;
use OCA\OpenCatalogi\Controller\Setup\SetupDemoDataSteps;
use OCA\OpenCatalogi\Controller\Setup\SetupStatusReport;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The setup status is derived from app config and object state, step by step.
 */
class SetupStatusReportTest extends TestCase
{

    /**
     * App config values by key.
     *
     * @var array<string, string>
     */
    private array $values = [];

    /**
     * The catalog steps the report reads.
     *
     * @var SetupCatalogSteps&MockObject
     */
    private SetupCatalogSteps&MockObject $catalogSteps;

    /**
     * The directory service.
     *
     * @var DirectoryServiceInterface&MockObject
     */
    private DirectoryServiceInterface&MockObject $directory;

    /**
     * The report under test.
     *
     * @var SetupStatusReport
     */
    private SetupStatusReport $report;

    /**
     * Build the report over mocks that read from the `$values` map.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $config = $this->createMock(IAppConfig::class);
        $config->method('getValueString')->willReturnCallback(
            fn (string $app, string $key, string $default = ''): string => ($this->values[$key] ?? $default)
        );

        $demo = $this->createMock(DemoDataServiceInterface::class);
        $demo->method('listChoices')->willReturn([['id' => 'demo']]);

        $this->directory = $this->createMock(DirectoryServiceInterface::class);
        $this->directory->method('getDefaultDirectoryUrl')->willReturn('https://dir.example/api');

        $this->catalogSteps = $this->createMock(SetupCatalogSteps::class);
        $this->report       = new SetupStatusReport($config, $demo, $this->directory, $this->catalogSteps);
    }//end setUp()

    /**
     * Nothing configured: only the welcome step is done and the wizard is not complete.
     *
     * @return void
     */
    public function testFreshInstallOnlyWelcomeIsDone(): void
    {
        $this->catalogSteps->method('registersConfigured')->willReturn(false);
        $this->catalogSteps->method('catalogExists')->willReturn(false);
        $this->catalogSteps->method('getObjectService')->willReturn(null);

        $payload = $this->report->payload();

        $this->assertSame(SetupCatalogSteps::SETUP_VERSION, $payload['version']);
        $this->assertFalse($payload['completed']);
        $this->assertFalse($payload['registersReady']);
        $this->assertSame([['id' => 'demo']], $payload['datasets']);
        $this->assertTrue($payload['steps']['welcome']['done']);
        foreach (['demo-data', 'catalog-scope', 'create-catalog', 'connect-federation', 'sync-all-directories', 'done'] as $id) {
            $this->assertFalse($payload['steps'][$id]['done'], $id);
        }
    }//end testFreshInstallOnlyWelcomeIsDone()

    /**
     * A chosen scope plus an existing catalog completes the wizard.
     *
     * @return void
     */
    public function testScopeAndCatalogComplete(): void
    {
        $this->values['default_catalog_scope'] = 'public';
        $this->catalogSteps->method('registersConfigured')->willReturn(true);
        $this->catalogSteps->method('catalogExists')->willReturn(true);
        $this->catalogSteps->method('getObjectService')->willReturn(null);

        $payload = $this->report->payload();

        $this->assertTrue($payload['completed']);
        $this->assertTrue($payload['registersReady']);
        $this->assertTrue($payload['steps']['catalog-scope']['done']);
        $this->assertTrue($payload['steps']['create-catalog']['done']);
    }//end testScopeAndCatalogComplete()

    /**
     * A scope without a catalog does not complete the wizard.
     *
     * @return void
     */
    public function testScopeWithoutCatalogIsNotComplete(): void
    {
        $this->values['default_catalog_scope'] = 'public';
        $this->catalogSteps->method('catalogExists')->willReturn(false);
        $this->catalogSteps->method('getObjectService')->willReturn(null);

        $this->assertFalse($this->report->payload()['completed']);
    }//end testScopeWithoutCatalogIsNotComplete()

    /**
     * Declining demo data, or picking a dataset, both count as dealt with.
     *
     * @return void
     */
    public function testDemoDataStepDoneWhenDecidedOrPicked(): void
    {
        $this->catalogSteps->method('getObjectService')->willReturn(null);

        $this->values[SetupDemoDataSteps::DEMO_DATA_DECIDED_KEY] = '1';
        $this->assertTrue($this->report->payload()['steps']['demo-data']['done']);

        unset($this->values[SetupDemoDataSteps::DEMO_DATA_DECIDED_KEY]);
        $this->assertFalse($this->report->payload()['steps']['demo-data']['done']);

        $this->values[SetupDemoDataSteps::DATASET_KEY] = 'small';
        $this->assertTrue($this->report->payload()['steps']['demo-data']['done']);
    }//end testDemoDataStepDoneWhenDecidedOrPicked()

    /**
     * Federation is done when a listing references the default directory URL,
     * and sync-all-directories follows it.
     *
     * @return void
     */
    public function testFederationDoneWhenListingReferencesDefaultDirectory(): void
    {
        $this->values['listing_register'] = 'reg';
        $this->values['listing_schema']   = 'lst';
        $this->catalogSteps->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
        $this->catalogSteps->method('searchAll')->willReturn(
            [
                $this->listing(['object' => ['directory' => 'https://other.example']]),
                $this->listing(['directory' => 'https://dir.example/api']),
            ]
        );

        $steps = $this->report->payload()['steps'];

        $this->assertTrue($steps['connect-federation']['done']);
        $this->assertTrue($steps['sync-all-directories']['done']);
    }//end testFederationDoneWhenListingReferencesDefaultDirectory()

    /**
     * No listing for the default directory leaves federation open.
     *
     * @return void
     */
    public function testFederationOpenWhenNoListingMatches(): void
    {
        $this->values['listing_register'] = 'reg';
        $this->values['listing_schema']   = 'lst';
        $this->catalogSteps->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
        $this->catalogSteps->method('searchAll')->willReturn([$this->listing(['directory' => 'https://other.example'])]);

        $this->assertFalse($this->report->payload()['steps']['connect-federation']['done']);
    }//end testFederationOpenWhenNoListingMatches()

    /**
     * An unset listing register or schema, or a non-array search result, leaves federation open.
     *
     * @return void
     */
    public function testFederationOpenWithoutLocationOrResult(): void
    {
        $this->catalogSteps->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
        $this->catalogSteps->expects($this->never())->method('searchAll');
        $this->values['listing_register'] = 'reg';
        $this->assertFalse($this->report->payload()['steps']['connect-federation']['done']);
    }//end testFederationOpenWithoutLocationOrResult()

    /**
     * A search that does not return a list leaves federation open.
     *
     * @return void
     */
    public function testFederationOpenWhenSearchReturnsNoList(): void
    {
        $this->values['listing_register'] = 'reg';
        $this->values['listing_schema']   = 'lst';
        $this->catalogSteps->method('getObjectService')->willReturn($this->createMock(ObjectService::class));
        $this->catalogSteps->method('searchAll')->willReturn(null);

        $this->assertFalse($this->report->payload()['steps']['connect-federation']['done']);
    }//end testFederationOpenWhenSearchReturnsNoList()

    /**
     * A listing object whose serialised form is the given data.
     *
     * @param array<string, mixed> $data The serialised data.
     *
     * @return object The listing.
     */
    private function listing(array $data): object
    {
        return new class ($data) {
            /**
             * @param array<string, mixed> $data The data.
             */
            public function __construct(private array $data)
            {
            }//end __construct()

            /**
             * @return array<string, mixed> The data.
             */
            public function jsonSerialize(): array
            {
                return $this->data;
            }//end jsonSerialize()
        };
    }//end listing()
}//end class
