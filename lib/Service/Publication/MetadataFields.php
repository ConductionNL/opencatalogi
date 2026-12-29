<?php

/**
 * Sets the Dublin Core and ODF user-defined fields of an office document's metadata part.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Publication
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
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

use DOMElement;

/**
 * Finds or adds the elements OfficeTitleUpdate writes into a package's metadata part.
 */
final class MetadataFields {
	/**
	 * The Dublin Core namespace.
	 */
	private const DC = 'http://purl.org/dc/elements/1.1/';

	/**
	 * The ODF meta namespace.
	 */
	private const ODF_META = 'urn:oasis:names:tc:opendocument:xmlns:meta:1.0';

	/**
	 * Set a user-defined field of an ODF meta element, adding it when absent.
	 *
	 * @param DOMElement $meta  The office:meta element.
	 * @param string     $name  The field name: `identifier`, `publisher` or `rsin`.
	 * @param string     $value Its value.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
	 */
	public function setOdfField(DOMElement $meta, string $name, string $value): void {
		foreach ($meta->getElementsByTagNameNS(self::ODF_META, 'user-defined') as $field) {
			if ($field instanceof DOMElement && $field->getAttributeNS(self::ODF_META, 'name') === $name) {
				$field->textContent = $value;
				return;
			}
		}

		$field = $meta->ownerDocument->createElementNS(self::ODF_META, 'meta:user-defined');
		$field->setAttributeNS(self::ODF_META, 'meta:name', $name);
		$field->textContent = $value;
		$meta->appendChild($field);
	}//end setOdfField()

	/**
	 * The first child element with a name, made when there is none.
	 *
	 * @param DOMElement $parent The element to look in.
	 * @param string     $name   Its qualified name, in the Dublin Core namespace.
	 *
	 * @return DOMElement
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
	 */
	public function dcElement(DOMElement $parent, string $name): DOMElement {
		$local = substr($name, (strpos($name, ':') + 1));
		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement && $child->namespaceURI === self::DC && $child->localName === $local) {
				return $child;
			}
		}

		$child = $parent->ownerDocument->createElementNS(self::DC, $name);
		$parent->appendChild($child);
		return $child;
	}//end dcElement()
}//end class
