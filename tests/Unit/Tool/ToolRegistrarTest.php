<?php

/**
 * Unit test for the ToolRegistrar interface binding.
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

namespace Unit\Tool;

use OCA\OpenCatalogi\Contract\CMSToolInterface;
use OCA\OpenCatalogi\Tool\CMSTool;
use OCA\OpenCatalogi\Tool\ToolRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the registrar binds the CMS tool interface to its implementation.
 *
 * @covers \OCA\OpenCatalogi\Tool\ToolRegistrar
 */
class ToolRegistrarTest extends TestCase {

	/**
	 * The registrar aliases the CMS tool interface to the CMS tool, exactly once.
	 *
	 * @return void
	 */
	public function testRegistersTheCmsToolAlias(): void {
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())
			->method('registerServiceAlias')
			->with(CMSToolInterface::class, CMSTool::class);

		(new ToolRegistrar())->register($context);
	}//end testRegistersTheCmsToolAlias()
}//end class
