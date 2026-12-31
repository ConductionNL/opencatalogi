<?php

/**
 * Tests for the values SettingValueNormaliser stores.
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

namespace Unit\Service;

use OCA\OpenCatalogi\Contract\SettingsServiceInterface;
use OCA\OpenCatalogi\Service\Publication\NationalIndexService;
use OCA\OpenCatalogi\Service\SettingValueNormaliser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A submitted setting becomes the value that is stored; unlisted settings pass through.
 */
#[CoversClass(SettingValueNormaliser::class)]
class SettingValueNormaliserTest extends TestCase {

	/**
	 * The normaliser under test.
	 *
	 * @var SettingValueNormaliser
	 */
	private SettingValueNormaliser $normaliser;

	/**
	 * Build a fresh normaliser.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->normaliser = new SettingValueNormaliser();

	}//end setUp()

	/**
	 * An unlisted key is stored as sent.
	 *
	 * @return void
	 */
	public function testUnlistedSettingPassesThrough(): void {
		$this->assertSame('x', $this->normaliser->storable(key: 'dcat_instance_title', value: 'x'));
		$this->assertSame(['a'], $this->normaliser->storable(key: 'other', value: ['a']));

	}//end testUnlistedSettingPassesThrough()

	/**
	 * Only the configurable channels that name a slug are kept, trimmed.
	 *
	 * @return void
	 */
	public function testChannelSourcesKeepsNamedConfigurableChannels(): void {
		$channel = NationalIndexService::CONFIGURABLE_CHANNELS[0];
		$stored  = $this->normaliser->storable(
			key: 'channel_sources',
			value: [$channel => '  my-source ', 'unknown' => 'x']
		);
		$this->assertSame(json_encode([$channel => 'my-source']), $stored);

		$fromJson = $this->normaliser->storable(
			key: 'channel_sources',
			value: json_encode([$channel => 'abc'])
		);
		$this->assertSame(json_encode([$channel => 'abc']), $fromJson);

	}//end testChannelSourcesKeepsNamedConfigurableChannels()

	/**
	 * Empty, non-string or unreadable channel sources store an empty object.
	 *
	 * @return void
	 */
	public function testChannelSourcesWithoutSlugsIsAnEmptyObject(): void {
		$channel = NationalIndexService::CONFIGURABLE_CHANNELS[0];
		$this->assertSame('{}', $this->normaliser->storable(key: 'channel_sources', value: [$channel => '  ']));
		$this->assertSame('{}', $this->normaliser->storable(key: 'channel_sources', value: [$channel => 5]));
		$this->assertSame('{}', $this->normaliser->storable(key: 'channel_sources', value: 'not json'));

	}//end testChannelSourcesWithoutSlugsIsAnEmptyObject()

	/**
	 * Cache seconds provider.
	 *
	 * @return array<string, array{0: mixed, 1: int}>
	 */
	public static function cacheSeconds(): array {
		return [
			'plain number'       => [120, 120],
			'numeric text'       => ['60', 60],
			'negative switches off' => [-5, 0],
			'unreadable switches off' => ['abc', 0],
			'above the ceiling'  => [SettingsServiceInterface::PUBLIC_API_CACHE_MAX_SECONDS + 1, SettingsServiceInterface::PUBLIC_API_CACHE_MAX_SECONDS],
		];

	}//end cacheSeconds()

	/**
	 * The public API cache time is clamped between 0 and the ceiling.
	 *
	 * @param mixed $input    The submitted value.
	 * @param int   $expected The stored seconds.
	 *
	 * @return void
	 */
	#[DataProvider('cacheSeconds')]
	public function testPublicApiCacheSecondsIsClamped(mixed $input, int $expected): void {
		$this->assertSame($expected, $this->normaliser->storable(key: 'public_api_cache_seconds', value: $input));

	}//end testPublicApiCacheSecondsIsClamped()

	/**
	 * Languages: Dutch first, tags trimmed with the primary subtag lower-cased, junk and repeats dropped.
	 *
	 * @return void
	 */
	public function testPublicationLanguagesStartWithDutchAndDropJunk(): void {
		$stored = $this->normaliser->storable(
			key: 'publication_languages',
			value: [' EN ', 'en', 'nl', 'de-AT', 'x', 7, 'fr_FR']
		);
		$this->assertSame('["nl","en","de-AT"]', $stored);

		$this->assertSame('["nl","fr"]', $this->normaliser->storable(key: 'publication_languages', value: '["FR"]'));
		$this->assertSame('["nl"]', $this->normaliser->storable(key: 'publication_languages', value: 'nonsense'));

	}//end testPublicationLanguagesStartWithDutchAndDropJunk()

	/**
	 * Lift groups: trimmed, each once, from a list, JSON text or comma text.
	 *
	 * @return void
	 */
	public function testLiftGroupsAcceptListJsonAndCommaText(): void {
		$this->assertSame('["a","b"]', $this->normaliser->storable(key: 'publication_embargo_lift_groups', value: [' a ', 'b', 'a', 3]));
		$this->assertSame('["a","b"]', $this->normaliser->storable(key: 'publication_embargo_lift_groups', value: '["a","b"]'));
		$this->assertSame('["a","b"]', $this->normaliser->storable(key: 'publication_embargo_lift_groups', value: 'a, b'));

	}//end testLiftGroupsAcceptListJsonAndCommaText()

	/**
	 * An empty or unusable list keeps the default admin group.
	 *
	 * @return void
	 */
	public function testEmptyLiftGroupsKeepTheAdminDefault(): void {
		$this->assertSame('["admin"]', $this->normaliser->storable(key: 'publication_embargo_lift_groups', value: ''));
		$this->assertSame('["admin"]', $this->normaliser->storable(key: 'publication_embargo_lift_groups', value: []));
		$this->assertSame('["admin"]', $this->normaliser->storable(key: 'publication_embargo_lift_groups', value: 5));

	}//end testEmptyLiftGroupsKeepTheAdminDefault()

	/**
	 * Only 'blocked' blocks search indexing.
	 *
	 * @return void
	 */
	public function testOnlyBlockedBlocksSearchIndexing(): void {
		$this->assertSame('blocked', $this->normaliser->storable(key: 'search_indexing', value: 'blocked'));
		$this->assertSame('allowed', $this->normaliser->storable(key: 'search_indexing', value: 'Blocked'));
		$this->assertSame('allowed', $this->normaliser->storable(key: 'search_indexing', value: true));

	}//end testOnlyBlockedBlocksSearchIndexing()
}//end class
