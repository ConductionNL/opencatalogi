<?php
/**
 * Seeded catalogue publication.
 *
 * Decides when a seeded catalogue is published after its scope resolves, and
 * remembers which ones were, so an admin who unpublishes one is not overruled.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenCatalogi.nl
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCP\IAppConfig;

/**
 * Publication rules for the seeded catalogues.
 *
 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-004-installing-stackiq-after-opencatalogi-completes-the-scope
 */
class CatalogSeedPublication {

	/**
	 * Seeded catalogues that ship unpublished and are published once their scope resolves.
	 *
	 * @var list<string>
	 */
	private const PUBLISH_WHEN_RESOLVED = ['applicatielandschap'];

	/**
	 * App config key listing the seeded catalogues already published automatically.
	 */
	private const SEEDS_PUBLISHED_KEY = 'catalog_seeds_published';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $config App configuration.
	 * @param string $appName The app id the settings are stored under.
	 */
	public function __construct(
		private readonly IAppConfig $config,
		private readonly string $appName,
	) {
	}//end __construct()

	/**
	 * The `published` date of a seeded catalogue due its one automatic publication, or nothing.
	 *
	 * @param array{data: array<string, mixed>, registers: mixed, schemas: mixed, changed: bool} $scope The resolved catalogue.
	 *
	 * @return array<string, string> The `published` field, or an empty array.
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	public function publicationStamp(array $scope): array {
		if ($this->shouldPublishResolvedSeed(scope: $scope) === false) {
			return [];
		}

		return ['published' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM)];
	}//end publicationStamp()

	/**
	 * The slug of a catalogue the patch publishes, or null.
	 *
	 * @param array<string, mixed> $catalog The catalogue as stored.
	 * @param array<string, mixed> $changes The fields the patch sets.
	 *
	 * @return string|null The slug when the patch sets `published`.
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	public function publishedSlugOf(array $catalog, array $changes): ?string {
		if (isset($changes['published']) === false) {
			return null;
		}

		return (string)$catalog['slug'];
	}//end publishedSlugOf()

	/**
	 * Whether a seeded catalogue is due its one automatic publication.
	 *
	 * True only for a slug in PUBLISH_WHEN_RESOLVED that has no `published`
	 * date, whose scope holds ids only, and that was never published this way
	 * before. The last condition keeps an administrator's later unpublish.
	 *
	 * @param array{data: array<string, mixed>, registers: mixed, schemas: mixed, changed: bool} $scope The resolved catalogue.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	public function shouldPublishResolvedSeed(array $scope): bool {
		$slug = ($scope['data']['slug'] ?? null);
		if (in_array($slug, self::PUBLISH_WHEN_RESOLVED, true) === false
			|| empty($scope['data']['published']) === false
			|| $this->isIdList(entries: $scope['registers']) === false
			|| $this->isIdList(entries: $scope['schemas']) === false
		) {
			return false;
		}

		return in_array($slug, $this->publishedSeeds(), true) === false;
	}//end shouldPublishResolvedSeed()

	/**
	 * Whether a scope list is a non-empty list of ids only.
	 *
	 * @param mixed $entries The registers or schemas of a scope.
	 *
	 * @return bool False for a missing or empty list, or one that still holds a slug.
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	public function isIdList(mixed $entries): bool {
		return is_array($entries) === true && $entries !== []
			&& (new CatalogScopeSlugResolver())->hasSlug(entries: $entries) === false;
	}//end isIdList()

	/**
	 * The seeded catalogues already published automatically once.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	public function publishedSeeds(): array {
		$done = json_decode($this->config->getValueString($this->appName, self::SEEDS_PUBLISHED_KEY, '[]'), true);
		if (is_array($done) === false) {
			return [];
		}

		return array_values(array_filter($done, 'is_string'));
	}//end publishedSeeds()

	/**
	 * Remember that a seeded catalogue had its one automatic publication.
	 *
	 * @param string $slug The catalogue slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/publish-from-stackiq/spec.md#requirement-req-pfs-001-opencatalogi-seeds-an-unpublished-applicatielandschap-catalogue-over-stackiq
	 */
	public function markSeedPublished(string $slug): void {
		$done = $this->publishedSeeds();
		$done[] = $slug;
		$this->config->setValueString(
			$this->appName,
			self::SEEDS_PUBLISHED_KEY,
			(string)json_encode(array_values(array_unique($done)))
		);
	}//end markSeedPublished()
}//end class
