<?php

/**
 * Appends the official title to a PDF as one incremental update.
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
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Publication;

/**
 * Writes a new Info dictionary with `/Title`, an XMP stream with `dc:title`
 * and `dc:identifier` (and `dc:publisher` and `oc:rsin` when the publisher is
 * known), a new revision of the catalog pointing at that stream,
 * and a cross-reference section with `/Prev` after the last byte of the file.
 * No earlier byte changes, so the input is an exact prefix of the output.
 *
 * The update is written in the form of the file's last cross-reference: a
 * table after a table, a cross-reference stream after a stream.
 *
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
 */
class PdfTitleUpdate {

	/**
	 * The reason a PDF that carries a digital signature is left alone.
	 */
	public const SIGNED = 'signed';

	/**
	 * The reason an encrypted PDF is left alone.
	 */
	public const ENCRYPTED = 'encrypted';

	/**
	 * The reason a PDF whose structure this writer cannot follow is left alone.
	 */
	public const UNPARSEABLE = 'unparseable';

	/**
	 * The XMP namespace of the publisher's RSIN, which Dublin Core has no element for.
	 */
	public const XMP_NAMESPACE = 'https://opencatalogi.nl/ns/publication/1.0/';

	/**
	 * Constructor.
	 *
	 * @param PdfSyntax $syntax Reads the dictionaries the update copies.
	 */
	public function __construct(
		private readonly PdfSyntax $syntax = new PdfSyntax(),
	) {
	}//end __construct()

	/**
	 * The bytes with the title appended.
	 *
	 * @param string $bytes      The PDF.
	 * @param EmbeddedTitle $facts The official title and the publication identifier.
	 *
	 * @return string The PDF with the update appended.
	 *
	 * @throws TitleNotWritten With the reason when the PDF is encrypted, signed or cannot be followed.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 */
	public function append(string $bytes, EmbeddedTitle $facts): string {
		$trailer = $this->lastTrailer(bytes: $bytes);
		$writable = $this->writableRoot(bytes: $bytes, trailer: $trailer['dict']);
		$catalog = $this->objectDictionary(bytes: $bytes, reference: $writable[0]);
		if ($catalog === null) {
			throw new TitleNotWritten(self::UNPARSEABLE);
		}

		$update = ['facts' => $facts, 'writable' => $writable, 'catalog' => $catalog, 'trailer' => $trailer['dict']];
		[$out, $offsets] = $this->appendedObjects(bytes: $bytes, update: $update);

		$newTrailer = self::updatedTrailer(writable: $writable, trailer: $trailer);

		if ($trailer['stream'] === true) {
			return $this->withXrefStream(out: $out, offsets: $offsets, number: ($writable[1] + 2), trailer: $newTrailer);
		}

		return $this->withXrefTable(out: $out, offsets: $offsets, size: ($writable[1] + 2), trailer: $newTrailer);
	}//end append()

	/**
	 * The trailer of the update: the root, the new info object and a pointer back to the previous trailer.
	 *
	 * @param array{0: array{0: int, 1: int}, 1: int}                  $writable The catalogue's object reference and the number of the new info object.
	 * @param array{offset: int, stream: bool, dict: array<string, string>} $trailer  The previous trailer and its offset.
	 *
	 * @return array<string, string> The new trailer entries, keeping the document `/ID` when there is one.
	 */
	private static function updatedTrailer(array $writable, array $trailer): array {
		[$root, $size] = $writable;
		return [
			'/Root' => $root[0] . ' ' . $root[1] . ' R',
			'/Info' => $size . ' 0 R',
			'/Prev' => (string)$trailer['offset'],
		] + array_intersect_key($trailer['dict'], ['/ID' => true]);
	}//end updatedTrailer()

	/**
	 * The file with the catalog, info and metadata objects appended, and where each one starts.
	 *
	 * @param string               $bytes  The PDF.
	 * @param array<string, mixed> $update The official title and publication identifier (`facts`), the catalog's
	 *                                     object number and generation with the old `/Size` the info object takes
	 *                                     (`writable`), the catalog dictionary (`catalog`) and the last trailer
	 *                                     dictionary (`trailer`).
	 *
	 * @return array{0: string, 1: array<int, array{0: int, 1: int}>} The bytes and the offsets per object number.
	 */
	private function appendedObjects(string $bytes, array $update): array {
		[$root, $size] = $update['writable'];
		$xmpNumber = ($size + 1);
		$catalog = $update['catalog'];
		$catalog['/Metadata'] = $xmpNumber . ' 0 R';

		$out = self::endingInNewline(bytes: $bytes);
		$offsets = [];
		$offsets[$root[0]] = [strlen($out), $root[1]];
		$out .= $root[0] . ' ' . $root[1] . " obj\n" . self::dictionary(entries: $catalog) . "\nendobj\n";
		$offsets[$size] = [strlen($out), 0];
		$out .= $size . " 0 obj\n" . self::dictionary(entries: $this->titledInfo(bytes: $bytes, update: $update)) . "\nendobj\n";
		$offsets[$xmpNumber] = [strlen($out), 0];
		$out .= self::xmpObject(facts: $update['facts'], number: $xmpNumber);

		return [$out, $offsets];
	}//end appendedObjects()

