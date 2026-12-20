<?php

/**
 * OpenCatalogi Markup Render Service.
 *
 * One endpoint, in and out, no side effect: a client posts this app's markup
 * dialect and gets back the HTML this app renders for it. A mobile client that
 * renders its own markdown shows something different from the website, and the
 * difference is a defect report nobody can reproduce.
 *
 * The dialect is deliberately small and is documented in
 * `docs/features/public-and-community-surface.md`. Every character of input is
 * escaped before any markup is applied, so nothing a caller sends can reach the
 * output as HTML. That matters more here than anywhere else in this app: this
 * endpoint takes text from anyone and hands back markup a client will render.
 *
 * @category Service
 * @package  OCA\OpenCatalogi\Service\Community
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://www.OpenCatalogi.nl
 *
 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-client-renders-our-markup-the-way-we-render-it-req-pcs-107
 */

declare(strict_types=1);

namespace OCA\OpenCatalogi\Service\Community;

use OCA\OpenCatalogi\Contract\MarkupRenderServiceInterface;

/**
 * Renders this app's markup dialect to HTML, and stores nothing.
 *
 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-client-renders-our-markup-the-way-we-render-it-req-pcs-107
 */
class MarkupRenderService implements MarkupRenderServiceInterface {

	/**
	 * The largest body this endpoint renders.
	 *
	 * @var integer
	 */
	public const MAX_LENGTH = 64000;

	/**
	 * The schemes a link may use.
	 *
	 * Anything else, `javascript:` above all, renders as text rather than as a
	 * link. A renderer that emits whatever scheme it was handed turns every
	 * client of this endpoint into a way to run somebody else's code.
	 *
	 * @var array<int, string>
	 */
	public const ALLOWED_SCHEMES = ['http', 'https', 'mailto'];

	/**
	 * Render a body of markup.
	 *
	 * @param string $markup The body.
	 *
	 * @return array{html: string, truncated: boolean}
	 *
	 * @spec openspec/specs/public-and-community-surface/spec.md#requirement-a-client-renders-our-markup-the-way-we-render-it-req-pcs-107
	 */
	public function render(string $markup): array {
		[$markup, $truncated] = $this->capped(markup: $markup);
		$html = [];
		foreach ($this->blocksOf(markup: $markup) as $block) {
			$html[] = $this->renderBlock(block: $block);
		}

		return [
			'html' => implode("\n", $html),
			'truncated' => $truncated,
		];

	}//end render()

	/**
	 * Cut a body to the maximum length.
	 *
	 * @param string $markup The body.
	 *
	 * @return array{0: string, 1: boolean} The body, and whether it was cut.
	 */
	private function capped(string $markup): array {
		if (strlen($markup) > self::MAX_LENGTH) {
			return [substr($markup, 0, self::MAX_LENGTH), true];
		}

		return [$markup, false];
	}//end capped()

	/**
	 * The non-empty blocks of a body, trimmed, split on blank lines.
	 *
	 * @param string $markup The body.
	 *
	 * @return array<int, string> The blocks.
	 */
	private function blocksOf(string $markup): array {
		$blocks = preg_split('/\R{2,}/', str_replace("\r\n", "\n", $markup));
		if (is_array($blocks) === false) {
			$blocks = [$markup];
		}

		return array_values(array_filter(array_map('trim', $blocks), static fn (string $block): bool => $block !== ''));
	}//end blocksOf()

	/**
	 * Render one block.
	 *
	 * @param string $block The block.
	 *
	 * @return string The HTML.
	 */
	private function renderBlock(string $block): string {
		$lines = explode("\n", $block);

		return ($this->codeBlock(block: $block, lines: $lines)
			?? $this->heading(line: $lines[0])
			?? $this->quote(lines: $lines)
			?? $this->listOf(lines: $lines)
			?? '<p>' . $this->inline(text: implode(' ', array_map('trim', $lines))) . '</p>');
	}//end renderBlock()

	/**
	 * A fenced code block, or null when the block is not one.
	 *
	 * @param string             $block The block.
	 * @param array<int, string> $lines The block's lines.
	 *
	 * @return string|null The HTML.
	 */
	private function codeBlock(string $block, array $lines): ?string {
		if (str_starts_with($block, '```') === false) {
			return null;
		}

		$code = implode("\n", array_slice($lines, 1, (count($lines) - 1)));
		$code = preg_replace('/\n?```\s*$/', '', $code);

		return '<pre><code>' . $this->escape(text: (string)$code) . '</code></pre>';
	}//end codeBlock()

	/**
	 * A heading, or null when the first line is not one.
	 *
	 * @param string $line The first line of the block.
	 *
	 * @return string|null The HTML.
	 */
	private function heading(string $line): ?string {
		if (preg_match('/^(#{1,6})\s+(.*)$/', $line, $matches) !== 1) {
			return null;
		}

		$level = strlen($matches[1]);

		return '<h' . $level . '>' . $this->inline(text: $matches[2]) . '</h' . $level . '>';
	}//end heading()

