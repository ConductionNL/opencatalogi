<?php

/**
 * The Generate annual report action is offered only when OpenRegister can generate it.
 *
 * @category Tests
 * @package  OCA\OpenCatalogi\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/changes/archive/2026-11-29-woo-annual-report/specs/woo-compliance/spec.md#requirement-an-officer-generates-the-annual-report-from-the-publications-report-req-war-002
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters -- PHPUnit assertion and mock helpers take positional arguments.

namespace OCA\OpenCatalogi\Tests\Unit\Service;

use OCA\OpenCatalogi\Contract\OpenRegisterServicesInterface;
use OCA\OpenCatalogi\Controller\AnnualReportController;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * AnnualReportController::availability().
 */
class WooAnnualReportCapabilityTest extends TestCase {

	/**
	 * Make the OpenRegister generator class resolvable, as a newer OpenRegister does.
	 *
	 * @return void
	 */
	private function withGenerator(): void {
		if (class_exists(AnnualReportController::GENERATOR_CLASS) === false) {
			eval('namespace OCA\OpenRegister\Search\Controller; class ReportTemplateController {}');
		}
	}//end withGenerator()

	/**
	 * An OpenRegister double whose object service finds the given template, or throws.
	 *
	 * @param object|null    $template The template the find returns.
	 * @param Throwable|null $error    What the find throws instead.
	 * @param array|null     $seen     The find's arguments, written back.
	 *
	 * @return OpenRegisterServicesInterface
	 */
	private function openRegister(?object $template, ?\Throwable $error = null, ?array &$seen = null): OpenRegisterServicesInterface {
		$objects = new class($template, $error, $seen) {
			/**
			 * @param object|null     $template The template.
			 * @param \Throwable|null $error    The error.
			 * @param array|null      $seen     The arguments seen.
			 */
			public function __construct(private ?object $template, private ?\Throwable $error, public ?array &$seen) {
			}

			/**
			 * @param string            $id      The id.
			 * @param ObjectFindOptions $options The options.
			 * @return object|null
			 */
			public function find(string $id, ObjectFindOptions $options): ?object {
				$this->seen = ['id' => $id, 'register' => $options->register, 'schema' => $options->schema];
				if ($this->error !== null) {
					throw $this->error;
				}

				return $this->template;
			}
		};
		$openRegister = $this->createMock(OpenRegisterServicesInterface::class);
		$openRegister->method('installedService')->willReturn($objects);

		return $openRegister;
	}//end openRegister()

	/**
	 * A template entity double with a uuid.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return object
	 */
	private function template(string $uuid): object {
		return new class($uuid) {
			/** @param string $uuid The uuid. */
			public function __construct(private string $uuid) {
			}

			/** @return string */
			public function getUuid(): string {
				return $this->uuid;
			}
		};
	}//end template()

	/**
	 * The availability the endpoint answers for an OpenRegister double.
	 *
	 * @param OpenRegisterServicesInterface $openRegister The double.
	 *
	 * @return array<string, mixed>
	 */
	private function availability(OpenRegisterServicesInterface $openRegister): array {
		return (new AnnualReportController('opencatalogi', $this->createMock(IRequest::class), $openRegister))->availability()->getData();
	}//end availability()

	/**
	 * Without OpenRegister's report templates the action is absent and the page is told why.
	 *
	 * @return void
	 */
	public function testWithoutReportGenerationTheActionIsAbsent(): void {
		$this->withGenerator();
		$this->assertSame(
			['available' => false, 'templateId' => null, 'reason' => 'needs-newer-openregister', 'formats' => []],
			$this->availability($this->openRegister(null, new RuntimeException('no register report-templates')))
		);
	}//end testWithoutReportGenerationTheActionIsAbsent()

	/**
	 * With the generator but without the shipped template the action is absent too.
	 *
	 * @return void
	 */
	public function testWithoutTheTemplateTheActionIsAbsent(): void {
		$this->withGenerator();

		$this->assertFalse($this->availability($this->openRegister(null))['available']);
		$this->assertFalse($this->availability($this->openRegister($this->template('')))['available']);
	}//end testWithoutTheTemplateTheActionIsAbsent()

	/**
	 * With both, the action generates from the shipped template, looked up in OpenRegister's report-templates.
	 *
	 * @return void
	 */
	public function testWithReportGenerationTheActionNamesTheTemplate(): void {
		$this->withGenerator();
		$seen = null;
		$availability = $this->availability($this->openRegister($this->template('t-1'), null, $seen));

		$this->assertSame(['available' => true, 'templateId' => 't-1', 'reason' => null, 'formats' => ['pdf', 'ods', 'csv']], $availability);
		$this->assertSame(['id' => 'woo-jaarverslag', 'register' => 'report-templates', 'schema' => 'report-templates'], $seen);
	}//end testWithReportGenerationTheActionNamesTheTemplate()
}//end class