	/**
	 * The info dictionary of the last trailer with the official title set.
	 *
	 * @param string               $bytes  The PDF.
	 * @param array<string, mixed> $update The official title (`facts`) and the last trailer dictionary (`trailer`).
	 *
	 * @return array<string, string> The info dictionary.
	 *
	 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/specs/woo-compliance/spec.md#requirement-the-published-file-carries-its-official-title-req-pff-002
	 */
	private function titledInfo(string $bytes, array $update): array {
		$info = $this->infoDictionary(bytes: $bytes, trailer: $update['trailer']);
		$info['/Title'] = self::textString(text: $update['facts']->title);
		return $info;
	}//end titledInfo()

	/**
	 * The metadata stream object that carries the XMP packet.
	 *
	 * @param EmbeddedTitle $facts  The official title and the publication identifier.
	 * @param int           $number The object number it is written under.
	 *
	 * @return string
	 */
	private static function xmpObject(EmbeddedTitle $facts, int $number): string {
		$xmp = self::xmp(facts: $facts);
		return $number . " 0 obj\n<< /Type /Metadata /Subtype /XML /Length " . strlen($xmp) . " >>\nstream\n" . $xmp . "\nendstream\nendobj\n";
	}//end xmpObject()

	/**
	 * The file with a line end after its last byte, so an appended object starts on its own line.
	 *
	 * @param string $bytes The file.
	 *
	 * @return string
	 */
	private static function endingInNewline(string $bytes): string {
		if (preg_match('/[\r\n]\z/', $bytes) === 1) {
			return $bytes;
		}

		return $bytes . "\n";
	}//end endingInNewline()

	/**
	 * The catalog reference and `/Size` of a PDF this writer may change.
	 *
	 * @param string                $bytes   The PDF.
	 * @param array<string, string> $trailer The last trailer dictionary.
	 *
	 * @return array{0: array{0: int, 1: int}, 1: int}
	 *
	 * @throws TitleNotWritten When it is encrypted, signed, or has no catalog or size.
	 */
	private function writableRoot(string $bytes, array $trailer): array {
		if (isset($trailer['/Encrypt']) === true) {
			throw new TitleNotWritten(self::ENCRYPTED);
		}

		if (preg_match('/\/ByteRange\s*\[|\/Type\s*\/Sig\b|\/SigFlags\s+[1-9]/', $bytes) === 1) {
			throw new TitleNotWritten(self::SIGNED);
		}

		$root = $this->reference(value: ($trailer['/Root'] ?? ''));
		$size = (int)($trailer['/Size'] ?? 0);
		if ($root === null || $size < 1) {
			throw new TitleNotWritten(self::UNPARSEABLE);
		}

		return [$root, $size];
	}//end writableRoot()

	/**
	 * The entries of the current Info dictionary, empty without one.
	 *
	 * @param string                $bytes   The PDF.
	 * @param array<string, string> $trailer The last trailer dictionary.
	 *
	 * @return array<string, string>
	 */
	private function infoDictionary(string $bytes, array $trailer): array {
		$info = $this->reference(value: ($trailer['/Info'] ?? ''));
		if ($info === null) {
			return [];
		}

		return ($this->objectDictionary(bytes: $bytes, reference: $info) ?? []);
	}//end infoDictionary()

	/**
	 * Close the update with a cross-reference table and a trailer.
	 *
	 * @param string                           $out     The bytes so far.
	 * @param array<int, array{0: int, 1: int}> $offsets Offset and generation per object number.
	 * @param int                              $size    The new `/Size`.
	 * @param array<string, string>            $trailer The trailer entries besides `/Size`.
	 *
	 * @return string
	 */
	private function withXrefTable(string $out, array $offsets, int $size, array $trailer): string {
		ksort($offsets);
		$start = strlen($out);
		$table = "xref\n";
		foreach ($this->runs(numbers: array_keys($offsets)) as [$first, $count]) {
			$table .= $first . ' ' . $count . "\n";
			for ($number = $first; $number < ($first + $count); $number++) {
				$table .= sprintf("%010d %05d n\r\n", $offsets[$number][0], $offsets[$number][1]);
			}
		}

		return $out . $table . "trailer\n" . self::dictionary(entries: ['/Size' => (string)$size] + $trailer) . "\nstartxref\n" . $start . "\n%%EOF\n";
	}//end withXrefTable()

