<?php

/**
 * Tests for the service aliases the portal and tool registrars bind at boot.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace Unit\Portal;

use OCA\OpenCatalogi\Contract\CMSToolInterface;
use OCA\OpenCatalogi\Contract\PortalAssertionVerifierInterface;
use OCA\OpenCatalogi\Contract\PortalContributionProviderInterface;
use OCA\OpenCatalogi\Portal\PortalAssertionVerifier;
use OCA\OpenCatalogi\Portal\PortalContributionProvider;
use OCA\OpenCatalogi\Portal\PortalRegistrar;
use OCA\OpenCatalogi\Tool\CMSTool;
use OCA\OpenCatalogi\Tool\ToolRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\OpenCatalogi\Portal\PortalRegistrar
 * @covers \OCA\OpenCatalogi\Tool\ToolRegistrar
 */
class PortalRegistrarTest extends TestCase {

	/**
	 * A registration context that records every alias it is given.
	 *
	 * @param array<int, array{0: string, 1: string}> $aliases The aliases, filled in order.
	 *
	 * @return IRegistrationContext
	 */
	private function context(array &$aliases): IRegistrationContext {
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			static function (string $alias, string $target) use (&$aliases): void {
				$aliases[] = [$alias, $target];
			}
		);

		return $context;
	}//end context()

	/**
	 * The portal interfaces other components ask for resolve to this app's portal classes.
	 *
	 * @return void
	 */
	public function testThePortalInterfacesResolveToThePortalClasses(): void {
		$aliases = [];
		(new PortalRegistrar())->register($this->context($aliases));

		$this->assertSame(
			[
				[PortalContributionProviderInterface::class, PortalContributionProvider::class],
				[PortalAssertionVerifierInterface::class, PortalAssertionVerifier::class],
			],
			$aliases
		);
	}//end testThePortalInterfacesResolveToThePortalClasses()

	/**
	 * The CMS tool interface resolves to the CMS tool.
	 *
	 * @return void
	 */
	public function testTheCmsToolInterfaceResolvesToTheCmsTool(): void {
		$aliases = [];
		(new ToolRegistrar())->register($this->context($aliases));

		$this->assertSame([[CMSToolInterface::class, CMSTool::class]], $aliases);
	}//end testTheCmsToolInterfaceResolvesToTheCmsTool()

	/**
	 * Every alias target implements the interface it is bound to.
	 *
	 * @return void
	 */
	public function testEveryTargetImplementsItsInterface(): void {
		$aliases = [];
		(new PortalRegistrar())->register($this->context($aliases));
		(new ToolRegistrar())->register($this->context($aliases));

		foreach ($aliases as [$interface, $class]) {
			$this->assertContains($interface, class_implements($class), $class . ' does not implement ' . $interface);
		}
	}//end testEveryTargetImplementsItsInterface()
}//end class
