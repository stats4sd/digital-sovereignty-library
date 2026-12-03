<?php

namespace App\Support\Translation;

use RuntimeException;
use ZipArchive;

/**
 * Writes one translator hand-off document as a .docx: a short instruction block, then a
 * three-column table per section (reference | English | translation). Pure PHP (ZipArchive +
 * hand-written WordprocessingML), so the export runs on the server with no extra packages.
 *
 * {@see DocxReader} reads the same layout back: it finds rows by the id in the first cell,
 * so translators may restyle, reorder or delete rows but must not edit the reference column.
 */
class DocxWriter
{
    private const COLUMNS = [2500, 6449, 6449]; // twips; A4 landscape with 720 margins

    /** @var list<string> external hyperlink targets, rId = index + 1 */
    private array $links = [];

    private string $body = '';

    public function __construct(
        private readonly string $locale,
        private readonly string $sourceLocale = 'en',
        private readonly bool $rtl = false,
    ) {}

    /**
     * @param  array{title: string, sections: list<array{heading: string, segments: list<Segment>}>}  $document
     * @param  array<string, string>  $meta  machine-readable rows (`meta:<key>` => value)
     * @param  list<string>  $instructions
     */
    public function write(string $path, array $document, array $meta, array $instructions, string $languageName): void
    {
        $this->body = '';
        $this->links = [];

        $this->paragraph($document['title'], size: 36, bold: true, after: 60);
        $this->paragraph('English → '.$languageName, size: 24, colour: '555555', after: 200);

        foreach ($instructions as $line) {
            $this->paragraph($line, size: 20, after: 80);
        }

        $rows = '';

        foreach ($meta as $key => $value) {
            $rows .= '<w:tr>'.$this->cell(2500, $this->para($this->run('meta:'.$key, size: 14, colour: '808080', font: 'Consolas')))
                .$this->cell(12898, $this->para($this->run($value, size: 16, colour: '555555'))).'</w:tr>';
        }

        $this->body .= $this->table([2500, 12898], $rows);

        foreach ($document['sections'] as $section) {
            $this->paragraph($section['heading'], size: 28, bold: true, before: 360, after: 120, keepNext: true);
            $this->body .= $this->table(self::COLUMNS, $this->headerRow($languageName).implode('', array_map($this->segmentRow(...), $section['segments'])));
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot write $path");
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRelationships());
        $zip->addFromString('word/document.xml', $this->documentXml());
        $zip->addFromString('word/styles.xml', $this->styles());
        $zip->addFromString('word/_rels/document.xml.rels', $this->documentRelationships());
        $zip->close();
    }

    private function headerRow(string $languageName): string
    {
        $cells = '';

        foreach (['Reference (do not edit)', 'English', 'Translation: '.$languageName] as $index => $title) {
            $cells .= $this->cell(self::COLUMNS[$index], $this->para($this->run($title, size: 18, bold: true)), shade: 'E7E6E6');
        }

        return '<w:tr><w:trPr><w:cantSplit/><w:tblHeader/></w:trPr>'.$cells.'</w:tr>';
    }

    private function segmentRow(Segment $segment): string
    {
        $reference = $this->para($this->run($segment->label, size: 15, colour: '555555'));

        if ($segment->note !== null) {
            $reference .= $this->para($this->run($segment->note, size: 14, colour: '808080', italic: true));
        }

        $reference .= $this->para($this->run($segment->id, size: 12, colour: '999999', font: 'Consolas'));

        return '<w:tr>'
            .$this->cell(self::COLUMNS[0], $reference, shade: 'F7F7F7')
            .$this->cell(self::COLUMNS[1], $this->content($segment->source, $segment->html, target: false))
            .$this->cell(self::COLUMNS[2], $this->content($segment->target, $segment->html, target: true))
            .'</w:tr>';
    }

    /** Cell content for a source or target value: plain text, or inline HTML as real formatting. */
    private function content(string $value, bool $html, bool $target): string
    {
        $language = str_replace('_', '-', $target ? $this->locale : $this->sourceLocale);
        $rtl = $target && $this->rtl;

        if (! $html) {
            $runs = '';

            foreach (explode("\n", str_replace("\r", '', $value)) as $index => $line) {
                $runs .= ($index > 0 ? '<w:r><w:br/></w:r>' : '').$this->run($line, language: $language, rtl: $rtl);
            }

            return $this->para($runs, rtl: $rtl);
        }

        $runs = '';

        foreach (HtmlBlocks::runs($value) as $run) {
            if ($run['break']) {
                $runs .= '<w:r><w:br/></w:r>';

                continue;
            }

            $xml = $this->run(
                $run['text'],
                bold: $run['bold'],
                italic: $run['italic'],
                underline: $run['underline'] || $run['href'] !== null,
                colour: $run['href'] !== null ? '0563C1' : null,
                font: $run['code'] ? 'Consolas' : null,
                vert: $run['vert'],
                language: $language,
                rtl: $rtl,
            );

            $runs .= $run['href'] !== null ? '<w:hyperlink r:id="rId'.$this->link($run['href']).'">'.$xml.'</w:hyperlink>' : $xml;
        }

        return $this->para($runs, rtl: $rtl);
    }