	/**
	 * Close the update with an uncompressed cross-reference stream.
	 *
	 * @param string                           $out     The bytes so far.
	 * @param array<int, array{0: int, 1: int}> $offsets Offset and generation per object number.
	 * @param int                              $number  The object number of the stream itself.
	 * @param array<string, string>            $trailer The trailer entries besides `/Size`.
	 *
	 * @return string
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function withXrefStream(string $out, array $offsets, int $number, array $trailer): string {
		$start = strlen($out);
		$offsets[$number] = [$start, 0];
		ksort($offsets);
		[$index, $data] = $this->xrefEntries(offsets: $offsets);

		$dict = [
			'/Type' => '/XRef',
			'/Size' => (string)($number + 1),
			'/W' => '[1 4 2]',
			'/Index' => '[' . implode(' ', $index) . ']',
			'/Length' => (string)strlen($data),
		] + $trailer;

		$object = $number . " 0 obj\n" . self::dictionary(entries: $dict) . "\nstream\n" . $data . "\nendstream\nendobj\n";
		return $out . $object . "startxref\n" . $start . "\n%%EOF\n";
	}//end withXrefStream()

	/**
	 * The `/Index` runs and the packed entries of a cross-reference stream.
	 *
	 * @param array<int, array{0: int, 1: int}> $offsets Byte offset and generation of every object, sorted by number.
	 *
	 * @return array{0: list<string>, 1: string} The `first count` runs and the binary entry data.
	 *
	 * @spec openspec/changes/archive/2026-12-06-maintainability-back-to-4.82/tasks.md#task-1.2
	 */
	private function xrefEntries(array $offsets): array {
		$index = [];
		$data = '';
		foreach ($this->runs(numbers: array_keys($offsets)) as [$first, $count]) {
			$index[] = $first . ' ' . $count;
			for ($entry = $first; $entry < ($first + $count); $entry++) {
				$data .= pack('CNn', 1, $offsets[$entry][0], $offsets[$entry][1]);
			}
		}

		return [$index, $data];
	}//end xrefEntries()

	/**
	 * Consecutive object numbers as `[first, count]` runs.
	 *
	 * @param array<int, int> $numbers Sorted object numbers.
	 *
	 * @return array<int, array{0: int, 1: int}>
	 */
	private function runs(array $numbers): array {
		$runs = [];
		foreach ($numbers as $number) {
			$last = (count($runs) - 1);
			if ($last >= 0 && ($runs[$last][0] + $runs[$last][1]) === $number) {
				$runs[$last][1]++;
				continue;
			}

			$runs[] = [$number, 1];
		}

		return $runs;
	}//end runs()

	/**
	 * The dictionary and offset of the file's last cross-reference.
	 *
	 * @param string $bytes The PDF.
	 *
	 * @return array{offset: int, stream: bool, dict: array<string, string>}
	 *
	 * @throws TitleNotWritten When there is no cross-reference to follow.
	 */
	private function lastTrailer(string $bytes): array {
		$offset = $this->lastXrefOffset(bytes: $bytes);
		$trailer = $this->classicTrailer(bytes: $bytes, offset: $offset) ?? $this->streamTrailer(bytes: $bytes, offset: $offset);

		return ['offset' => $offset, 'stream' => $trailer[0], 'dict' => $trailer[1]];
	}//end lastTrailer()

	/**
	 * The offset the file's last `startxref` points at.
	 *
	 * @param string $bytes The PDF.
	 *
	 * @return int The offset.
	 *
	 * @throws TitleNotWritten When the file is no PDF or has no `startxref`.
	 */
	private function lastXrefOffset(string $bytes): int {
		if (str_starts_with($bytes, '%PDF-') === false || preg_match_all('/startxref\s+(\d+)\s+%%EOF/', $bytes, $found) < 1) {
			throw new TitleNotWritten(self::UNPARSEABLE);
		}

		return (int)end($found[1]);
	}//end lastXrefOffset()

	/**
	 * The trailer dictionary of a classic `xref` table at the offset, or null.
	 *
	 * @param string $bytes  The PDF.
	 * @param int    $offset The cross-reference offset.
	 *
	 * @return array{0: bool, 1: array<string, string>}|null False (no stream) and the dictionary.
	 */
	private function classicTrailer(string $bytes, int $offset): ?array {
		if (substr($bytes, $offset, 4) !== 'xref') {
			return null;
		}

		$pos = strpos($bytes, 'trailer', $offset);
		if ($pos === false) {
			return null;
		}

		$open = strpos($bytes, '<<', $pos);
		if ($open === false) {
			return null;
		}

		return [false, $this->syntax->dictionaryAt(bytes: $bytes, offset: $open)[0]];
	}//end classicTrailer()

