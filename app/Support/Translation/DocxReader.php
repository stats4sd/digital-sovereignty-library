<?php

namespace App\Support\Translation;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Reads a translated hand-off .docx written by {@see DocxWriter}: every table row whose
 * first cell carries a segment id yields that row's English and translation text.
 *
 * Deliberately tolerant of what word processors do to a file: it ignores styling, takes the
 * accepted view of tracked changes (inserted text is read, deleted text is not), and does
 * not depend on row order or on the tables staying separate.
 */
class DocxReader
{
    public const ID_PATTERN = '/^[ \t]*((?:ui|site|module|session|item|glossary|trove|collection|trovetype|tagtype|tag):\S+)[ \t]*$/m';

    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @return array{meta: array<string, string>, rows: array<string, array{source: string, target: string}>}
     */
    public function read(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException("$path is not a readable .docx file.");
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml === false) {
            throw new RuntimeException("$path has no word/document.xml: is it a Word document?");
        }

        $document = new DOMDocument;
        $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::W);

        $meta = [];
        $rows = [];

        foreach ($xpath->query('//w:tr') as $row) {
            $cells = [];

            foreach ($xpath->query('./w:tc', $row) as $cell) {
                $cells[] = $this->cellText($xpath, $cell);
            }

            if (count($cells) >= 2 && preg_match('/^meta:([a-z_]+)$/', trim($cells[0]), $match)) {
                $meta[$match[1]] = trim($cells[1]);

                continue;
            }

            if (count($cells) >= 3 && preg_match(self::ID_PATTERN, $cells[0], $match)) {
                $rows[$match[1]] = ['source' => trim($cells[1]), 'target' => trim($cells[2])];
            }
        }

        return ['meta' => $meta, 'rows' => $rows];
    }

    private function cellText(DOMXPath $xpath, DOMElement $cell): string
    {
        $paragraphs = [];

        // Only the cell's own paragraphs, not those of a table nested inside it.
        foreach ($xpath->query('./w:p', $cell) as $paragraph) {
            $text = '';

            foreach ($xpath->query('.//w:t | .//w:br | .//w:cr | .//w:tab | .//w:noBreakHyphen', $paragraph) as $node) {
                $text .= match ($node->localName) {
                    't' => $node->textContent,
                    'tab' => "\t",
                    'noBreakHyphen' => '-',
                    default => "\n",
                };
            }

            $paragraphs[] = $text;
        }

        return implode("\n", $paragraphs);
    }
}
