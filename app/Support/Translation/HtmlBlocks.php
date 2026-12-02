<?php

namespace App\Support\Translation;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Splits rich-text HTML into the text-bearing blocks a translator works on (one paragraph,
 * heading, list item or table cell each), so a hand-off file never shows block markup and a
 * translation can later be poured back into the English structure block by block.
 *
 * The walk is deterministic: the n-th block of a document is always the same node, which is
 * what makes the `#n` suffix of a segment id a stable address for as long as the English
 * source is unchanged.
 */
class HtmlBlocks
{
    private const BLOCK_TAGS = [
        'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'figure', 'figcaption', 'section',
        'article', 'hr', 'dl', 'dt', 'dd',
    ];

    private const KIND_LABELS = [
        'p' => 'paragraph', 'div' => 'paragraph', 'li' => 'list item', 'blockquote' => 'quote',
        'pre' => 'code block', 'td' => 'table cell', 'th' => 'table heading',
        'figcaption' => 'caption', 'dt' => 'term', 'dd' => 'definition',
        'h1' => 'heading', 'h2' => 'heading', 'h3' => 'heading', 'h4' => 'heading',
        'h5' => 'heading', 'h6' => 'heading',
    ];

    public static function looksLikeHtml(?string $value): bool
    {
        return $value !== null && preg_match('/<\/?[a-z][a-z0-9]*\b[^>]*>/i', $value) === 1;
    }

    /**
     * @return list<array{kind: string, html: string}> text-bearing blocks, in document order
     */
    public static function split(?string $html): array
    {
        if ($html === null || trim($html) === '') {
            return [];
        }

        $blocks = [];
        self::walk(self::body($html), 'p', $blocks);

        return $blocks;
    }

    public static function kindLabel(string $kind): string
    {
        return self::KIND_LABELS[$kind] ?? 'text';
    }

    /** Plain text of an HTML fragment, whitespace collapsed, `<br>` kept as a line break. */
    public static function plainText(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        // Source line breaks are just whitespace in HTML; only <br> is a real one.
        $text = preg_replace('/\s+/u', ' ', $html);
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[^\S\n]+/u', ' ', $text);

        return trim(preg_replace('/ ?\n ?/', "\n", $text));
    }

    /**
     * Inline runs of a block for a word processor: text plus the formatting that applies.
     *
     * @return list<array{text: string, bold: bool, italic: bool, underline: bool, code: bool, vert: ?string, href: ?string, break: bool}>
     */
    public static function runs(string $inlineHtml): array
    {
        $runs = [];
        $format = ['bold' => false, 'italic' => false, 'underline' => false, 'code' => false, 'vert' => null, 'href' => null];

        self::collectRuns(self::body($inlineHtml), $format, $runs);

        return $runs;
    }

    private static function body(string $html): DOMElement
    {
        $document = new DOMDocument;

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
            .$html.'</body></html>'
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document->getElementsByTagName('body')->item(0);
    }

    /**
     * @param  list<array{kind: string, html: string}>  $blocks
     */
    private static function walk(DOMNode $node, string $kind, array &$blocks): void
    {
        $inline = [];

        $flush = function () use (&$inline, &$blocks, $kind): void {
            $html = '';

            foreach ($inline as $child) {
                $html .= $child->ownerDocument->saveHTML($child);
            }

            $inline = [];

            if (trim(self::plainText($html)) !== '') {
                $blocks[] = ['kind' => $kind, 'html' => trim($html)];
            }
        };

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), self::BLOCK_TAGS, true)) {
                $flush();

                $tag = strtolower($child->tagName);

                if ($tag === 'pre') {
                    $text = trim($child->textContent);

                    if ($text !== '') {
                        $blocks[] = ['kind' => 'pre', 'html' => nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5), false)];
                    }

                    continue;
                }

                // A wrapper passes its own kind down, so `<li><p>…</p></li>` reads as a list item.
                $childKind = in_array($tag, ['p', 'div', 'section', 'article'], true) && $kind !== 'p' ? $kind : $tag;

                self::walk($child, $childKind, $blocks);

                continue;
            }

            $inline[] = $child;
        }

        $flush();
    }

    /**
     * @param  array{bold: bool, italic: bool, underline: bool, code: bool, vert: ?string, href: ?string}  $format
     * @param  list<array<string, mixed>>  $runs
     */
    private static function collectRuns(DOMNode $node, array $format, array &$runs): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text = preg_replace('/\s+/u', ' ', $child->nodeValue);

                if ($text !== '') {
                    $runs[] = ['text' => $text, 'break' => false] + $format;
                }

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if ($tag === 'br') {
                $runs[] = ['text' => '', 'break' => true] + $format;

                continue;
            }

            $next = $format;

            match ($tag) {
                'strong', 'b' => $next['bold'] = true,
                'em', 'i' => $next['italic'] = true,
                'u' => $next['underline'] = true,
                'code', 'kbd', 'samp' => $next['code'] = true,
                'sup' => $next['vert'] = 'superscript',
                'sub' => $next['vert'] = 'subscript',
                'a' => $next['href'] = $child->getAttribute('href') ?: null,
                default => null,
            };

            self::collectRuns($child, $next, $runs);
        }
    }
}