	/**
	 * The dictionary of a cross-reference stream object at the offset, or null.
	 *
	 * @param string $bytes  The PDF.
	 * @param int    $offset The cross-reference offset.
	 *
	 * @return array{0: bool, 1: array<string, string>} True (a stream) and the dictionary.
	 *
	 * @throws TitleNotWritten When no cross-reference stream sits at the offset.
	 */
	private function streamTrailer(string $bytes, int $offset): array {
		$dict = [];
		if (preg_match('/\G\d+\s+\d+\s+obj\s*/', $bytes, $head, 0, $offset) === 1) {
			$dict = $this->syntax->dictionaryAt(bytes: $bytes, offset: ($offset + strlen($head[0])))[0];
		}

		if (($dict['/Type'] ?? '') !== '/XRef') {
			throw new TitleNotWritten(self::UNPARSEABLE);
		}

		return [true, $dict];
	}//end streamTrailer()

	/**
	 * The dictionary of the newest revision of an object written in the file
	 * itself (not inside an object stream), or null.
	 *
	 * @param string                 $bytes     The PDF.
	 * @param array{0: int, 1: int} $reference Object number and generation.
	 *
	 * @return array<string, string>|null
	 *
	 * @throws TitleNotWritten When the object is not a dictionary this writer can read.
	 */
	private function objectDictionary(string $bytes, array $reference): ?array {
		$pattern = '/(?<![0-9])' . $reference[0] . '\s+' . $reference[1] . '\s+obj\s*/';
		if (preg_match_all($pattern, $bytes, $found, PREG_OFFSET_CAPTURE) < 1) {
			return null;
		}

		$last = end($found[0]);
		return $this->syntax->dictionaryAt(bytes: $bytes, offset: ($last[1] + strlen($last[0])))[0];
	}//end objectDictionary()

	/**
	 * An indirect reference `n g R` as `[n, g]`, or null.
	 *
	 * @param string $value The raw value.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private function reference(string $value): ?array {
		if (preg_match('/^(\d+)\s+(\d+)\s+R$/', trim($value), $match) !== 1) {
			return null;
		}

		return [(int)$match[1], (int)$match[2]];
	}//end reference()

	/**
	 * A dictionary written out.
	 *
	 * @param array<string, string> $entries Raw values by key.
	 *
	 * @return string
	 */
	private static function dictionary(array $entries): string {
		$parts = [];
		foreach ($entries as $key => $value) {
			$parts[] = $key . ' ' . $value;
		}

		return '<< ' . implode(' ', $parts) . ' >>';
	}//end dictionary()

	/**
	 * A PDF text string in UTF-16BE with its byte order mark, as hex.
	 *
	 * @param string $text UTF-8 text.
	 *
	 * @return string
	 */
	private static function textString(string $text): string {
		return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))) . '>';
	}//end textString()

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
	private static function xmp(EmbeddedTitle $facts): string {
		return '<?xpacket begin="' . "\u{FEFF}" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>' . "\n"
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:oc="' . self::XMP_NAMESPACE . '">'
			. '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">' . self::xmpEscape(text: $facts->title) . '</rdf:li></rdf:Alt></dc:title>'
			. '<dc:identifier>' . self::xmpEscape(text: $facts->identifier) . '</dc:identifier>'
			. self::xmpPublisherAndRsin(facts: $facts)
			. '</rdf:Description></rdf:RDF></x:xmpmeta>' . "\n"
			. '<?xpacket end="w"?>';
	}//end xmp()

	/**
	 * The `dc:publisher` and `oc:rsin` elements, each only when the publication knows it.
	 *
	 * @param EmbeddedTitle $facts The official title and the publication identifier.
	 *
	 * @return string
	 */
	private static function xmpPublisherAndRsin(EmbeddedTitle $facts): string {
		$publisher = '';
		if ($facts->publisher !== null && $facts->publisher !== '') {
			$publisher = '<dc:publisher><rdf:Bag><rdf:li>' . self::xmpEscape(text: $facts->publisher) . '</rdf:li></rdf:Bag></dc:publisher>';
		}

		$rsin = '';
		if ($facts->rsin !== null && $facts->rsin !== '') {
			$rsin = '<oc:rsin>' . self::xmpEscape(text: $facts->rsin) . '</oc:rsin>';
		}

		return $publisher . $rsin;
	}//end xmpPublisherAndRsin()

	/**
	 * Escape text for an XML element of the XMP packet.
	 *
	 * @param string $text The text.
	 *
	 * @return string
	 */
	private static function xmpEscape(string $text): string {
		return htmlspecialchars($text, (ENT_XML1 | ENT_QUOTES), 'UTF-8');
	}//end xmpEscape()
}//end class
