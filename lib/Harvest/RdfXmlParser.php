<?php

/**
 * EasyRdf's RDF/XML parser with its XML handlers bound as callables.
 *
 * EasyRdf 1.1.1 registers its expat handlers by method name before it calls
 * xml_set_object(). PHP 8.4 refuses a method name without an object already
 * set, so every RDF/XML document failed to parse there ("an object must be
 * set via xml_set_object()"). This parser registers the same handlers as
 * [$this, method] callables, which every supported PHP version accepts.
 * Drop it once easyrdf ships the fix upstream.
 *
 * @category Harvest
 * @package  OCA\OpenCatalogi\Harvest
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Harvest;

use EasyRdf\Parser\RdfXml;

/**
 * RDF/XML parser that works on PHP 8.3 and 8.4.
 *
 * @spec openspec/specs/harvest-feed-intake/spec.md#requirement-the-other-protocols-read-whole-sources-incrementally-req-hpp-003
 */
class RdfXmlParser extends RdfXml {

	/**
	 * The expat parser, created on first use.
	 *
	 * @var \XMLParser|null
	 */
	protected $xmlParser;

	/**
	 * Create the expat parser with callable handlers.
	 *
	 * @return void
	 */
	protected function initXMLParser() {
		if (isset($this->xmlParser) === false) {
			$parser = xml_parser_create_ns('UTF-8', '');
			xml_parser_set_option($parser, XML_OPTION_SKIP_WHITE, 0);
			xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
			xml_set_element_handler($parser, [$this, 'startElementHandler'], [$this, 'endElementHandler']);
			xml_set_character_data_handler($parser, [$this, 'cdataHandler']);
			xml_set_start_namespace_decl_handler($parser, [$this, 'newNamespaceHandler']);
			$this->xmlParser = $parser;
		}

	}//end initXMLParser()
}//end class