	/**
	 * A block quote, or null when not every line is quoted.
	 *
	 * @param array<int, string> $lines The block's lines.
	 *
	 * @return string|null The HTML.
	 */
	private function quote(array $lines): ?string {
		if ($this->everyLineStartsWith(lines: $lines, prefix: '> ') === false) {
			return null;
		}

		$quoted = array_map(static fn (string $line): string => substr($line, 2), $lines);

		return '<blockquote><p>' . $this->inline(text: implode(' ', $quoted)) . '</p></blockquote>';
	}//end quote()

	/**
	 * A bulleted or numbered list, or null when the block is neither.
	 *
	 * @param array<int, string> $lines The block's lines.
	 *
	 * @return string|null The HTML.
	 */
	private function listOf(array $lines): ?string {
		if ($this->isList(lines: $lines, ordered: false) === true) {
			return $this->renderList(lines: $lines, tag: 'ul', pattern: '/^[-*]\s+/');
		}

		if ($this->isList(lines: $lines, ordered: true) === true) {
			return $this->renderList(lines: $lines, tag: 'ol', pattern: '/^\d+\.\s+/');
		}

		return null;
	}//end listOf()

	/**
	 * Whether every line of a block starts with a prefix.
	 *
	 * @param array<int, string> $lines The lines.
	 * @param string $prefix The prefix.
	 *
	 * @return boolean True when every line does.
	 */
	private function everyLineStartsWith(array $lines, string $prefix): bool {
		foreach ($lines as $line) {
			if (str_starts_with($line, $prefix) === false) {
				return false;
			}
		}

		return ($lines !== []);
	}//end everyLineStartsWith()

	/**
	 * Whether a block is a list.
	 *
	 * @param array<int, string> $lines The lines.
	 * @param boolean $ordered Whether to test for an ordered list.
	 *
	 * @return boolean True when every line is an item.
	 */
	private function isList(array $lines, bool $ordered): bool {
		$pattern = '/^[-*]\s+/';
		if ($ordered === true) {
			$pattern = '/^\d+\.\s+/';
		}

		foreach ($lines as $line) {
			if (preg_match($pattern, $line) !== 1) {
				return false;
			}
		}

		return ($lines !== []);
	}//end isList()

	/**
	 * Render a list.
	 *
	 * @param array<int, string> $lines The lines.
	 * @param string $tag The list tag.
	 * @param string $pattern The item prefix pattern.
	 *
	 * @return string The HTML.
	 */
	private function renderList(array $lines, string $tag, string $pattern): string {
		$items = [];
		foreach ($lines as $line) {
			$items[] = '<li>' . $this->inline(text: (string)preg_replace($pattern, '', $line)) . '</li>';
		}

		return '<' . $tag . '>' . implode('', $items) . '</' . $tag . '>';
	}//end renderList()

	/**
	 * Escape every character that means something in HTML.
	 *
	 * @param string $text The text.
	 *
	 * @return string The escaped text.
	 */
	private function escape(string $text): string {
		return htmlspecialchars($text, (ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5), 'UTF-8');
	}//end escape()

	/**
	 * Render the inline constructs inside already-escaped text.
	 *
	 * The escaping happens first, so a caller's `<script>` is `&lt;script&gt;`
	 * before any markup rule sees it and cannot become a tag afterwards.
	 *
	 * @param string $text The text.
	 *
	 * @return string The HTML.
	 */
	private function inline(string $text): string {
		$escaped = $this->escape(text: $text);

		$escaped = (string)preg_replace('/`([^`]+)`/', '<code>$1</code>', $escaped);
		$escaped = (string)preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped);
		$escaped = (string)preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $escaped);

		return (string)preg_replace_callback(
			'/\[([^\]]+)\]\(([^)\s]+)\)/',
			fn (array $matches): string => $this->link(matches: $matches),
			$escaped
		);

	}//end inline()

	/**
	 * One markdown link `[text](href)`, already escaped, as an anchor.
	 *
	 * @param array<int, string> $matches The whole link, its text and its href.
	 *
	 * @return string The anchor, or the text with the address when the scheme is not allowed.
	 */
	private function link(array $matches): string {
		$href = html_entity_decode($matches[2], (ENT_QUOTES | ENT_HTML5), 'UTF-8');
		$scheme = strtolower((string)parse_url($href, PHP_URL_SCHEME));

		if ($scheme !== '' && in_array($scheme, self::ALLOWED_SCHEMES, true) === false) {
			// Rendered as the text it is, never as a link. A scheme this
			// app does not allow is not a link it renders more
			// carefully; it is not a link.
			return $matches[1] . ' (' . $this->escape(text: $href) . ')';
		}

		return '<a href="' . $this->escape(text: $href) . '" rel="nofollow noopener">' . $matches[1] . '</a>';
	}//end link()
}//end class