    private function link(string $href): int
    {
        $index = array_search($href, $this->links, true);

        if ($index === false) {
            $this->links[] = $href;
            $index = count($this->links) - 1;
        }

        return $index + 1;
    }

    private function paragraph(string $text, int $size = 20, bool $bold = false, ?string $colour = null, int $before = 0, int $after = 0, bool $keepNext = false): void
    {
        $this->body .= '<w:p><w:pPr>'.($keepNext ? '<w:keepNext/>' : '')
            .'<w:spacing w:before="'.$before.'" w:after="'.$after.'"/></w:pPr>'
            .$this->run($text, size: $size, bold: $bold, colour: $colour).'</w:p>';
    }

    private function para(string $runs, bool $rtl = false): string
    {
        return '<w:p><w:pPr>'.($rtl ? '<w:bidi/>' : '').'<w:spacing w:before="40" w:after="40"/></w:pPr>'.$runs.'</w:p>';
    }

    private function run(
        string $text,
        int $size = 20,
        bool $bold = false,
        bool $italic = false,
        bool $underline = false,
        ?string $colour = null,
        ?string $font = null,
        ?string $vert = null,
        ?string $language = null,
        bool $rtl = false,
    ): string {
        $properties = ($font ? '<w:rFonts w:ascii="'.$font.'" w:hAnsi="'.$font.'" w:cs="'.$font.'"/>' : '')
            .($bold ? '<w:b/><w:bCs/>' : '')
            .($italic ? '<w:i/><w:iCs/>' : '')
            .($colour ? '<w:color w:val="'.$colour.'"/>' : '')
            .'<w:sz w:val="'.$size.'"/><w:szCs w:val="'.$size.'"/>'
            .($underline ? '<w:u w:val="single"/>' : '')
            .($vert ? '<w:vertAlign w:val="'.$vert.'"/>' : '')
            .($rtl ? '<w:rtl/>' : '')
            .($language ? '<w:lang w:val="'.$this->xml($language).'" w:bidi="'.$this->xml($language).'"/>' : '');

        return '<w:r><w:rPr>'.$properties.'</w:rPr><w:t xml:space="preserve">'.$this->xml($text).'</w:t></w:r>';
    }

    private function cell(int $width, string $content, ?string $shade = null): string
    {
        return '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/>'
            .($shade ? '<w:shd w:val="clear" w:color="auto" w:fill="'.$shade.'"/>' : '')
            .'</w:tcPr>'.$content.'</w:tc>';
    }

    /** @param  list<int>  $columns */
    private function table(array $columns, string $rows): string
    {
        $borders = '';

        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
            $borders .= '<w:'.$side.' w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>';
        }

        $grid = implode('', array_map(fn (int $width) => '<w:gridCol w:w="'.$width.'"/>', $columns));

        return '<w:tbl><w:tblPr><w:tblW w:w="'.array_sum($columns).'" w:type="dxa"/><w:tblBorders>'.$borders.'</w:tblBorders>'
            .'<w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="100" w:type="dxa"/>'
            .'<w:bottom w:w="40" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid>'.$grid.'</w:tblGrid>'.$rows.'</w:tbl><w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr></w:p>';
    }

    private function xml(string $text): string
    {
        // Strip characters XML 1.0 cannot carry, then escape.
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function documentXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body>'
            .$this->body
            .'<w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/>'
            .'<w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" w:header="360" w:footer="360" w:gutter="0"/></w:sectPr>'
            .'</w:body></w:document>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr>'
            .'<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:eastAsia="Calibri" w:cs="Arial"/><w:sz w:val="20"/><w:szCs w:val="20"/>'
            .'<w:lang w:val="en-GB" w:eastAsia="en-GB" w:bidi="ar-SA"/></w:rPr></w:rPrDefault>'
            .'<w:pPrDefault><w:pPr><w:spacing w:after="0" w:line="252" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style></w:styles>';
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            .'</Types>';
    }

    private function rootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rIdDoc" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';
    }

    private function documentRelationships(): string
    {
        $relationships = '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        foreach ($this->links as $index => $href) {
            $relationships .= '<Relationship Id="rId'.($index + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="'
                .$this->xml($href).'" TargetMode="External"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relationships.'</Relationships>';
    }
}
