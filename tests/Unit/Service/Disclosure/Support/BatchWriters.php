<?php

/**
 * Builds a BatchPublicationWriter from the collaborators a test has at hand.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-4.3
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Tests\Unit\Service\Disclosure\Support;

use OCA\OpenCatalogi\Service\Portal\PublicationLinker;
use OCA\OpenCatalogi\Service\Publication\DocumentReferenceResolver;
use OCA\OpenCatalogi\Service\Publication\EmbeddedTitleWriter;
use OCA\OpenCatalogi\Service\Publication\PublicationFileAttacher;
use OCA\OpenCatalogi\Service\Publication\SystemPublicationStore;
use OCA\OpenCatalogi\Service\Disclosure\BatchPublicationWriter;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use Psr\Container\ContainerInterface;

/**
 * The writer as the container would build it, from the root folder, the container,
 * the linker, the translator, the app manager and the title writer.
 */
final class BatchWriters {

	/**
	 * The writer's constructor arguments, in order.
	 *
	 * @param IRootFolder              $rootFolder Resolves document references.
	 * @param ContainerInterface       $container  Resolves OpenRegister.
	 * @param PublicationLinker        $linker     The public link.
	 * @param IL10N                    $l10n       The refusal messages.
	 * @param IAppManager|null         $appManager Whether OpenRegister is installed.
	 * @param EmbeddedTitleWriter|null $titles     Writes the official title into each copy.
	 *
	 * @return array{0: DocumentReferenceResolver, 1: SystemPublicationStore, 2: PublicationFileAttacher, 3: PublicationLinker}
	 */
	public static function parts(
		IRootFolder $rootFolder,
		ContainerInterface $container,
		PublicationLinker $linker,
		IL10N $l10n,
		?IAppManager $appManager = null,
		?EmbeddedTitleWriter $titles = null
	): array {
		return [
			new DocumentReferenceResolver(rootFolder: $rootFolder, l10n: $l10n),
			new SystemPublicationStore(container: $container, appManager: $appManager),
			new PublicationFileAttacher(container: $container, l10n: $l10n, appManager: $appManager, titles: $titles),
			$linker,
		];
	}//end parts()

	/**
	 * The writer.
	 *
	 * @param IRootFolder              $rootFolder Resolves document references.
	 * @param ContainerInterface       $container  Resolves OpenRegister.
	 * @param PublicationLinker        $linker     The public link.
	 * @param IL10N                    $l10n       The refusal messages.
	 * @param IAppManager|null         $appManager Whether OpenRegister is installed.
	 * @param EmbeddedTitleWriter|null $titles     Writes the official title into each copy.
	 *
	 * @return BatchPublicationWriter
	 */
	public static function make(
		IRootFolder $rootFolder,
		ContainerInterface $container,
		PublicationLinker $linker,
		IL10N $l10n,
		?IAppManager $appManager = null,
		?EmbeddedTitleWriter $titles = null
	): BatchPublicationWriter {
		$parts = self::parts(
			rootFolder: $rootFolder,
			container: $container,
			linker: $linker,
			l10n: $l10n,
			appManager: $appManager,
			titles: $titles
		);

		return new BatchPublicationWriter(...$parts);
	}//end make()
}//end class
