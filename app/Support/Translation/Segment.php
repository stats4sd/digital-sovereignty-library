<?php

namespace App\Support\Translation;

/**
 * One translatable unit in a translator hand-off file: a UI string, a plain model field, or
 * one block (paragraph, list item, heading, table cell) of a rich-text field.
 *
 * `source` and `target` are plain text unless `html` is true, in which case they hold the
 * block's inline HTML (`<strong>`, `<em>`, `<a href>` …) and never a block-level tag.
 */
final class Segment
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $source,
        public readonly string $target = '',
        public readonly bool $html = false,
        public readonly ?string $note = null,
    ) {}

    public function sourceText(): string
    {
        return $this->html ? HtmlBlocks::plainText($this->source) : $this->source;
    }

    public function targetText(): string
    {
        return $this->html ? HtmlBlocks::plainText($this->target) : $this->target;
    }

    public function isTranslated(): bool
    {
        return trim($this->targetText()) !== '';
    }

    public function sourceWords(): int
    {
        return self::countWords($this->sourceText());
    }

    public static function countWords(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’\-]*/u', $text);
    }
}
