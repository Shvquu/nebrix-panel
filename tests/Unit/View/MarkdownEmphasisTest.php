<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\View;

use Nebrix\Marketing\Markdown as MarketingMarkdown;
use Nebrix\Support\Markdown as HelpMarkdown;
use Nebrix\View\MarkdownEmphasis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Emphasis and headings of both Markdown renderers in linear time: the same
 * results as the lazy regular expressions used before, and no input – a
 * staff member's blog or help article, a preview, a generated draft – can
 * make them slow (unclosed emphasis took about 6 s for 100 kB).
 */
final class MarkdownEmphasisTest extends TestCase
{
    /** rule => [the former regular expression, delimiter, opener, closer, tag, stop character] */
    private const RULES = [
        'marketing **' => ['/\*\*(?=[^\s<])([^<]+?)(?<=[^\s<])\*\*/u', '**', '/(?=\*\*[^\s<])/u', '/(?<=[^\s<])(?=\*\*)/u', 'strong', '<'],
        'marketing __' => ['/(?<![\p{L}\p{N}_])__(?=[^\s<])([^<]+?)(?<=[^\s<])__(?![\p{L}\p{N}_])/u', '__', '/(?<![\p{L}\p{N}_])(?=__[^\s<])/u', '/(?<=[^\s<])(?=__(?![\p{L}\p{N}_]))/u', 'strong', '<'],
        'marketing *' => ['/(?<!\*)\*(?=[^\s*<])([^<]+?)(?<=[^\s*<])\*(?!\*)/u', '*', '/(?<!\*)(?=\*[^\s*<])/u', '/(?<=[^\s*<])(?=\*(?!\*))/u', 'em', '<'],
        'marketing _' => ['/(?<![\p{L}\p{N}_])_(?=[^\s_<])([^<]+?)(?<=[^\s_<])_(?![\p{L}\p{N}_])/u', '_', '/(?<![\p{L}\p{N}_])(?=_[^\s_<])/u', '/(?<=[^\s_<])(?=_(?![\p{L}\p{N}_]))/u', 'em', '<'],
        'help **' => ['/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '**', '/(?=\*\*\S)/u', '/(?<=\S)(?=\*\*)/u', 'strong', "\n"],
        'help *' => ['/(?<![\w*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![\w*])/u', '*', '/(?<![\w*])(?=\*[^\s*])/u', '/(?<=[^\s*])(?=\*(?![\w*]))/u', 'em', "\n"],
    ];

    public function testTheSameResultsAsTheFormerRegularExpressions(): void
    {
        $alphabet = ['*', '*', '*', '_', '_', 'a', 'b', ' ', '<', 'ä', '€', "\u{00A0}", '1', "\n", '&', ';'];
        mt_srand(20261129);
        foreach (self::RULES as $name => [$regex, $delimiter, $opener, $closer, $tag, $stop]) {
            for ($i = 0; $i < 3000; $i++) {
                $text = '';
                for ($length = mt_rand(0, 16); $length > 0; $length--) {
                    $text .= $alphabet[mt_rand(0, count($alphabet) - 1)];
                }
                self::assertSame(
                    (string) preg_replace($regex, '<' . $tag . '>$1</' . $tag . '>', $text),
                    MarkdownEmphasis::wrap($text, $delimiter, $opener, $closer, $tag, $stop),
                    $name . ': ' . json_encode($text),
                );
            }
        }
        // The renderers keep their output.
        self::assertSame('<p>Mit <strong>fett</strong>, <em>kursiv</em>, <strong>auch</strong> und <em>so</em>; **offen, snake_case_name und 2<em>3</em>4</p>', MarketingMarkdown::toHtml('Mit **fett**, *kursiv*, __auch__ und _so_; **offen, snake_case_name und 2*3*4'));
        self::assertSame('<p><strong>a</strong> und <em>x <strong>y</strong></em>, **offen und 2*3*4</p>', HelpMarkdown::render('**a** und *x **y***, **offen und 2*3*4'));
        self::assertSame('<h2>Titel</h2>', MarketingMarkdown::toHtml('## Titel ##'));
        self::assertSame('<h3>Titel #1</h3>', HelpMarkdown::render('## Titel #1 ##'));
        self::assertSame('<h2>#</h2>', HelpMarkdown::render('# ##'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathologicalInputs(): array
    {
        return [
            'unclosed bold' => [str_repeat('**a ', 25000)],
            'unclosed italic' => [str_repeat('*a ', 33334)],
            'unclosed underscores' => [str_repeat('_a ', 33334)],
            'unclosed double underscores' => [str_repeat('__a ', 25000)],
            'umlauts' => [str_repeat('**ä ', 25000)],
            'only stars' => [str_repeat('*', 100000)],
            'emphasis between tags' => [str_repeat('**a `b` ', 12500)],
            'heading with a run of #' => ['# ' . str_repeat('#', 100000) . 'b'],
            'heading with spaces' => ['# a' . str_repeat(' ', 100000) . 'b'],
            'brackets' => [str_repeat('[', 100000) . ']x)'],
            'links without end' => [str_repeat('[a](', 25000) . 'x y)'],
            'code spans' => [str_repeat('`a', 50000)],
        ];
    }

    #[DataProvider('pathologicalInputs')]
    public function testNoInputMakesTheRenderersSlow(string $markdown): void
    {
        foreach ([
            'marketing' => static fn (): string => MarketingMarkdown::toHtml($markdown, 'https://example.test'),
            'help center' => static fn (): string => HelpMarkdown::render($markdown),
            'plain text' => static fn (): string => MarketingMarkdown::toPlainText($markdown) . HelpMarkdown::toText($markdown),
        ] as $renderer => $render) {
            $started = microtime(true);
            $html = $render();
            $seconds = microtime(true) - $started;
            self::assertLessThan(1.0, $seconds, sprintf('%s renderer took %.2f s', $renderer, $seconds));
            self::assertNotSame('', $html, $renderer);
        }
    }
}
