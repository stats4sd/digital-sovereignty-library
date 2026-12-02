<?php

use App\Support\Translation\HtmlBlocks;

it('splits rich text into its text-bearing blocks in document order', function () {
    $blocks = HtmlBlocks::split(
        '<h2>Why it matters</h2><p>First <strong>bold</strong> point.</p>'
        .'<ul><li>One</li><li><p>Two</p><ul><li>Nested</li></ul></li></ul>'
        .'<blockquote><p>Quoted.</p></blockquote>'
        .'<table><tr><th>Head</th><td>Cell</td></tr></table><p> </p><hr>'
    );

    expect(array_column($blocks, 'kind'))->toBe(['h2', 'p', 'li', 'li', 'li', 'blockquote', 'th', 'td'])
        ->and(array_column($blocks, 'html'))->toBe([
            'Why it matters', 'First <strong>bold</strong> point.', 'One', 'Two', 'Nested', 'Quoted.', 'Head', 'Cell',
        ]);
});

it('treats text without block markup as a single block', function () {
    expect(HtmlBlocks::split('Plain <em>inline</em> text'))->toBe([['kind' => 'p', 'html' => 'Plain <em>inline</em> text']])
        ->and(HtmlBlocks::split(''))->toBe([])
        ->and(HtmlBlocks::looksLikeHtml('2 < 3 and 4 > 1'))->toBeFalse()
        ->and(HtmlBlocks::looksLikeHtml('<p>x</p>'))->toBeTrue();
});

it('keeps non-ASCII text intact', function () {
    expect(HtmlBlocks::split('<p>Souveraineté — السيادة الرقمية 数字主权</p>')[0]['html'])
        ->toBe('Souveraineté — السيادة الرقمية 数字主权');
});

it('turns inline markup into formatted runs', function () {
    $runs = HtmlBlocks::runs('See <a href="https://example.org/x?a=1&amp;b=2">the <strong>guide</strong></a><br>now');

    expect(array_column($runs, 'text'))->toBe(['See ', 'the ', 'guide', '', 'now'])
        ->and($runs[1]['href'])->toBe('https://example.org/x?a=1&b=2')
        ->and($runs[2]['bold'])->toBeTrue()
        ->and($runs[2]['href'])->toBe('https://example.org/x?a=1&b=2')
        ->and($runs[3]['break'])->toBeTrue()
        ->and($runs[4]['href'])->toBeNull();
});

it('reduces a block to plain text for word counts and comparisons', function () {
    expect(HtmlBlocks::plainText("A  <strong>bold</strong>\n move<br>next &amp; last"))->toBe("A bold move\nnext & last");
});
