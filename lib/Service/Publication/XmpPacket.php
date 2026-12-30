<?php

/**
 * The XMP packet a published PDF carries: its title, identifier, publisher and RSIN.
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

/**
 * Writes the XMP packet PdfTitleUpdate appends as the document's metadata stream.
 */
final class XmpPacket {
	/**
	 * The XMP namespace of the publisher's RSIN, which Dublin Core has no element for.
	 */
	public const NAMESPACE_URI = 'https://opencatalogi.nl/ns/publication/1.0/';

	/**
	 * The XMP packet with the title and the identifier, and the publisher's
	 * name as `dc:publisher` and RSIN as `oc:rsin` when they are known.
	 *
	 * @param EmbeddedTitle $facts The official title and the publication identifier.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-2.2c
	 */
	public function packet(EmbeddedTitle $facts): string {
		return '<?xpacket begin="' . "\u{FEFF}" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>' . "\n"
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:oc="' . self::NAMESPACE_URI . '">'
			. '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">' . $this->escape(text: $facts->title) . '</rdf:li></rdf:Alt></dc:title>'
			. '<dc:identifier>' . $this->escape(text: $facts->identifier) . '</dc:identifier>'
			. $this->publisherAndRsin(facts: $facts)
			. '</rdf:Description></rdf:RDF></x:xmpmeta>' . "\n"
			. '<?xpacket end="w"?>';
	}//end packet()

	/**
	 * The `dc:publisher` and `oc:rsin` elements, each only when the publication knows it.
	 *
	 * @param EmbeddedTitle $facts The official title and the publication identifier.
	 *
	 * @return string
	 */
	private function publisherAndRsin(EmbeddedTitle $facts): string {
		$publisher = '';
		if ($facts->publisher !== null && $facts->publisher !== '') {
			$publisher = '<dc:publisher><rdf:Bag><rdf:li>' . $this->escape(text: $facts->publisher) . '</rdf:li></rdf:Bag></dc:publisher>';
		}

		$rsin = '';
		if ($facts->rsin !== null && $facts->rsin !== '') {
			$rsin = '<oc:rsin>' . $this->escape(text: $facts->rsin) . '</oc:rsin>';
		}

		return $publisher . $rsin;
	}//end publisherAndRsin()

	/**
	 * Escape text for an XML element of the XMP packet.
	 *
	 * @param string $text The text.
	 *
	 * @return string
	 */
	private function escape(string $text): string {
		return htmlspecialchars($text, (ENT_XML1 | ENT_QUOTES), 'UTF-8');
	}//end escape()
}//end class
