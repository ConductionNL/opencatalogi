<?php

/**
 * DcatInstanceDocument
 *
 * Builds the instance-level DCAT document that lists every DCAT-enabled catalog.
 * Split out of DcatService so that class stays under the phpmd length limit.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2025 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service;

/**
 * Builds the instance-level DCAT document.
 *
 * @spec openspec/specs/dcat-ap-harvest/spec.md
 */
class DcatInstanceDocument {
	/**
	 * Constructor for DcatInstanceDocument.
	 *
	 * @param DcatMappingService $mappingService Pure publication to DCAT mapping.
	 * @param InstanceSettings $instance The base URL and the app configuration (publisher and licence defaults).
	 */
	public function __construct(
		private readonly DcatMappingService $mappingService,
		private readonly InstanceSettings $instance,
	) {
	}//end __construct()

	/**
	 * Build the instance-level DCAT document listing every DCAT-enabled catalog.
	 *
	 * @param array{catalogs: array<int, array>, organisation: array|null, endpointUrl: \Closure} $source The DCAT-enabled
	 *        catalogs, the organisation of the first catalog (null when it resolves none) and a closure mapping a catalog
	 *        slug to its absolute DCAT endpoint URL.
	 *
	 * @return array<string, mixed> The JSON-LD document plus `_meta`.
	 *
	 * @spec openspec/specs/dcat-ap-harvest/spec.md#requirement-instance-level-dcat-catalog-document-dcat-002
	 */
	public function build(array $source): array {
		$graph = $this->instanceCatalogNodes(catalogs: $source['catalogs'], endpointUrl: $source['endpointUrl']);

		$rootNode = $this->withInstanceTerms(
			rootNode: $this->instanceRootNode(graph: $graph),
			publisher: $this->instancePublisher(organisation: $source['organisation'])
		);

		return [
			'@context' => $this->mappingService->context(),
			'@graph' => array_merge([$rootNode], $graph),
			'_meta' => self::instanceMeta(count: count($graph)),
		];
	}//end build()

	/**
	 * The `_meta` block of the instance document.
	 *
	 * @param integer $count The number of catalog nodes.
	 *
	 * @return array<string, mixed> The meta block.
	 *
	 * @spec exclude Internal meta step of buildInstanceDocument().
	 */
	private static function instanceMeta(int $count): array {
		return [
			'lastModified' => gmdate('D, d M Y H:i:s') . ' GMT',
			'etag' => '"' . md5('instance:' . $count) . '"',
			'count' => $count,
			'hasNext' => false,
		];
	}//end instanceMeta()

	/**
	 * One catalog node per DCAT-enabled catalog that has a slug.
	 *
	 * @param array<int, array> $catalogs The DCAT-enabled catalogs.
	 * @param \Closure $endpointUrl Maps a catalog slug to its absolute DCAT endpoint URL.
	 *
	 * @return array<int, array<string, mixed>> The catalog nodes.
	 *
	 * @spec exclude Internal graph step of buildInstanceDocument().
	 */
	private function instanceCatalogNodes(array $catalogs, \Closure $endpointUrl): array {
		$graph = [];
		foreach ($catalogs as $catalog) {
			$slug = (string)($catalog['slug'] ?? '');
			if ($slug === '') {
				continue;
			}

			$endpoint = $endpointUrl($slug);
			$graph[] = ['@id' => $endpoint, '@type' => 'dcat:Catalog', 'dct:title' => ($catalog['title'] ?? $slug), 'foaf:homepage' => ['@id' => $endpoint]];
		}

		return $graph;
	}//end instanceCatalogNodes()

	/**
	 * The instance-level publisher, completed via the DCAT-005 fallback chain.
	 *
	 * The configured instance publisher comes first; the first DCAT-enabled
	 * catalog's owning Organisation fills what it leaves open.
	 *
	 * @param array|null $organisation The organisation of the first catalog, if it resolves one.
	 *
	 * @return array|null The publisher node, or null.
	 *
	 * @spec exclude Internal publisher step of buildInstanceDocument().
	 */
	private function instancePublisher(?array $organisation): ?array {
		$defaults = [
			'publisherName' => $this->instance->stringValue('dcat_publisher_name', ''),
			'publisherUri' => $this->instance->stringValue('dcat_publisher_uri', ''),
		];
		return $this->mappingService->buildPublisher($organisation, $defaults);
	}//end instancePublisher()

	/**
	 * The instance catalog node that lists every catalog node.
	 *
	 * @param array<int, array<string, mixed>> $graph The catalog nodes.
	 *
	 * @return array<string, mixed> The root node.
	 *
	 * @spec exclude Internal root step of buildInstanceDocument().
	 */
	private function instanceRootNode(array $graph): array {
		$base = $this->instance->baseUrl();

		return [
			'@id' => "$base/apps/opencatalogi/api/dcat",
			'@type' => 'dcat:Catalog',
			'dct:title' => $this->instance->stringValue('dcat_instance_title', 'OpenCatalogi'),
			'dct:modified' => gmdate('Y-m-d\TH:i:sP'),
			'foaf:homepage' => ['@id' => $this->instance->stringValue('dcat_instance_homepage', $base)],
			'dcat:catalog' => array_map(static fn ($node) => ['@id' => $node['@id']], $graph),
		];
	}//end instanceRootNode()

	/**
	 * Add the DONL harvest-source terms to the instance root node (DCAT-NPF-001).
	 *
	 * The source catalog node carries publisher, license and contactPoint when
	 * they resolve to a value.
	 *
	 * @param array<string, mixed> $rootNode The root node.
	 * @param array|null $publisher The instance publisher, or null.
	 *
	 * @return array<string, mixed> The root node with its terms.
	 *
	 * @spec openspec/changes/archive/2026-11-29-dcat-catalogue-completion/specs/dcat-ap-harvest/spec.md#requirement-the-licence-comes-from-a-controlled-list-bind-or-omit-req-dcc-001
	 */
	private function withInstanceTerms(array $rootNode, ?array $publisher): array {
		$license = $this->mappingService->licenceNode(
			value: $this->instance->stringValue('dcat_default_license', 'http://creativecommons.org/publicdomain/zero/1.0/')
		);
		$contactPoint = $this->instance->stringValue('dcat_contact_point', '');

		$terms = [
			'dct:publisher' => $publisher,
			'dct:license' => $license,
			'dcat:contactPoint' => $this->contactPointNode(contactPoint: $contactPoint),
		];

		return array_merge($rootNode, array_filter($terms, static fn ($term) => $term !== null));
	}//end withInstanceTerms()

	/**
	 * The vCard node for the configured contact point.
	 *
	 * @param string $contactPoint The configured contact point name
	 *
	 * @return array|null The node, or null when none is configured
	 */
	private function contactPointNode(string $contactPoint): ?array {
		if ($contactPoint === '') {
			return null;
		}

		return ['@type' => 'vcard:Organization', 'vcard:fn' => $contactPoint];
	}//end contactPointNode()
}//end class
